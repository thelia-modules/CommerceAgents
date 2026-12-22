<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Run;

use CommerceAgents\Agent\AgentEvent;
use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Ai\AiFailure;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\SystemPromptFactory;
use CommerceAgents\Tool\Shopping\Gateway\NewsletterGatewayInterface;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\LoggerInterface;
use Thelia\Domain\Ai\AiActor;
use Thelia\Model\CustomerQuery;

/**
 * Executes one queued agent_run: budget gates, a dedicated conversation, the
 * capability-scoped tool loop, then the persisted outcome. The model is reached through the AI gateway of the core, under the
 * `commerceagents.agent_run` usage: the gateway enforces the budget and the
 * rate, and a scripted gateway runs the whole path in tests.
 */
final readonly class AgentRunner
{
    /** Consecutive failures after which the agent is auto-paused. */
    public const CIRCUIT_BREAKER_THRESHOLD = 3;

    private const SUMMARY_MAX_LENGTH = 2000;

    /**
     * A running run that has not moved for this long lost its process. A live one moves at each step of the model, and
     * a step lasts minutes: the core gives up on a call to a provider after 5 minutes, and tries it twice at most.
     */
    private const INTERRUPTED_AFTER_HOURS = 6;

    private const INTERRUPTED_ERROR = 'The run was interrupted before its end (process stopped or restarted) and has been closed.';

    private const UNEXPECTED_ERROR = 'The run stopped on an unexpected error, see the logs.';

    public function __construct(
        private AgentRuntime $runtime,
        private ConversationService $conversationService,
        private SystemPromptFactory $systemPromptFactory,
        private AgentMemoryManager $memoryManager,
        private LoggerInterface $logger,
        private AssistantLocaleResolver $localeResolver,
        private NewsletterGatewayInterface $newsletterGateway,
    ) {
    }

    /**
     * A run acts for the administrator who started it by hand, else for the one the agent acts for (the last to
     * save it): the registry of the core offers it the tools that administrator holds the right to, read at each
     * call. An agent without such an administrator (an old one, or his account was deleted) acts as the system,
     * which is offered no tool of the registry.
     *
     * @param array<string, mixed> $context
     */
    private function actorOf(array $context, AgentDefinition $definition): AiActor
    {
        $adminId = isset($context['admin_id']) ? (int) $context['admin_id'] : $definition->getActingAdminId();

        return null !== $adminId ? AiActor::admin($adminId) : AiActor::system('commerceagents:run');
    }

    public function executeRun(AgentRun $run, \DateTimeImmutable $now = new \DateTimeImmutable()): AgentRun
    {
        if ($run->getStatus() !== AgentRunQueue::STATUS_QUEUED) {
            return $run;
        }

        /** @var AgentDefinition|null $definition the generated getter does not say it can be null */
        $definition = $run->getAgentDefinition();
        if (null === $definition) {
            // The agent was deleted during the pass, its runs with it.
            return $run;
        }

        // The budgets are the gateway's: it refuses the call before any model is reached.
        $context = $this->decodeContext($run);
        $skippedAs = $this->skippedAs($definition, $context, $now);
        $locale = $this->localeResolver->forAgentRun();

        // Taken right before the first write: whatever failed above left the run in the queue.
        if (!$this->claim($run)) {
            return $this->reread($run);
        }

        try {
            return $this->executeClaimed($run, $definition, $context, $skippedAs, $locale, $now);
        } catch (\Throwable $exception) {
            // Left running, the run would pass for alive for hours and count as done.
            $this->logCrash($exception, $run, $definition);
            $this->reread($run);
            $finished = $this->finish($run, AgentRunQueue::STATUS_FAILED, error: self::UNEXPECTED_ERROR);
            $this->registerFailure($definition);

            return $finished;
        }
    }

    /**
     * Fails the runs whose process stopped before closing them (deployment, memory), which nothing would otherwise
     * take up again. One conditional update: a run that finishes meanwhile is left as it is.
     *
     * @return int the number of runs closed
     */
    public function closeInterruptedRuns(\DateTimeImmutable $now = new \DateTimeImmutable()): int
    {
        $closed = AgentRunQuery::create()
            ->filterByStatus(AgentRunQueue::STATUS_RUNNING)
            ->filterByUpdatedAt(\DateTime::createFromImmutable($now->modify(\sprintf('-%d hours', self::INTERRUPTED_AFTER_HOURS))), Criteria::LESS_THAN)
            ->update([
                'Status' => AgentRunQueue::STATUS_FAILED,
                'Error' => self::INTERRUPTED_ERROR,
                'FinishedAt' => \DateTime::createFromImmutable($now),
                'UpdatedAt' => \DateTime::createFromImmutable($now),
            ]);

        if ($closed > 0) {
            $this->logger->warning('[commerce-agents] interrupted runs closed', ['runs' => $closed]);
        }

        return $closed;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function executeClaimed(AgentRun $run, AgentDefinition $definition, array $context, ?string $skippedAs, string $locale, \DateTimeImmutable $now): AgentRun
    {
        if (!$definition->getEnabled()) {
            return $this->finish($run, AgentRunQueue::STATUS_FAILED, error: 'Agent definition is disabled');
        }

        if (null !== $skippedAs) {
            $run->setStartedAt(\DateTime::createFromImmutable($now));

            return $this->finish($run, $skippedAs);
        }

        $conversation = $this->conversationService->getOrCreate(
            'agent',
            'agent_run:'.$run->getId(),
            null,
            $locale,
            isset($context['admin_id']) ? (int) $context['admin_id'] : null,
        );

        $run
            ->setStatus(AgentRunQueue::STATUS_RUNNING)
            ->setConversationId($conversation->getId())
            ->setStartedAt(\DateTime::createFromImmutable($now));
        $run->save();

        $toolContext = new ToolContext(
            isAdmin: true,
            adminId: isset($context['admin_id']) ? (int) $context['admin_id'] : null,
            conversationId: $conversation->getId(),
            sessionId: 'agent_run:'.$run->getId(),
            locale: $locale,
            agentDefinitionId: $definition->getId(),
            capabilities: $this->capabilityCodes($definition),
            channel: ToolContext::CHANNEL_RUN,
            agentRunId: $run->getId(),
        );

        $instruction = $this->instruction($context);
        $this->conversationService->appendMessage($conversation->getId(), 'user', $instruction);

        $summary = '';
        $error = null;
        $refused = false;

        try {
            $assistantText = '';
            $toolWarnings = [];
            $failedTools = [];

            $systemPrompt = $this->systemPromptFactory->agent(
                $definition->getTitle(),
                (string) $definition->getRolePrompt(),
                $locale,
                $this->memoryManager->activeContents($definition->getId()),
            );

            foreach ($this->runtime->runTurn(
                [LlmMessage::user($instruction)],
                $systemPrompt,
                $toolContext,
                AgentRuntime::RUN_USAGE,
                ToolApprovals::runCorrelation($run->getId()),
                $this->actorOf($context, $definition),
                max(1, $definition->getMaxIterations()),
            ) as $event) {
                if (AgentEvent::TEXT_DELTA !== $event->type) {
                    $this->keepAlive($run);
                }

                switch ($event->type) {
                    case AgentEvent::TEXT_DELTA:
                        $assistantText .= $event->payload['text'];
                        break;

                    case AgentEvent::TOOL_CALL:
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'assistant',
                            $assistantText,
                            [['id' => $event->payload['id'], 'name' => $event->payload['name'], 'arguments' => $event->payload['arguments']]],
                        );
                        $assistantText = '';
                        break;

                    case AgentEvent::TOOL_RESULT:
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'tool',
                            json_encode($event->payload['result'], \JSON_THROW_ON_ERROR),
                            ['tool_call_id' => $event->payload['id']],
                        );
                        // A ToolException (unknown tool, denied capability, gateway failure) is
                        // recovered by AgentRuntime as an ordinary tool_result so the LLM can react
                        // to it, but that means it never reaches AgentEvent::ERROR below and the run
                        // still finishes STATUS_DONE: collect it so it surfaces on the run
                        // itself instead of staying buried in agent_action_log. Only the tool name goes on
                        // the run: the error text answers the arguments the model sent, and is shown from the
                        // action log only to an administrator who holds the right of the tool.
                        if (isset($event->payload['result']['error'])) {
                            $toolWarnings[] = \sprintf('%s: %s', $event->payload['name'], (string) $event->payload['result']['error']);
                            $failedTools[$event->payload['name']] = true;
                        }
                        break;

                    case AgentEvent::ERROR:
                        $error = (string) $event->payload['message'];
                        // A switched-off usage, a spent budget or a rate limit is
                        // a decision of the shop, not a failure of the agent.
                        $refused = \in_array($event->payload['reason'] ?? null, [AiFailure::REASON_UNAVAILABLE, AiFailure::REASON_RATE_LIMIT], true);
                        break;
                }
            }

            if ($assistantText !== '') {
                $this->conversationService->appendMessage($conversation->getId(), 'assistant', $assistantText);
                $summary = $assistantText;
            }
        } catch (\Throwable $exception) {
            $error = self::UNEXPECTED_ERROR;
            $this->logCrash($exception, $run, $definition);
        }

        if ($error !== null && $refused) {
            return $this->finish($run, AgentRunQueue::STATUS_SKIPPED_BUDGET, summary: $summary, error: $error);
        }

        if ($error !== null) {
            $this->registerFailure($definition);

            return $this->finish($run, AgentRunQueue::STATUS_FAILED, summary: $summary, error: $error);
        }

        $definition->setConsecutiveFailures(0);
        $definition->save();

        if ($toolWarnings !== []) {
            $this->logger->warning('[commerce-agents] run finished successfully but recovered from tool call failures', [
                'run_id' => $run->getId(),
                'agent' => $definition->getCode(),
                'tool_warnings' => $toolWarnings,
            ]);
        }

        $warning = $toolWarnings !== []
            ? \sprintf('Tool call(s) failed during this run; the agent recovered and still completed its mission: %s. The action log of the run holds the detail for the administrators who hold the right of the tool.', implode(', ', array_keys($failedTools)))
            : null;

        return $this->finish($run, AgentRunQueue::STATUS_DONE, summary: $summary, error: $warning);
    }

    /**
     * The status of a run that must not reach the model, null for one that may.
     *
     * @param array<string, mixed> $context
     */
    private function skippedAs(AgentDefinition $definition, array $context, \DateTimeImmutable $now): ?string
    {
        // Read now, not when the run was queued: the customer subscribes after the account is created. Without the
        // consent no model is called, the e-mail tool would refuse what it writes.
        if (true === ($context[TriggerConditions::REQUIRES_NEWSLETTER] ?? false) && !$this->isSubscribed((int) ($context['customer_id'] ?? 0))) {
            return AgentRunQueue::STATUS_SKIPPED_CONSENT;
        }

        return $this->dailyCapReached($definition, (int) ($context[AgentRunQueue::CONTEXT_DAILY_CAP] ?? 0), $now)
            ? AgentRunQueue::STATUS_SKIPPED_CAP
            : null;
    }

    /**
     * Takes the run for this executor, in one conditional update: false when another one did, even though the object
     * read before still says queued.
     */
    private function claim(AgentRun $run): bool
    {
        // A query update leaves the date of the row alone, and a run that waited long in the queue would look
        // interrupted as soon as it is taken.
        return 1 === AgentRunQuery::create()
            ->filterById($run->getId())
            ->filterByStatus(AgentRunQueue::STATUS_QUEUED)
            ->update(['Status' => AgentRunQueue::STATUS_RUNNING, 'UpdatedAt' => new \DateTime()]);
    }

    /**
     * The row is gone when its agent was deleted during the pass: the object is then left as it is, so that the pass
     * goes on with the next run.
     */
    private function reread(AgentRun $run): AgentRun
    {
        if (AgentRunQuery::create()->filterById($run->getId())->exists()) {
            $run->reload();
        }

        return $run;
    }

    private function keepAlive(AgentRun $run): void
    {
        AgentRunQuery::create()
            ->filterById($run->getId())
            ->filterByStatus(AgentRunQueue::STATUS_RUNNING)
            ->update(['UpdatedAt' => new \DateTime()]);
    }

    private function logCrash(\Throwable $exception, AgentRun $run, AgentDefinition $definition): void
    {
        $this->logger->error('[commerce-agents] run crashed: '.$exception->getMessage(), [
            'run_id' => $run->getId(),
            'agent' => $definition->getCode(),
            'exception' => $exception::class,
            'trace' => $exception->getTraceAsString(),
        ]);
    }

    private function isSubscribed(int $customerId): bool
    {
        $email = CustomerQuery::create()->findPk($customerId)?->getEmail();

        return null !== $email && $this->newsletterGateway->isSubscribed($email);
    }

    /**
     * The cap of the runs that need the consent: only those that reached the model count. Counted on the agent, not
     * on its trigger, which the merchant may remove and add again.
     */
    private function dailyCapReached(AgentDefinition $definition, int $maxPerDay, \DateTimeImmutable $now): bool
    {
        if ($maxPerDay <= 0) {
            return false;
        }

        $executedToday = AgentRunQuery::create()
            ->filterByAgentDefinitionId($definition->getId())
            ->filterByStatus([AgentRunQueue::STATUS_RUNNING, AgentRunQueue::STATUS_DONE, AgentRunQueue::STATUS_FAILED], Criteria::IN)
            ->filterByStartedAt(['min' => $now->setTime(0, 0)])
            ->filterByContext(\sprintf('%%"%s":true%%', TriggerConditions::REQUIRES_NEWSLETTER), Criteria::LIKE)
            ->count();

        return $executedToday >= $maxPerDay;
    }

    /**
     * @return list<string>
     */
    private function capabilityCodes(AgentDefinition $definition): array
    {
        $codes = [];
        foreach ($definition->getAgentCapabilities() as $capability) {
            $codes[] = $capability->getCapability();
        }

        return $codes;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function instruction(array $context): string
    {
        $instruction = isset($context['instruction']) && trim((string) $context['instruction']) !== ''
            ? trim((string) $context['instruction'])
            : 'Carry out your mission now.';

        $payload = array_diff_key($context, array_flip(['instruction', 'admin_id', AgentRunQueue::CONTEXT_NOT_BEFORE, AgentRunQueue::CONTEXT_DAILY_CAP, TriggerConditions::REQUIRES_NEWSLETTER]));
        if ($payload !== []) {
            $instruction .= "\n\nTrigger context:\n".json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT);
        }

        return $instruction;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeContext(AgentRun $run): array
    {
        $decoded = json_decode((string) $run->getContext(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function registerFailure(AgentDefinition $definition): void
    {
        $failures = $definition->getConsecutiveFailures() + 1;
        $definition->setConsecutiveFailures($failures);

        if ($failures >= self::CIRCUIT_BREAKER_THRESHOLD && $definition->getEnabled()) {
            $definition->setEnabled(0);
            $this->logger->warning('[commerce-agents] agent auto-paused after consecutive failures', [
                'agent' => $definition->getCode(),
                'failures' => $failures,
            ]);
        }

        $definition->save();
    }

    private function finish(AgentRun $run, string $status, string $summary = '', ?string $error = null): AgentRun
    {
        // Taken in one conditional update: a run closed as interrupted while it was still working stays closed.
        $stillRunning = 1 === AgentRunQuery::create()
            ->filterById($run->getId())
            ->filterByStatus(AgentRunQueue::STATUS_RUNNING)
            ->update(['Status' => $status]);
        if (!$stillRunning) {
            $this->logger->warning('[commerce-agents] run finished after it had been closed', ['run_id' => $run->getId(), 'status' => $status]);

            return $this->reread($run);
        }

        $run
            ->setStatus($status)
            ->setSummary($summary !== '' ? mb_substr($summary, 0, self::SUMMARY_MAX_LENGTH) : null)
            ->setError($error)
            ->setFinishedAt(new \DateTime());
        $run->save();

        return $run;
    }
}
