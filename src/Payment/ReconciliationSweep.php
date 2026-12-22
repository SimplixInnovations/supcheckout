<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * Hourly safety net for payment reconciliation.
 *
 * Per-order checks run on WP-Cron, which only fires on site traffic and can lose or
 * refuse an event. A UPayments webhook is acknowledged once and never resent, so a
 * lost check can leave a paid order unpaid. Each run re-checks a small, recent batch
 * of UPayments orders that still carry a payment cursor but have no check scheduled,
 * through the normal authenticated reconcile_order() path (rate-gated):
 * - pending orders with any cursor, and failed orders with an unverified cursor or a
 *   result UPayments has not flagged as final (a decline can still become a capture
 *   until its payment link expires);
 * - pending orders come first, then failed orders whose callback was never verified, then
 *   declines whose payment link has settled; within each, never-swept ones first. A
 *   swept order waits RECHECK_AFTER_SECONDS, so orders stuck at a non-final result
 *   cannot hold the batch every hour.
 * It also leaves one neutral note on a charged pending order that never got a
 * callback (no provider call), and in a batch of its own looks up accepted Charges whose
 * callback never came (PaymentLifecycle::recover_lost_callback()).
 */
final class ReconciliationSweep {
    public const HOOK = 'supcheckout_reconciliation_sweep';
    private const GROUP = 'supcheckout';
    private const BATCH = 10;
    private const LOOKUP_BATCH = 10;
    // Rows read per query: orders left to their scheduled check take no place in the batch.
    private const SCAN = 50;
    public const LOOKBACK_SECONDS = 172800;
    private const RECHECK_AFTER_SECONDS = 21600;
    private const NO_CALLBACK_AFTER_SECONDS = 1800;
    // Non-autoloaded; read only on admin, WP-Cron and WP-CLI requests.
    private const ENSURED_OPTION = 'supcheckout_sweep_ensured_at';
    private const ENSURE_INTERVAL_SECONDS = 43200;

    /**
     * @return void
     */
    public static function register() {
        add_action(self::HOOK, array(self::class, 'run'));
        add_action('admin_init', array(self::class, 'ensure_scheduled'));
        // Covers stores updated through WP-CLI or an auto-update with no admin visit after.
        // Not woocommerce_init: WooCommerce fires it at init:0, before Action Scheduler
        // initialises at init:1, so its API would refuse to schedule.
        add_action('action_scheduler_init', array(self::class, 'ensure_scheduled_in_background'));
    }

    /**
     * Ensures the recurring action from WP-Cron and WP-CLI requests only, so storefront
     * requests never pay for it. With ALTERNATE_WP_CRON, cron runs inside a visitor
     * request that is not flagged as a cron request, so on those stores only the
     * admin_init path ensures the action.
     *
     * @return void
     */
    public static function ensure_scheduled_in_background() {
        $cron = function_exists('wp_doing_cron') && wp_doing_cron();
        if (!$cron && !(defined('WP_CLI') && WP_CLI)) {
            return;
        }
        self::ensure_scheduled();
    }

    /**
     * Ensuring the recurring action costs an Action Scheduler query, so it is skipped on
     * AJAX (Heartbeat, front-end admin-ajax) and runs at most once per interval.
     *
     * @return void
     */
    public static function ensure_scheduled() {
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return;
        }
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }
        // Before initialisation the Action Scheduler API returns false/0 and flags
        // _doing_it_wrong; no marker is written, so a later request tries again.
        if (class_exists('ActionScheduler') && !\ActionScheduler::is_initialized()) {
            return;
        }
        $now = time();
        $ensured_at = (int) get_option(self::ENSURED_OPTION, 0);
        if ($ensured_at <= $now && $ensured_at > $now - self::ENSURE_INTERVAL_SECONDS) {
            return;
        }
        if (!as_has_scheduled_action(self::HOOK, array(), self::GROUP)
            && (int) as_schedule_recurring_action($now + 300, 3600, self::HOOK, array(), self::GROUP) <= 0
        ) {
            return;
        }
        update_option(self::ENSURED_OPTION, $now, false);
    }

    /**
     * Deactivation cleanup (A3-08): cancels the recurring action (exact hook, arguments and
     * group, never group-wide) and deletes the throttle marker, so a reactivation schedules
     * the sweep on its first admin, WP-Cron or WP-CLI request. Before Action Scheduler
     * initialises only the marker goes; ensure_scheduled() then finds the existing action.
     *
     * @return void
     */
    public static function unschedule() {
        try {
            if (function_exists('as_unschedule_all_actions')
                && !(class_exists('ActionScheduler') && !\ActionScheduler::is_initialized())
            ) {
                as_unschedule_all_actions(self::HOOK, array(), self::GROUP);
            }
        } finally {
            delete_option(self::ENSURED_OPTION);
        }
    }

    /**
     * @return void
     */
    public static function run() {
        // Runs only from Action Scheduler, which ships with WooCommerce.
        foreach (self::candidates() as $order_id) {
            PaymentLifecycle::sweep_order($order_id);
        }
        $now = time();
        $quiet = self::query(
            array('pending'),
            ($now - self::LOOKBACK_SECONDS) . '...' . ($now - self::NO_CALLBACK_AFTER_SECONDS),
            PaymentLifecycle::missing_callback_meta_query(),
            self::BATCH
        );
        foreach ($quiet as $order_id) {
            PaymentLifecycle::note_missing_callback($order_id);
        }
        foreach (self::lookups_due() as $order_id) {
            if (!PaymentLifecycle::recover_lost_callback($order_id)) {
                return;
            }
        }
    }

    /**
     * Orders with a Charge to look up, longest due first. No status, payment method or
     * creation date: WooCommerce may have cancelled the order, another attempt may have paid
     * it, and an old order can be charged today. ChargeLookup removes the key within 48 hours.
     *
     * @return list<int>
     */
    private static function lookups_due() {
        $due = ChargeLookup::due_meta_query(time());
        return self::positive_ids(wc_get_orders(array(
            'limit' => self::LOOKUP_BATCH,
            'return' => 'ids',
            'orderby' => array(key($due) => 'ASC'),
            'meta_query' => OrderMetaQuery::hpos($due),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($due),
        )));
    }

    /**
     * Group by group (PaymentLifecycle::SWEEP_GROUPS): pending orders, then failed orders
     * whose callback was never verified, then declines, so a busy hour of declines never
     * keeps the others from their re-check. Within a group, never-swept orders first, then
     * orders whose last sweep is older than the recheck window; oldest first within each
     * query.
     * An order with a live scheduled check is skipped and keeps its slot.
     *
     * @return list<int>
     */
    private static function candidates() {
        $since = '>' . (time() - self::LOOKBACK_SECONDS);
        $ids = array();
        foreach (PaymentLifecycle::SWEEP_GROUPS as $group => $status) {
            foreach (array(null, time() - self::RECHECK_AFTER_SECONDS) as $checked_before) {
                $meta_query = PaymentLifecycle::sweep_candidate_meta_query($group, $checked_before);
                foreach (self::query(array($status), $since, $meta_query, self::SCAN) as $order_id) {
                    if (in_array($order_id, $ids, true) || PaymentLifecycle::has_live_scheduled_check($order_id)) {
                        continue;
                    }
                    $ids[] = $order_id;
                    if (count($ids) >= self::BATCH) {
                        return $ids;
                    }
                }
            }
        }
        return $ids;
    }

    /**
     * @param list<string> $statuses
     * @param string       $date_created wc_get_orders() date_created expression.
     * @param array        $meta_query
     * @param int          $limit
     * @return list<int>
     */
    private static function query(array $statuses, $date_created, array $meta_query, $limit) {
        return self::positive_ids(wc_get_orders(array(
            'limit' => (int) $limit,
            'return' => 'ids',
            'status' => $statuses,
            'payment_method' => Keys::payment_method_query(),
            'date_created' => $date_created,
            'orderby' => 'date',
            'order' => 'ASC',
            'meta_query' => OrderMetaQuery::hpos($meta_query),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($meta_query),
        )));
    }

    /**
     * @param mixed $order_ids wc_get_orders() result.
     * @return list<int>
     */
    private static function positive_ids($order_ids) {
        if (!is_array($order_ids)) {
            return array();
        }
        $ids = array();
        foreach ($order_ids as $order_id) {
            $order_id = (int) $order_id;
            if ($order_id > 0) {
                $ids[] = $order_id;
            }
        }
        return $ids;
    }

    private function __construct() {}
}
