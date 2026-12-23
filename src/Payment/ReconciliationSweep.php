<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\RenewalOrder;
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
 * callback never came (PaymentLifecycle::recover_lost_callback()). When lookups are left
 * over, a follow-up run five minutes later does only that part, and so on until none are:
 * up to 120 orders an hour, still within the re-checks' share of StatusRateGate.
 * Without an API key and a Secret Key (HMAC) a run asks nothing and marks no order, and the
 * first answer that refuses the credentials ends its requests. One extra run follows a
 * change of the credentials (CredentialRecheck).
 */
final class ReconciliationSweep {
    public const HOOK = 'supcheckout_reconciliation_sweep';
    private const GROUP = 'supcheckout';
    private const BATCH = 10;
    // Orders a run asks UPayments about; each takes one or two requests.
    private const LOOKUP_BATCH = 10;
    // The argument of the follow-up action.
    private const LOOKUPS_ONLY = 'lookups';
    private const FOLLOW_UP_SECONDS = 300;
    // The argument of the run after the credentials changed.
    private const CREDENTIALS_CHANGED = 'credentials';
    private const CREDENTIAL_CHECK_SECONDS = 60;
    // Action Scheduler gives an action 300 seconds. No request starts after REQUESTS_UNTIL
    // (a lookup is two requests of at most 15 seconds each), no upkeep after UPKEEP_UNTIL.
    private const REQUESTS_UNTIL_SECONDS = 200;
    private const UPKEEP_UNTIL_SECONDS = 260;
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
        CredentialRecheck::register();
        UnpaidOrderHold::register();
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
     * Deactivation cleanup (A3-08): cancels the recurring action, its follow-up and the check
     * after a credential change (exact hook, arguments and group, never group-wide) and
     * deletes the throttle marker, so a reactivation schedules the sweep on its first admin, WP-Cron or WP-CLI request. Before Action Scheduler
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
                as_unschedule_all_actions(self::HOOK, array(self::LOOKUPS_ONLY), self::GROUP);
                as_unschedule_all_actions(self::HOOK, array(self::CREDENTIALS_CHANGED), self::GROUP);
            }
        } finally {
            delete_option(self::ENSURED_OPTION);
        }
    }

    /**
     * Runs only from Action Scheduler, which ships with WooCommerce.
     *
     * @param string $only LOOKUPS_ONLY for a follow-up, CREDENTIALS_CHANGED after a change of
     *                     the credentials; nothing for the hourly run.
     * @return void
     */
    public static function run($only = '') {
        $started = time();
        $can_ask = PaymentLifecycle::can_ask();
        if ($only !== self::LOOKUPS_ONLY) {
            $can_ask = $can_ask && self::recheck_orders($started, $only === self::CREDENTIALS_CHANGED);
            self::note_missing_callbacks();
        }
        $left = $can_ask && self::look_up_charges($started + self::REQUESTS_UNTIL_SECONDS);
        if (self::tidy_charges($started + self::UPKEEP_UNTIL_SECONDS) || $left) {
            self::schedule_once(self::LOOKUPS_ONLY, self::FOLLOW_UP_SECONDS);
        }
    }

    /**
     * An order the time limit leaves out is still a candidate in the next hourly run.
     *
     * @return bool False when UPayments refused the credentials.
     */
    private static function recheck_orders($started, $credentials_changed) {
        foreach (self::candidates($credentials_changed) as $order_id) {
            if (time() >= $started + self::REQUESTS_UNTIL_SECONDS) {
                break;
            }
            if (!PaymentLifecycle::sweep_order($order_id)) {
                return false;
            }
        }
        return true;
    }

    private static function note_missing_callbacks() {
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
    }

    /**
     * Only an order UPayments was asked about counts against the batch.
     *
     * @param int $until Unix time after which no lookup starts.
     * @return bool Whether lookups are left that a follow-up can do.
     */
    private static function look_up_charges($until) {
        $order_ids = self::lookups_due();
        $sent = 0;
        foreach (self::first_lookups_first($order_ids) as $order_id) {
            if ($sent >= self::LOOKUP_BATCH || time() >= $until) {
                return true;
            }
            $result = PaymentLifecycle::recover_lost_callback($order_id);
            if ($result === PaymentLifecycle::LOOKUP_LIMITED) {
                return true;
            }
            if ($result === PaymentLifecycle::LOOKUP_DOWN) {
                return false;
            }
            $sent += $result === PaymentLifecycle::LOOKUP_SENT ? 1 : 0;
        }
        return count($order_ids) >= self::SCAN;
    }

    /**
     * Ends expired lookups and writes owed notes, without a request, so a backlog of lookups
     * delays neither (PaymentLifecycle::tidy_lookups()).
     *
     * @param int $until Unix time after which no order is started.
     * @return bool Whether orders may be left.
     */
    private static function tidy_charges($until) {
        $order_ids = self::upkeep_due();
        foreach ($order_ids as $order_id) {
            if (time() >= $until) {
                return true;
            }
            PaymentLifecycle::tidy_lookups($order_id);
        }
        return count($order_ids) >= self::SCAN;
    }

    /** Checks open orders a minute after the credentials changed. */
    public static function schedule_credential_check() {
        self::schedule_once(self::CREDENTIALS_CHANGED, self::CREDENTIAL_CHECK_SECONDS);
    }

    /**
     * One waiting run of each kind at a time. Only the status "pending" counts: as_has_scheduled_action()
     * is also true for a run in progress, which may be this one, or one that has already asked
     * with the old credentials.
     */
    private static function schedule_once($kind, $delay) {
        $args = array($kind);
        if (!function_exists('as_schedule_single_action') || !function_exists('as_get_scheduled_actions')
            || (class_exists('ActionScheduler') && !\ActionScheduler::is_initialized())
        ) {
            return;
        }
        try {
            $waiting = as_get_scheduled_actions(
                array('hook' => self::HOOK, 'args' => $args, 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1),
                'ids'
            );
            if ($waiting === array()) {
                as_schedule_single_action(time() + $delay, self::HOOK, $args, self::GROUP);
            }
        } catch (\Throwable $e) {
            // Action Scheduler could not save it: the next hourly run goes on.
            return;
        }
    }

    /**
     * Orders with a Charge to look up, the most recently due first: under a backlog new
     * orders still get their lookup, and the oldest ones expire. No status, payment method
     * or creation date: WooCommerce may have cancelled the order, another attempt may have
     * paid it, and an old order can be charged today. ChargeLookup removes the key within 48
     * hours.
     *
     * @return list<int>
     */
    private static function lookups_due() {
        $due = ChargeLookup::due_meta_query(time());
        return self::positive_ids(wc_get_orders(array(
            'limit' => self::SCAN,
            'return' => 'ids',
            'orderby' => array(key($due) => 'DESC'),
            'meta_query' => OrderMetaQuery::hpos($due),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($due),
        )));
    }

    /**
     * Orders whose missing-callback note is owed or whose oldest entry has expired, longest
     * due first. The same open scope as lookups_due().
     *
     * @return list<int>
     */
    private static function upkeep_due() {
        $due = ChargeLookup::upkeep_meta_query(time());
        return self::positive_ids(wc_get_orders(array(
            'limit' => self::SCAN,
            'return' => 'ids',
            'orderby' => array(key($due) => 'ASC'),
            'meta_query' => OrderMetaQuery::hpos($due),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($due),
        )));
    }

    /**
     * Orders never asked about come before those UPayments already had no payment for.
     *
     * @param list<int> $order_ids Orders with a lookup due.
     * @return list<int>
     */
    private static function first_lookups_first(array $order_ids) {
        $now = time();
        $first = array_values(array_filter($order_ids, static function ($order_id) use ($now) {
            $order = wc_get_order($order_id);
            return is_object($order) && ChargeLookup::has_first_lookup_due($order, $now);
        }));
        return array_merge($first, array_values(array_diff($order_ids, $first)));
    }

    /**
     * Group by group (PaymentLifecycle::SWEEP_GROUPS): pending orders, then failed orders
     * whose callback was never verified, then declines, so a busy hour of declines never
     * keeps the others from their re-check. Within a group, never-swept orders first, then
     * orders whose last sweep is older than the recheck window; oldest first within each
     * query.
     * An order with a live scheduled check is skipped and keeps its slot.
     * After a change of the credentials, every order whose callback was never verified comes
     * first, however recently it was swept: that sweep may have had no working credentials.
     * Automatic renewal orders come next. They wait on-hold and RenewalSettlement asks about
     * them, but its checks may all have been used up without working credentials.
     *
     * @param bool $credentials_changed Whether the credentials have just changed.
     * @return list<int>
     */
    private static function candidates($credentials_changed) {
        $now = time();
        $since = '>' . ($now - self::LOOKBACK_SECONDS);
        $ids = array();
        $passes = $credentials_changed ? array(
            array('failed_unverified', array('pending', 'failed'), $now, null),
            array('failed_unverified', array('on-hold'), $now, RenewalOrder::CREATED_VIA),
        ) : array();
        foreach (PaymentLifecycle::SWEEP_GROUPS as $group => $status) {
            $passes[] = array($group, array($status), $now - self::RECHECK_AFTER_SECONDS, null);
        }
        foreach ($passes as list($group, $statuses, $swept_before, $created_via)) {
            foreach (array(null, $swept_before) as $checked_before) {
                $meta_query = PaymentLifecycle::sweep_candidate_meta_query($group, $checked_before);
                foreach (self::query($statuses, $since, $meta_query, self::SCAN, $created_via) as $order_id) {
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
     * @param string|null  $created_via  Only orders created this way; null for every order.
     * @return list<int>
     */
    private static function query(array $statuses, $date_created, array $meta_query, $limit, $created_via = null) {
        return self::positive_ids(wc_get_orders(array(
            'limit' => (int) $limit,
            'return' => 'ids',
            'status' => $statuses,
            // WooCommerce leaves a null out of the query.
            'created_via' => $created_via,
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
