<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Run;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\AgentTrigger;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Run\AgentRunner;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Service\SystemPromptFactory;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\NewsletterRows;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Test\IntegrationTestCase;

/**
 * A scheduled run goes through the AI gateway under `commerceagents.agent_run`
 * with the system actor: nobody is in front of the screen, so the outcome is
 * all the merchant sees on the run.
 */
final class AgentRunnerTest extends IntegrationTestCase
{
    private FakeAiGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAiGateway();
    }

    protected function tearDown(): void
    {
        AgentDefinitionQuery::create()->filterByCode('runner-test-%', \Propel\Runtime\ActiveQuery\Criteria::LIKE)->delete();
        AgentConversationQuery::create()->filterBySessionRef('agent_run:%')->delete();

        parent::tearDown();
    }

    private function runner(?\CommerceAgents\Tests\Support\FakeAiToolRegistry $tools = null, ?\Thelia\Domain\Ai\AiGatewayInterface $gateway = null): AgentRunner
    {
        return new AgentRunner(
            new AgentRuntime($gateway ?? $this->gateway, $tools ?? new \CommerceAgents\Tests\Support\FakeAiToolRegistry(), new ToolRegistry(), new \CommerceAgents\Tests\Support\FakeActorResolver()),
            $this->getService(ConversationService::class),
            $this->getService(SystemPromptFactory::class),
            $this->getService(AgentMemoryManager::class),
            new NullLogger(),
            $this->getService(AssistantLocaleResolver::class),
            new TheliaNewsletterGateway(),
        );
    }

    private function queuedRun(string $context = '{}'): AgentRun
    {
        $definition = (new AgentDefinition())
            ->setCode('runner-test-'.uniqid())
            ->setTitle('Runner test')
            ->setEnabled(1);
        $definition->save($this->getPropelConnection());

        $run = (new AgentRun())
            ->setAgentDefinitionId($definition->getId())
            ->setStatus(AgentRunQueue::STATUS_QUEUED)
            ->setContext($context);
        $run->save($this->getPropelConnection());

        return $run;
    }

    public function testARunAsksTheGatewayUnderItsUsageAsTheSystemActor(): void
    {
        $this->gateway->streamed(['All quiet.'], FakeAiGateway::response('All quiet.'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
        $this->assertSame('All quiet.', $finished->getSummary());
        $request = $this->gateway->requests[0];
        $this->assertSame('commerceagents.agent_run', $request->usageId);
        $this->assertSame('system', $request->actor?->type->value);
        $this->assertSame('commerceagents.run.'.$run->getId(), $request->correlationId);
    }

    public function testARunStartedByAnAdministratorActsForHimAndTheRegistryOffersHisTools(): void
    {
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry();

        $this->runner($tools)->executeRun($this->queuedRun('{"admin_id": 5}'));

        $this->assertSame('admin', $this->gateway->requests[0]->actor->type->value);
        $this->assertSame('5', $this->gateway->requests[0]->actor->identifier);
        $this->assertSame('admin', $tools->offeredFor[0]->actor->type->value);
        $this->assertSame('5', $tools->offeredFor[0]->actor->identifier);
        $this->assertSame('commerceagents.agent_run', $tools->offeredFor[0]->usageId);
    }

    public function testARunWithoutAnAdministratorActsAsTheSystemAndTheRegistryKnowsIt(): void
    {
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry();

        $this->runner($tools)->executeRun($this->queuedRun());

        $this->assertSame('system', $tools->offeredFor[0]->actor->type->value);
    }

    public function testARunWhoseAgentWasDeletedSinceTheQueueWasReadIsLeftAlone(): void
    {
        $run = $this->queuedRun();
        AgentDefinitionQuery::create()->filterById($run->getAgentDefinitionId())->delete($this->getPropelConnection());
        $run->clearAllReferences();
        \CommerceAgents\Model\Map\AgentDefinitionTableMap::clearInstancePool();

        $this->runner()->executeRun($run);

        $this->assertSame([], $this->gateway->requests);
    }

    public function testAnAgentDeletedWhileItsRunWorksDoesNotStopThePass(): void
    {
        $run = $this->queuedRun();
        $connection = $this->getPropelConnection();
        $gateway = $this->createStub(\Thelia\Domain\Ai\AiGatewayInterface::class);
        $gateway->method('stream')->willReturnCallback(static function () use ($run, $connection): never {
            AgentDefinitionQuery::create()->filterById($run->getAgentDefinitionId())->delete($connection);

            throw new \RuntimeException('The agent is gone.');
        });

        $this->runner(gateway: $gateway)->executeRun($run);

        $this->assertFalse(AgentRunQuery::create()->filterById($run->getId())->exists());
    }

    public function testARunThatNeedsTheNewsletterConsentCallsNoModelForACustomerWhoDidNotSubscribe(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['email' => 'welcome-'.bin2hex(random_bytes(6)).'@example.com']);
        $run = $this->queuedRun(json_encode(['customer_id' => $customer->getId(), 'requires_newsletter' => true], \JSON_THROW_ON_ERROR));

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_SKIPPED_CONSENT, $finished->getStatus());
        $this->assertSame([], $this->gateway->requests);
        $this->assertNull($finished->getConversationId());
        $this->assertNotNull($finished->getStartedAt());
        $this->assertNull($finished->getError());
        $this->assertSame(0, $finished->getAgentDefinition()->getConsecutiveFailures());
    }

    public function testACustomerWhoSubscribedWhileTheRunWaitedIsWrittenTo(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['email' => 'welcome-'.bin2hex(random_bytes(6)).'@example.com']);
        $run = $this->queuedRun(json_encode(['customer_id' => $customer->getId(), 'requires_newsletter' => true, 'not_before' => '2026-03-02T10:30:00+00:00'], \JSON_THROW_ON_ERROR));
        NewsletterRows::subscribe($customer->getEmail());
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
        $asked = $this->gateway->requests[0]->messages[0];
        $text = print_r($asked, true);
        $this->assertStringContainsString('customer_id', $text);
        $this->assertStringNotContainsString('not_before', $text);
        $this->assertStringNotContainsString('requires_newsletter', $text);
    }

    public function testTheDailyCapOfARunThatNeedsTheConsentCountsOnlyTheRunsThatReachedTheModel(): void
    {
        $event = 'action.test.welcome-'.uniqid();
        $definition = (new AgentDefinition())->setCode('runner-test-'.uniqid())->setTitle('Runner test')->setEnabled(1);
        $definition->save($this->getPropelConnection());
        (new AgentTrigger())
            ->setAgentDefinitionId($definition->getId())
            ->setType('event')
            ->setEventName($event)
            ->setConditions('{"requires_newsletter": true, "max_per_day": 2}')
            ->setEnabled(1)
            ->save($this->getPropelConnection());
        $factory = $this->createFixtureFactory();
        $title = $factory->customerTitle();
        $queue = $this->getService(AgentRunQueue::class);
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $runs = [];
        foreach (['A' => false, 'B' => false, 'C' => false, 'D' => true, 'E' => true, 'F' => true] as $name => $subscribes) {
            $customer = $factory->customer($title, ['email' => 'cap-'.bin2hex(random_bytes(6)).'@example.com']);
            if ($subscribes) {
                NewsletterRows::subscribe($customer->getEmail());
            }
            $queued = $queue->enqueueForEvent($event, 'cap:'.$name.':'.$definition->getId(), runContext: ['customer_id' => $customer->getId()]);
            $this->assertCount(1, $queued, $name.' is queued, the cap waits for the run to start');
            $runs[$name] = $queued[0];
        }

        $statuses = array_map(fn (AgentRun $run): string => $this->runner()->executeRun($run)->getStatus(), $runs);

        $this->assertSame([
            'A' => AgentRunQueue::STATUS_SKIPPED_CONSENT,
            'B' => AgentRunQueue::STATUS_SKIPPED_CONSENT,
            'C' => AgentRunQueue::STATUS_SKIPPED_CONSENT,
            'D' => AgentRunQueue::STATUS_DONE,
            'E' => AgentRunQueue::STATUS_DONE,
            'F' => AgentRunQueue::STATUS_SKIPPED_CAP,
        ], $statuses);
        $this->assertCount(2, $this->gateway->requests);
        $this->assertStringNotContainsString('max_per_day', print_r($this->gateway->requests[0]->messages[0], true));
        $this->assertNotNull($runs['F']->getFinishedAt());
    }

    #[DataProvider('statusesThatReachedTheModel')]
    public function testARunThatFailedOrStillRunsCountsTowardsTheDailyCap(string $status): void
    {
        [$run] = $this->cappedRunAfter($status, startedAt: '2026-03-02 00:00:00');

        $finished = $this->runner()->executeRun($run, new \DateTimeImmutable('2026-03-02 09:00:00'));

        $this->assertSame(AgentRunQueue::STATUS_SKIPPED_CAP, $finished->getStatus());
        $this->assertSame([], $this->gateway->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusesThatReachedTheModel(): iterable
    {
        yield 'failed' => [AgentRunQueue::STATUS_FAILED];
        yield 'running' => [AgentRunQueue::STATUS_RUNNING];
    }

    public function testTheDailyCapStartsOverTheNextDay(): void
    {
        [$run] = $this->cappedRunAfter(AgentRunQueue::STATUS_DONE, startedAt: '2026-03-01 23:59:59');
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $finished = $this->runner()->executeRun($run, new \DateTimeImmutable('2026-03-02 00:00:00'));

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
    }

    public function testARunTakenByAnotherExecutorSinceItWasReadIsLeftToIt(): void
    {
        $run = $this->queuedRun();
        AgentRunQuery::create()->filterById($run->getId())->update(['Status' => AgentRunQueue::STATUS_RUNNING]);
        $run->setStatus(AgentRunQueue::STATUS_QUEUED)->resetModified();

        $returned = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_RUNNING, $returned->getStatus());
        $this->assertSame([], $this->gateway->requests);
    }

    /**
     * A queued run of an agent capped at one a day, next to one that already started.
     *
     * @return array{AgentRun, AgentRun}
     */
    private function cappedRunAfter(string $status, string $startedAt): array
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['email' => 'cap-'.bin2hex(random_bytes(6)).'@example.com']);
        NewsletterRows::subscribe($customer->getEmail());
        $context = json_encode(['customer_id' => $customer->getId(), 'requires_newsletter' => true, 'max_per_day' => 1], \JSON_THROW_ON_ERROR);

        $run = $this->queuedRun($context);
        $earlier = (new AgentRun())
            ->setAgentDefinitionId($run->getAgentDefinitionId())
            ->setStatus($status)
            ->setStartedAt(new \DateTime($startedAt))
            ->setContext($context);
        $earlier->save($this->getPropelConnection());

        return [$run, $earlier];
    }

    public function testASpentBudgetSkipsTheRunWithoutCountingAFailureOfTheAgent(): void
    {
        $this->gateway->answer(new AiBudgetExceededException('commerceagents.agent_run'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_SKIPPED_BUDGET, $finished->getStatus());
        $this->assertSame(0, $finished->getAgentDefinition()->getConsecutiveFailures(), 'a decision of the shop does not trip the circuit breaker');
    }

    public function testAProviderOutageFailsTheRunWithAGenericMessage(): void
    {
        $this->gateway->answer(new AiProviderUnavailableException('mistral-main', true, 'HTTP 503 from https://internal.example/v1'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertStringNotContainsString('internal.example', (string) $finished->getError());
        $this->assertSame(1, $finished->getAgentDefinition()->getConsecutiveFailures());
    }

    public function testACrashLeavesOnlyAGenericMessageOnTheRun(): void
    {
        $this->gateway->answer(new \RuntimeException('SQLSTATE[HY000] db.internal'));
        $run = $this->queuedRun();

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertStringNotContainsString('db.internal', (string) $finished->getError());
    }

    public function testARecoveredToolFailureNamesTheToolOnTheRunWithoutTheTextOfItsError(): void
    {
        $definition = new \Thelia\Domain\Ai\AiToolDefinition('commerceagents_send_email_to_customer', 'A tool', ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()]);
        $tools = new \CommerceAgents\Tests\Support\FakeAiToolRegistry([$definition], ['commerceagents_send_email_to_customer' => ['error' => 'Customer jean@example.com has no e-mail address on file.']]);
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [new \Thelia\Domain\Ai\AiToolCall('tc_1', 'commerceagents_send_email_to_customer', [])]))
            ->streamed(['done'], FakeAiGateway::response('done'));
        $run = $this->queuedRun();

        $finished = $this->runner($tools)->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
        $this->assertStringContainsString('commerceagents_send_email_to_customer', (string) $finished->getError());
        $this->assertStringNotContainsString('jean@example.com', (string) $finished->getError());
    }

    public function testARunLeftRunningByAStoppedProcessIsClosedAsFailed(): void
    {
        $run = $this->queuedRun();
        $this->leftRunning($run, '-7 hours');

        $closed = $this->runner()->closeInterruptedRuns();

        $run->reload();
        $this->assertSame(1, $closed);
        $this->assertSame(AgentRunQueue::STATUS_FAILED, $run->getStatus());
        $this->assertStringContainsString('interrupted', (string) $run->getError());
        $this->assertNotNull($run->getFinishedAt());
    }

    public function testARunStillMovingIsNotClosedHoweverLongAgoItStarted(): void
    {
        $run = $this->queuedRun();
        $run->setStartedAt(new \DateTime('-2 days'));
        $run->save($this->getPropelConnection());
        $this->leftRunning($run, '-5 hours');

        $this->assertSame(0, $this->runner()->closeInterruptedRuns());

        $run->reload();
        $this->assertSame(AgentRunQueue::STATUS_RUNNING, $run->getStatus());
    }

    public function testARunThatWaitedLongInTheQueueIsNotTakenForAnInterruptedOne(): void
    {
        $run = $this->queuedRun();
        AgentRunQuery::create()->filterById($run->getId())->update(['UpdatedAt' => new \DateTime('-2 days')]);
        $runner = $this->runner();

        // The moment right after the run is taken, before anything else is written on it.
        (new \ReflectionMethod($runner, 'claim'))->invoke($runner, $run);

        $this->assertSame(0, $runner->closeInterruptedRuns());
        $run->reload();
        $this->assertSame(AgentRunQueue::STATUS_RUNNING, $run->getStatus());
    }

    public function testALongRunShowsItIsAliveAtEachStepOfTheModel(): void
    {
        $run = $this->queuedRun();
        $this->twoStepAnswer();
        $calls = 0;
        $closed = null;

        $finished = $this->runnerCalling(function () use (&$calls, &$closed, $run): void {
            if (1 === ++$calls) {
                // As if the first step had taken longer than the delay.
                AgentRunQuery::create()->filterById($run->getId())->update(['UpdatedAt' => new \DateTime('-7 hours')]);

                return;
            }

            $closed = $this->runner()->closeInterruptedRuns();
        })->executeRun($run);

        $this->assertSame(0, $closed);
        $this->assertSame(AgentRunQueue::STATUS_DONE, $finished->getStatus());
    }

    public function testARunThatEndsAfterHavingBeenClosedKeepsWhatItWasClosedWith(): void
    {
        $run = $this->queuedRun();
        $this->gateway->streamed(['Late.'], FakeAiGateway::response('Late.'));

        $finished = $this->runnerCalling(function (): void {
            $this->runner()->closeInterruptedRuns(new \DateTimeImmutable('+7 hours'));
        })->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertStringContainsString('interrupted', (string) $finished->getError());
        $this->assertNull($finished->getSummary());
    }

    public function testAnErrorRightAfterTheRunIsTakenClosesItAtOnce(): void
    {
        // Read back as an infinite number, which the instruction of the model cannot carry.
        $run = $this->queuedRun('{"amount": 1e999}');

        $finished = $this->runner()->executeRun($run);

        $this->assertSame(AgentRunQueue::STATUS_FAILED, $finished->getStatus());
        $this->assertSame('The run stopped on an unexpected error, see the logs.', $finished->getError());
        $this->assertSame(1, $finished->getAgentDefinition()->getConsecutiveFailures());
        $this->assertSame([], $this->gateway->requests);
    }

    private function leftRunning(AgentRun $run, string $lastSign): void
    {
        AgentRunQuery::create()
            ->filterById($run->getId())
            ->update(['Status' => AgentRunQueue::STATUS_RUNNING, 'UpdatedAt' => new \DateTime($lastSign)]);
    }

    /** A tool call, then the end of the turn: two calls to the model. */
    private function twoStepAnswer(): void
    {
        $this->gateway
            ->streamed([], FakeAiGateway::response('', toolCalls: [new \Thelia\Domain\Ai\AiToolCall('tc_1', 'unknown_tool', [])]))
            ->streamed(['done'], FakeAiGateway::response('done'));
    }

    /** A runner whose model runs `$onCall` before each of its answers. */
    private function runnerCalling(\Closure $onCall): AgentRunner
    {
        $gateway = new class($this->gateway, $onCall) implements \Thelia\Domain\Ai\AiGatewayInterface {
            public function __construct(private readonly FakeAiGateway $answers, private readonly \Closure $onCall)
            {
            }

            public function complete(\Thelia\Domain\Ai\AiRequest $request): \Thelia\Domain\Ai\AiResponse
            {
                return $this->answers->complete($request);
            }

            public function stream(\Thelia\Domain\Ai\AiRequest $request): iterable
            {
                ($this->onCall)();

                return $this->answers->stream($request);
            }
        };

        return $this->runner(gateway: $gateway);
    }
}
