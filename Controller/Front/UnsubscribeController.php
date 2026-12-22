<?php

declare(strict_types=1);

namespace CommerceAgents\Controller\Front;

use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Consent\UnsubscribeLink;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Core\Event\Newsletter\NewsletterEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Translation\Translator;
use Thelia\Model\NewsletterQuery;
use Twig\Environment;

/**
 * The page behind the unsubscribe link of an e-mail. A GET only asks: mail programs and scanners follow links on
 * their own. The POST unsubscribes, from the button of the page or in one click from the mail program (RFC 8058),
 * with neither session nor CSRF token: the signature of the link is what authorises it.
 */
final class UnsubscribeController extends BaseFrontController
{
    public function __construct(
        private readonly UnsubscribeLink $unsubscribeLink,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Translator $pageTranslator,
        private readonly Environment $twig,
    ) {
    }

    #[Route(
        UnsubscribeLink::PATH,
        name: 'commerceagents_unsubscribe',
        requirements: ['subscriptionId' => '\d{1,10}', 'locale' => '[A-Za-z0-9_@-]{2,20}'],
        methods: ['GET', 'POST'],
    )]
    public function unsubscribe(Request $request, int $subscriptionId, string $signature, string $locale): Response
    {
        // Same answer whether the row exists or not.
        if (!$this->unsubscribeLink->isSigned($subscriptionId, $signature)) {
            throw new NotFoundHttpException();
        }

        $done = $request->isMethod('POST');
        if ($done) {
            $this->leaveTheList($subscriptionId);
        }

        $translate = fn (string $id): string => $this->pageTranslator->trans($id, [], CommerceAgents::DOMAIN_NAME, $locale);

        $response = new Response($this->twig->render('@CommerceAgentsModule/public/unsubscribe.html.twig', [
            'language' => substr($locale, 0, 2),
            'done' => $done,
            'title' => $translate('Unsubscribe from our e-mails'),
            'question' => $translate('Do you want to stop receiving our newsletter and our commercial e-mails?'),
            'button' => $translate('Confirm'),
            'confirmation' => $translate('You will no longer receive our newsletter or our commercial e-mails.'),
        ]));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * A row already out of the list, or gone since, is left alone: replaying the request changes nothing.
     */
    private function leaveTheList(int $subscriptionId): void
    {
        $newsletter = NewsletterQuery::create()->findPk($subscriptionId);
        if (null === $newsletter || $newsletter->getUnsubscribed()) {
            return;
        }

        $event = (new NewsletterEvent($newsletter->getEmail(), (string) $newsletter->getLocale()))
            ->setId((string) $newsletter->getId())
            ->setFirstname((string) $newsletter->getFirstname())
            ->setLastname((string) $newsletter->getLastname());
        $this->eventDispatcher->dispatch($event, TheliaEvents::NEWSLETTER_UNSUBSCRIBE);
    }
}
