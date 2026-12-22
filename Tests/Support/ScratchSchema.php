<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Symfony\Component\Dotenv\Dotenv;
use Thelia\Core\Install\Database;
use Thelia\Test\TestToken;

/**
 * Runs an update file on scratch copies of the tables it touches (never on the real ones). DDL commits, so it runs on
 * its own connection: on the one of the integration tests it would end the transaction that rolls the other tests
 * back. The class using it names the copies with SCRATCH_PREFIX and lists the tables in TABLES.
 */
trait ScratchSchema
{
    private \PDO $connection;

    private function runUpdateFile(string $version): void
    {
        $sql = (string) file_get_contents(__DIR__.'/../../Config/update/'.$version.'.sql');
        $sql = (string) preg_replace('/--.*$/m', '', $sql);
        foreach (self::TABLES as $table) {
            $sql = str_replace('`'.$table.'`', '`'.self::SCRATCH_PREFIX.$table.'`', $sql);
            // The checks read information_schema by name.
            $sql = str_replace("`TABLE_NAME` = '".$table."'", "`TABLE_NAME` = '".self::SCRATCH_PREFIX.$table."'", $sql);
        }
        // The name of a foreign key is unique in a database, where the real table may hold it already.
        $sql = str_replace('fk_agent_', self::SCRATCH_PREFIX.'fk_agent_', $sql);

        // Cut into statements by the core, as on a module update.
        $file = (string) tempnam(sys_get_temp_dir(), 'update-sql-');
        file_put_contents($file, $sql);
        try {
            (new Database($this->connection))->insertSql(null, [$file]);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return list<string>
     */
    private function columns(string $table): array
    {
        $rows = $this->connection
            ->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' ORDER BY COLUMN_NAME")
            ->fetchAll(\PDO::FETCH_COLUMN);

        return array_values($rows);
    }

    private function dropScratchTables(): void
    {
        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $this->connection->exec('DROP TABLE IF EXISTS `'.self::SCRATCH_PREFIX.$table.'`');
        }
        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function ownConnection(): \PDO
    {
        $file = \dirname(__DIR__, 5).'/.env.test';
        if (!is_file($file)) {
            self::markTestSkipped('No .env.test: the test database is unknown.');
        }

        $dotenv = new Dotenv();
        $values = $dotenv->parse((string) file_get_contents($file));
        // Read after .env.test, as Symfony does: the CI writes its database there.
        if (is_file($file.'.local')) {
            $values = [...$values, ...$dotenv->parse((string) file_get_contents($file.'.local'))];
        }
        $pick = static fn (string $name): string => (string) ($values[$name] ?? getenv($name));

        // A process running next to others (TEST_TOKEN) has a database of its own.
        $database = $pick('DATABASE_NAME');
        $suffix = class_exists(TestToken::class) ? TestToken::suffix() : '';
        if ('' !== $suffix && !str_ends_with($database, $suffix)) {
            $database .= $suffix;
        }

        $connection = new \PDO(
            \sprintf('mysql:host=%s;port=%s;dbname=%s', $pick('DATABASE_HOST'), $pick('DATABASE_PORT'), $database),
            $pick('DATABASE_USER'),
            $pick('DATABASE_PASSWORD'),
        );
        $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $connection;
    }
}
