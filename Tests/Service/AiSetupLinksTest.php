<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service;

use CommerceAgents\Service\AiReadinessReason;
use CommerceAgents\Service\AiSetupLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * The "Fix" button leads to the getting started page of the AI settings when the theme has it, to the page of the
 * missing thing when the theme is older, and to nothing when the theme has no AI settings at all.
 */
final class AiSetupLinksTest extends TestCase
{
    private const USAGE = 'commerceagents.shopping_assistant';

    /**
     * @return iterable<string, array{AiReadinessReason}>
     */
    public static function reasons(): iterable
    {
        foreach (AiReadinessReason::cases() as $reason) {
            yield $reason->value => [$reason];
        }
    }

    #[DataProvider('reasons')]
    public function testEveryReasonLeadsToTheSetupPageOnTheLineOfTheAssistantWhenTheThemeHasIt(AiReadinessReason $reason): void
    {
        $links = new AiSetupLinks(self::router([AiSetupLinks::SETUP_ROUTE, AiSetupLinks::CONNECTIONS_ROUTE, AiSetupLinks::RANGES_ROUTE, AiSetupLinks::USAGE_ROUTE]));

        self::assertSame('/admin/configuration/ai/setup?usage=commerceagents.shopping_assistant', $links->forReason($reason, self::USAGE));
    }

    /**
     * @return iterable<string, array{AiReadinessReason, string}>
     */
    public static function fallbacks(): iterable
    {
        yield 'the shop switch is on the connections page' => [AiReadinessReason::GlobalOff, '/admin/configuration/ai'];
        yield 'a missing connection is on the connections page' => [AiReadinessReason::NoConnection, '/admin/configuration/ai'];
        yield 'a failed connection is on the connections page' => [AiReadinessReason::ConnectionFailed, '/admin/configuration/ai'];
        yield 'a missing model is on the ranges page' => [AiReadinessReason::NoModel, '/admin/configuration/ai/tiers'];
        yield 'the switch of the assistant is in its own settings' => [AiReadinessReason::SwitchedOff, '/admin/configuration/ai/usages/commerceagents.shopping_assistant'];
        yield 'the budget is the field of its own settings' => [AiReadinessReason::NoBudget, '/admin/configuration/ai/usages/commerceagents.shopping_assistant#ai-usage-budget'];
    }

    #[DataProvider('fallbacks')]
    public function testAnOlderThemeWithoutTheSetupPageGetsThePageThatHoldsTheMissingThing(AiReadinessReason $reason, string $expected): void
    {
        $links = new AiSetupLinks(self::router([AiSetupLinks::CONNECTIONS_ROUTE, AiSetupLinks::RANGES_ROUTE, AiSetupLinks::USAGE_ROUTE]));

        self::assertSame($expected, $links->forReason($reason, self::USAGE));
    }

    #[DataProvider('reasons')]
    public function testWithoutAnyAiPageThereIsNoLinkAndNoException(AiReadinessReason $reason): void
    {
        self::assertNull((new AiSetupLinks(self::router([])))->forReason($reason, self::USAGE));
    }

    /**
     * @param list<string> $routes the names of the routes the theme has
     */
    private static function router(array $routes): UrlGeneratorInterface
    {
        $paths = [
            AiSetupLinks::SETUP_ROUTE => '/admin/configuration/ai/setup',
            AiSetupLinks::CONNECTIONS_ROUTE => '/admin/configuration/ai',
            AiSetupLinks::RANGES_ROUTE => '/admin/configuration/ai/tiers',
            AiSetupLinks::USAGE_ROUTE => '/admin/configuration/ai/usages/{id}',
        ];

        return new class($routes, $paths) implements UrlGeneratorInterface {
            private RequestContext $context;

            /**
             * @param list<string>          $routes
             * @param array<string, string> $paths
             */
            public function __construct(private readonly array $routes, private readonly array $paths)
            {
                $this->context = new RequestContext();
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                if (!\in_array($name, $this->routes, true)) {
                    throw new RouteNotFoundException(\sprintf('Route "%s" does not exist.', $name));
                }

                $path = $this->paths[$name];
                if (isset($parameters['id'])) {
                    $path = str_replace('{id}', (string) $parameters['id'], $path);
                    unset($parameters['id']);
                }

                return $path.([] === $parameters ? '' : '?'.http_build_query($parameters));
            }
        };
    }
}
