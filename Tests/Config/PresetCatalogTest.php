<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use CommerceAgents\Service\AgentPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The titles of the presets are translated from a variable: no scan of the sources sees them.
 */
final class PresetCatalogTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en_US', 'fr_FR', 'es_ES', 'it_IT'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryPresetIsTranslated(string $locale): void
    {
        $catalog = require \dirname(__DIR__, 2).'/I18n/'.$locale.'.php';

        foreach (AgentPresets::all() as $preset) {
            self::assertArrayHasKey($preset['title'], $catalog);
            self::assertArrayHasKey($preset['subtitle'], $catalog);
        }
    }
}
