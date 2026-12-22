<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Shopping;

use CommerceAgents\Tool\Shopping\Gateway\NewsletterGatewayInterface;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\NewsletterQuery;

final readonly class TheliaNewsletterGateway implements NewsletterGatewayInterface
{
    public function isSubscribed(string $email): bool
    {
        return null !== $this->subscriptionIdOf($email);
    }

    public function subscriptionIdOf(string $email): ?int
    {
        $newsletter = NewsletterQuery::create()
            ->filterByEmail($email)
            ->filterByUnsubscribed(false)
            ->findOne();

        // The collation of the column also ignores accents: two such addresses are not the same mailbox.
        return null !== $newsletter && mb_strtolower($newsletter->getEmail()) === mb_strtolower($email)
            ? $newsletter->getId()
            : null;
    }

    public function subscribedAmong(array $emails): array
    {
        if ([] === $emails) {
            return [];
        }

        $subscribed = NewsletterQuery::create()
            ->filterByEmail($emails, Criteria::IN)
            ->filterByUnsubscribed(false)
            ->select('Email')
            ->find()
            ->getData();

        return array_values(array_intersect(array_map(mb_strtolower(...), $emails), array_map(mb_strtolower(...), $subscribed)));
    }
}
