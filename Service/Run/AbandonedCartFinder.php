<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Run;

use CommerceAgents\Tool\Shopping\Gateway\NewsletterGatewayInterface;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\OrderQuery;

/**
 * Carts old enough to count as abandoned (carts
 * older than a given age), for the `abandoned_cart` cron trigger. A cart already converted to
 * an order is never abandoned, even if nobody touched it since.
 *
 * A guest cart (no `customer_id`) is never returned either: there
 * is no legitimate way to identify who to relaunch, and every tool that
 * could reach a real customer -- `commerceagents_get_customer_profile`,
 * `send_email_to_customer` -- requires a `customer_id`. Enqueuing it anyway
 * would only invite the agent to guess one.
 *
 * A customer has one cart to be reminded of, the last one created that holds something: the older ones he left behind
 * would otherwise take turns, a reminder each day. That last one being ordered, still in use or too old, none is
 * returned. The carts the core creates for the installments of a subscription are not carts of the customer.
 *
 * Nor is the cart of a customer without a newsletter subscription: the relaunch is a commercial e-mail, so it is left
 * out here, before any run and any call to a model.
 */
final class AbandonedCartFinder
{
    public const DEFAULT_DELAY_HOURS = 24;

    /** Past the delay of the merchant, a cart left untouched for longer than this is too old to be chased. */
    public const MAX_IDLE_DAYS_AFTER_DELAY = 30;

    public function __construct(
        private readonly NewsletterGatewayInterface $newsletterGateway,
    ) {
    }

    /**
     * @return Cart[]
     */
    public function find(int $delayHours, \DateTimeImmutable $now): array
    {
        $cutoff = \DateTime::createFromImmutable($now->modify(\sprintf('-%d hours', max(0, $delayHours))));

        $oldest = (clone $cutoff)->modify(\sprintf('-%d days', self::MAX_IDLE_DAYS_AFTER_DELAY));

        $candidates = CartQuery::create()
            ->filterByUpdatedAt(['min' => $oldest, 'max' => $cutoff])
            ->filterByCustomerId(null, Criteria::ISNOTNULL)
            ->useCartItemExistsQuery()->endUse()
            ->find();

        if ($candidates->isEmpty()) {
            return [];
        }

        $candidateIds = [];
        foreach ($candidates as $cart) {
            $candidateIds[] = $cart->getId();
        }

        $orderedCartIds = [];
        foreach (OrderQuery::create()->filterByCartId($candidateIds, Criteria::IN)->find() as $order) {
            $orderedCartIds[$order->getCartId()] = true;
        }

        return $this->ofConsentingCustomers($this->lastOfTheirCustomer(array_values(array_filter(
            iterator_to_array($candidates),
            static fn (Cart $cart): bool => !isset($orderedCartIds[$cart->getId()]),
        ))));
    }

    /**
     * One query whatever the number of carts. The id says which cart is the last one: the core does not move the date
     * of a cart when a quantity changes, and copies the cart under a new id when the customer signs in.
     *
     * @param list<Cart> $carts
     *
     * @return list<Cart>
     */
    private function lastOfTheirCustomer(array $carts): array
    {
        if ([] === $carts) {
            return [];
        }

        $customerIds = array_values(array_unique(array_map(static fn (Cart $cart): int => (int) $cart->getCustomerId(), $carts)));
        $lastCartIds = array_column(
            CartQuery::create()
                ->filterByCustomerId($customerIds, Criteria::IN)
                // InstallmentOrderPlacer of the core gives its carts a "subscription-" token.
                ->condition('noToken', 'Cart.Token IS NULL')
                ->condition('notSubscription', 'Cart.Token NOT LIKE ?', 'subscription-%')
                ->where(['noToken', 'notSubscription'], Criteria::LOGICAL_OR)
                ->useCartItemExistsQuery()->endUse()
                ->withColumn('MAX(Cart.Id)', 'LastCartId')
                ->groupByCustomerId()
                ->select(['CustomerId', 'LastCartId'])
                ->find()
                ->toArray(),
            'LastCartId',
            'CustomerId',
        );

        return array_values(array_filter(
            $carts,
            static fn (Cart $cart): bool => (int) ($lastCartIds[$cart->getCustomerId()] ?? 0) === $cart->getId(),
        ));
    }

    /**
     * Two queries whatever the number of carts.
     *
     * @param list<Cart> $carts
     *
     * @return list<Cart>
     */
    private function ofConsentingCustomers(array $carts): array
    {
        if ([] === $carts) {
            return [];
        }

        $customerIds = array_values(array_unique(array_map(static fn (Cart $cart): int => (int) $cart->getCustomerId(), $carts)));
        $emails = array_column(
            CustomerQuery::create()->filterById($customerIds, Criteria::IN)->select(['Id', 'Email'])->find()->toArray(),
            'Email',
            'Id',
        );
        $emails = array_map(mb_strtolower(...), array_filter($emails));
        $subscribed = array_flip($this->newsletterGateway->subscribedAmong(array_values($emails)));

        return array_values(array_filter(
            $carts,
            static fn (Cart $cart): bool => isset($emails[$cart->getCustomerId()], $subscribed[$emails[$cart->getCustomerId()]]),
        ));
    }
}
