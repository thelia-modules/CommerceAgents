<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * Config/update/*.sql must survive being replayed against a schema
 * where they already ran, because CommerceAgents::update() no longer trusts
 * $currentVersion to skip files it believes are already applied (that value
 * comes from Thelia\Module\ModuleManagement, which can record a version
 * ahead of what the schema actually has -- see the module README, "Schema
 * migrations" section).
 */
class UpdateSqlIdempotencyTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function updateFiles(): array
    {
        $files = glob(__DIR__.'/../../Config/update/*.sql');
        self::assertNotFalse($files);
        self::assertNotEmpty($files, 'update file discovery must not silently find nothing');

        return $files;
    }

    /**
     * Strips `-- ...` line comments so an explanatory comment mentioning a
     * statement keyword in prose (e.g. "no IF NOT EXISTS for foreign keys,
     * unlike ADD COLUMN/ADD INDEX above") cannot be mistaken for the SQL
     * itself.
     */
    private static function withoutLineComments(string $sql): string
    {
        return (string) preg_replace('/--.*$/m', '', $sql);
    }

    public function testCreateTableStatementsAreGuarded(): void
    {
        foreach (self::updateFiles() as $file) {
            $sql = self::withoutLineComments((string) file_get_contents($file));

            preg_match_all('/CREATE TABLE\s+(?!IF NOT EXISTS)/i', $sql, $matches);

            self::assertSame(
                [],
                $matches[0],
                basename($file).' has a CREATE TABLE without IF NOT EXISTS: replaying it against an already-migrated schema would fail with "table already exists".',
            );
        }
    }

    public function testNoStatementUsesAGuardOfMariaDbOnly(): void
    {
        foreach (self::updateFiles() as $file) {
            $sql = self::withoutLineComments((string) file_get_contents($file));

            preg_match_all('/\b(?:ADD|DROP|MODIFY|CHANGE)\s+(?:COLUMN|INDEX|KEY|CONSTRAINT|FOREIGN KEY)\s+IF\s+(?:NOT\s+)?EXISTS/i', $sql, $matches);

            self::assertSame(
                [],
                $matches[0],
                basename($file).' guards an ALTER with IF [NOT] EXISTS: MySQL answers with a syntax error (1064). Run a prepared statement only when information_schema says so, as 0.5.0.sql does.',
            );
        }
    }

    public function testAddColumnStatementsAreGuarded(): void
    {
        $this->assertGuardedByInformationSchema('/ADD COLUMN\s+`?(\w+)`?/i', 'COLUMNS', 'COLUMN_NAME', 'duplicate column');
    }

    public function testAddIndexStatementsAreGuarded(): void
    {
        $this->assertGuardedByInformationSchema('/ADD INDEX\s+`?(\w+)`?/i', 'STATISTICS', 'INDEX_NAME', 'duplicate key name');
    }

    /**
     * A bare `ADD CONSTRAINT` outside of a CREATE TABLE (which is atomically guarded by IF NOT EXISTS already) is
     * run as a prepared statement only when information_schema says the constraint is missing.
     */
    public function testAddConstraintStatementsAreGuarded(): void
    {
        $this->assertGuardedByInformationSchema('/ALTER TABLE `\w+` ADD CONSTRAINT `(\w+)`/i', 'TABLE_CONSTRAINTS', 'CONSTRAINT_NAME', 'duplicate key name');
    }

    private function assertGuardedByInformationSchema(string $added, string $view, string $column, string $error): void
    {
        foreach (self::updateFiles() as $file) {
            $sql = self::withoutLineComments((string) file_get_contents($file));

            preg_match_all($added, $sql, $matches);

            $unguarded = array_values(array_filter(
                $matches[1],
                static fn (string $name): bool => 1 !== preg_match(
                    '/SELECT 1 FROM `information_schema`\.`'.$view.'`[^;]*?`'.$column."` = '".$name."'/",
                    $sql,
                ),
            ));

            self::assertSame([], $unguarded, basename($file).' adds without an information_schema check: replaying it against an already-migrated schema would fail with "'.$error.'".');
        }
    }
}
