<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Front;

use CommerceAgents\Service\Consent\UnsubscribeLink;
use CommerceAgents\Tests\Support\NewsletterRows;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\NewsletterQuery;
use Thelia\Test\WebIntegrationTestCase;

/**
 * The public page behind the unsubscribe link, asked for as a mail program or a signed out visitor does.
 */
final class UnsubscribeControllerTest extends WebIntegrationTestCase
{
    private Newsletter $subscription;

    private string $shopUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopUrl = (string) ConfigQuery::read('url_site', '');
        ConfigQuery::write('url_site', 'https://shop.example.com');
        $this->subscription = NewsletterRows::subscribe('leaving-'.bin2hex(random_bytes(6)).'@example.com');
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('url_site', $this->shopUrl);

        parent::tearDown();
    }

    public function testOpeningTheLinkOnlyAsks(): void
    {
        $path = $this->pathOf($this->subscription->getId());
        self::assertStringNotContainsString('leaving', $path);

        $this->client->request('GET', $path);

        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<form method="post">', (string) $response->getContent());
        self::assertStringNotContainsString('leaving', (string) $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertFalse($this->isUnsubscribed());
    }

    public function testTheOneClickPostUnsubscribesAndCanBeReplayed(): void
    {
        $path = $this->pathOf($this->subscription->getId());

        foreach (['first', 'replayed'] as $attempt) {
            // RFC 8058: no cookie, no token, a form body.
            $this->client->request('POST', $path, ['List-Unsubscribe' => 'One-Click']);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $attempt);
            self::assertTrue($this->isUnsubscribed(), $attempt);
        }
    }

    public function testThePageIsWrittenInTheLanguageOfTheLink(): void
    {
        $this->client->request('GET', $this->pathOf($this->subscription->getId(), 'fr_FR'));

        self::assertStringContainsString('Désabonnement de nos e-mails', (string) $this->client->getResponse()->getContent());
    }

    public function testALanguageCodeOfAnyShapeKeepsTheLinkWorking(): void
    {
        $this->client->request('GET', $this->pathOf($this->subscription->getId(), 'es_419'));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testAWrongSignatureIsNotFoundWhetherTheAddressExistsOrNot(): void
    {
        $forged = str_repeat('0', 64);

        foreach ([$this->subscription->getId(), 999999999] as $id) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, '/agent/unsubscribe/'.$id.'/'.$forged.'/en_US');

                self::assertSame(404, $this->client->getResponse()->getStatusCode(), $method.' '.$id);
            }
        }

        self::assertFalse($this->isUnsubscribed());
    }

    public function testTheSignatureOfOneRowDoesNotOpenAnother(): void
    {
        $other = NewsletterRows::subscribe('other-'.bin2hex(random_bytes(6)).'@example.com');
        $path = str_replace('/unsubscribe/'.$other->getId().'/', '/unsubscribe/'.$this->subscription->getId().'/', $this->pathOf($other->getId()));

        $this->client->request('POST', $path);

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->isUnsubscribed());
    }

    private function pathOf(int $subscriptionId, string $locale = 'en_US'): string
    {
        $url = (string) $this->getService(UnsubscribeLink::class)->url($subscriptionId, $locale);

        return (string) strstr($url, '/agent/unsubscribe/');
    }

    private function isUnsubscribed(): bool
    {
        \Thelia\Model\Map\NewsletterTableMap::clearInstancePool();

        return (bool) NewsletterQuery::create()->findPk($this->subscription->getId())?->getUnsubscribed();
    }
}
