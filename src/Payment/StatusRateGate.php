<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * Small database-atomic rate gate for authenticated payment-status queries.
 *
 * The provider's dedicated endpoint documents 30 requests/minute. We use 30
 * one-minute slots per credential/mode scope. Each slot is claimed with an
 * INSERT IGNORE against the unique option_name index, so concurrent workers cannot
 * acquire the same slot (WordPress add_option() is check-then-upsert, not a lock).
 * Old slot options are removed when the minute bucket advances.
 *
 * Callback-triggered lookups (browser return, webhook) are reachable by any
 * visitor who knows an order's routing identifiers, so they may use only the
 * first CALLBACK_SLOTS_PER_MINUTE slots. The remainder stays reserved for
 * bounded reconciliation, which recovers callbacks refused here.
 *
 * Reconciliation (scheduled re-checks and the hourly sweep) may use only the last
 * RECONCILE_SLOTS_PER_MINUTE slots, so a burst of declines waiting for a re-check never
 * keeps a real callback from its lookup. A re-check refused here is scheduled again.
 *
 * A notification with a valid UPayments signature (WebhookSignature) may also use half of the
 * slots that unsigned callbacks cannot, after the ones it shares with them, so made-up
 * callbacks alone never keep a real one from its lookup. The last slots stay with the re-checks.
 */
final class StatusRateGate {
    private const LIMIT_PER_MINUTE = 30;
    private const CALLBACK_SLOTS_PER_MINUTE = 24;
    private const SIGNED_SLOTS_PER_MINUTE = 27;
    private const RECONCILE_SLOTS_PER_MINUTE = 18;
    /** Source of a callback whose UPayments signature is valid. */
    public const SIGNED_WEBHOOK = 'signed_webhook';
    private const PREFIX = 'simplixpay_upay_status_v1_';

    /**
     * @param mixed $gateway Defensive active-gateway boundary value.
     * @param string $source 'reconcile' for a re-check or sweep, SIGNED_WEBHOOK for a notification with
     *                       a valid signature; any other source is an unsigned callback.
     * @return bool True when one provider-query slot was acquired.
     */
    public static function acquire($gateway, $source = 'reconcile') {
        if (!is_object($gateway)
            || !isset($gateway->apiKey)
            || !is_string($gateway->apiKey)
            || $gateway->apiKey === ''
            || !method_exists($gateway, 'getMode')
        ) {
            return false;
        }

        $mode = $gateway->getMode() ? 'test' : 'live';
        // This class is reachable only after the WordPress hook API is live.
        // Call the canonical WP salt function directly; an empty result still
        // fails closed and never creates a credential-derived option name.
        $salt = (string) wp_salt('auth');
        if ($salt === '') {
            return false;
        }

        $scope = substr(hash_hmac('sha256', $mode . '|' . $gateway->apiKey, $salt), 0, 16);
        $bucket = gmdate('YmdHi');
        // Each source starts at its own reserved end; the slots in the middle are shared.
        $slots = $source === 'reconcile'
            ? range(self::LIMIT_PER_MINUTE - 1, self::LIMIT_PER_MINUTE - self::RECONCILE_SLOTS_PER_MINUTE)
            : range(0, ($source === self::SIGNED_WEBHOOK ? self::SIGNED_SLOTS_PER_MINUTE : self::CALLBACK_SLOTS_PER_MINUTE) - 1);

        // One slot under every gate prefix (Keys::ephemeral_names(): only the legacy
        // prefix until the takeover starts copying, both during the switch window, only
        // the new one after Finalize), so workers on either side of cutover share one
        // provider budget. A slot claimed under the first prefix is never returned:
        // over-counting only slows status queries, it never exceeds the provider limit.
        foreach (Keys::ephemeral_names(self::PREFIX) as $prefix) {
            if (!self::acquire_slot($prefix, $scope, $bucket, $slots)) {
                return false;
            }
        }

        return true;
    }

    private static function acquire_slot($prefix, $scope, $bucket, array $slots) {
        $marker_name = $prefix . $scope . '_bucket';
        $previous_bucket = get_option($marker_name, '');

        if (is_string($previous_bucket) && $previous_bucket !== '' && $previous_bucket !== $bucket) {
            self::delete_bucket($prefix, $scope, $previous_bucket);
        }

        if ($previous_bucket !== $bucket) {
            // A stale/absent marker is observability state only. The slots below
            // remain the authoritative concurrency gate even if this update loses
            // a race against another worker.
            update_option($marker_name, $bucket, false);
        }

        foreach ($slots as $slot) {
            $option_name = self::slot_name($prefix, $scope, $bucket, $slot);
            if (OrderLock::insert_if_absent($option_name, (string) time())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Exposed for deterministic harness verification only; no runtime caller
     * should derive financial meaning from this number.
     *
     * @return int
     */
    public static function limit_per_minute() {
        return self::LIMIT_PER_MINUTE;
    }

    private static function delete_bucket($prefix, $scope, $bucket) {
        if (!is_string($scope) || !preg_match('/^[a-f0-9]{16}$/', $scope)) {
            return;
        }
        if (!is_string($bucket) || !preg_match('/^[0-9]{12}$/', $bucket)) {
            return;
        }
        // One scoped DELETE instead of a delete_option() round trip per slot; this runs
        // on the shopper's return from UPayments at each minute rollover. The slots
        // are written with raw INSERT IGNORE and never read through get_option().
        global $wpdb;
        if (is_object($wpdb) && isset($wpdb->options) && is_string($wpdb->options) && $wpdb->options !== ''
            && method_exists($wpdb, 'prepare') && method_exists($wpdb, 'query') && method_exists($wpdb, 'esc_like')
        ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped rate-gate slot cleanup is prepared inline; the slots never enter the option cache.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix . $scope . '_' . $bucket . '_') . '%'
            ));
            return;
        }
        for ($slot = 0; $slot < self::LIMIT_PER_MINUTE; $slot++) {
            delete_option(self::slot_name($prefix, $scope, $bucket, $slot));
        }
    }

    private static function slot_name($prefix, $scope, $bucket, $slot) {
        return $prefix . $scope . '_' . $bucket . '_' . (int) $slot;
    }

    private function __construct() {
    }
}
