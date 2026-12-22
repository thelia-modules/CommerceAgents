<?php

declare(strict_types=1);

namespace CommerceAgents\Channel;

final readonly class ChannelMessage
{
    /**
     * Metadata key of the absolute link that takes the recipient off the list. Only the code of the module sets it,
     * on an e-mail that needs consent; the mail connector then adds it to the message.
     */
    public const UNSUBSCRIBE_URL = 'unsubscribe_url';

    /**
     * @param array<string, mixed> $metadata free-form context (e.g. run id, trigger code) a connector may use for formatting
     */
    public function __construct(
        public ?string $subject,
        public string $body,
        public array $metadata = [],
    ) {
    }
}
