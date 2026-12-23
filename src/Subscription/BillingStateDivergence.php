<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\BackSync;
use Simplixi\SUPCheckout\Takeover\CopyRemoval;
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
 * A rollback leaves only one of the two copies. It lists every order that has a copy to remove
 * and whose billing values differ in its own progress before it switches (Rollback, TakeoverState::ROLLBACK_DIFFERED), and the clean-up
 * writes the record (RECORD_META, which no takeover step copies or removes) and reads it back
 * before it removes the copy. An order that cannot be saved keeps both copies and stays on the
 * list while the clean-up is open. found() is true for a listed or recorded order until a person
 * settles it: no later state of its copies proves anything.
 *
 * Once the rollback has read an order, SUPCheckout itself may change the old name, so from then
 * on only a billing date that is later under the new name still counts. A new takeover copies
 * the old name over the new one, and also records only such a later date; an older date and
 * another attempt or status are overwritten without a record.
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
        return self::is_recorded($order) || self::differing($order) !== array();
    }

    /**
     * After a rollback SUPCheckout reads only the old names. On an order the rollback could not
     * save, a value may be left under its new name, for example that the customer pays by hand.
     * The clean-up names the order and moves the value once the order can be saved.
     *
     * @param \WC_Order $order Subscription parent.
     * @return bool True while the store is rolled back and the order has such a value.
     */
    public static function has_value_left_behind($order) {
        return TakeoverState::get()['status'] === TakeoverState::ROLLED_BACK && BackSync::is_unfilled($order, Keys::order_meta());
    }

    /**
     * @param \WC_Order $order Order.
     * @return bool True when a rollback or a takeover met a difference on this order.
     */
    public static function is_recorded($order) {
        return OrderCopier::values($order, self::RECORD_META) !== array()
            || in_array((int) $order->get_id(), TakeoverState::rollback_differed(), true);
    }

    /**
     * Adds the record in memory; the caller saves it before it removes a copy.
     *
     * @param \WC_Order $order Order, under its lock.
     * @return bool Whether it changed.
     */
    public static function add_record($order) {
        if (!self::needs_record($order)) {
            return false;
        }
        $order->add_meta_data(self::RECORD_META, self::json(self::copies($order)));
        return true;
    }

    /**
     * A person settled the difference: the value SUPCheckout reads now becomes the only one,
     * and the record goes. In memory; the caller saves it and asks found() again.
     *
     * @param \WC_Order $order Order, under its lock.
     * @return void
     */
    public static function settle($order) {
        $order->delete_meta_data(self::RECORD_META);
        foreach (self::FIELDS as $legacy) {
            $value = Keys::read_order_meta($order, $legacy);
            if (!is_scalar($value) || (string) $value === '') {
                Keys::delete_order_meta($order, $legacy);
                continue;
            }
            Keys::update_order_meta($order, $legacy, $value);
            // After Finalize only the new name is written, and an old copy that differs is left.
            foreach (array($legacy, Keys::order_meta()[$legacy]) as $name) {
                if (OrderCopier::values($order, $name) !== array()) {
                    $order->update_meta_data($name, $value);
                }
            }
        }
    }

    /**
     * What differs or differed, for the person who has to decide.
     *
     * @param \WC_Order $order Order.
     * @return array<string, array{0: string, 1: string}> Old name of the value => as saved by the
     *                                                   official plugin, as saved by SUPCheckout.
     */
    public static function described($order) {
        $pairs = array_intersect_key(self::copies($order), array_flip(self::differing($order)));
        foreach ((array) OrderCopier::values($order, self::RECORD_META) as $row) {
            $recorded = is_string($row) ? json_decode($row, true) : null;
            $pairs = (is_array($recorded) ? array_intersect_key($recorded, array_flip(self::FIELDS)) : array()) + $pairs;
        }
        return array_map(static function ($pair) {
            return array(
                is_array($pair) && isset($pair[0]) ? implode(', ', (array) $pair[0]) : '?',
                is_array($pair) && isset($pair[1]) ? implode(', ', (array) $pair[1]) : '?',
            );
        }, $pairs);
    }

    /**
     * @param \WC_Order $order Order.
     * @return bool False when there is a record already and no other difference.
     */
    public static function needs_record($order) {
        $rows = (array) OrderCopier::values($order, self::RECORD_META);
        $unrecorded = array_filter(self::FIELDS, static function ($legacy) use ($order) {
            $new = OrderCopier::values($order, Keys::order_meta()[$legacy]);
            return $new !== array() && $new !== OrderCopier::values($order, $legacy);
        });
        return $rows === array() || ($unrecorded !== array() && !in_array(self::json(self::copies($order)), $rows, true));
    }

    /**
     * @param \WC_Order $order Order.
     * @return bool True when the billing date under the new name is later than the one under the
     *              old name, or one of them cannot be read.
     */
    public static function has_later_date($order) {
        $old = self::values($order, self::BILLED);
        $new = self::values($order, Keys::order_meta()[self::BILLED]);
        if ($new === array() || ($new === $old && $new !== null)) {
            return false;
        }
        return $new === null || $old === null || self::latest($new) > self::latest($old);
    }

    /**
     * A takeover, before it writes the old billing date over a later one. Its own save, read
     * back also after an exception: the caller drops the later date next.
     *
     * @param \WC_Order $order Order, under its lock.
     * @return array{ok:bool, exception?:string} Not ok when there is a later date that is not
     *                                           recorded; exception: the class of what save() threw.
     */
    public static function record_later_date($order) {
        if (!self::has_later_date($order) || !self::add_record($order)) {
            return array('ok' => true);
        }
        $record = self::json(self::copies($order));
        $exception = CopyRemoval::save($order);
        $saved = wc_get_order($order->get_id());
        if (is_object($saved) && in_array($record, (array) OrderCopier::values($saved, self::RECORD_META), true)) {
            return array('ok' => true); // What is stored decides.
        }
        return array('ok' => false) + ($exception === null ? array() : array('exception' => $exception));
    }

    /**
     * @param array<string, array{0:list<string>|null, 1:list<string>|null}> $copies Both copies.
     * @return string The ones that differ; null stands for a value that cannot be read.
     */
    private static function json(array $copies) {
        return (string) wp_json_encode(array_filter($copies, static function ($pair) {
            return $pair[0] === null || $pair[0] !== $pair[1];
        }));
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
     * @param \WC_Order $order Subscription parent.
     * @return list<string> Old names of the values that differ or cannot be read now.
     */
    public static function differing($order) {
        $status = TakeoverState::get()['status'];
        if ($status === TakeoverState::IDLE) {
            // Nothing was ever copied.
            return array();
        }
        // While cut over both names must hold the same value. In every other state one of
        // them may be missing: not copied yet, or already removed by Finalize.
        $both_required = $status === TakeoverState::CUT_OVER || $status === TakeoverState::INVALID;
        $differing = array();
        foreach (self::copies($order) as $legacy => list($old, $new)) {
            if ($old === null || $new === null) {
                $differing[] = $legacy;
                continue;
            }
            $unread = TakeoverState::is_cut_over() ? $old : $new;
            if ($unread === array() && !$both_required) {
                continue;
            }
            if (self::meaning($legacy, $old) !== self::meaning($legacy, $new)) {
                $differing[] = $legacy;
            }
        }
        return $differing;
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
