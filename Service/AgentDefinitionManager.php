<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Agent\Tool\Capability;
use CommerceAgents\Model\AgentCapability;
use CommerceAgents\Model\AgentCapabilityQuery;
use CommerceAgents\Model\AgentChannel;
use CommerceAgents\Model\AgentChannelQuery;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentDefinitionQuery;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Model\AgentRunQuery;
use CommerceAgents\Model\AgentTrigger;
use CommerceAgents\Model\AgentTriggerQuery;
use CommerceAgents\Service\Run\AgentRunQueue;
use CommerceAgents\Service\Run\AgentTriggerType;
use CommerceAgents\Service\Run\CronSchedule;
use CommerceAgents\Service\Run\TriggerConditions;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\LoggerInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\AdminQuery;

/**
 * Back-office CRUD for configurable agents (agent_definition + its
 * capabilities/triggers/channels). Read side
 * feeds the "Agents IA" list; write side is the wizard
 * and edit screens.
 */
final readonly class AgentDefinitionManager
{
    /** Channel connectors selectable in the wizard, matching ChannelConnectorRegistry codes. */
    public const CHANNEL_CONNECTORS = ['mail', 'mattermost', 'slack'];

    /** Connectors announced but not selectable yet (V2). */
    public const CHANNEL_CONNECTORS_SOON = ['telegram'];

    /** Server-side backstop for the role/override prompt field cap shown in the UI. */
    public const MAX_ROLE_PROMPT_CHARS = 8000;

    public function __construct(
        private TriggerCatalog $triggerCatalog,
        private AgentRunQueue $runQueue,
        private LoggerInterface $logger,
        private ActingAdminRecorder $actingAdmin,
    ) {
    }

    /**
     * True now that the central channel connector settings panel:
     * the wizard step renders real channel checkboxes instead of the "coming
     * soon" placeholder. Settings themselves are configured once, centrally,
     * via ChannelConnectorConfigService — not per agent_channel row.
     */
    public function channelsAvailable(): bool
    {
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSummaries(): array
    {
        $definitions = AgentDefinitionQuery::create()->orderById()->find();

        return array_map($this->toSummary(...), $definitions->getData());
    }

    public function count(): int
    {
        return AgentDefinitionQuery::create()->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummary(AgentDefinition $definition): array
    {
        $triggers = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->find()->getData();
        $channels = AgentChannelQuery::create()->filterByAgentDefinitionId($definition->getId())->find()->getData();
        $lastRun = AgentRunQuery::create()
            ->filterByAgentDefinitionId($definition->getId())
            ->orderByCreatedAt(Criteria::DESC)
            ->findOne();

        return [
            'id' => $definition->getId(),
            'code' => $definition->getCode(),
            'title' => $definition->getTitle(),
            'description' => $definition->getDescription(),
            'enabled' => (bool) $definition->getEnabled(),
            'protected' => \in_array($definition->getCode(), AgentDefinitionSeeder::PROTECTED_CODES, true),
            'triggerChips' => array_map(fn (AgentTrigger $t): array => $this->triggerChip($t), $triggers),
            'channelChips' => array_map(fn (AgentChannel $c): array => $this->channelChip($c), $channels),
            'lastRun' => $lastRun !== null ? $this->lastRunSummary($lastRun) : null,
        ];
    }

    /**
     * The protected shopping/merchant assistants are agent_definition rows
     * too (AgentDefinitionSeeder): this is how the chat controllers reach
     * their editable override and memory.
     */
    public function findByCode(string $code): ?AgentDefinition
    {
        return AgentDefinitionQuery::create()->filterByCode($code)->findOne();
    }

    public function find(int $id): ?AgentDefinition
    {
        return AgentDefinitionQuery::create()->findPk($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function findForEdit(int $id): array
    {
        $definition = AgentDefinitionQuery::create()->findPk($id);
        if ($definition === null) {
            throw new \RuntimeException(\sprintf('Agent %d not found', $id));
        }

        $triggers = AgentTriggerQuery::create()->filterByAgentDefinitionId($id)->find()->getData();
        $channels = AgentChannelQuery::create()->filterByAgentDefinitionId($id)->find()->getData();

        return [
            'definition' => $definition,
            'capabilities' => $this->capabilitiesFor($id),
            'triggers' => $triggers,
            'channels' => $channels,
        ];
    }

    /**
     * @return list<string>
     */
    public function capabilitiesFor(int $agentDefinitionId): array
    {
        return array_map(
            static fn (AgentCapability $c): string => $c->getCapability(),
            AgentCapabilityQuery::create()->filterByAgentDefinitionId($agentDefinitionId)->find()->getData(),
        );
    }

    /**
     * Creates or updates an agent definition with its capabilities, triggers
     * and channels. Capabilities and channels replace the previous set; a
     * trigger that stays keeps its row (agent_run history points at it).
     *
     * @param array{
     *     title: string, description: string, rolePrompt: string, enabled: bool,
     *     capabilities: list<string>,
     *     triggers: list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}>,
     *     channels: list<array{connectorCode: string, enabled: bool}>,
     *     presetCode?: ?string,
     * } $data
     * @param bool $keepStoredConditions for a screen that does not show every condition: a trigger it keeps holds on
     *                                   to the conditions the screen did not send
     */
    public function save(?int $id, array $data, bool $keepStoredConditions = false): AgentDefinition
    {
        $definition = $id !== null ? AgentDefinitionQuery::create()->findPk($id) : null;
        if ($id !== null && $definition === null) {
            throw new \RuntimeException(\sprintf('Agent %d not found', $id));
        }

        $isNew = $definition === null;
        if ($isNew) {
            $definition = new AgentDefinition();
            $definition->setCode($this->generateCode($data['title']));
            // Recorded once at creation so "Reset to preset" knows
            // which AgentPresets entry to restore, whatever is typed afterwards.
            $presetCode = $data['presetCode'] ?? null;
            $definition->setPresetCode($presetCode !== null && AgentPresets::find($presetCode) !== null ? $presetCode : null);
        }

        $definition
            ->setTitle($data['title'])
            ->setDescription($data['description'])
            ->setRolePrompt(mb_substr($data['rolePrompt'], 0, self::MAX_ROLE_PROMPT_CHARS))
            ->setEnabled($data['enabled'] ? 1 : 0);
        // The agent acts for the administrator who saves it: its scheduled and triggered runs are offered his
        // tools, read at each call. Nobody logged in (a command, the demo seed) leaves the column as it is.
        $this->actingAdmin->record($definition);
        $definition->save();

        $this->replaceCapabilities($definition, $data['capabilities']);
        $triggers = $keepStoredConditions ? $this->withStoredConditions($definition, $data['triggers']) : $data['triggers'];
        $this->replaceTriggers($definition, $triggers, $data['capabilities']);
        $this->replaceChannels($definition, $data['channels']);

        return $definition;
    }

    /**
     * The login of the administrator the agent acts for, null when it has none (an agent saved before the
     * module knew about it, or whose administrator was deleted): the screen of the agent warns about it.
     */
    public function actingAdminLogin(AgentDefinition $definition): ?string
    {
        $adminId = $definition->getActingAdminId();

        return null === $adminId ? null : AdminQuery::create()->findPk($adminId)?->getLogin();
    }

    public function toggle(int $id): AgentDefinition
    {
        $definition = $this->requireDefinition($id);

        return $this->setEnabled($definition, !$definition->getEnabled());
    }

    /**
     * Switching an agent on or off changes what it does: the administrator who does it becomes the one it acts for.
     */
    public function setEnabled(AgentDefinition $definition, bool $enabled): AgentDefinition
    {
        $this->actingAdmin->record($definition);
        $definition->setEnabled($enabled ? 1 : 0)->save();

        return $definition;
    }

    public function delete(int $id): void
    {
        $definition = $this->requireDefinition($id);
        if (\in_array($definition->getCode(), AgentDefinitionSeeder::PROTECTED_CODES, true)) {
            throw new \RuntimeException('This assistant is built-in and cannot be deleted.');
        }
        $definition->delete();
    }

    public function runNow(int $id, ?int $adminId): AgentRun
    {
        return $this->runQueue->enqueueManual($this->requireDefinition($id), [], $adminId);
    }

    private function requireDefinition(int $id): AgentDefinition
    {
        $definition = AgentDefinitionQuery::create()->findPk($id);
        if ($definition === null) {
            throw new \RuntimeException(\sprintf('Agent %d not found', $id));
        }

        return $definition;
    }

    /**
     * @param list<string> $capabilities
     */
    private function replaceCapabilities(AgentDefinition $definition, array $capabilities): void
    {
        AgentCapabilityQuery::create()->filterByAgentDefinitionId($definition->getId())->delete();
        foreach (array_unique($capabilities) as $capability) {
            (new AgentCapability())
                ->setAgentDefinitionId($definition->getId())
                ->setCapability($capability)
                ->save();
        }
    }

    /**
     * @param list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}> $triggers
     * @param list<string>                                                                                                 $capabilities
     */
    private function replaceTriggers(AgentDefinition $definition, array $triggers, array $capabilities): void
    {
        [$kept, $removed] = $this->matchStoredTriggers($definition, $triggers);
        foreach ($removed as $row) {
            $row->delete();
        }

        $now = new \DateTimeImmutable();
        foreach ($triggers as $index => $trigger) {
            $cronExpression = $trigger['cronExpression'] ?? null;
            $conditions = $trigger['conditions'] ?? null;
            if (AgentTriggerType::EVENT === $trigger['type'] && TheliaEvents::CUSTOMER_CREATEACCOUNT === ($trigger['eventName'] ?? null)) {
                $conditions = $this->newCustomerConditions($definition, $capabilities, $conditions ?? []);
            }
            $row = $kept[$index] ?? (new AgentTrigger())->setAgentDefinitionId($definition->getId());
            // An unchanged schedule keeps its next date: a run already due is not pushed to the following one.
            if (!isset($kept[$index]) || $row->getCronExpression() !== $cronExpression || null === $row->getNextRunAt()) {
                $row->setNextRunAt($this->nextRunAt($cronExpression, $now));
            }
            $row
                ->setType($trigger['type'])
                ->setEventName($trigger['eventName'] ?? null)
                ->setCronExpression($cronExpression)
                ->setConditions(null !== $conditions ? json_encode($conditions, \JSON_THROW_ON_ERROR) : null)
                ->setEnabled(1)
                ->save();
        }
    }

    /**
     * Pairs the triggers sent with the rows stored, on their type and event, the cron expression telling apart
     * several of the same. The id of a row carries what already happened today: the daily cap and the dedup keys.
     *
     * @param list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}> $triggers
     *
     * @return array{array<int, AgentTrigger>, array<int, AgentTrigger>} the rows kept, by position in the list sent,
     *                                                                   and the rows to delete
     */
    private function matchStoredTriggers(AgentDefinition $definition, array $triggers): array
    {
        $stored = AgentTriggerQuery::create()->filterByAgentDefinitionId($definition->getId())->orderById()->find()->getData();
        $kept = [];
        foreach ([true, false] as $sameCron) {
            foreach ($triggers as $index => $trigger) {
                if (isset($kept[$index])) {
                    continue;
                }

                foreach ($stored as $position => $row) {
                    if ($row->getType() === $trigger['type']
                        && $row->getEventName() === ($trigger['eventName'] ?? null)
                        && (!$sameCron || $row->getCronExpression() === ($trigger['cronExpression'] ?? null))
                    ) {
                        $kept[$index] = $row;
                        unset($stored[$position]);
                        break;
                    }
                }
            }
        }

        return [$kept, $stored];
    }

    /**
     * @param list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}> $triggers
     *
     * @return list<array{type: string, cronExpression?: ?string, eventName?: ?string, conditions?: ?array<string, mixed>}>
     */
    private function withStoredConditions(AgentDefinition $definition, array $triggers): array
    {
        [$kept] = $this->matchStoredTriggers($definition, $triggers);

        foreach ($triggers as $index => $trigger) {
            $stored = isset($kept[$index]) ? json_decode((string) $kept[$index]->getConditions(), true) : null;
            $conditions = ($trigger['conditions'] ?? []) + (\is_array($stored) ? $stored : []);
            $triggers[$index]['conditions'] = [] === $conditions ? null : $conditions;
        }

        return $triggers;
    }

    /**
     * The screen of an agent does not show these conditions: they are put back from its preset at each save. An agent
     * that cannot write to customers only tells the merchant, it runs at once and for every new customer.
     *
     * @param list<string>         $capabilities
     * @param array<string, mixed> $conditions
     *
     * @return array<string, mixed>|null
     */
    private function newCustomerConditions(AgentDefinition $definition, array $capabilities, array $conditions): ?array
    {
        if (\in_array(Capability::CUSTOMER_PROFILE_READ, $capabilities, true)) {
            $conditions += AgentPresets::newCustomerConditions($definition->getPresetCode());
        } else {
            unset($conditions[TriggerConditions::REQUIRES_NEWSLETTER], $conditions[TriggerConditions::DELAY_MINUTES]);
        }

        return [] === $conditions ? null : $conditions;
    }

    /**
     * Seeds next_run_at at creation (and on every cron_expression change)
     * so a fresh cron trigger is picked up by AgentRunQueue::enqueueDueCronRuns() on the next
     * drain instead of staying NULL forever. Same computation
     * AgentRunQueue::advanceSchedule() uses to roll the schedule forward.
     */
    private function nextRunAt(?string $cronExpression, \DateTimeImmutable $now): ?\DateTime
    {
        if ($cronExpression === null) {
            return null;
        }

        try {
            $next = CronSchedule::nextRunDate($cronExpression, $now);
        } catch (\InvalidArgumentException $exception) {
            $this->logger->error('[commerce-agents] cron trigger unscheduled: '.$exception->getMessage(), [
                'cron_expression' => $cronExpression,
            ]);

            return null;
        }

        return $next !== null ? \DateTime::createFromImmutable($next) : null;
    }

    /**
     * @param list<array{connectorCode: string, enabled: bool}> $channels
     */
    private function replaceChannels(AgentDefinition $definition, array $channels): void
    {
        AgentChannelQuery::create()->filterByAgentDefinitionId($definition->getId())->delete();
        foreach ($channels as $channel) {
            (new AgentChannel())
                ->setAgentDefinitionId($definition->getId())
                ->setConnectorCode($channel['connectorCode'])
                ->setEnabled($channel['enabled'] ? 1 : 0)
                ->setMode('draft')
                ->save();
        }
    }

    private function generateCode(string $title): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $title), '_'));
        $slug = $slug !== '' ? $slug : 'agent';
        $code = $slug;
        $suffix = 1;
        while (AgentDefinitionQuery::create()->filterByCode($code)->exists()) {
            $code = $slug.'_'.++$suffix;
        }

        return $code;
    }

    /**
     * @return array{icon: string, label: string}
     */
    private function triggerChip(AgentTrigger $trigger): array
    {
        if ($trigger->getType() === 'cron') {
            return ['icon' => 'bi-clock', 'label' => $trigger->getCronExpression() ?? $this->triggerCatalog->label(TriggerCatalog::SCHEDULE)];
        }

        return ['icon' => $this->triggerCatalog->icon((string) $trigger->getEventName()), 'label' => $this->triggerCatalog->label((string) $trigger->getEventName())];
    }

    /**
     * @return array{icon: string, label: string}
     */
    private function channelChip(AgentChannel $channel): array
    {
        $icons = ['mail' => 'bi-envelope', 'mattermost' => 'bi-chat-square-dots', 'slack' => 'bi-slack', 'telegram' => 'bi-telegram'];
        $labels = ['mail' => 'E-mail', 'mattermost' => 'Mattermost', 'slack' => 'Slack', 'telegram' => 'Telegram'];
        $code = $channel->getConnectorCode();

        return ['icon' => $icons[$code] ?? 'bi-broadcast', 'label' => $labels[$code] ?? $code];
    }

    /**
     * @return array{status: string, icon: string, colorClass: string, at: ?\DateTimeInterface}
     */
    private function lastRunSummary(AgentRun $run): array
    {
        $icons = [
            AgentRunQueue::STATUS_DONE => ['bi-check-circle', 'text-success'],
            AgentRunQueue::STATUS_FAILED => ['bi-exclamation-triangle', 'text-danger'],
            AgentRunQueue::STATUS_SKIPPED_BUDGET => ['bi-exclamation-triangle', 'text-danger'],
            AgentRunQueue::STATUS_SKIPPED_CONSENT => ['bi-slash-circle', 'text-muted'],
            AgentRunQueue::STATUS_SKIPPED_CAP => ['bi-slash-circle', 'text-muted'],
            AgentRunQueue::STATUS_RUNNING => ['bi-arrow-repeat', 'text-muted'],
            AgentRunQueue::STATUS_QUEUED => ['bi-hourglass-split', 'text-muted'],
        ];
        [$icon, $colorClass] = $icons[$run->getStatus()] ?? ['bi-question-circle', 'text-muted'];

        return [
            'status' => $run->getStatus(),
            'icon' => $icon,
            'colorClass' => $colorClass,
            'at' => $run->getFinishedAt() ?? $run->getStartedAt() ?? $run->getCreatedAt(),
        ];
    }
}
