<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Hook\Theme;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Tests\Support\AiConnectionRows;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Ai\Service\AiSettingsWriter;
use Thelia\Test\WebIntegrationTestCase;

/**
 * A visitor is never shown a chat that can only answer that it is not available.
 */
final class ChatWidgetVisibilityTest extends WebIntegrationTestCase
{
    /**
     * @return iterable<string, array{bool, ?string, bool, ?string, int}>
     */
    public static function settings(): iterable
    {
        yield 'no budget' => [true, null, true, null, 0];
        yield 'budget of zero' => [true, '0.00', true, null, 0];
        yield 'switched off' => [false, '10.00', true, null, 0];
        yield 'no connection' => [true, '10.00', false, null, 0];
        yield 'connection that failed its test' => [true, '10.00', true, 'Wrong key', 0];
        yield 'ready' => [true, '10.00', true, null, 1];
    }

    #[DataProvider('settings')]
    public function testTheWidgetIsOnThePageOnlyWhenTheAssistantCanAnswer(bool $enabled, ?string $budget, bool $connected, ?string $checkError, int $expected): void
    {
        if ($connected) {
            AiConnectionRows::serveEveryRange($checkError);
        }

        $writer = $this->getService(AiSettingsWriter::class);
        $writer->setEnabled(true);
        $writer->saveUsageSetting(null, AgentRuntime::SHOPPING_USAGE, $enabled, null, $budget);

        $this->client->request('GET', '/');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame($expected, substr_count((string) $this->client->getResponse()->getContent(), 'id="commerce-agents-widget"'));
    }
}
