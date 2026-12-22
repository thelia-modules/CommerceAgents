<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\AgentOutboundMessageLoggerInterface;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Service\Approval\ToolApprovalEntry;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Service\Consent\UnsubscribeLink;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\NewsletterGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolChannel;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;
use Thelia\Model\CustomerQuery;

/**
 * Sends an e-mail to a customer: the only tool of this module that reaches an actual customer of the shop rather
 * than the merchant (contrast with SendToChannelTool, whose destination is always the shop's own configured
 * channel). The model never supplies an address: only a customer_id, resolved server-side, so a hallucinated or
 * copied address can never receive mail. The mail leaves when an administrator approves it, and only if the
 * customer still has the address the proposal was made for.
 *
 * An e-mail is a commercial one unless it replies to one person, asked for by an administrator in a chat or by an MCP
 * client: it needs the newsletter consent of the customer, checked when it is proposed and again when it is sent, and
 * it leaves with an unsubscribe link the model never sees. This holds for every e-mail of a run, a service one too,
 * and for a call whose origin the module does not know.
 */
#[AsAiTool(
    name: 'commerceagents_send_email_to_customer',
    description: 'Proposes an e-mail to a customer, identified by customer_id only: never supply an e-mail address yourself. '
        .'Nothing is sent until an administrator approves it. Outside a chat of the back office and an MCP client, only a '
        .'customer who subscribed to the newsletter can be written to.',
    resource: AdminResources::CUSTOMER,
    access: AccessManager::UPDATE,
    risks: [AiToolRisk::PrivateData, AiToolRisk::ExternalCommunication],
)]
final readonly class SendCustomerEmailTool implements AiWriteToolInterface
{
    /** Excerpt length for the agent_outbound_message trail. */
    private const EXCERPT_LENGTH = 280;

    private const TARGET_PREFIX = 'customer:';

    public function __construct(
        private CustomerAdminGatewayInterface $customerAdminGateway,
        private ChannelConnectorRegistry $connectorRegistry,
        private ToolApprovals $approvals,
        private NewsletterGatewayInterface $newsletterGateway,
        private UnsubscribeLink $unsubscribeLink,
        private ?AgentOutboundMessageLoggerInterface $outboundMessageLogger = null,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Customer id, e.g. from commerceagents_get_customer_profile or an order lookup'],
                'subject' => ['type' => 'string', 'maxLength' => 200, 'description' => 'E-mail subject; optional, a default is used when omitted'],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000, 'description' => 'E-mail body, plain text'],
            ],
            'required' => ['customer_id', 'body'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $customerId = (int) $arguments['customer_id'];
        $body = trim((string) $arguments['body']);
        if ('' === $body) {
            throw new AiToolFailedException('body must not be empty.');
        }

        $subject = isset($arguments['subject']) ? trim((string) $arguments['subject']) : '';

        $profile = $this->customerAdminGateway->getCustomerProfile($customerId, $context->locale)
            ?? throw new AiToolFailedException(\sprintf('No customer found with id %d.', $customerId));

        $recipient = $profile['email'];
        if (!\is_string($recipient) || '' === $recipient) {
            throw new AiToolFailedException(\sprintf('Customer %d has no e-mail address on file.', $customerId));
        }

        if (!self::isReplyToOnePerson(self::originOf($context), $context->correlationId) && null === $this->newsletterGateway->subscriptionIdOf($recipient)) {
            throw new AiToolFailedException(\sprintf('Customer %d has not consented to commercial e-mails (no newsletter subscription): no e-mail can be proposed to this customer.', $customerId));
        }

        return new AiChangeProposal(
            self::TARGET_PREFIX.$customerId,
            \sprintf('E-mail to customer %d (%s): %s', $customerId, $recipient, '' === $subject ? 'default subject' : mb_strimwidth($subject, 0, 100, '…')),
            ['recipient' => $recipient],
            ['recipient' => $recipient, 'subject' => '' === $subject ? null : $subject, 'body' => $body],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $customerId = (int) substr($change->target, \strlen(self::TARGET_PREFIX));
        $recipient = (string) ($change->after['recipient'] ?? '');

        $current = $this->customerAdminGateway->getCustomerProfile($customerId, 'en_US');
        if (null === $current || $current['email'] !== ($change->before['recipient'] ?? null) || '' === $recipient) {
            throw new AiStaleChangeException('The customer is gone or no longer has the address this e-mail was written for.');
        }

        $connector = $this->connectorRegistry->get('mail') ?? throw new AiToolFailedException('No "mail" channel connector is registered: this e-mail cannot be sent.');
        $body = (string) ($change->after['body'] ?? '');
        $subject = isset($change->after['subject']) ? (string) $change->after['subject'] : null;
        $entry = $this->approvals->entryOf($change->approvalId);
        $trail = $this->trailContext($entry);
        // A proposal that cannot be traced back needs the consent.
        $metadata = null !== $entry && self::isReplyToOnePerson($entry->channel, $entry->correlationId) ? [] : $this->commercialMetadata($customerId, $recipient);

        // The e-mail is the only thing this change does: nothing is written after it that a failure could undo.
        try {
            $connector->send(new ChannelMessage($subject, $body, $metadata), ['to' => $recipient]);
        } catch (ChannelException $exception) {
            $this->outboundMessageLogger?->log($trail, 'mail', $recipient, AgentOutboundMessageLoggerInterface::STATUS_FAILED, $exception->getMessage(), $this->excerpt($body));

            throw new AiToolFailedException($exception->getMessage(), 0, $exception);
        }

        $this->outboundMessageLogger?->log($trail, 'mail', $recipient, AgentOutboundMessageLoggerInterface::STATUS_SENT, null, $this->excerpt($body));
    }

    /**
     * The one rule of consent, for the proposal and for the sending: false means a commercial e-mail.
     */
    private static function isReplyToOnePerson(?AiToolChannel $channel, ?string $correlationId): bool
    {
        return AiToolChannel::Mcp === $channel || ToolApprovals::isConversation($correlationId);
    }

    /**
     * The channel the proposal was first made on. When an administrator amends one, the core hands the back office
     * channel and keeps the correlation and the usage of the proposal: only an MCP proposal has neither.
     */
    private static function originOf(AiToolContext $context): AiToolChannel
    {
        $amendsAnMcpProposal = AiToolChannel::BackOffice === $context->channel
            && null === $context->correlationId
            && AiToolContext::BACK_OFFICE_USAGE_ID === $context->usageId;

        return $amendsAnMcpProposal ? AiToolChannel::Mcp : $context->channel;
    }

    /**
     * What an e-mail that needs consent adds to its message: the language of the recipient and his unsubscribe link.
     * The consent is read again here, he may have left the list since the proposal.
     *
     * @return array<string, string>
     */
    private function commercialMetadata(int $customerId, string $recipient): array
    {
        $subscriptionId = $this->newsletterGateway->subscriptionIdOf($recipient)
            ?? throw new AiStaleChangeException('The customer has not, or no longer, consented to commercial e-mails: nothing was sent.');

        if (!$this->unsubscribeLink->hasSecret()) {
            throw new AiToolFailedException('The application has no secret (kernel.secret) to sign the unsubscribe link with: set it in the configuration of the server. Nothing was sent.');
        }

        $locale = CustomerQuery::create()->findPk($customerId)?->getCustomerLang()->getLocale() ?? 'en_US';
        $url = $this->unsubscribeLink->url($subscriptionId, $locale)
            ?? throw new AiToolFailedException('The shop has no web address to build the unsubscribe link on: set it in the store configuration. Nothing was sent.');

        return ['locale' => $locale, ChannelMessage::UNSUBSCRIBE_URL => $url];
    }

    /**
     * The run the proposal came from, so the mail shows in the history of that run.
     */
    private function trailContext(?ToolApprovalEntry $entry): ToolContext
    {
        return new ToolContext(isAdmin: true, agentDefinitionId: $entry?->agentDefinitionId, channel: ToolContext::CHANNEL_RUN, agentRunId: $entry?->runId);
    }

    private function excerpt(string $body): string
    {
        return mb_strlen($body) <= self::EXCERPT_LENGTH ? $body : mb_substr($body, 0, self::EXCERPT_LENGTH).'…';
    }
}
