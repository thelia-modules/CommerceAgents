<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use Thelia\Domain\Ai\AiTier;

/**
 * Whether one assistant can work now and, when it cannot, the first thing that stops it.
 */
final readonly class AiUsageReadiness
{
    private function __construct(
        public string $usageId,
        public ?AiReadinessReason $reason,
        public ?AiTier $tier,
    ) {
    }

    public static function ready(string $usageId): self
    {
        return new self($usageId, null, null);
    }

    /**
     * @param AiTier|null $tier the range that has no model, only for AiReadinessReason::NoModel
     */
    public static function blocked(string $usageId, AiReadinessReason $reason, ?AiTier $tier = null): self
    {
        return new self($usageId, $reason, $tier);
    }

    public function isReady(): bool
    {
        return null === $this->reason;
    }

    /**
     * The range named in the sentence of AiReadinessReason::NoModel, as a key of the module catalogues.
     */
    public function rangeLabel(): ?string
    {
        return match ($this->tier) {
            AiTier::Fast => 'fast and economical',
            AiTier::Standard => 'standard',
            AiTier::Advanced => 'advanced',
            null => null,
        };
    }
}
