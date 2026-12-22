<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Run;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Tool\ToolRegistry;
use CommerceAgents\Model\AgentConversationQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\Map\AgentRunTableMap;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Tests\Support\FakeActorResolver;
use CommerceAgents\Tests\Support\FakeAiGateway;
use CommerceAgents\Tests\Support\FakeAiToolRegistry;
use CommerceAgents\Tests\Support\RunDueFactory;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Test\IntegrationTestCase;

/**
 * Two executors at once, each a process of its own with its kernel and its connection. The rows are committed for the
 * other process to see them, and deleted by the test.
 */
final class RunDueConcurrencyTest extends IntegrationTestCase
{
    private const PROCESS_TIMEOUT = 90;

    protected bool $useTransaction = false;

    private FakeAiGateway $gateway;

    private AgentDefinition $definition;

    /** @var list<int> */
    private array $runIds = [];

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $insideMarker;

    private string $releaseMarker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeAiGateway();
        $marker = sys_get_temp_dir().'/commerce-agents-run-'.bin2hex(random_bytes(6));
        $this->insideMarker = $marker.'.inside';
        $this->releaseMarker = $marker.'.release';
        $this->definition = (new AgentDefinition())->setCode('concurrency-test-'.uniqid())->setTitle('Concurrency test')->setEnabled(1);
        $this->definition->save();
    }

    protected function tearDown(): void
    {
        $this->stopTheOtherProcess();
        foreach ($this->runIds as $runId) {
            AgentConversationQuery::create()->filterBySessionRef('agent_run:'.$runId)->delete();
        }
        $this->definition->delete();
        foreach ([$this->insideMarker, $this->releaseMarker] as $marker) {
            if (is_file($marker)) {
                unlink($marker);
            }
        }

        parent::tearDown();
    }

    public function testAPassStartedWhileAnotherOneRunsLeavesWithoutRunningAnything(): void
    {
        $first = $this->queuedRun();
        $this->startAPassInAnotherProcess();
        $second = $this->queuedRun();

        $drained = $this->pass();

        self::assertSame([], $drained);
        self::assertSame(AgentRunQueue::STATUS_QUEUED, $this->statusOf($second));
        self::assertSame([], $this->gateway->requests);

        self::assertSame([[$first->getId(), AgentRunQueue::STATUS_DONE]], $this->finishTheOtherProcess());
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
        self::assertSame([$second->getId()], array_map(static fn (AgentRun $run): int => $run->getId(), $this->pass()), 'the lock is free again');
    }

    public function testARunTakenByAnotherProcessIsNotExecutedByACallOutsideOfAPass(): void
    {
        $run = $this->queuedRun();
        $readBefore = AgentRunQuery::create()->findPk($run->getId());
        $this->startAPassInAnotherProcess();
        $this->gateway->streamed(['Twice.'], FakeAiGateway::response('Twice.'));

        RunDueFactory::runner(static::getContainer(), $this->runtime())->executeRun($readBefore);

        self::assertSame([], $this->gateway->requests);
        $this->finishTheOtherProcess();
        self::assertSame(AgentRunQueue::STATUS_DONE, $this->statusOf($run));
        self::assertSame(1, AgentConversationQuery::create()->filterBySessionRef('agent_run:'.$run->getId())->count());
    }

    public function testThePassOfAKilledProcessDoesNotHoldTheNextOnes(): void
    {
        $this->queuedRun();
        $this->startAPassInAnotherProcess();
        proc_terminate($this->process, 9);
        $this->stopTheOtherProcess();
        $next = $this->queuedRun();
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        $drained = $this->pass();

        self::assertSame([$next->getId()], array_map(static fn (AgentRun $run): int => $run->getId(), $drained));
    }

    public function testTwoShopsSharingTheLockStoreOfTheServerDoNotWaitForEachOther(): void
    {
        $first = $this->queuedRun();
        $second = null;
        $sameShop = null;
        $otherShop = null;
        $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));

        // While the pass of this shop waits for its model, a pass of this shop starts, then one of its neighbour.
        $gateway = new class($this->gateway, function () use (&$second, &$sameShop, &$otherShop): void {
            $second = $this->queuedRun();
            $sameShop = $this->pass();
            $this->gateway->streamed(['Done.'], FakeAiGateway::response('Done.'));
            $otherShop = RunDueFactory::runDueService(static::getContainer(), $this->runtime(), 'the-secret-of-another-shop')->run(new \DateTimeImmutable(RunDueFactory::NOW));
        }) implements AiGatewayInterface {
            private bool $called = false;

            public function __construct(private readonly FakeAiGateway $answers, private readonly \Closure $meanwhile)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                return $this->answers->complete($request);
            }

            public function stream(AiRequest $request): iterable
            {
                $answer = iterator_to_array($this->answers->stream($request), false);
                if (!$this->called) {
                    $this->called = true;
                    ($this->meanwhile)();
                }

                return $answer;
            }
        };
        RunDueFactory::runDueService(static::getContainer(), new AgentRuntime($gateway, new FakeAiToolRegistry(), new ToolRegistry(), new FakeActorResolver()))
            ->run(new \DateTimeImmutable(RunDueFactory::NOW), 1);

        self::assertSame(AgentRunQueue::STATUS_DONE, $this->statusOf($first));
        self::assertSame([], $sameShop);
        self::assertSame([$second->getId()], array_map(static fn (AgentRun $run): int => $run->getId(), $otherShop));
    }

    private function queuedRun(): AgentRun
    {
        $run = (new AgentRun())->setAgentDefinitionId($this->definition->getId())->setStatus(AgentRunQueue::STATUS_QUEUED)->setContext('{}');
        $run->save();
        $this->runIds[] = $run->getId();

        return $run;
    }

    private function statusOf(AgentRun $run): string
    {
        AgentRunTableMap::clearInstancePool();

        return AgentRunQuery::create()->findPk($run->getId())->getStatus();
    }

    private function runtime(): AgentRuntime
    {
        return new AgentRuntime($this->gateway, new FakeAiToolRegistry(), new ToolRegistry(), new FakeActorResolver());
    }

    /**
     * @return AgentRun[]
     */
    private function pass(): array
    {
        return RunDueFactory::runDueService(static::getContainer(), $this->runtime())->run(new \DateTimeImmutable(RunDueFactory::NOW));
    }

    /**
     * Returns once that process holds its pass and waits for its model, on its first run.
     */
    private function startAPassInAnotherProcess(): void
    {
        $process = proc_open(
            [\PHP_BINARY, \dirname(__DIR__, 2).'/Support/run-agents-in-another-process.php', THELIA_ROOT, $this->insideMarker, $this->releaseMarker],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->pipes = $pipes;

        $deadline = microtime(true) + self::PROCESS_TIMEOUT;
        while (!is_file($this->insideMarker)) {
            if (!proc_get_status($process)['running']) {
                self::fail('The other process ended before its run: '.stream_get_contents($pipes[2]).stream_get_contents($pipes[1]));
            }
            self::assertLessThan($deadline, microtime(true), 'The other process never reached its run.');
            usleep(50000);
            clearstatcache();
        }
    }

    /**
     * @return list<array{int, string}> the runs the other process drained
     */
    private function finishTheOtherProcess(): array
    {
        touch($this->releaseMarker);
        $output = (string) stream_get_contents($this->pipes[1]);
        $errors = (string) stream_get_contents($this->pipes[2]);
        $exitCode = proc_close($this->process);
        $this->process = null;

        self::assertSame(0, $exitCode, 'The other process failed: '.$errors.$output);

        // The JSON is the last thing the process prints, after whatever booting it wrote.
        return json_decode(substr($output, (int) strrpos($output, '{"runs"')), true, 512, \JSON_THROW_ON_ERROR)['runs'];
    }

    private function stopTheOtherProcess(): void
    {
        if (null === $this->process) {
            return;
        }

        if (proc_get_status($this->process)['running']) {
            proc_terminate($this->process, 9);
        }
        proc_close($this->process);
        $this->process = null;
    }
}
