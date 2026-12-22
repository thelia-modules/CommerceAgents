<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Run;

use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\AgentTrigger;
use CommerceAgents\Model\AgentTriggerQuery;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Psr\Log\LoggerInterface;
use Thelia\Model\Cart;
use Thelia\Model\OrderQuery;

/**
 * Inserts and lists the pending agent_run rows. Execution never happens here:
 * runs are drained by the commerce-agents:run-due command.
 */
final readonly class AgentRunQueue
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED_BUDGET = 'skipped_budget';
    public const STATUS_SKIPPED_CONSENT = 'skipped_consent';
    public const STATUS_SKIPPED_CAP = 'skipped_cap';

    /** Key of the run context: the run is left in the queue until that date. */
    public const CONTEXT_NOT_BEFORE = 'not_before';

    /** Key of the run context: the daily cap applied when the run starts, for a run that needs the consent. */
    public const CONTEXT_DAILY_CAP = 'max_per_day';

    private const ABANDONED_CART_KEY_PREFIX = 'cart-reminder:';

    public function __construct(
        private LoggerInterface $logger,
        private AbandonedCartFinder $abandonedCartFinder,
        private LowStockFinder $lowStockFinder,
        private AssistantLocaleResolver $localeResolver,
        private ToolApprovals $approvals,
    ) {
    }

    /**
     * Queues one run. Returns null when an identical dedup_key is already
     * queued or executed for this agent (idempotent triggers), or when the
     * trigger's daily proposal cap is already reached today. A trigger that
     * requires the newsletter consent is capped when its runs start instead:
     * nobody knows yet who will have subscribed.
     *
     * @param array<string, mixed> $context trigger context persisted as JSON on the run
     */
    public function enqueue(AgentDefinition $definition, array $context = [], ?AgentTrigger $trigger = null, ?string $dedupKey = null): ?AgentRun
    {
        if ($trigger !== null && !self::requiresNewsletter($trigger->getConditions()) && $this->dailyCapReached($trigger)) {
            $this->logger->info('[commerce-agents] run skipped: daily proposal cap reached', [
                'agent' => $definition->getCode(),
                'trigger_id' => $trigger->getId(),
            ]);

            return null;
        }

        $run = (new AgentRun())
            ->setAgentDefinitionId($definition->getId())
            ->setAgentTriggerId($trigger?->getId())
            ->setStatus(self::STATUS_QUEUED)
            ->setDedupKey($dedupKey)
            ->setContext(json_encode($context, \JSON_THROW_ON_ERROR));

        try {
            $run->save();
        } catch (PropelException $exception) {
            if ($dedupKey === null) {
                throw $exception;
            }
            $this->logger->info('[commerce-agents] run deduplicated', [
                'agent' => $definition->getCode(),
                'dedup_key' => $dedupKey,
            ]);

            return null;
        }

        return $run;
    }

    /**
     * Queues a manual run ("Run now"). The acting administrator
     * id, when known, is kept in the context so staged changes created by the
     * run carry a human author.
     *
     * @param array<string, mixed> $context trigger context persisted as JSON on the run
     */
    public function enqueueManual(AgentDefinition $definition, array $context = [], ?int $adminId = null): AgentRun
    {
        $context['trigger'] = 'manual';
        if ($adminId !== null) {
            $context['admin_id'] = $adminId;
        }

        /** @var AgentRun $run manual runs carry no dedup key, enqueue() cannot return null */
        $run = $this->enqueue($definition, $context);

        return $run;
    }

    /**
     * Turns a whitelisted Thelia event into queued runs for every enabled
     * agent with a matching, enabled `event` trigger whose conditions the
     * event context satisfies. Never touches the
     * LLM: this is the only path an event subscriber is allowed to call.
     *
     * @param array<string, mixed> $conditionContext keys {@see TriggerConditions} understands, e.g. 'amount', 'status_id'
     * @param array<string, mixed> $runContext       extra data stored on the queued run's context
     *
     * @return AgentRun[] the newly queued runs
     */
    public function enqueueForEvent(string $eventName, string $dedupKey, array $conditionContext = [], array $runContext = [], \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $triggers = AgentTriggerQuery::create()
            ->filterByType(AgentTriggerType::EVENT)
            ->filterByEventName($eventName)
            ->filterByEnabled(1)
            ->useAgentDefinitionQuery()
                ->filterByEnabled(1)
            ->endUse()
            ->find();

        $runs = [];
        foreach ($triggers as $trigger) {
            if (!TriggerConditions::matches($trigger->getConditions(), $conditionContext)) {
                continue;
            }

            $run = $this->enqueue(
                $trigger->getAgentDefinition(),
                ['trigger' => AgentTriggerType::EVENT, 'event_name' => $eventName] + $runContext + self::startConditions($trigger->getConditions(), $now),
                $trigger,
                $dedupKey,
            );
            if ($run !== null) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * Turns every due, enabled cron trigger of an enabled agent into a queued
     * run, then advances the trigger schedule.
     *
     * @return AgentRun[] the newly queued runs
     */
    public function enqueueDueCronRuns(\DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $runs = [];
        foreach ($this->dueTriggers(AgentTriggerType::CRON, $now) as $trigger) {
            $run = $this->enqueue(
                $trigger->getAgentDefinition(),
                ['trigger' => AgentTriggerType::CRON, 'cron_expression' => $trigger->getCronExpression()],
                $trigger,
                \sprintf('cron:%d:%s', $trigger->getId(), $trigger->getNextRunAt()->format('YmdHis')),
            );
            if ($run !== null) {
                $runs[] = $run;
            }

            $this->advanceSchedule($trigger, $now);
        }

        return $runs;
    }

    /**
     * Business-cron trigger: no native Thelia
     * event fires for an abandoned cart, so the schedule itself runs the
     * detection query — one queued run per cart found abandoned, and no
     * other while the last reminder of the customer is about that same
     * content and no order followed it: a reminder sent every day would be a
     * persistent solicitation.
     *
     * The queued context carries the real `customer_id` and `cart_items`
     * resolved from the cart right here: the catalogue has no tool
     * that turns a bare `cart_id` into a customer, so leaving that to the LLM
     * meant it either guessed (the numeric cart id used as a customer id) or
     * invented cart contents outright. Handing over the already-known,
     * server-resolved facts removes the guess entirely instead of adding a
     * tool the model could still skip.
     *
     * `min_amount` (only chase carts above a given amount)
     * is evaluated here against the cart's untaxed total through the same
     * `TriggerConditions::matches()` used for event triggers — carts under
     * the threshold are silently skipped, never queued.
     *
     * @return AgentRun[] the newly queued runs
     */
    public function enqueueDueAbandonedCartRuns(\DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $runs = [];
        foreach ($this->dueTriggers(AgentTriggerType::ABANDONED_CART, $now) as $trigger) {
            $delayHours = TriggerConditions::intOption($trigger->getConditions(), 'delay_hours', AbandonedCartFinder::DEFAULT_DELAY_HOURS);

            $chasedCartKeys = $this->chasedCartKeys($trigger->getAgentDefinitionId());

            foreach ($this->abandonedCartFinder->find($delayHours, $now) as $cart) {
                if (!TriggerConditions::matches($trigger->getConditions(), ['amount' => $cart->getTotalAmount()])) {
                    continue;
                }

                $cartKey = self::abandonedCartKey($cart);
                // The key holds the customer, who has one cart in the list: no other can be added during this pass.
                if (isset($chasedCartKeys[$cartKey])) {
                    continue;
                }

                $run = $this->enqueue(
                    $trigger->getAgentDefinition(),
                    ['trigger' => AgentTriggerType::ABANDONED_CART] + $this->abandonedCartContext($cart, $now, $delayHours),
                    $trigger,
                    $cartKey.':'.$now->format('Ymd'),
                );
                if ($run !== null) {
                    $runs[] = $run;
                }
            }

            $this->advanceSchedule($trigger, $now);
        }

        return $runs;
    }

    /**
     * Business-cron trigger: same shape as
     * abandoned carts, one queued run per sale element still under its
     * trigger's threshold, deduplicated per day.
     *
     * @return AgentRun[] the newly queued runs
     */
    public function enqueueDueLowStockRuns(\DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $runs = [];
        foreach ($this->dueTriggers(AgentTriggerType::LOW_STOCK, $now) as $trigger) {
            $threshold = TriggerConditions::intOption($trigger->getConditions(), 'threshold', LowStockFinder::DEFAULT_THRESHOLD);

            foreach ($this->lowStockFinder->find($threshold) as $pse) {
                $run = $this->enqueue(
                    $trigger->getAgentDefinition(),
                    ['trigger' => AgentTriggerType::LOW_STOCK, 'product_sale_elements_id' => $pse->getId(), 'threshold' => $threshold],
                    $trigger,
                    \sprintf('low_stock:%d:%d:%s', $trigger->getId(), $pse->getId(), $now->format('Ymd')),
                );
                if ($run !== null) {
                    $runs[] = $run;
                }
            }

            $this->advanceSchedule($trigger, $now);
        }

        return $runs;
    }

    /**
     * The runs that may start at that date: one still waiting for its delay stays in the queue and takes no place
     * among them.
     *
     * @return AgentRun[] oldest first
     */
    public function queuedRuns(int $limit, \DateTimeImmutable $now = new \DateTimeImmutable()): array
    {
        $queued = AgentRunQuery::create()
            ->filterByStatus(self::STATUS_QUEUED)
            ->orderById(Criteria::ASC)
            ->find()
            ->getData();

        return \array_slice(array_values(array_filter($queued, static fn (AgentRun $run): bool => self::isDue($run, $now))), 0, $limit);
    }

    private static function isDue(AgentRun $run, \DateTimeImmutable $now): bool
    {
        $context = json_decode((string) $run->getContext(), true);
        $notBefore = \is_array($context) ? ($context[self::CONTEXT_NOT_BEFORE] ?? null) : null;

        return !\is_string($notBefore) || new \DateTimeImmutable($notBefore) <= $now;
    }

    /**
     * What a run keeps of the conditions of its trigger to apply them when it starts. Kept on the run: saving the
     * agent may change or remove its triggers.
     *
     * @return array<string, bool|int|string>
     */
    private static function startConditions(?string $conditions, \DateTimeImmutable $now): array
    {
        $context = [];
        if (self::requiresNewsletter($conditions)) {
            $context[TriggerConditions::REQUIRES_NEWSLETTER] = true;

            $maxPerDay = TriggerConditions::intOption($conditions, 'max_per_day', 0);
            if ($maxPerDay > 0) {
                $context[self::CONTEXT_DAILY_CAP] = $maxPerDay;
            }
        }

        $delayMinutes = TriggerConditions::intOption($conditions, TriggerConditions::DELAY_MINUTES, 0);
        if ($delayMinutes > 0) {
            $context[self::CONTEXT_NOT_BEFORE] = $now->modify(\sprintf('+%d minutes', $delayMinutes))->format(\DATE_ATOM);
        }

        return $context;
    }

    private static function requiresNewsletter(?string $conditions): bool
    {
        return true === TriggerConditions::option($conditions, TriggerConditions::REQUIRES_NEWSLETTER);
    }

    /**
     * "plafond quotidien de propositions": `conditions.max_per_day`
     * caps how many runs a trigger may queue per calendar day, counted
     * against `agent_run` (already existing table, zero schema change). No
     * value or a value ≤ 0 means unlimited, the settings screen's default.
     */
    private function dailyCapReached(AgentTrigger $trigger): bool
    {
        $maxPerDay = TriggerConditions::intOption($trigger->getConditions(), 'max_per_day', 0);
        if ($maxPerDay <= 0) {
            return false;
        }

        $runsToday = AgentRunQuery::create()
            ->filterByAgentTriggerId($trigger->getId())
            ->filterByCreatedAt(['min' => new \DateTimeImmutable('today')])
            ->count();

        return $runsToday >= $maxPerDay;
    }

    /**
     * @return AgentTrigger[]
     */
    private function dueTriggers(string $type, \DateTimeImmutable $now): array
    {
        return AgentTriggerQuery::create()
            ->filterByType($type)
            ->filterByEnabled(1)
            ->filterByNextRunAt(['max' => $now])
            ->useAgentDefinitionQuery()
                ->filterByEnabled(1)
            ->endUse()
            ->find()
            ->getData();
    }

    /**
     * The customer and what the cart holds, neither the cart id nor its date: the core copies the cart when the
     * customer signs in and saves it again on a new discount or currency, and none of that is the customer
     * changing the cart. The lines a promotion offers are left out for the same reason.
     */
    private static function abandonedCartKey(Cart $cart): string
    {
        $lines = [];
        foreach ($cart->getCartItems() as $cartItem) {
            if (1 !== (int) $cartItem->getIsOffered()) {
                $line = $cartItem->getProductSaleElementsId().':'.(float) $cartItem->getQuantity();
                // The components chosen for a bundle, stored by the core as canonical JSON from thelia/core 3.4 on:
                // an older core has no such column. A line without them keeps the key it always had.
                $composition = (string) ($cartItem->toArray()['BundleComposition'] ?? '');
                $lines[] = '' === $composition ? $line : $line.':'.$composition;
            }
        }
        sort($lines);

        return self::ABANDONED_CART_KEY_PREFIX.$cart->getCustomerId().':'.sha1(implode('|', $lines));
    }

    /**
     * The key of the last cart this agent reminded each customer of, as long as that customer has ordered nothing
     * since: an older reminder says nothing about the cart of today. A run that ended before proposing anything
     * (failure, spent budget) does not count: the cart is tried again the next day.
     *
     * @return array<string, true>
     */
    private function chasedCartKeys(int $agentDefinitionId): array
    {
        $runs = AgentRunQuery::create()
            ->filterByAgentDefinitionId($agentDefinitionId)
            ->filterByDedupKey(self::ABANDONED_CART_KEY_PREFIX.'%', Criteria::LIKE)
            ->orderById(Criteria::ASC)
            ->select(['Id', 'DedupKey', 'Status', 'CreatedAt'])
            ->find()
            ->toArray();

        $unfinished = array_filter($runs, static fn (array $run): bool => \in_array($run['Status'], [self::STATUS_FAILED, self::STATUS_SKIPPED_BUDGET], true));
        $withProposal = array_flip($this->approvals->runsWithProposal(array_map(\intval(...), array_column($unfinished, 'Id'))));

        $lastReminders = [];
        foreach ($runs as $index => $run) {
            if (!isset($unfinished[$index]) || isset($withProposal[(int) $run['Id']])) {
                // The key is the prefix, the customer, the content of the cart, then the day of the run.
                $customerId = (int) substr($run['DedupKey'], \strlen(self::ABANDONED_CART_KEY_PREFIX));
                $lastReminders[$customerId] = $run;
            }
        }

        $lastOrders = $this->lastOrderDates(array_keys($lastReminders));

        $keys = [];
        foreach ($lastReminders as $customerId => $run) {
            if (!isset($lastOrders[$customerId]) || $lastOrders[$customerId] <= $run['CreatedAt']) {
                $keys[substr($run['DedupKey'], 0, (int) strrpos($run['DedupKey'], ':'))] = true;
            }
        }

        return $keys;
    }

    /**
     * One query whatever the number of customers.
     *
     * @param list<int> $customerIds
     *
     * @return array<int, string> date of the last order, by customer id, for those who have one
     */
    private function lastOrderDates(array $customerIds): array
    {
        if ([] === $customerIds) {
            return [];
        }

        return array_column(
            OrderQuery::create()
                ->filterByCustomerId($customerIds, Criteria::IN)
                ->withColumn('MAX(Order.CreatedAt)', 'LastOrderedAt')
                ->groupByCustomerId()
                ->select(['CustomerId', 'LastOrderedAt'])
                ->find()
                ->toArray(),
            'LastOrderedAt',
            'CustomerId',
        );
    }

    /**
     * @return array{cart_id: int, customer_id: int, cart_items: list<array{product_id: int, title: string, quantity: int}>, cart_last_changed_at: string, hours_since_last_change: int, delay_hours_set_by_merchant: int, abandonment_delay_reached: true}
     */
    private function abandonedCartContext(Cart $cart, \DateTimeImmutable $now, int $delayHours): array
    {
        $locale = $this->localeResolver->forAgentRun();

        $items = [];
        foreach ($cart->getCartItems() as $cartItem) {
            $items[] = [
                'product_id' => (int) $cartItem->getProductId(),
                'title' => $cartItem->getProduct()->setLocale($locale)->getTitle(),
                'quantity' => (int) $cartItem->getQuantity(),
            ];
        }

        return [
            'cart_id' => $cart->getId(),
            // AbandonedCartFinder::find() only ever returns carts with a
            // customer attached: this is never null here.
            'customer_id' => (int) $cart->getCustomerId(),
            'cart_items' => $items,
            // The mission of the agent names a delay ("more than 24 hours") and no tool returns a cart: without
            // its age, the model cannot tell that the delay has passed and proposes nothing.
            'cart_last_changed_at' => $cart->getUpdatedAt()->format(\DATE_ATOM),
            'hours_since_last_change' => intdiv($now->getTimestamp() - $cart->getUpdatedAt()->getTimestamp(), 3600),
            // The merchant may set another delay than the one written in the mission.
            'delay_hours_set_by_merchant' => $delayHours,
            'abandonment_delay_reached' => true,
        ];
    }

    private function advanceSchedule(AgentTrigger $trigger, \DateTimeImmutable $now): void
    {
        $trigger->setLastRunAt($now);
        try {
            $next = $trigger->getCronExpression() !== null
                ? CronSchedule::nextRunDate($trigger->getCronExpression(), $now)
                : null;
        } catch (\InvalidArgumentException $exception) {
            // A malformed expression must not be retried on every drain.
            $next = null;
            $this->logger->error('[commerce-agents] cron trigger unscheduled: '.$exception->getMessage(), [
                'trigger_id' => $trigger->getId(),
            ]);
        }
        $trigger->setNextRunAt($next !== null ? \DateTime::createFromImmutable($next) : null);
        $trigger->save();
    }
}
