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
 *
 * A rollback leaves only one of the two copies, and a takeover can write one over the other.
 * Before they do, a difference is recorded on the order itself (RECORD_META, not copied or
 * removed by any takeover step). From then on found() is true for that parent until a person
 * settles it: no later state of the copies proves anything.
 *
 * Finalize records nothing, because it removes no copy that differs: it keeps the one under
 * the old name. A parent that has a value under the new name only loses nothing either; that
 * value stays the one in use.
 */
final class BillingStateDivergence {
    /** JSON: {legacy key: [values under the old name, values under the new name]}, one row per difference. */
    public const RECORD_META = '_supcheckout_billing_copies_differed_v1';

    private const STATUS = '_upay_subscription_status';
    private const BILLED = '_upay_last_billed_at';
    private const FIELDS = array(self::BILLED, '_upay_last_attempt_at', self::STATUS);

    /**
     * @param \WC_Order $order Subscription parent.
     * @return bool True when the copies differ or cannot be read, or differed when a takeover
     *              step dropped one of them.
     */
    public static function found($order) {
        return self::is_recorded($order) || self::differs($order);
    }

    /**
     * @param \WC_Order $order Order.
     * @return bool True when a rollback or a takeover met a difference on this order.
     */
    public static function is_recorded($order) {
        return OrderCopier::values($order, self::RECORD_META) !== array();
    }

    /**
     * Rollback, before it fills or removes anything on this order.
     *
     * @param \WC_Order $order Order, under its lock.
     * @return bool False when there is a difference that could not be saved.
     */
    public static function record($order) {
        $copies = self::copies($order);
        foreach ($copies as $pair) {
            if (in_array(null, $pair, true)) {
                // The rollback refuses a row it cannot read, and keeps both copies.
                return true;
            }
        }
        return !self::differs($order) || self::save($order, $copies);
    }

    /**
     * Where a takeover step is about to drop the copy under the new name, and the old name is
     * the one SUPCheckout itself may have written alone since: only a billing date that is
     * later under the new name is certainly not such a normal change.
     *
     * @param \WC_Order $order Order, under its lock.
     * @return bool False when there is a later date that could not be saved.
     */
    public static function record_later_date($order) {
        $copies = self::copies($order);
        list($old, $new) = $copies[self::BILLED];
        if ($new === array() || $new === $old || ($new !== null && $old !== null && self::latest($new) <= self::latest($old))) {
            return true;
        }
        return self::save($order, $copies);
    }

    /**
     * @param \WC_Order $order Order.
     * @return array<string, array{0:list<string>|null, 1:list<string>|null}> Legacy key => both copies.
     */
    private static function copies($order) {
        $names = Keys::order_meta();
        $copies = array();
        foreach (self::FIELDS as $legacy) {
            $copies[$legacy] = array(self::values($order, $legacy), self::values($order, $names[$legacy]));
        }
        return $copies;
    }

    /**
     * @param list<string> $dates Stored dates.
     * @return int The latest; one that cannot be read counts as later than any date.
     */
    private static function latest(array $dates) {
        $latest = 0;
        foreach ($dates as $date) {
            $time = strtotime($date);
            $latest = max($latest, $time === false ? PHP_INT_MAX : $time);
        }
        return $latest;
    }

    /**
     * Its own save, and read back: the caller removes a copy next.
     *
     * @param \WC_Order $order  Order.
     * @param array<string, array{0:list<string>|null, 1:list<string>|null}> $copies Both copies.
     * @return bool
     */
    private static function save($order, array $copies) {
        $record = (string) wp_json_encode(array_filter($copies, static function ($pair) {
            return $pair[0] !== $pair[1];
        }));
        if (in_array($record, (array) OrderCopier::values($order, self::RECORD_META), true)) {
            return true;
        }
        $order->add_meta_data(self::RECORD_META, $record);
        try {
            $order->save();
            $saved = wc_get_order($order->get_id());
        } catch (\Throwable $e) {
            return false;
        }
        return is_object($saved) && in_array($record, (array) OrderCopier::values($saved, self::RECORD_META), true);
    }

    /**
     * @param \WC_Order $order Subscription parent.
     * @return bool True when the copies differ or cannot be read now.
     */
    private static function differs($order) {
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
     * Whether a difference seen earlier is certainly over. It never is once it was recorded
     * (RECORD_META). A copy that is gone proves nothing either:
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
            || $state['cut_over_at'] <= 0 || $seen === false || $seen <= $state['cut_over_at'] || self::is_recorded($order)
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
