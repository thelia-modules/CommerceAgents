<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Approval;

use Thelia\Domain\Ai\Tool\AiToolChannel;

/**
 * One proposal of an agent as the module shows it: a row of `ai_tool_approval` of the core, read, never the model.
 * Everything in it was written by a tool from a request of the model: show it escaped.
 */
final readonly class ToolApprovalEntry
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function __construct(
        public int $id,
        public string $toolName,
        public string $target,
        public string $summary,
        public array $before,
        public array $after,
        public string $status,
        public ?\DateTimeInterface $createdAt,
        public ?string $error,
        public ?int $runId,
        public ?int $agentDefinitionId,
        public ?AiToolChannel $channel,
        public ?string $correlationId,
    ) {
    }
}
