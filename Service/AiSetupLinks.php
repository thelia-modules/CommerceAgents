<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where the "Fix" button of an assistant leads: the getting started page of the AI settings, on the line of the
 * assistant, when the installed back-office theme has it; otherwise the page of the AI settings that holds the
 * missing thing (connections, ranges, the settings of the usage), which every version of the theme has.
 */
final readonly class AiSetupLinks
{
    public const SETUP_ROUTE = 'admin.configuration.ai.setup.default';
    public const CONNECTIONS_ROUTE = 'admin.configuration.ai.default';
    public const RANGES_ROUTE = 'admin.configuration.ai.tiers.default';
    public const USAGE_ROUTE = 'admin.configuration.ai.usages.edit';
    public const BUDGET_FIELD = '#ai-usage-budget';

    public function __construct(private UrlGeneratorInterface $urlGenerator)
    {
    }

    /**
     * @return string|null null when the theme has none of the pages (no AI settings screen to lead to)
     */
    public function forReason(AiReadinessReason $reason, string $usageId): ?string
    {
        return $this->generate(self::SETUP_ROUTE, ['usage' => $usageId])
            ?? match ($reason) {
                AiReadinessReason::GlobalOff, AiReadinessReason::NoConnection, AiReadinessReason::ConnectionFailed => $this->generate(self::CONNECTIONS_ROUTE),
                AiReadinessReason::NoModel => $this->generate(self::RANGES_ROUTE),
                AiReadinessReason::SwitchedOff => $this->generate(self::USAGE_ROUTE, ['id' => $usageId]),
                AiReadinessReason::NoBudget => null === ($url = $this->generate(self::USAGE_ROUTE, ['id' => $usageId])) ? null : $url.self::BUDGET_FIELD,
            };
    }

    /**
     * @param array<string, string> $parameters
     */
    private function generate(string $route, array $parameters = []): ?string
    {
        try {
            return $this->urlGenerator->generate($route, $parameters);
        } catch (RoutingException) {
            return null;
        }
    }
}
