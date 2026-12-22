<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Approval;

use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Consent\UnsubscribeLink;
use CommerceAgents\Service\Shopping\TheliaNewsletterGateway;
use CommerceAgents\Tests\Support\NewsletterRows;
use CommerceAgents\Tests\Support\RecordingChannelConnector;
use CommerceAgents\Tests\Support\RecordingOutboundMessageLogger;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use CommerceAgents\Tool\Admin\SendCustomerEmailTool;
use Thelia\Domain\Ai\AiActor;
use Thelia\Domain\Ai\AiActorType;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiToolApprovalStatus;
use Thelia\Domain\Ai\Tool\AiToolCallStatus;
use Thelia\Domain\Ai\Tool\AiToolChannel;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolResult;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\AiToolApprovalQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\AiToolApprovalTableMap;

/**
 * An e-mail a run of an agent wrote is a commercial one: the customer must be on the newsletter list when it is
 * proposed and still when it is sent, and it leaves with an unsubscribe link. So is an e-mail of an unknown origin.
 * A chat e-mail and one of an MCP client are not concerned.
 */
final class CustomerEmailConsentTest extends ApprovedToolTestCase
{
    private const TOOL = 'commerceagents_send_email_to_customer';
    /** A run of its own per test: the rate limiter of the registry keeps its windows between test runs. */
    private string $run;

    private Customer $customer;

    private RecordingChannelConnector $mail;

    private string $shopUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopUrl = (string) ConfigQuery::read('url_site', '');
        ConfigQuery::write('url_site', 'https://shop.example.com');
        $this->run = ToolApprovals::runCorrelation(random_int(1_000_000, 999_999_999));
        $factory = $this->createFixtureFactory();
        $this->customer = $factory->customer($factory->customerTitle(), ['email' => 'consent-'.bin2hex(random_bytes(6)).'@example.com']);
        $this->mail = new RecordingChannelConnector('mail');
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('url_site', $this->shopUrl);

        parent::tearDown();
    }

    public function testARunMayNotProposeAnEmailToACustomerWhoNeverSubscribed(): void
    {
        $result = $this->askFromARun();

        self::assertNotSame(AiToolCallStatus::PendingApproval, $result->status);
        self::assertNull($result->approvalId);
        self::assertStringContainsString('has not consented to commercial e-mails', json_encode($result->content, \JSON_THROW_ON_ERROR));
        self::assertSame(0, AiToolApprovalQuery::create()->filterByTarget('customer:'.$this->customer->getId())->count());
    }

    public function testARunMayNotProposeAnEmailToACustomerWhoLeftTheList(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail(), unsubscribed: true);

        self::assertNotSame(AiToolCallStatus::PendingApproval, $this->askFromARun()->status);
    }

    public function testTheEmailOfARunCarriesTheUnsubscribeLinkInTheLanguageOfTheRecipient(): void
    {
        $subscription = NewsletterRows::subscribe($this->customer->getEmail());
        $french = LangQuery::create()->findOneByLocale('fr_FR');
        self::assertNotNull($french);
        $this->customer->setLangId($french->getId())->save();

        $this->tool()->apply($this->approvedChange($this->pendingFromARun()));

        self::assertCount(1, $this->mail->sent);
        $metadata = $this->mail->sent[0]['message']->metadata;
        self::assertSame('fr_FR', $metadata['locale']);
        self::assertSame(
            $this->getService(UnsubscribeLink::class)->url($subscription->getId(), 'fr_FR'),
            $metadata[ChannelMessage::UNSUBSCRIBE_URL],
        );
    }

    public function testACustomerWhoUnsubscribedSinceTheProposalMakesTheApprovalFail(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail());
        $approvalId = $this->pendingFromARun();
        NewsletterRows::subscribe($this->customer->getEmail(), unsubscribed: true);

        $view = $this->approve($this->createFixtureFactory()->admin(), $approvalId);

        self::assertSame(AiToolApprovalStatus::Failed, $view->status);
        self::assertStringContainsString('consented to commercial e-mails', (string) $view->error);

        try {
            $this->tool()->apply($this->approvedChange($approvalId));
            self::fail('An e-mail left without consent.');
        } catch (AiStaleChangeException) {
            self::assertSame([], $this->mail->sent);
        }
    }

    public function testAnEmailAskedForInAChatNeedsNoConsentAndCarriesNoLink(): void
    {
        $approvalId = $this->propose($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello']);

        $this->tool()->apply($this->approvedChange($approvalId));

        self::assertCount(1, $this->mail->sent);
        self::assertSame([], $this->mail->sent[0]['message']->metadata);
    }

    public function testAnApprovalThatCannotBeTracedBackIsHeldToTheRuleOfARun(): void
    {
        $recipient = ['recipient' => $this->customer->getEmail()];

        $this->expectException(AiStaleChangeException::class);

        $this->tool()->apply(new AiApprovedChange(999999999, self::TOOL, 'customer:'.$this->customer->getId(), [], $recipient, $recipient + ['body' => 'Hello'], 1, AiActorType::Admin));
    }

    public function testTheModelCannotPassALinkOfItsOwn(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail());

        $result = $this->ask($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello', ChannelMessage::UNSUBSCRIBE_URL => 'https://evil.example.com'], $this->run, AgentRuntime::RUN_USAGE);

        self::assertSame(AiToolCallStatus::InvalidArguments, $result->status);
    }

    public function testACallThatIsNeitherAChatNorARunNeedsTheConsent(): void
    {
        $result = $this->ask($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello'], 'othermodule.task.'.bin2hex(random_bytes(8)));

        self::assertNotSame(AiToolCallStatus::PendingApproval, $result->status);
        self::assertStringContainsString('has not consented', json_encode($result->content, \JSON_THROW_ON_ERROR));

        $this->expectException(AiToolFailedException::class);
        $this->expectExceptionMessage('has not consented');

        $this->tool()->propose(['customer_id' => $this->customer->getId(), 'body' => 'Hello'], ToolTestContext::admin());
    }

    public function testAnMcpClientNeedsNoConsentToProposeNorWhenItsProposalIsAmended(): void
    {
        $arguments = ['customer_id' => $this->customer->getId(), 'body' => 'Hello'];
        $admin = AiActor::admin(1);

        self::assertSame('customer:'.$this->customer->getId(), $this->tool()->propose($arguments, AiToolContext::forMcp($admin, 1))->target);
        self::assertSame('customer:'.$this->customer->getId(), $this->tool()->propose($arguments, AiToolContext::forBackOffice($admin, null, null))->target);

        $this->expectException(AiToolFailedException::class);

        $this->tool()->propose($arguments, AiToolContext::forBackOffice($admin, AgentRuntime::RUN_USAGE, $this->run));
    }

    public function testTheSendingFollowsTheOriginKeptOnTheProposal(): void
    {
        $approvalId = $this->propose($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello']);

        // No correlation and not MCP: unknown.
        AiToolApprovalQuery::create()->filterById($approvalId)->update(['CorrelationId' => null]);
        AiToolApprovalTableMap::clearInstancePool();

        try {
            $this->tool()->apply($this->approvedChange($approvalId));
            self::fail('An e-mail of an unknown origin left without consent.');
        } catch (AiStaleChangeException) {
            self::assertSame([], $this->mail->sent);
        }
    }

    public function testAnEmailAnMcpClientProposedLeavesWithoutConsentNorUnsubscribeLink(): void
    {
        $approvalId = $this->propose($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello']);
        AiToolApprovalQuery::create()->filterById($approvalId)->update(['CorrelationId' => null]);
        AiToolApprovalQuery::create()->filterById($approvalId)->update(['Channel' => AiToolChannel::Mcp->value, 'UsageId' => null]);
        AiToolApprovalTableMap::clearInstancePool();
        $this->tool()->apply($this->approvedChange($approvalId));

        self::assertCount(1, $this->mail->sent);
        self::assertSame([], $this->mail->sent[0]['message']->metadata);
    }

    public function testAProposalAmendedAfterTheCustomerLeftTheListIsRefused(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail());
        $approvalId = $this->pendingFromARun();
        NewsletterRows::subscribe($this->customer->getEmail(), unsubscribed: true);
        $this->logInAsAdmin($this->createFixtureFactory()->admin());

        try {
            $this->approvals()->approve($approvalId, ['customer_id' => $this->customer->getId(), 'body' => 'Amended']);
            self::fail('A proposal was amended without consent.');
        } catch (AiToolFailedException $exception) {
            self::assertStringContainsString('has not consented', $exception->getMessage());
        }

        self::assertSame(AiToolApprovalStatus::Pending->value, $this->statusOf($approvalId));
    }

    public function testWithoutAnApplicationSecretNothingIsSentAndTheShopAddressIsNotBlamed(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail());
        $approvalId = $this->pendingFromARun();

        try {
            $this->tool(new UnsubscribeLink(''))->apply($this->approvedChange($approvalId));
            self::fail('A commercial e-mail left without its unsubscribe link.');
        } catch (AiToolFailedException $exception) {
            self::assertStringContainsString('kernel.secret', $exception->getMessage());
            self::assertStringNotContainsString('web address', $exception->getMessage());
            self::assertSame([], $this->mail->sent);
        }
    }

    public function testWithoutAnAddressForTheShopNothingIsSent(): void
    {
        NewsletterRows::subscribe($this->customer->getEmail());
        $approvalId = $this->pendingFromARun();
        ConfigQuery::write('url_site', '');

        try {
            $this->tool()->apply($this->approvedChange($approvalId));
            self::fail('A commercial e-mail left without its unsubscribe link.');
        } catch (AiToolFailedException $exception) {
            self::assertStringContainsString('no web address', $exception->getMessage());
            self::assertSame([], $this->mail->sent);
        }
    }

    private function askFromARun(): AiToolResult
    {
        return $this->ask($this->createFixtureFactory()->admin(), self::TOOL, ['customer_id' => $this->customer->getId(), 'body' => 'Hello'], $this->run, AgentRuntime::RUN_USAGE);
    }

    private function pendingFromARun(): int
    {
        $result = $this->askFromARun();
        self::assertSame(AiToolCallStatus::PendingApproval, $result->status, json_encode($result->content, \JSON_THROW_ON_ERROR));
        self::assertNotNull($result->approvalId);

        return $result->approvalId;
    }

    private function approvedChange(int $approvalId): AiApprovedChange
    {
        $row = AiToolApprovalQuery::create()->findPk($approvalId);
        self::assertNotNull($row);

        return new AiApprovedChange(
            $approvalId,
            self::TOOL,
            $row->getTarget(),
            [],
            json_decode((string) $row->getBeforeState(), true, flags: \JSON_THROW_ON_ERROR),
            json_decode((string) $row->getAfterState(), true, flags: \JSON_THROW_ON_ERROR),
            1,
            AiActorType::Admin,
        );
    }

    private function tool(?UnsubscribeLink $unsubscribeLink = null): SendCustomerEmailTool
    {
        return new SendCustomerEmailTool(
            $this->getService(CustomerAdminGatewayInterface::class),
            new ChannelConnectorRegistry([$this->mail]),
            $this->getService(ToolApprovals::class),
            new TheliaNewsletterGateway(),
            $unsubscribeLink ?? $this->getService(UnsubscribeLink::class),
            new RecordingOutboundMessageLogger(),
        );
    }
}
