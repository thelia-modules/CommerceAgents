<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiUsageRegistryInterface;
use Thelia\Domain\Ai\Exception\AiExceptionInterface;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Domain\Ai\Provider\AiTargetResolver;
use Thelia\Domain\Ai\Service\AiSettings;
use Thelia\Model\AiConnectionQuery;
use Thelia\Model\AiUsageSettingQuery;

/**
 * Says, for each assistant of the module, whether it can work and, when it cannot, the first thing that stops it.
 *
 * The registry of the AI layer only reads the switches and the budget: an assistant it calls active can still have
 * no connection, no model or a connection that failed its test. This service reads the rest, in the order of the
 * setup page of the AI settings of Thelia: the shop switch, the switch of the assistant, a connection, a model for
 * its range, the last test of that connection, the budget. Read only: it never writes a setting.
 */
final readonly class AiReadiness
{
    public function __construct(
        private AiSettings $settings,
        private AiUsageRegistryInterface $usages,
        private AiTargetResolver $targets,
    ) {
    }

    /**
     * @param list<string> $usageIds
     *
     * @return list<AiUsageReadiness>
     */
    public function forUsages(array $usageIds): array
    {
        return array_map($this->forUsage(...), $usageIds);
    }

    /**
     * @throws \Thelia\Domain\Ai\Exception\UnknownAiUsageException when no active module declares the usage
     */
    public function forUsage(string $usageId): AiUsageReadiness
    {
        $usage = $this->usages->get($usageId);

        if (!$this->settings->isEnabled()) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::GlobalOff);
        }

        $setting = AiUsageSettingQuery::create()->findOneByUsageId($usageId);

        if (null !== $setting && !$setting->getEnabled()) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::SwitchedOff);
        }

        if (0 === AiConnectionQuery::create()->filterByActive(true)->count()) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::NoConnection);
        }

        $connectionId = null;
        try {
            $connectionId = $this->targets->resolve($usageId)->connectionId;
        } catch (InactiveAiUsageException) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::NoModel, $setting?->effectiveTier($usage->tier) ?? $usage->tier);
        } catch (AiExceptionInterface) {
            // A model serves the assistant but its key cannot be read: that is the business of the connection, which the setup page says.
        }

        $connection = null === $connectionId ? null : AiConnectionQuery::create()->findPk($connectionId);

        if (null !== $connection && null !== $connection->getCheckedAt() && '' !== (string) $connection->getCheckError()) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::ConnectionFailed);
        }

        // Same rule as the registry: only an assistant that talks to visitors needs a budget, and a budget of zero is none.
        if (AiAudience::Public === $usage->audience && 1 !== preg_match('/[1-9]/', (string) $setting?->getMonthlyBudget())) {
            return AiUsageReadiness::blocked($usageId, AiReadinessReason::NoBudget);
        }

        return AiUsageReadiness::ready($usageId);
    }
}
