<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Thelia\Model\Newsletter;
use Thelia\Model\NewsletterQuery;

/**
 * Rows of the newsletter list of the shop, the consent to commercial e-mails.
 */
final class NewsletterRows
{
    public static function subscribe(string $email, bool $unsubscribed = false): Newsletter
    {
        $newsletter = NewsletterQuery::create()->findOneByEmail($email) ?? (new Newsletter())->setEmail($email);
        $newsletter->setLocale('en_US')->setUnsubscribed($unsubscribed)->save();

        return $newsletter;
    }
}
