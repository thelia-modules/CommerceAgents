<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Service\CapabilityCatalog;
use CommerceAgents\Tests\Support\ScratchSchema;
use PHPUnit\Framework\TestCase;

/**
 * 0.5.0.sql drops what the LLM layer of the module stored. It is run here on
 * scratch copies of the three tables it touches (never on the real ones), twice,
 * because every update file is replayed on each module update. DDL commits, so it
 * runs on its own connection: on the one of the integration tests it would end the
 * transaction that rolls the other tests back.
 */
final class UpdateSql050Test extends TestCase
{
    use ScratchSchema;

    private const SCRATCH_PREFIX = 'zz050_';

    private const TABLES = ['agent_model', 'agent_message', 'agent_definition', 'agent_review_reply', 'agent_staged_change', 'agent_capability'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::ownConnection();
        $this->dropScratchTables();
    }

    protected function tearDown(): void
    {
        $this->dropScratchTables();
        parent::tearDown();
    }

    public function testItDropsTheModelTheTokenColumnsAndThePerAgentModelAndKeepsTheRest(): void
    {
        $connection = $this->connection;
        $connection->exec('CREATE TABLE `zz050_agent_model` (`id` INT PRIMARY KEY, `model_id` VARCHAR(120))');
        $connection->exec('CREATE TABLE `zz050_agent_message` (`id` INT PRIMARY KEY, `content` TEXT, `tokens_in` INT, `tokens_out` INT, `model` VARCHAR(120), `cost` DECIMAL(14,8))');
        $connection->exec('CREATE TABLE `zz050_agent_definition` (`id` INT PRIMARY KEY, `role_prompt` TEXT, `provider` VARCHAR(40), `model` VARCHAR(120), `monthly_budget_usd` DECIMAL(12,4), `auto_apply` TINYINT NOT NULL DEFAULT 0, `preset_code` VARCHAR(60))');
        $connection->exec('CREATE TABLE `zz050_agent_review_reply` (`id` INT PRIMARY KEY, `staged_change_id` INT NULL)');
        $connection->exec('CREATE TABLE `zz050_agent_staged_change` (`id` INT PRIMARY KEY, `status` VARCHAR(20) NOT NULL, `error` TEXT NULL)');
        $connection->exec('CREATE TABLE `zz050_agent_capability` (`id` INT PRIMARY KEY, `agent_definition_id` INT NOT NULL, `capability` VARCHAR(60) NOT NULL)');
        $connection->exec("INSERT INTO `zz050_agent_staged_change` (`id`, `status`) VALUES (1, 'pending'), (2, 'applied'), (3, 'rejected')");
        $connection->exec("INSERT INTO `zz050_agent_message` (`id`, `content`, `tokens_in`) VALUES (1, 'kept text', 10)");

        $this->runUpdateFile('0.5.0');
        $this->runUpdateFile('0.5.0');

        self::assertSame([], $this->tables(['zz050_agent_model']), 'agent_model is dropped');
        self::assertSame(['content', 'id'], $this->columns('zz050_agent_message'));
        self::assertSame(['acting_admin_id', 'id', 'monthly_budget_usd', 'preset_code', 'role_prompt'], $this->columns('zz050_agent_definition'), 'the per-agent budget stays until the migration command has carried it, auto_apply goes, the acting administrator comes');
        self::assertSame(['approval_id', 'id', 'staged_change_id'], $this->columns('zz050_agent_review_reply'));
        self::assertSame(
            [[1, 'rejected', 'migrated'], [2, 'applied', null], [3, 'rejected', null]],
            array_map('array_values', $connection->query('SELECT `id`, `status`, `error` FROM `zz050_agent_staged_change` ORDER BY `id`')->fetchAll(\PDO::FETCH_NUM)),
            'what waited is closed with the note migrated, what was decided is left alone',
        );
        self::assertSame('kept text', $connection->query('SELECT `content` FROM `zz050_agent_message` WHERE `id` = 1')->fetchColumn());
    }

    public function testItRemovesTheRetiredMarketingWriteCapabilityFromEveryAgentAndKeepsTheOthers(): void
    {
        $connection = $this->connection;
        $connection->exec('CREATE TABLE `zz050_agent_model` (`id` INT PRIMARY KEY, `model_id` VARCHAR(120))');
        $connection->exec('CREATE TABLE `zz050_agent_message` (`id` INT PRIMARY KEY, `content` TEXT, `tokens_in` INT, `tokens_out` INT, `model` VARCHAR(120), `cost` DECIMAL(14,8))');
        $connection->exec('CREATE TABLE `zz050_agent_definition` (`id` INT PRIMARY KEY, `role_prompt` TEXT, `provider` VARCHAR(40), `model` VARCHAR(120), `monthly_budget_usd` DECIMAL(12,4), `auto_apply` TINYINT NOT NULL DEFAULT 0, `preset_code` VARCHAR(60))');
        $connection->exec('CREATE TABLE `zz050_agent_review_reply` (`id` INT PRIMARY KEY, `staged_change_id` INT NULL)');
        $connection->exec('CREATE TABLE `zz050_agent_staged_change` (`id` INT PRIMARY KEY, `status` VARCHAR(20) NOT NULL, `error` TEXT NULL)');
        $connection->exec('CREATE TABLE `zz050_agent_capability` (`id` INT PRIMARY KEY, `agent_definition_id` INT NOT NULL, `capability` VARCHAR(60) NOT NULL)');
        $connection->exec("INSERT INTO `zz050_agent_capability` (`id`, `agent_definition_id`, `capability`) VALUES (1, 1, 'marketing.write'), (2, 1, 'catalog.read'), (3, 2, 'marketing.write')");

        $this->runUpdateFile('0.5.0');
        $this->runUpdateFile('0.5.0');

        self::assertSame(
            ['catalog.read'],
            $connection->query('SELECT `capability` FROM `zz050_agent_capability` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    public function testTheMarketingWriteCapabilityIsNoLongerOffered(): void
    {
        self::assertNotContains('marketing.write', Capability::ALL);
        self::assertArrayNotHasKey('marketing.write', (new \ReflectionClassConstant(CapabilityCatalog::class, 'DEFINITIONS'))->getValue());
    }

    public function testTheInstallSchemaAndTheMappingAgreeWithTheMigration(): void
    {
        $install = (string) file_get_contents(__DIR__.'/../../Config/TheliaMain.sql');
        $schema = (string) file_get_contents(__DIR__.'/../../Config/schema.xml');

        foreach ([$install, $schema] as $source) {
            self::assertStringNotContainsString('agent_model', $source);
            self::assertStringNotContainsString('tokens_in', $source);
            self::assertStringNotContainsString('tokens_out', $source);
            self::assertStringNotContainsString('auto_apply', $source);
            self::assertStringContainsString('acting_admin_id', $source);
        }
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function tables(array $names): array
    {
        $in = "'".implode("','", $names)."'";

        return array_values($this->connection
            ->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in})")
            ->fetchAll(\PDO::FETCH_COLUMN));
    }
}
