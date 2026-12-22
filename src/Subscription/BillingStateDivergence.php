<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\OrderCopier;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * Whether the two copies a takeover leaves of a parent's billing dates or status differ
 * (A5-01). SUPCheckout writes both copies together, so a difference means something else
 * billed or changed the subscription, for example the official plugin after someone activated
 * it again. The copy SUPCheckout reads could then be the old one, and the customer would pay
 * the same cycle twice.
 */
final class BillingStateDivergence {
    private const STATUS = '_upay_subscription_status';
    private const BILLED = '_upay_last_billed_at';
    private const FIELDS = array(self::BILLED, '_upay_last_attempt_at', self::STATUS);

    /**
     * @param \WC_Order $order Subscription parent.
     * @return bool True when the copies differ or cannot be read.
     */
    public static function found($order) {
        $status = TakeoverState::get()['status'];
        if ($status === TakeoverState::IDLE) {
            // Nothing was ever copied.
            return false;
        }
        // While cut over both names must hold the same value. In every other state one of
        // them may be missing: not copied yet, or already removed by Finalize.
        $both_required = $status === TakeoverState::CUT_OVER || $status === TakeoverState::INVALID;
        $names = Keys::order_meta();
        foreach (self::FIELDS as $legacy) {
            $old = self::values($order, $legacy);
            $new = self::values($order, $names[$legacy]);
            if ($old === null || $new === null) {
                return true;
            }
            $unread = TakeoverState::is_cut_over() ? $old : $new;
            if ($unread === array() && !$both_required) {
                continue;
            }
            if (self::meaning($legacy, $old) !== self::meaning($legacy, $new)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a difference seen earlier is certainly over. A copy that is gone proves nothing:
     * Rollback and Finalize remove one of the two, and the next takeover makes a new one from
     * whatever is left. So both must still be the copies that were seen to differ.
     *
     * @param \WC_Order $order    Subscription parent.
     * @param string    $seen_gmt When they differed (MySQL datetime, GMT).
     * @return bool True only when both copies exist, can be read and are the same.
     */
    public static function is_over($order, $seen_gmt) {
        $state = TakeoverState::get();
        $seen = strtotime($seen_gmt . ' UTC');
        if (!in_array($state['status'], array(TakeoverState::CUT_OVER, TakeoverState::FINALIZED), true)
            || $state['cut_over_at'] <= 0 || $seen === false || $seen <= $state['cut_over_at']
        ) {
            return false;
        }
        $names = Keys::order_meta();
        foreach (self::FIELDS as $legacy) {
            $old = self::values($order, $legacy);
            // Many parents have no status and no attempt. Without a billing date the copies prove nothing.
            if ($old === null || $old !== self::values($order, $names[$legacy]) || ($legacy === self::BILLED && $old === array())) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param \WC_Order $order Order.
     * @param string    $key   Meta key.
     * @return list<string>|null The values that are not empty; null when one is unreadable.
     */
    private static function values($order, $key) {
        $rows = OrderCopier::values($order, $key);
        if ($rows === null) {
            return null;
        }
        $values = array();
        foreach ($rows as $row) {
            if ($row !== null && !is_scalar($row)) {
                return null;
            }
            if ((string) $row !== '') {
                $values[] = (string) $row;
            }
        }
        return $values;
    }

    /**
     * No status is read as active (historical orders).
     *
     * @param string       $legacy Legacy meta key.
     * @param list<string> $values Values.
     * @return list<string>
     */
    private static function meaning($legacy, array $values) {
        return $legacy === self::STATUS && $values === array() ? array('active') : $values;
    }

    private function __construct() {}
}
