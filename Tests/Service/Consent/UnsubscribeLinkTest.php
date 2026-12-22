<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Consent;

use CommerceAgents\Service\Consent\UnsubscribeLink;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;
use Thelia\Test\IntegrationTestCase;

final class UnsubscribeLinkTest extends IntegrationTestCase
{
    private string $shopUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopUrl = (string) ConfigQuery::read('url_site', '');
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('url_site', $this->shopUrl);

        parent::tearDown();
    }

    public function testTheLinkIsBuiltOnTheAddressOfTheShopAndSigned(): void
    {
        ConfigQuery::write('url_site', 'https://shop.example.com/store/');
        $link = new UnsubscribeLink('a-secret');

        $url = (string) $link->url(12, 'fr_FR');

        self::assertMatchesRegularExpression('#^https://shop\.example\.com/store/agent/unsubscribe/12/[0-9a-f]{64}/fr_FR$#', $url);
        $signature = explode('/', $url)[7];
        self::assertTrue($link->isSigned(12, $signature));
        self::assertFalse($link->isSigned(13, $signature));
        self::assertFalse((new UnsubscribeLink('another-secret'))->isSigned(12, $signature));
    }

    public function testThereIsNoLinkWithoutAConfiguredAddressWhateverTheHostOfTheRequest(): void
    {
        ConfigQuery::write('url_site', '');

        self::assertNull((new UnsubscribeLink('a-secret'))->url(12, 'en_US'));
    }

    public function testWithOneDomainByLanguageTheLinkIsOnTheDomainOfTheRecipient(): void
    {
        $perLanguage = (string) ConfigQuery::read('one_domain_foreach_lang', '0');
        $french = LangQuery::create()->findOneByLocale('fr_FR');
        self::assertNotNull($french);
        $frenchUrl = (string) $french->getUrl();
        ConfigQuery::write('url_site', 'https://shop.example.com');

        try {
            ConfigQuery::write('one_domain_foreach_lang', '1');
            $french->setUrl('https://boutique.example.fr')->save();

            self::assertStringStartsWith('https://boutique.example.fr/agent/unsubscribe/12/', (string) (new UnsubscribeLink('a-secret'))->url(12, 'fr_FR'));
        } finally {
            ConfigQuery::write('one_domain_foreach_lang', $perLanguage);
            $french->setUrl($frenchUrl)->save();
        }
    }

    public function testWithoutASecretNothingIsSignedNorAccepted(): void
    {
        ConfigQuery::write('url_site', 'https://shop.example.com');
        $link = new UnsubscribeLink('');

        self::assertNull($link->url(12, 'en_US'));
        self::assertFalse($link->isSigned(12, hash_hmac('sha256', 'commerceagents.unsubscribe:12', '')));
    }
}
