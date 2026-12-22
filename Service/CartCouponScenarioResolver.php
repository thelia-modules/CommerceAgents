<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

use CommerceAgents\Agent\Proactive\ProactiveMessage;
use CommerceAgents\Agent\Proactive\ProactiveScenarioResolverInterface;
use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Proactive\CouponConditionLabel;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CouponGatewayInterface;
use Thelia\Core\Translation\Translator;

/**
 * scenarios 1 and 7: fired on a successful add_to_cart
 * (tool_result add_to_cart). Scenario 1 alone announces a coupon
 * that already matches the cart; scenario 7 is an extension of the very
 * same signal (an extension of scenario 1) that additionally
 * points at the next amount tier not reached yet, when the BO has more than
 * one amount-threshold coupon configured. Both share ProactiveGuard's
 * per-scenario dedupe (keyed on the signal type), so this single resolver
 * covers both scenarios.
 */
final readonly class CartCouponScenarioResolver implements ProactiveScenarioResolverInterface
{
    public const SIGNAL_ADD_TO_CART = 'add_to_cart';

    public function __construct(
        private CouponGatewayInterface $couponGateway,
        private CartGatewayInterface $cartGateway,
        private Translator $translator,
        private CouponConditionLabel $conditionLabels,
    ) {
    }

    public function resolve(ProactiveSignal $signal, ToolContext $context): ?ProactiveMessage
    {
        if ($signal->type !== self::SIGNAL_ADD_TO_CART) {
            return null;
        }

        $applicable = $this->couponGateway->findApplicableCoupons($context);
        if ($applicable === []) {
            // Nothing real to suggest: no data resolution beyond this reaches
            // the LLM, per the tool's guardrail.
            return null;
        }

        $coupon = $applicable[0];
        $conditionLabel = $this->conditionLabels->for($coupon, $context->locale);
        $message = $this->say('You unlock %discount% with the code %code%!', ['%discount%' => $coupon['discountLabel'], '%code%' => $coupon['code']], $context);

        $tiered = $this->tierExtension($context);
        if ($tiered === null) {
            return new ProactiveMessage($message, couponCode: $coupon['code'], conditionLabel: $conditionLabel);
        }

        return new ProactiveMessage(
            $message,
            couponCode: $coupon['code'],
            conditionLabel: $conditionLabel,
            progressLabel: $tiered['progressLabel'],
            progressPercent: $tiered['progressPercent'],
            progressAria: $tiered['progressAria'],
            tiers: $tiered['tiers'],
        );
    }

    /**
     * @return array{progressLabel: string, progressPercent: float, progressAria: string, tiers: list<array{threshold: float, label: string, position: float, reached: bool}>}|null
     */
    private function tierExtension(ToolContext $context): ?array
    {
        $ladder = $this->couponGateway->findAmountTierLadder($context);
        if (\count($ladder) < 2) {
            // A ladder needs at least two amount-threshold coupons in the BO
            // to mean anything; one alone is just the plain scenario 1 card.
            return null;
        }

        $next = null;
        foreach ($ladder as $tier) {
            if (!$tier['matching']) {
                $next = $tier;
                break;
            }
        }

        if ($next === null) {
            // Every configured tier is already unlocked, nothing to nudge toward.
            return null;
        }

        $cart = $this->cartGateway->getCart($context);
        $cartTotal = (float) $cart['totalTaxedAmount'];
        $maxThreshold = max(array_column($ladder, 'threshold'));

        $tiers = array_map(fn (array $tier): array => [
            'threshold' => $tier['threshold'],
            'label' => $this->say('%discount% from %amount%', ['%discount%' => $tier['discountLabel'], '%amount%' => self::formatAmount($tier['threshold'])], $context),
            'position' => $maxThreshold > 0 ? min(100.0, round($tier['threshold'] / $maxThreshold * 100, 1)) : 0.0,
            'reached' => $tier['matching'],
        ], $ladder);

        $progressPercent = $next['threshold'] > 0 ? min(100.0, round($cartTotal / $next['threshold'] * 100, 1)) : 100.0;

        return [
            'progressLabel' => $this->say('%cart% of %target%', ['%cart%' => self::formatAmount($cartTotal), '%target%' => self::formatAmount($next['threshold'])], $context),
            'progressPercent' => $progressPercent,
            'progressAria' => $this->say('%cart% of %target%, next tier %discount% from %amount%', [
                '%cart%' => self::formatAmount($cartTotal),
                '%target%' => self::formatAmount($next['threshold']),
                '%discount%' => $next['discountLabel'],
                '%amount%' => self::formatAmount($next['threshold']),
            ], $context),
            'tiers' => $tiers,
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function say(string $text, array $parameters, ToolContext $context): string
    {
        return $this->translator->trans($text, $parameters, CommerceAgents::DOMAIN_NAME, $context->locale);
    }

    private static function formatAmount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.').'€';
    }
}
