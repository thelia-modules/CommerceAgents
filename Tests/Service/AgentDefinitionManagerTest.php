<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\AgentTriggerQuery;
use CommerceAgents\Model\Map\AgentRunTableMap;
use CommerceAgents\Service\ActingAdminRecorder;
use CommerceAgents\Service\AgentDefinitionManager;
use CommerceAgents\Service\AgentPresets;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AbandonedCartFinder;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Run\LowStockFinder;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Service\TriggerCatalog;
use CommerceAgents\Tests\Support\FakeSiteDefaultLocaleProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Translation\Translator;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * replaceTriggers() must seed agent_trigger.next_run_at at creation
 * (and on any cron_expression change) or
 * a fresh cron trigger is never picked up by
 * AgentRunQueue::enqueueDueCronRuns() -- dueTriggers() only matches rows
 * where next_run_at <= now, which a NULL column never satisfies.
 */
class AgentDefinitionManagerTest extends IntegrationTestCase
{
    private AgentDefinitionManager $manager;

    private AgentRunQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = new AgentRunQueue(
            new NullLogger(),
            new AbandonedCartFinder(new TheliaNewsletterGateway()),
            new LowStockFinder(),
            new AssistantLocaleResolver(new FakeSiteDefaultLocaleProvider('en_US')),
            new ToolApprovals(),
        );
        $this->manager = new AgentDefinitionManager(
            new TriggerCatalog(new Translator(new RequestStack())),
            $this->queue,
            new NullLogger(),
            new ActingAdminRecorder($this->getService(SecurityContext::class)),
        );
    }

    public function testSaveSeedsNextRunAtForAFreshCronTrigger(): void
    {
        $before = new \DateTimeImmutable();

        $definition = $this->manager->save(null, $this->data([
            ['type' => 'cron', 'cronExpression' => '0 9 * * *'],
        ]));

        $trigger = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne();

        self::assertNotNull($trigger->getNextRunAt(), 'a freshly created cron trigger must have next_run_at seeded, not NULL');
        self::assertGreaterThan($before, $trigger->getNextRunAt());
    }

    public function testSaveRecomputesNextRunAtWhenTheCronExpressionChanges(): void
    {
        $definition = $this->manager->save(null, $this->data([
            ['type' => 'cron', 'cronExpression' => '0 9 * * *'],
        ]));
        $firstNextRunAt = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne()->getNextRunAt();

        $this->manager->save($definition->getId(), $this->data([
            ['type' => 'cron', 'cronExpression' => '30 14 * * *'],
        ]));
        $secondNextRunAt = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne()->getNextRunAt();

        self::assertNotEquals($firstNextRunAt->format('H:i'), $secondNextRunAt->format('H:i'));
    }

    public function testSaveLeavesNextRunAtNullForANonCronTrigger(): void
    {
        $definition = $this->manager->save(null, $this->data([
            ['type' => 'event', 'eventName' => 'action.order.pay'],
        ]));

        $trigger = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne();

        self::assertNull($trigger->getNextRunAt());
    }

    public function testTheWelcomeAgentKeepsTheConditionsOfItsPresetThroughEverySave(): void
    {
        $data = $this->welcomeData(['customer.profile.read'], AgentPresets::WELCOME_NEW_CUSTOMER);

        $definition = $this->manager->save(null, $data);
        self::assertSame(['requires_newsletter' => true, 'delay_minutes' => 30], $this->conditionsOf($definition->getId()));

        // The screen sends no condition and no preset code on a later save.
        $this->manager->save($definition->getId(), ['presetCode' => null] + $data);
        self::assertSame(['requires_newsletter' => true, 'delay_minutes' => 30], $this->conditionsOf($definition->getId()));

        $data['triggers'][0]['conditions'] = ['max_per_day' => 3];
        $this->manager->save($definition->getId(), $data);
        self::assertSame(['max_per_day' => 3, 'requires_newsletter' => true, 'delay_minutes' => 30], $this->conditionsOf($definition->getId()));
    }

    public function testAnAgentThatOnlyTellsTheMerchantRunsWithoutConditionNorDelay(): void
    {
        $repurposed = $this->manager->save(null, $this->welcomeData(['customer.profile.read'], AgentPresets::WELCOME_NEW_CUSTOMER));
        $this->manager->save($repurposed->getId(), $this->welcomeData(['customer.read'], null));
        $fromScratch = $this->manager->save(null, $this->welcomeData(['customer.profile.read'], null));

        self::assertNull($this->conditionsOf($repurposed->getId()));
        self::assertNull($this->conditionsOf($fromScratch->getId()));
    }

    public function testSavingTheAgentKeepsItsRunsOnTheTriggerAndTheCapOfTheDay(): void
    {
        $event = 'action.test.cap-'.uniqid();
        $data = $this->data([['type' => 'event', 'eventName' => $event, 'conditions' => ['max_per_day' => 1]]]);
        $definition = $this->manager->save(null, $data);
        [$run] = $this->queue->enqueueForEvent($event, 'first');

        $this->manager->save($definition->getId(), $data);
        AgentRunTableMap::clearInstancePool();

        self::assertNotNull(AgentRunQuery::create()->findPk($run->getId())->getAgentTriggerId());
        self::assertSame([], $this->queue->enqueueForEvent($event, 'second'), 'the cap of the day is still reached');
    }

    public function testSavingTheAgentDoesNotReplayTheStockAlertsOfTheDay(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        ProductSaleElementsQuery::create()->filterByProductId($product->getId())->update(['Quantity' => 1]);
        $data = $this->data([['type' => 'low_stock', 'cronExpression' => '* * * * *', 'conditions' => ['threshold' => 1]]]);
        $definition = $this->manager->save(null, $data);
        $later = new \DateTimeImmutable('+2 minutes');
        $alerts = static fn (): int => AgentRunQuery::create()->filterByAgentDefinitionId($definition->getId())->count();

        $this->queue->enqueueDueLowStockRuns($later);
        $queued = $alerts();
        self::assertGreaterThan(0, $queued);

        $this->manager->save($definition->getId(), $data);
        $this->queue->enqueueDueLowStockRuns($later->modify('+2 minutes'));

        self::assertSame($queued, $alerts());
    }

    public function testSavingAnUnchangedScheduleKeepsARunThatIsDue(): void
    {
        $data = $this->data([['type' => 'cron', 'cronExpression' => '0 9 * * *']]);
        $definition = $this->manager->save(null, $data);
        AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne()->setNextRunAt(new \DateTime('2026-01-05 09:00:00'))->save();

        $this->manager->save($definition->getId(), $data);

        self::assertSame('2026-01-05 09:00:00', AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->findOne()->getNextRunAt()->format('Y-m-d H:i:s'));
    }

    public function testOnlyTheUncheckedTriggersAreRemovedAndSeveralSchedulesKeepTheirRow(): void
    {
        $morning = ['type' => 'cron', 'cronExpression' => '0 9 * * *'];
        $evening = ['type' => 'cron', 'cronExpression' => '0 18 * * *'];
        $paid = ['type' => 'event', 'eventName' => 'action.order.pay'];
        $definition = $this->manager->save(null, $this->data([$morning, $evening, $paid]));
        $before = $this->triggerIds($definition->getId());

        $this->manager->save($definition->getId(), $this->data([$evening, $morning]));

        self::assertSame(
            ['0 18 * * *' => $before['0 18 * * *'], '0 9 * * *' => $before['0 9 * * *']],
            array_replace(['0 18 * * *' => 0, '0 9 * * *' => 0], $this->triggerIds($definition->getId())),
        );
    }

    public function testSeveralSchedulesEachKeepTheConditionsOfTheirOwnRow(): void
    {
        $morning = ['type' => 'cron', 'cronExpression' => '0 9 * * *'];
        $evening = ['type' => 'cron', 'cronExpression' => '0 18 * * *'];
        $definition = $this->manager->save(null, $this->data([
            $morning + ['conditions' => ['max_per_day' => 1]],
            $evening + ['conditions' => ['max_per_day' => 2]],
        ]));

        $this->manager->save($definition->getId(), $this->data([$morning, $evening]), keepStoredConditions: true);

        $stored = [];
        foreach (AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->orderById()->find() as $trigger) {
            $stored[$trigger->getCronExpression()] = json_decode((string) $trigger->getConditions(), true)['max_per_day'] ?? null;
        }
        self::assertSame(['0 9 * * *' => 1, '0 18 * * *' => 2], $stored);
    }

    /**
     * @return array<string, int> by cron expression, or event name
     */
    private function triggerIds(int $definitionId): array
    {
        $ids = [];
        foreach (AgentTriggerQuery::create()->filterByAgentDefinitionId($definitionId)->find() as $trigger) {
            $ids[$trigger->getCronExpression() ?? $trigger->getEventName()] = $trigger->getId();
        }

        return $ids;
    }

    /**
     * @param list<string> $capabilities
     *
     * @return array<string, mixed>
     */
    private function welcomeData(array $capabilities, ?string $presetCode): array
    {
        return ['capabilities' => $capabilities, 'presetCode' => $presetCode] + $this->data([
            ['type' => 'event', 'eventName' => 'action.createCustomer', 'conditions' => null],
        ]);
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, mixed>|null
     */
    private function conditionsOf(int $definitionId): ?array
    {
        $conditions = AgentTriggerQuery::create()->filterByAgentDefinitionId($definitionId)->findOne()->getConditions();

        return null === $conditions ? null : json_decode($conditions, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}> $triggers
     *
     * @return array<string, mixed>
     */
    private function data(array $triggers): array
    {
        return [
            'title' => 'Test agent '.uniqid(),
            'description' => '',
            'rolePrompt' => '',
            'enabled' => true,
            'capabilities' => [],
            'triggers' => $triggers,
            'channels' => [],
        ];
    }
}
