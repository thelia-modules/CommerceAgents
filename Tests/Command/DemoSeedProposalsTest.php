<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Command;

use CommerceAgents\Command\DemoSeedCommand;
use Symfony\Component\Console\Output\BufferedOutput;
use Thelia\Model\AiToolApprovalQuery;
use Thelia\Model\Customer;
use Thelia\Model\NewsletterQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The "late order" e-mail of the demo seed goes through the consent rule like any e-mail of a run.
 */
final class DemoSeedProposalsTest extends IntegrationTestCase
{
    public function testTheCustomerOfTheLateOrderIsSubscribedAndGetsAProposal(): void
    {
        $customer = $this->lateOrderCustomer();

        $written = $this->seedProposals();

        self::assertTrue(NewsletterQuery::create()->filterByEmail($customer->getEmail())->filterByUnsubscribed(false)->exists(), $written);
        self::assertTrue(AiToolApprovalQuery::create()->filterByTarget('customer:'.$customer->getId())->exists(), $written);
    }

    public function testACustomerWhoLeftTheListIsNotPutBackAndTheRefusalIsWritten(): void
    {
        $customer = $this->lateOrderCustomer();
        (new \Thelia\Model\Newsletter())->setEmail($customer->getEmail())->setLocale('en_US')->setUnsubscribed(true)->save();

        $written = $this->seedProposals();

        self::assertTrue(NewsletterQuery::create()->findOneByEmail($customer->getEmail())?->getUnsubscribed());
        self::assertStringContainsString('commerceagents_send_email_to_customer for customer:'.$customer->getId().' refused', $written);
        self::assertStringContainsString('has not consented', $written);
    }

    private function lateOrderCustomer(): Customer
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle(), ['email' => 'late-'.bin2hex(random_bytes(6)).'@example.com']);
        $processing = OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PROCESSING);
        self::assertNotNull($processing);
        // The seed takes the latest processing order older than 48 hours.
        $factory->order($customer)
            ->setStatusId($processing->getId())
            ->setCreatedAt(new \DateTime('-49 hours'))
            ->save($this->getPropelConnection());

        return $customer;
    }

    private function seedProposals(): string
    {
        $output = new BufferedOutput();
        $admin = $this->createFixtureFactory()->admin();

        (new \ReflectionMethod(DemoSeedCommand::class, 'seedProposals'))
            ->invoke($this->getService(DemoSeedCommand::class), $output, $admin->getId(), null);

        return $output->fetch();
    }
}
