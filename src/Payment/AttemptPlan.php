<?php

namespace Simplixi\SUPCheckout\Payment;

use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * The subscription plan of each payment attempt of an unpaid order (link review L4).
 *
 * A customer can start a subscription payment, go back and retry the same order as a one-time
 * purchase, and either payment page can still be paid. The order's own plan meta follows the
 * latest attempt; the verified capture puts back the plan of the attempt that was paid.
 */
final class AttemptPlan {
    /** Order meta: provider order identity => plan, interval, digest of the chosen saved card. */
    public const META = '_supcheckout_attempt_plans_v1';

    private const ONE_TIME = 'one_time';
    /** The current attempt and the bounded earlier ones, with room for the one being added. */
    private const MAX_ENTRIES = 8;
    private const CARD_DOMAIN = 'supcheckout_attempt_plan_card_v1';

    /**
     * Stage the plan of a recorded attempt. The caller saves the order under its lock.
     *
     * @param object      $order     Order.
     * @param string      $requested Provider order identity of the attempt.
     * @param string|null $plan      Chosen plan; empty or 'one_time' for none.
     * @param mixed       $interval  Chosen interval.
     * @param string|null $card      Saved card the customer chose; empty for a new card.
     * @return void
     */
    public static function remember($order, $requested, $plan, $interval, $card) {
        $plan = is_string($plan) && $plan !== '' ? $plan : self::ONE_TIME;
        $entries = self::entries($order);
        $entries[$requested] = array(
            'plan'     => $plan,
            'interval' => $plan !== self::ONE_TIME && is_scalar($interval) ? (string) $interval : '',
            'card'     => is_string($card) && $card !== '' ? self::card_digest($requested, $card) : '',
        );
        $order->update_meta_data(self::META, array_slice($entries, -self::MAX_ENTRIES, null, true));
    }

    /**
     * Another attempt becomes the current one. An earlier attempt without a plan entry (made
     * before this version) gets the plan the order has for it. The caller saves the order
     * before it changes the plan on it.
     *
     * WooCommerce stores a newly chosen plan before the payment starts, so only the
     * subscription status shows that an earlier attempt had a plan. The card such an attempt
     * chose is not known any more (the order holds the new attempt's choice), so it gets none
     * and its capture leaves no renewal card.
     *
     * @param object       $order    Order, before the new attempt is written to it.
     * @param list<string> $earlier  Provider order identities of the earlier attempts.
     * @return void
     */
    public static function remember_earlier($order, array $earlier) {
        $had_plan = Keys::read_order_meta($order, '_upay_subscription_status') !== '';
        $plan = $had_plan ? Keys::read_order_meta($order, '_upay_subscription_plan') : self::ONE_TIME;
        $entries = self::entries($order);
        foreach ($earlier as $requested) {
            if (!isset($entries[$requested])) {
                self::remember($order, $requested, $plan, Keys::read_order_meta($order, '_upay_subscription_interval'), '');
            }
        }
    }

    /**
     * @param object $order     Order.
     * @param string $requested Provider order identity.
     * @return array{plan: string, interval: string, card: string|null}|null
     */
    public static function of($order, $requested) {
        $entries = self::entries($order);
        return isset($entries[$requested]) ? $entries[$requested] : null;
    }

    /**
     * Give the order the plan of the attempt that was paid. Runs before WooCommerce's payment
     * hooks. An attempt without an entry leaves the order as it is.
     *
     * A saved card chosen for another attempt was not chosen for this subscription, so it is
     * removed instead of becoming its renewal card.
     *
     * A server that stopped while a later attempt was stored can have left a part of the plan.
     *
     * @param object $order     Order under its lock.
     * @param mixed  $requested Provider order identity of the captured attempt.
     * @return void
     */
    public static function apply($order, $requested) {
        $entry = is_string($requested) ? self::of($order, $requested) : null;
        if ($entry === null) {
            return;
        }
        if ($entry['plan'] === self::ONE_TIME) {
            self::clear($order);
            return;
        }
        if (Keys::read_order_meta($order, '_upay_subscription_plan') !== $entry['plan']
            || (string) Keys::read_order_meta($order, '_upay_subscription_interval') !== $entry['interval']
            || Keys::read_order_meta($order, '_upay_subscription_status') === ''
            || Keys::read_order_meta($order, 'UPayments_AutoDeduction') === ''
        ) {
            self::clear($order);
            Keys::update_order_meta($order, '_upay_subscription_plan', $entry['plan']);
            Keys::update_order_meta($order, '_upay_subscription_interval', $entry['interval']);
            Keys::update_order_meta($order, '_upay_subscription_status', 'active');
            Keys::update_order_meta($order, 'UPayments_AutoDeduction', 'no');
        }
        $stored = Keys::read_order_meta($order, '_upay_credit_card_token');
        if (is_string($stored) && $stored !== '' && !hash_equals($entry['card'], self::card_digest($requested, $stored))) {
            Keys::delete_order_meta($order, '_upay_credit_card_token');
        }
    }

    /** @param object $order Order with a recorded capture: no other attempt can change its plan. */
    public static function forget($order) {
        $order->delete_meta_data(self::META);
    }

    /** @param object $order Order whose current attempt, or whose paid attempt, has no plan or another one. */
    public static function clear($order) {
        foreach (array('_upay_subscription_plan', '_upay_subscription_interval', '_upay_subscription_status', 'UPayments_AutoDeduction') as $key) {
            Keys::delete_order_meta($order, $key);
        }
    }

    /** @return array<string, array{plan: string, interval: string, card: string}> */
    private static function entries($order) {
        $stored = $order->get_meta(self::META);
        $entries = array();
        foreach (is_array($stored) ? $stored : array() as $requested => $entry) {
            if (is_array($entry) && isset($entry['plan'], $entry['interval'], $entry['card'])
                && is_string($entry['plan']) && $entry['plan'] !== '' && is_string($entry['interval']) && is_string($entry['card'])
            ) {
                $entries[(string) $requested] = $entry;
            }
        }
        return $entries;
    }

    /** Compares two choices on one order; never the token itself. */
    private static function card_digest($requested, $card) {
        return hash_hmac('sha256', self::CARD_DOMAIN . '|' . $requested . '|' . $card, wp_salt('auth'));
    }

    private function __construct() {}
}
