<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Front;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Test\WebIntegrationTestCase;

final class ProactiveCardErrorsTest extends WebIntegrationTestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'coupon, French' => ['proactive-apply-coupon', ['code' => 'NOSUCHCODE'], 'fr', "Ce code n'est plus valide."];
        yield 'coupon, English' => ['proactive-apply-coupon', ['code' => 'NOSUCHCODE'], 'en', 'This code is no longer valid.'];
        yield 'newsletter without consent, French' => ['proactive-subscribe-newsletter', ['email' => 'jean@example.com'], 'fr', 'Votre accord est nécessaire.'];
        yield 'newsletter without consent, English' => ['proactive-subscribe-newsletter', ['email' => 'jean@example.com'], 'en', 'Consent is required'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('refusals')]
    public function testTheVisitorReadsTheRefusalInTheLanguageOfThePage(string $endpoint, array $payload, string $lang, string $expected): void
    {
        $this->client->request('POST', '/agent/chat/'.$endpoint.'?lang='.$lang, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], content: json_encode($payload, \JSON_THROW_ON_ERROR));

        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame($expected, $answer['error'] ?? null, (string) $this->client->getResponse()->getStatusCode());
    }
}
