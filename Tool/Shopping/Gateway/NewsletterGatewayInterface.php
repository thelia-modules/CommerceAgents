<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

/**
 * The newsletter list of the shop: an active row for an address is its consent to commercial e-mails. Addresses are
 * compared without regard to case.
 */
interface NewsletterGatewayInterface
{
    /**
     * Whether this e-mail already has an active (non-unsubscribed) row in
     * the real `newsletter` table.
     */
    public function isSubscribed(string $email): bool;

    /**
     * The id of the active row of this address, null without one.
     */
    public function subscriptionIdOf(string $email): ?int;

    /**
     * The same question for many addresses, in one query.
     *
     * @param list<string> $emails
     *
     * @return list<string> those which have an active row, in lower case
     */
    public function subscribedAmong(array $emails): array;
}
