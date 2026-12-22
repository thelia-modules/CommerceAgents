<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Shopping;

use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Tests\Support\NewsletterRows;
use Thelia\Test\IntegrationTestCase;

final class TheliaNewsletterGatewayTest extends IntegrationTestCase
{
    public function testAnAddressIsFoundWhateverItsCase(): void
    {
        $id = NewsletterRows::subscribe('Jean.Dupont@Example.COM')->getId();
        $gateway = new TheliaNewsletterGateway();

        self::assertSame($id, $gateway->subscriptionIdOf('jean.dupont@example.com'));
        self::assertSame(['jean.dupont@example.com'], $gateway->subscribedAmong(['jean.DUPONT@example.com', 'nobody@example.com']));
    }

    public function testAnAddressThatDiffersByAnAccentDoesNotBorrowTheConsentOfAnother(): void
    {
        NewsletterRows::subscribe('josé@example.com');
        $gateway = new TheliaNewsletterGateway();

        self::assertNull($gateway->subscriptionIdOf('jose@example.com'));
        self::assertSame([], $gateway->subscribedAmong(['jose@example.com']));
    }

    public function testARowThatLeftTheListIsNoConsent(): void
    {
        NewsletterRows::subscribe('gone@example.com', unsubscribed: true);
        $gateway = new TheliaNewsletterGateway();

        self::assertNull($gateway->subscriptionIdOf('gone@example.com'));
        self::assertSame([], $gateway->subscribedAmong(['gone@example.com']));
        self::assertFalse($gateway->isSubscribed('gone@example.com'));
    }
}
