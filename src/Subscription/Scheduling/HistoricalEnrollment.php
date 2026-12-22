<?php

namespace Simplixi\SUPCheckout\Subscription\Scheduling;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\AutoDeductResultVerifier;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * Bounded historical subscription enrollment (migration / repair / recovery).
 *
 * Steady-state new subscriptions schedule via LifecycleScheduler. This class
 * discovers existing parents on older installs. Each feeder tick loads at
 * most BATCH_SIZE order objects and advances a persistent cursor.
 *
 * A3-04: the database selects the subscription parents (paid, our
 * payment_method, a real plan, not a renewal) and the cursor is the last order
 * ID read, so the cost follows the number of subscriptions and not the number
 * of orders, and a deleted order cannot shift the next page. After a complete
 * pass the cursor returns to 0, so an order that qualifies later is found by
 * the next pass. A second visit is harmless because ensure_cycle_action is
 * duplicate-safe. Versions before A3-04 stored an offset under the same name;
 * read as an ID it only shortens or repeats one pass. Never POSTs.
 */
final class HistoricalEnrollment
{
    public const OPTION_CURSOR = 'upay_subscription_enrollment_cursor';
    public const BATCH_SIZE   = 50;

    /**
     * One bounded enrollment batch. Resume-safe and duplicate-safe.
     *
     * @return array{scanned:int,scheduled:int,skipped:int,complete:bool,cursor:int}
     */
    public static function run_batch(): array
    {
        $stats = array(
            'scanned'   => 0,
            'scheduled' => 0,
            'skipped'   => 0,
            'complete'  => false,
            'cursor'    => (int) Keys::get_option(self::OPTION_CURSOR, 0),
        );

        if (!ActionSchedulerBridge::is_ready()) {
            return $stats;
        }

        $ids = self::candidate_ids_after(max(0, $stats['cursor']));
        if ($ids === null) {
            // The search failed: nothing is known, so the cursor stays where it is.
            return $stats;
        }

        $orders = $ids === array() ? array() : wc_get_orders(array(
            'post__in' => $ids,
            'type'     => 'shop_order',
            'status'   => self::paid_statuses(),
            'payment_method' => Keys::payment_method_query(),
            'limit'    => self::BATCH_SIZE,
            'orderby'  => 'ID',
            'order'    => 'ASC',
            'return'   => 'objects',
        ));
        $complete = count($ids) < self::BATCH_SIZE;

        $stats = self::enroll_slice(is_array($orders) ? $orders : array(), $complete);
        $stats['cursor'] = $complete ? 0 : (int) max($ids);
        Keys::update_copied_option(self::OPTION_CURSOR, $stats['cursor'], false);

        return $stats;
    }

    /**
     * The next subscription parents by order ID, in the store WooCommerce reads.
     *
     * The search starts from the plan meta rows, which have an index on the key, because in
     * most stores few orders have one.
     *
     * @param int $after_id Exclusive lower bound.
     * @return list<int>|null At most BATCH_SIZE IDs, ascending; null when the search failed.
     */
    private static function candidate_ids_after(int $after_id): ?array
    {
        global $wpdb;
        $plan_keys = Keys::meta_names('_upay_subscription_plan');
        $renewal_keys = Keys::meta_names('UPayments_AutoDeduction');
        $gateways = (array) Keys::payment_method_query();
        $statuses = array_map(static function ($status) {
            return 'wc-' . $status;
        }, array_values(self::paid_statuses()));
        $lists = array();
        foreach (array($plan_keys, $statuses, $gateways, $renewal_keys) as $values) {
            $lists[] = implode(', ', array_fill(0, max(1, count($values)), '%s'));
        }
        list($plan_list, $status_list, $gateway_list, $renewal_list) = $lists;

        if (Environment::hpos_enabled()) {
            $sql = 'SELECT DISTINCT m.order_id FROM %i m INNER JOIN %i o ON o.id = m.order_id'
                . ' WHERE m.meta_key IN (' . $plan_list . ") AND m.meta_value NOT IN ('', 'one_time') AND m.order_id > %d"
                . ' AND o.type = %s AND o.status IN (' . $status_list . ') AND o.payment_method IN (' . $gateway_list . ')'
                . ' AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.order_id = o.id AND r.meta_key IN (' . $renewal_list . ") AND r.meta_value = 'yes')"
                . ' ORDER BY m.order_id ASC LIMIT %d';
            $meta_table = $wpdb->prefix . 'wc_orders_meta';
            $tables = array($meta_table, $wpdb->prefix . 'wc_orders');
        } else {
            // Legacy storage: payment_method is the order post's _payment_method meta.
            $sql = 'SELECT DISTINCT m.post_id FROM %i m INNER JOIN %i o ON o.ID = m.post_id'
                . ' WHERE m.meta_key IN (' . $plan_list . ") AND m.meta_value NOT IN ('', 'one_time') AND m.post_id > %d"
                . ' AND o.post_type = %s AND o.post_status IN (' . $status_list . ')'
                . " AND EXISTS (SELECT 1 FROM %i g WHERE g.post_id = o.ID AND g.meta_key = '_payment_method' AND g.meta_value IN (" . $gateway_list . '))'
                . ' AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.post_id = o.ID AND r.meta_key IN (' . $renewal_list . ") AND r.meta_value = 'yes')"
                . ' ORDER BY m.post_id ASC LIMIT %d';
            $meta_table = $wpdb->postmeta;
            $tables = array($meta_table, $wpdb->posts);
        }
        $args = array_merge(
            $tables,
            $plan_keys,
            array($after_id, 'shop_order'),
            $statuses,
            Environment::hpos_enabled() ? array() : array($meta_table),
            $gateways,
            array($meta_table),
            $renewal_keys,
            array(self::BATCH_SIZE)
        );
        // Placeholders only; every value is bound.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is literal SQL and placeholders only; the cursor must see live rows.
        $ids = $wpdb->get_col($wpdb->prepare($sql, $args));
        if (!is_array($ids) || !empty($wpdb->last_error)) {
            return null;
        }
        return array_values(array_map('intval', $ids));
    }

    /**
     * Enroll a concrete order slice. Used by run_batch() and focused tests.
     *
     * @param array<int,\WC_Order> $orders
     * @return array{scanned:int,scheduled:int,skipped:int,complete:bool,cursor:int}
     */
    public static function enroll_slice(array $orders, bool $complete): array
    {
        $stats = array(
            'scanned'   => 0,
            'scheduled' => 0,
            'skipped'   => 0,
            'complete'  => $complete,
            'cursor'    => (int) Keys::get_option(self::OPTION_CURSOR, 0),
        );

        if (!ActionSchedulerBridge::is_ready()) {
            return $stats;
        }

        foreach ($orders as $order) {
            if (!$order instanceof \WC_Order) {
                continue;
            }
            $stats['scanned']++;

            if (!self::parent_qualifies($order)) {
                $stats['skipped']++;
                continue;
            }
            RenewalCardCapture::settle_overdue($order);
            if (!AutoDeductResultVerifier::can_verify_success()) {
                // Automatic renewal charges are blocked (fix A1-01): no due-parent action is
                // queued; the merchant is told once on the parent.
                LifecycleScheduler::note_auto_renewal_paused($order);
                $stats['skipped']++;
                continue;
            }

            $run_at = self::next_run_at($order);
            if ($run_at === null) {
                $stats['skipped']++;
                continue;
            }

            $parent_id = (int) $order->get_id();
            // Repair feeder schedules attempt 0 only. A pending retry for the
            // same cycle must not be replaced by competing primary work.
            if (ActionSchedulerBridge::has_any_open_cycle_attempt($parent_id, $run_at)) {
                $stats['skipped']++;
                continue;
            }
            if (ActionSchedulerBridge::ensure_cycle_action($parent_id, $run_at, null, 0)) {
                $stats['scheduled']++;
            } else {
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    public static function reset_cursor(): void
    {
        Keys::delete_copied_option(self::OPTION_CURSOR);
    }

    /**
     * @return array<int,string>
     */
    public static function paid_statuses(): array
    {
        return function_exists('wc_get_is_paid_statuses')
            ? wc_get_is_paid_statuses()
            : array('processing', 'completed');
    }

    /**
     * Local subscription-parent qualification. Never provider truth.
     * Includes Woo paid-status check so stale workers are skipped early.
     */
    public static function parent_qualifies(\WC_Order $order): bool
    {
        if ((int) $order->get_id() <= 0) {
            return false;
        }
        if (!$order->has_status(self::paid_statuses())) {
            return false;
        }
        if (Keys::read_order_meta($order, 'UPayments_AutoDeduction') === 'yes') {
            return false;
        }
        if (!Keys::is_our_gateway((string) $order->get_payment_method())) {
            return false;
        }

        $status = Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active';
        if ($status !== 'active') {
            return false;
        }

        $plan = Keys::read_order_meta($order, '_upay_subscription_plan');
        $interval = (int) Keys::read_order_meta($order, '_upay_subscription_interval');
        if ($plan === 'daily') {
            $interval = 1;
        }
        if ((!$plan || $interval < 1) || $plan === 'one_time') {
            return false;
        }

        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();
            if ($product && method_exists($product, 'get_type') && Keys::is_subscription_product_type($product->get_type())) {
                return true;
            }
        }
        return false;
    }

    /**
     * Next legitimate due run timestamp, or null when not schedulable.
     */
    public static function next_run_at(\WC_Order $order): ?int
    {
        $plan = Keys::read_order_meta($order, '_upay_subscription_plan');
        $interval = (int) Keys::read_order_meta($order, '_upay_subscription_interval');
        if ($plan === 'daily') {
            $interval = 1;
        }
        if (!$plan || $interval < 1) {
            return null;
        }

        $start_date = Keys::read_order_meta($order, '_upay_last_billed_at')
            ?: $order->get_date_paid()
            ?: $order->get_date_completed()
            ?: $order->get_date_created();
        if (!$start_date) {
            return null;
        }
        if (is_string($start_date)) {
            $start_date = new \DateTime($start_date);
        } elseif ($start_date instanceof \DateTimeInterface) {
            $start_date = new \DateTime($start_date->format('Y-m-d H:i:s'), $start_date->getTimezone());
        }

        $next = \Simplixi\SUPCheckout\Subscription\Cron\Scheduler::getNextBillingDate($start_date, (string) $plan, $interval);
        if (!$next) {
            return null;
        }
        return $next->getTimestamp();
    }
}
