<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use CommerceAgents\Tests\Support\ScratchSchema;
use PHPUnit\Framework\TestCase;

/**
 * The update files that add columns, run on tables in the shape of the version before them, then again, as every later
 * update of the module does.
 */
final class UpdateSqlGuardedColumnsTest extends TestCase
{
    use ScratchSchema;

    private const SCRATCH_PREFIX = 'zz03x_';

    private const TABLES = ['agent_staged_change', 'agent_definition', 'agent_conversation', 'agent_outbound_message', 'agent_memory'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::ownConnection();
        $this->dropScratchTables();
        $this->connection->exec('CREATE TABLE `zz03x_agent_definition` (`id` INTEGER PRIMARY KEY, `consecutive_failures` INT)');
        $this->connection->exec('CREATE TABLE `zz03x_agent_staged_change` (`id` INT PRIMARY KEY, `conversation_id` INT, `admin_id` INT NOT NULL)');
        $this->connection->exec('CREATE TABLE `zz03x_agent_conversation` (`id` INT PRIMARY KEY, `locale` VARCHAR(10))');
        $this->connection->exec('CREATE TABLE `zz03x_agent_outbound_message` (`id` INT PRIMARY KEY, `business_reference` VARCHAR(255))');
    }

    protected function tearDown(): void
    {
        $this->dropScratchTables();
        parent::tearDown();
    }

    public function testTheyAddWhatIsMissingAndCanBeRunAgain(): void
    {
        foreach ([1, 2] as $ignored) {
            foreach (['0.3.2', '0.3.3', '0.3.4', '0.3.8'] as $version) {
                $this->runUpdateFile($version);
            }
        }

        self::assertSame(['admin_id', 'agent_definition_id', 'conversation_id', 'id'], $this->columns('zz03x_agent_staged_change'));
        self::assertSame(['id', 'locale', 'proactive_dismissed', 'proactive_last_prompted_at', 'proactive_prompt_count', 'proactive_scenarios'], $this->columns('zz03x_agent_conversation'));
        self::assertSame(['consecutive_failures', 'id', 'preset_code'], $this->columns('zz03x_agent_definition'));
        self::assertSame(['body_excerpt', 'business_reference', 'id'], $this->columns('zz03x_agent_outbound_message'));
        self::assertSame(
            ['idx_agent_staged_change_definition'],
            $this->connection->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz03x_agent_staged_change' AND INDEX_NAME <> 'PRIMARY'")->fetchAll(\PDO::FETCH_COLUMN),
        );
        self::assertSame(
            ['zz03x_fk_agent_staged_change_definition'],
            $this->connection->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'zz03x_agent_staged_change' AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->fetchAll(\PDO::FETCH_COLUMN),
        );
    }
}
