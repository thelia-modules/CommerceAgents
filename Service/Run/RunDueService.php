<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Run;

use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\Map\AgentRunTableMap;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * Queues every due trigger (cron, abandoned cart, low stock), then drains up
 * to `$limit` queued runs. The single execution path shared by the
 * `commerce-agents:run-due` command and the BO pseudo-cron fallback,
 * so both stay in lockstep by construction.
 *
 * One pass at a time: the cron starts one every minute, and a pass waiting for a
 * model can last longer than that.
 */
final readonly class RunDueService
{
    private const DEFAULT_LIMIT = 20;

    private const LOCK_NAME = 'commerce-agents:run-due';

    /**
     * How long a store that cannot see its holder die (Redis, database) keeps the lock of a dead pass. The pass
     * renews it before each run. The local stores release it with the process.
     */
    private const LOCK_TTL_SECONDS = 900;

    public function __construct(
        private AgentRunQueue $queue,
        private AgentRunner $runner,
        private LockFactory $lockFactory,
        #[Autowire(param: 'kernel.secret')]
        private string $applicationSecret,
    ) {
    }

    /**
     * @return AgentRun[] the runs drained during this pass, none when another pass is running
     */
    public function run(\DateTimeImmutable $now = new \DateTimeImmutable(), int $limit = self::DEFAULT_LIMIT): array
    {
        $lock = $this->lockFactory->createLock($this->lockName(), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            return [];
        }

        try {
            // First: a cart whose run is closed here is free to be tried again.
            $this->runner->closeInterruptedRuns($now);
            $this->queue->enqueueDueCronRuns($now);
            $this->queue->enqueueDueAbandonedCartRuns($now);
            $this->queue->enqueueDueLowStockRuns($now);

            $drained = [];
            foreach ($this->queue->queuedRuns(max(1, $limit), $now) as $run) {
                $lock->refresh();
                $drained[] = $this->runner->executeRun($run, $now);
            }

            return $drained;
        } finally {
            $lock->release();
        }
    }

    /**
     * One name per installation: the file store keeps its locks in the temporary directory of the server, shared by
     * every shop that runs there. The secret and the database of the queue are the same for all the servers and
     * releases of one shop.
     */
    private function lockName(): string
    {
        $database = (string) Propel::getConnection(AgentRunTableMap::DATABASE_NAME)->query('SELECT DATABASE()')->fetchColumn();

        return self::LOCK_NAME.':'.hash('sha256', $this->applicationSecret."\0".$database);
    }
}
