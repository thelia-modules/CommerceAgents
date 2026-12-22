<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Approval;

use CommerceAgents\Model\AgentRunQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Ai\Tool\AiToolApprovalStatus;
use Thelia\Domain\Ai\Tool\AiToolChannel;
use Thelia\Model\AiToolApproval;
use Thelia\Model\AiToolApprovalQuery;

/**
 * What the module reads of the approvals of the core: the proposals its tools made, for the screens of its agents
 * and its notifications. The decisions are never taken here, the back office of the core takes them
 * (AiToolApprovalServiceInterface). The link to an agent goes through the correlation of the call, which the module
 * sets to `commerceagents.run.<id>` for a run of an agent.
 */
final readonly class ToolApprovals
{
    public const MODULE = 'commerceagents';

    public const RUN_CORRELATION_PREFIX = 'commerceagents.run.';

    public const CONVERSATION_CORRELATION_PREFIX = 'commerceagents.conversation.';

    public static function runCorrelation(int $runId): string
    {
        return self::RUN_CORRELATION_PREFIX.$runId;
    }

    public static function conversationCorrelation(int $conversationId): string
    {
        return self::CONVERSATION_CORRELATION_PREFIX.$conversationId;
    }

    public static function isConversation(?string $correlationId): bool
    {
        return null !== $correlationId && str_starts_with($correlationId, self::CONVERSATION_CORRELATION_PREFIX);
    }

    public static function runIdOf(?string $correlationId): ?int
    {
        if (null === $correlationId || !str_starts_with($correlationId, self::RUN_CORRELATION_PREFIX)) {
            return null;
        }

        $id = substr($correlationId, \strlen(self::RUN_CORRELATION_PREFIX));

        return ctype_digit($id) ? (int) $id : null;
    }

    /**
     * The proposals still waiting, newest first, of one agent or of every agent.
     *
     * @return list<ToolApprovalEntry>
     */
    public function pending(?int $agentDefinitionId = null, int $limit = 100): array
    {
        $query = $this->ofModule()
            ->filterByStatus(AiToolApprovalStatus::Pending->value)
            ->filterByExpiresAt(new \DateTime(), Criteria::GREATER_THAN)
            ->orderById(Criteria::DESC)
            ->limit($limit);

        if (null !== $agentDefinitionId) {
            $query->filterByCorrelationId($this->correlationsOfAgent($agentDefinitionId), Criteria::IN);
        }

        return $this->entries($query->find()->getData());
    }

    /**
     * @return list<ToolApprovalEntry>
     */
    public function forRun(int $runId): array
    {
        return $this->entries($this->ofModule()->filterByCorrelationId(self::runCorrelation($runId))->orderById(Criteria::ASC)->find()->getData());
    }

    /**
     * @param list<int> $runIds
     *
     * @return list<int> those of these runs that proposed something, whatever was decided since
     */
    public function runsWithProposal(array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }

        $correlations = $this->ofModule()
            ->filterByCorrelationId(array_map(self::runCorrelation(...), $runIds), Criteria::IN)
            ->select('CorrelationId')
            ->distinct()
            ->find()
            ->getData();

        return array_values(array_filter(array_map(self::runIdOf(...), $correlations), static fn (?int $id): bool => null !== $id));
    }

    /**
     * @param list<string> $toolNames
     *
     * @return list<ToolApprovalEntry> newest first
     */
    public function forAgent(int $agentDefinitionId, array $toolNames, int $limit): array
    {
        return $this->entries($this->ofAgent($agentDefinitionId, $toolNames)->orderById(Criteria::DESC)->limit($limit)->find()->getData());
    }

    /**
     * @param list<string> $toolNames
     */
    public function countForAgent(int $agentDefinitionId, array $toolNames): int
    {
        return $this->ofAgent($agentDefinitionId, $toolNames)->count();
    }

    public function hasPending(string $toolName, string $target): bool
    {
        return $this->ofModule()
            ->filterByToolName($toolName)
            ->filterByTarget($target)
            ->filterByStatus(AiToolApprovalStatus::Pending->value)
            ->filterByExpiresAt(new \DateTime(), Criteria::GREATER_THAN)
            ->exists();
    }

    public function entryOf(int $approvalId): ?ToolApprovalEntry
    {
        $row = $this->ofModule()->filterById($approvalId)->findOne();

        return null === $row ? null : $this->entries([$row])[0];
    }

    /**
     * @param list<int> $agentDefinitionIds
     *
     * @return array{applied: int, rejected: int} the decisions taken on the proposals of these agents
     */
    public function decisions(array $agentDefinitionIds): array
    {
        $counts = ['applied' => 0, 'rejected' => 0];

        if ([] === $agentDefinitionIds) {
            return $counts;
        }

        foreach (array_keys($counts) as $status) {
            $counts[$status] = $this->ofModule()
                ->filterByStatus($status)
                ->filterByCorrelationId($this->correlationsOfAgents($agentDefinitionIds), Criteria::IN)
                ->count();
        }

        return $counts;
    }

    public function appliedSince(\DateTimeInterface $since): int
    {
        return $this->ofModule()
            ->filterByStatus(AiToolApprovalStatus::Applied->value)
            ->filterByDecidedAt($since, Criteria::GREATER_EQUAL)
            ->count();
    }

    private function ofModule(): AiToolApprovalQuery
    {
        return AiToolApprovalQuery::create()->filterByModule(self::MODULE);
    }

    /**
     * @param list<string> $toolNames
     */
    private function ofAgent(int $agentDefinitionId, array $toolNames): AiToolApprovalQuery
    {
        return $this->ofModule()
            ->filterByToolName($toolNames, Criteria::IN)
            ->filterByCorrelationId($this->correlationsOfAgent($agentDefinitionId), Criteria::IN);
    }

    /**
     * @return list<string>
     */
    private function correlationsOfAgent(int $agentDefinitionId): array
    {
        return $this->correlationsOfAgents([$agentDefinitionId]);
    }

    /**
     * @param list<int> $agentDefinitionIds
     *
     * @return list<string> an impossible value when the agents have no run: IN () is not valid SQL
     */
    private function correlationsOfAgents(array $agentDefinitionIds): array
    {
        $runIds = AgentRunQuery::create()->filterByAgentDefinitionId($agentDefinitionIds, Criteria::IN)->select('Id')->find()->getData();

        return [] === $runIds ? ['commerceagents.run.none'] : array_map(static fn (int|string $id): string => self::runCorrelation((int) $id), $runIds);
    }

    /**
     * @param list<AiToolApproval> $rows
     *
     * @return list<ToolApprovalEntry>
     */
    private function entries(array $rows): array
    {
        $runIds = array_values(array_unique(array_filter(array_map(static fn (AiToolApproval $row): ?int => self::runIdOf($row->getCorrelationId()), $rows))));
        $definitionByRun = [] === $runIds ? [] : array_column(
            AgentRunQuery::create()->filterById($runIds, Criteria::IN)->select(['Id', 'AgentDefinitionId'])->find()->toArray(),
            'AgentDefinitionId',
            'Id',
        );

        return array_map(static function (AiToolApproval $row) use ($definitionByRun): ToolApprovalEntry {
            $runId = self::runIdOf($row->getCorrelationId());
            $decode = static fn (?string $json): array => \is_array($decoded = null === $json ? null : json_decode($json, true)) ? $decoded : [];

            return new ToolApprovalEntry(
                $row->getId(),
                $row->getToolName(),
                $row->getTarget(),
                $row->getSummary(),
                $decode($row->getBeforeState()),
                $decode($row->getAfterState()),
                $row->getStatus(),
                $row->getCreatedAt(),
                $row->getError(),
                $runId,
                null === $runId ? null : (isset($definitionByRun[$runId]) ? (int) $definitionByRun[$runId] : null),
                AiToolChannel::tryFrom($row->getChannel()),
                $row->getCorrelationId(),
            );
        }, $rows);
    }
}
