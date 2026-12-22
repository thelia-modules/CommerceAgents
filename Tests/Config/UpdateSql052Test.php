<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use CommerceAgents\Model\AgentCapability;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentTrigger;
use CommerceAgents\Model\AgentTriggerQuery;
use CommerceAgents\Model\Map\AgentTriggerTableMap;
use CommerceAgents\Service\AgentPresets;
use Thelia\Test\IntegrationTestCase;

/**
 * 0.5.2.sql gives the welcome agents already installed the conditions of their preset. It only writes rows, so it
 * runs on the real tables inside the transaction of the test, twice like on any later update.
 */
final class UpdateSql052Test extends IntegrationTestCase
{
    private const CONDITIONS = ['requires_newsletter' => true, 'delay_minutes' => 30];

    public function testOnlyTheWelcomeAgentsThatWriteToCustomersGetTheConditions(): void
    {
        $welcome = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.profile.read', 'catalog.read'], null);
        $capped = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.profile.read'], '{"max_per_day":5}');
        $merchantOnly = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.read'], null);
        $fromScratch = $this->trigger(null, ['customer.profile.read'], null);
        $otherEvent = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.profile.read'], null, 'action.order.pay');
        $emptyObject = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.profile.read'], '{}');
        $jsonNull = $this->trigger(AgentPresets::WELCOME_NEW_CUSTOMER, ['customer.profile.read'], 'null');

        $this->runUpdateFile();
        $this->runUpdateFile();

        self::assertSame(self::CONDITIONS, $this->conditionsOf($welcome));
        self::assertSame(self::CONDITIONS + ['max_per_day' => 5], $this->conditionsOf($capped), 'what the trigger held is kept');
        self::assertNull($this->conditionsOf($merchantOnly));
        self::assertNull($this->conditionsOf($fromScratch));
        self::assertNull($this->conditionsOf($otherEvent));
        self::assertSame(self::CONDITIONS, $this->conditionsOf($emptyObject));
        self::assertSame(self::CONDITIONS, $this->conditionsOf($jsonNull));
    }

    /**
     * @param list<string> $capabilities
     */
    private function trigger(?string $presetCode, array $capabilities, ?string $conditions, string $eventName = 'action.createCustomer'): int
    {
        $definition = (new AgentDefinition())->setCode('agent-'.uniqid('', true))->setTitle('Migration')->setPresetCode($presetCode)->setEnabled(1);
        $definition->save();
        foreach ($capabilities as $capability) {
            (new AgentCapability())->setAgentDefinitionId($definition->getId())->setCapability($capability)->save();
        }
        $trigger = (new AgentTrigger())->setAgentDefinitionId($definition->getId())->setType('event')->setEventName($eventName)->setConditions($conditions)->setEnabled(1);
        $trigger->save();

        return $trigger->getId();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function conditionsOf(int $triggerId): ?array
    {
        AgentTriggerTableMap::clearInstancePool();
        $conditions = AgentTriggerQuery::create()->findPk($triggerId)?->getConditions();

        return null === $conditions ? null : json_decode($conditions, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function runUpdateFile(): void
    {
        $sql = (string) preg_replace('/--.*$/m', '', (string) file_get_contents(__DIR__.'/../../Config/update/0.5.2.sql'));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->getPropelConnection()->exec($statement);
        }
    }
}
