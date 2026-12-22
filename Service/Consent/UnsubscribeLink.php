<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Consent;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;

/**
 * The address a recipient follows to leave the newsletter list, without signing in. It names a row of the list by its
 * id, never by the e-mail address, and is signed with the secret of the application: nobody can build the link of
 * another row. It does not expire. The locale only picks the language of the page. Without a secret nothing is signed.
 */
final readonly class UnsubscribeLink
{
    public const PATH = '/agent/unsubscribe/{subscriptionId}/{signature}/{locale}';

    private const PURPOSE = 'commerceagents.unsubscribe:';

    public function __construct(
        #[\SensitiveParameter]
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function isSigned(int $subscriptionId, string $signature): bool
    {
        return $this->hasSecret() && hash_equals($this->signature($subscriptionId), $signature);
    }

    /**
     * The absolute link, null when the shop has no configured web address to build it on. The host of the current
     * request is never used: the request that sends the e-mail is the one of the back office, whose name may not be
     * reachable from outside.
     */
    public function url(int $subscriptionId, string $locale): ?string
    {
        if (!$this->hasSecret()) {
            return null;
        }

        $path = strtr(self::PATH, [
            '{subscriptionId}' => (string) $subscriptionId,
            '{signature}' => $this->signature($subscriptionId),
            '{locale}' => $locale,
        ]);

        $base = ConfigQuery::isMultiDomainActivated() ? (string) LangQuery::create()->findOneByLocale($locale)?->getUrl() : '';
        if (!self::isWebAddress($base)) {
            $base = (string) ConfigQuery::read('url_site', '');
        }

        return self::isWebAddress($base) ? rtrim($base, '/').$path : null;
    }

    public function hasSecret(): bool
    {
        return '' !== trim($this->secret);
    }

    private function signature(int $subscriptionId): string
    {
        return hash_hmac('sha256', self::PURPOSE.$subscriptionId, $this->secret);
    }

    private static function isWebAddress(string $url): bool
    {
        return 1 === preg_match('#^https?://[^/\s]+#i', $url);
    }
}
