<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Consent\UnsubscribeLink;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Tests\Support\NewsletterRows;
use CommerceAgents\Tests\Support\RecordingChannelConnector;
use CommerceAgents\Tests\Support\RecordingOutboundMessageLogger;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use CommerceAgents\Tool\Admin\SendCustomerEmailTool;
use Thelia\Domain\Ai\AiActorType;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;

/**
 * An e-mail to a customer: proposed with the address the shop holds, never one the model supplies, and sent only
 * when an administrator approves and the customer still has that address.
 */
final class CustomerEmailApprovalTest extends ApprovedToolTestCase
{
    private Customer $customer;

    private RecordingChannelConnector $mail;

    private RecordingOutboundMessageLogger $trail;

    private string $shopUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopUrl = (string) ConfigQuery::read('url_site', '');
        ConfigQuery::write('url_site', 'https://shop.example.com');
        $factory = $this->createFixtureFactory();
        $this->customer = $factory->customer($factory->customerTitle(), ['email' => 'jean@example.com']);
        // apply() on an approval id with no row holds the e-mail to the rule of a run.
        NewsletterRows::subscribe('jean@example.com');
        $this->mail = new RecordingChannelConnector('mail');
        $this->trail = new RecordingOutboundMessageLogger();
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('url_site', $this->shopUrl);

        parent::tearDown();
    }

    private function tool(): SendCustomerEmailTool
    {
        return new SendCustomerEmailTool(
            $this->getService(CustomerAdminGatewayInterface::class),
            new ChannelConnectorRegistry([$this->mail]),
            $this->getService(ToolApprovals::class),
            new TheliaNewsletterGateway(),
            $this->getService(UnsubscribeLink::class),
            $this->trail,
        );
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function proposal(): array
    {
        $proposal = $this->tool()->propose(['customer_id' => $this->customer->getId(), 'subject' => 'Your order', 'body' => 'Hello'], ToolTestContext::admin());

        return [$proposal->target, $proposal->before, $proposal->after];
    }

    public function testTheProposalGoesThroughTheRegistryAndSendsNothing(): void
    {
        $admin = $this->createFixtureFactory()->admin();

        $id = $this->propose($admin, 'commerceagents_send_email_to_customer', ['customer_id' => $this->customer->getId(), 'body' => 'Hello']);

        self::assertSame('pending', $this->statusOf($id));
        self::assertSame([], $this->mail->sent);
    }

    public function testTheAddressComesFromTheShopNeverFromTheModel(): void
    {
        [, $before, $after] = $this->proposal();

        self::assertSame('jean@example.com', $before['recipient']);
        self::assertSame('jean@example.com', $after['recipient']);
        self::assertSame(AiToolCallStatus::InvalidArguments, $this->ask($this->createFixtureFactory()->admin(), 'commerceagents_send_email_to_customer', ['customer_id' => 1, 'body' => 'x', 'to' => 'evil@example.com'])->status);
    }

    public function testTheApprovalSendsTheMailOnceToTheAddressOfTheProposalAndKeepsATrail(): void
    {
        [$target, $before, $after] = $this->proposal();

        $this->tool()->apply(new AiApprovedChange(5, 'commerceagents_send_email_to_customer', $target, [], $before, $after, 1, AiActorType::Admin));

        self::assertCount(1, $this->mail->sent);
        self::assertSame(['to' => 'jean@example.com'], $this->mail->sent[0]['settings']);
        self::assertSame('Your order', $this->mail->sent[0]['message']->subject);
        self::assertSame('sent', $this->trail->logged[0]['status']);
    }

    public function testACustomerWhoChangedHisAddressMakesTheApprovalFailAndNothingIsSent(): void
    {
        [$target, $before, $after] = $this->proposal();
        $this->customer->setEmail('other@example.com')->save();

        try {
            $this->tool()->apply(new AiApprovedChange(5, 'commerceagents_send_email_to_customer', $target, [], $before, $after, 1, AiActorType::Admin));
            self::fail('A stale e-mail was sent.');
        } catch (AiStaleChangeException) {
            self::assertSame([], $this->mail->sent);
        }
    }

    public function testAFailingConnectorFailsTheApprovalWithItsMessageAndTrailsTheFailure(): void
    {
        [$target, $before, $after] = $this->proposal();
        $this->mail->failWith = new ChannelException('No store e-mail configured');

        try {
            $this->tool()->apply(new AiApprovedChange(5, 'commerceagents_send_email_to_customer', $target, [], $before, $after, 1, AiActorType::Admin));
            self::fail('The failure was swallowed.');
        } catch (AiToolFailedException $exception) {
            self::assertSame('No store e-mail configured', $exception->getMessage());
            self::assertSame('failed', $this->trail->logged[0]['status']);
        }
    }

    public function testACustomerWithoutAnAddressIsRefusedAtTheProposalBeforeAnythingIsQueued(): void
    {
        $gateway = new class implements CustomerAdminGatewayInterface {
            public function getCustomerProfile(int $customerId, string $locale): array
            {
                return ['customerId' => $customerId, 'reference' => 'REF', 'firstName' => 'A', 'lastName' => 'B', 'email' => null, 'createdAt' => null, 'defaultAddress' => null, 'adminUrl' => ''];
            }
        };
        $tool = new SendCustomerEmailTool($gateway, new ChannelConnectorRegistry([$this->mail]), $this->getService(ToolApprovals::class), new TheliaNewsletterGateway(), $this->getService(UnsubscribeLink::class), $this->trail);

        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('has no e-mail address on file');

        $tool->propose(['customer_id' => $this->customer->getId(), 'body' => 'Hello'], ToolTestContext::admin());
    }

    public function testAnUnknownCustomerIsRefusedAtTheProposal(): void
    {
        $this->expectException(AiToolFailedException::class);

        $this->tool()->propose(['customer_id' => 999999999, 'body' => 'Hello'], ToolTestContext::admin());
    }

    public function testAnAdministratorWithoutRightsOnCustomersIsNeverOfferedTheTool(): void
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin(['admin.customer' => ['VIEW']]);

        self::assertSame(AiToolCallStatus::UnknownTool, $this->ask($admin, 'commerceagents_send_email_to_customer', ['customer_id' => $this->customer->getId(), 'body' => 'Hello'])->status);
    }
}
