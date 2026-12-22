<?php

declare(strict_types=1);

namespace CommerceAgents\Channel\Connector;

use CommerceAgents\Channel\ChannelConnectorInterface;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\ConnectorTestResult;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Transparency\EmailFooter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Thelia\Core\Translation\Translator;
use Thelia\Model\ConfigQuery;

final readonly class MailChannelConnector implements ChannelConnectorInterface
{
    public function __construct(
        private MailerInterface $mailer,
        private Translator $translator,
        private EmailFooter $footer,
    ) {
    }

    public function getCode(): string
    {
        return 'mail';
    }

    public function getLabel(): string
    {
        return 'E-mail';
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'to' => [
                    'type' => 'string',
                    'format' => 'email',
                    'description' => $this->translator->trans('Recipient e-mail address', [], CommerceAgents::DOMAIN_NAME),
                ],
            ],
            'required' => ['to'],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function test(array $settings): ConnectorTestResult
    {
        try {
            $this->send(
                new ChannelMessage('Test de connexion CommerceAgents', 'Ce message confirme que le canal e-mail est correctement configuré.'),
                $settings,
            );
        } catch (ChannelException $exception) {
            return ConnectorTestResult::failure($exception->getMessage());
        }

        return ConnectorTestResult::success(\sprintf('E-mail de test envoyé à %s', $settings['to']));
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function send(ChannelMessage $message, array $settings): void
    {
        $to = trim((string) ($settings['to'] ?? ''));
        if ($to === '' || filter_var($to, \FILTER_VALIDATE_EMAIL) === false) {
            throw new ChannelException('Le paramètre "to" doit être une adresse e-mail valide');
        }

        $email = (new Email())
            ->to(new Address($to))
            ->subject($message->subject ?? 'Notification CommerceAgents');

        // Every e-mail of an agent says an AI wrote it: added here, after the content, so that nothing the agent
        // writes can remove it and no setting turns it off.
        $locale = \is_string($message->metadata['locale'] ?? null) ? $message->metadata['locale'] : null;
        $unsubscribeUrl = \is_string($message->metadata[ChannelMessage::UNSUBSCRIBE_URL] ?? null) ? $message->metadata[ChannelMessage::UNSUBSCRIBE_URL] : null;
        $email->text($this->footer->appendToText($message->body, $locale, $unsubscribeUrl));
        $email->html($this->footer->html($message->body, $locale, $unsubscribeUrl));

        if (null !== $unsubscribeUrl) {
            $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
            // RFC 8058 allows the one-click unsubscription over HTTPS only.
            if (str_starts_with($unsubscribeUrl, 'https://')) {
                $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        }

        if (($from = $this->storeFromAddress()) !== null) {
            $email->from($from);
        }

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $exception) {
            throw new ChannelException('Envoi e-mail impossible : '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Two distinct failure modes here, not one:
     * - Propel/the config table is unreachable (e.g. pure unit tests without
     *   Propel booted): silently return null, the transport's own default
     *   "From" applies. This is a technical limitation of the test/runtime
     *   context, not a merchant-facing problem.
     * - The config read succeeds but `store_email` is empty/absent: this is
     *   a real merchant misconfiguration (no store e-mail set up) and must
     *   fail loudly instead of letting the message go out with no sender.
     */
    private function storeFromAddress(): ?Address
    {
        try {
            $storeEmail = ConfigQuery::getStoreEmail();
        } catch (\Throwable) {
            return null;
        }

        if (!\is_string($storeEmail) || $storeEmail === '') {
            throw new ChannelException('Le canal e-mail nécessite un expéditeur : renseignez l\'e-mail de la boutique (Configuration > Boutique) avant de l\'utiliser.');
        }

        return new Address($storeEmail);
    }
}
