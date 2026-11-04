<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use CommerceAgents\Hook\Admin\AdminHookManager;
use CommerceAgents\Service\AiReadinessReason;
use CommerceAgents\Service\AiUsageReadiness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\AiTier;

/**
 * The sentences of the readiness checklist reach the template through variables, which the scan of
 * I18nCatalogCompletenessTest cannot see: each one is checked here in the four catalogues, translated.
 */
final class ReadinessCatalogTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sentences(): iterable
    {
        $keys = array_map(static fn (AiReadinessReason $reason): string => $reason->message(), AiReadinessReason::cases());
        $keys = array_merge(
            $keys,
            array_map(static fn (AiTier $tier): string => (string) AiUsageReadiness::blocked('x.y', AiReadinessReason::NoModel, $tier)->rangeLabel(), AiTier::cases()),
            array_values((new \ReflectionClassConstant(AdminHookManager::class, 'USAGE_DESCRIPTIONS'))->getValue()),
        );

        foreach (['en_US', 'es_ES', 'fr_FR', 'it_IT'] as $locale) {
            foreach ($keys as $key) {
                yield $locale.' '.$key => [$locale, $key];
            }
        }
    }

    #[DataProvider('sentences')]
    public function testTheSentenceIsInTheCatalogue(string $locale, string $key): void
    {
        $catalogue = require \dirname(__DIR__, 2).'/I18n/'.$locale.'.php';

        self::assertArrayHasKey($key, $catalogue);
        self::assertNotSame('', $catalogue[$key]);
        if ('en_US' !== $locale && 'standard' !== $key) {
            self::assertNotSame($key, $catalogue[$key], 'translated, not left in English');
        }
    }

    public function testTheSentenceOfAMissingModelNamesTheRangeThroughAPlaceholder(): void
    {
        self::assertStringContainsString('%range%', AiReadinessReason::NoModel->message());
    }
}
