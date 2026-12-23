<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

/**
 * Keeps WooCommerce from cancelling an unpaid order while a UPayments notification waits for
 * an answer that the saved credentials, or no connection, made impossible.
 *
 * A notification is not authenticated: anyone can send one about their own order. So an order
 * is only ever held for a failure that stops new payment requests too (a missing or refused
 * API key or Secret Key, or UPayments out of reach). An HTTP 401 refuses the API key, and a
 * payment request needs the same key. An order gets its provider order ID only from an accepted
 * payment request, so while such a failure lasts nobody can add orders to hold; and the first
 * real answer about a made-up track ends the hold.
 */
final class UnpaidOrderHold {
    // The payment attempt (provider order ID) whose notification got no answer.
    private const UNANSWERED_META = '_supcheckout_notice_unanswered_v1';
    private const NOTED_META = '_supcheckout_hold_noted_v1';

    /** @return void */
    public static function register() {
        add_filter('woocommerce_cancel_unpaid_order', array(self::class, 'filter'), 10, 2);
    }

    /**
     * Without usable credentials no check can be answered. The caller saves this together with
     * the notification, so a process that ends right after that save leaves the hold.
     *
     * @param object $order     Order that keeps the notification.
     * @param string $requested Its current payment attempt.
     * @return void
     */
    public static function mark($order, $requested) {
        $order->update_meta_data(self::UNANSWERED_META, $requested);
    }

    /**
     * Records on the order whether the check of its kept notification was answered.
     *
     * @param object $order  Order whose check gave no bound answer.
     * @param string $reason StatusVerifier or PaymentLifecycle reason.
     * @return void
     */
    public static function record($order, $reason) {
        $requested = PaymentLifecycle::unanswered_attempt($order);
        if ($requested === null) {
            return;
        }
        $stored = (string) $order->get_meta(self::UNANSWERED_META);
        // A 401 is not in REASONS: one track that UPayments always answers with it would stop every sweep.
        if (in_array($reason, array_merge(array('network_error', 'unexpected_http_401'), CredentialRecheck::REASONS), true)) {
            if ($stored !== $requested) {
                $order->update_meta_data(self::UNANSWERED_META, $requested);
                $order->save();
            }
        } elseif ($stored !== '' && !self::says_nothing($reason)) {
            $order->delete_meta_data(self::UNANSWERED_META);
            $order->save();
        }
    }

    /** Neither starts nor ends a hold: nothing was asked, or the answer is about the service. */
    private static function says_nothing($reason) {
        return in_array($reason, array('status_rate_limited', 'callback_rate_limited'), true)
            || preg_match('/^unexpected_http_(408|425|429|5[0-9]{2})\z/', $reason) === 1;
    }

    /**
     * `woocommerce_cancel_unpaid_order`. False only for a pending UPayments order younger than
     * the sweep's 48 hours that has a notification for its current payment attempt, no
     * UPayments answer bound to that attempt, and a last check that went unanswered (record());
     * a bound answer stores the trusted cursor, so an order UPayments reported as pending,
     * declined or cancelled keeps WooCommerce's decision, also while the notification is still
     * on it.
     *
     * @param mixed $cancel WooCommerce's decision so far.
     * @param mixed $order  Order.
     * @return mixed False to keep the order, else $cancel unchanged.
     */
    public static function filter($cancel, $order = null) {
        if (!$cancel) {
            return $cancel;
        }
        try {
            if (!self::is_unanswered($order)) {
                return $cancel;
            }
        } catch (\Throwable $e) {
            return $cancel;
        }
        try {
            self::note_once($order);
        } catch (\Throwable $e) {
            // The order is still held; a note that failed never cancels it.
            return false;
        }
        return false;
    }

    private static function is_unanswered($order) {
        $requested = PaymentLifecycle::unanswered_attempt($order);
        if ($requested === null
            || (string) $order->get_status() !== 'pending'
            || (string) $order->get_meta(self::UNANSWERED_META) !== $requested
        ) {
            return false;
        }
        $created = $order->get_date_created();
        return $created instanceof \DateTimeInterface
            && $created->getTimestamp() > time() - ReconciliationSweep::LOOKBACK_SECONDS;
    }

    private static function note_once($order) {
        if ((string) $order->get_meta(self::NOTED_META) !== '') {
            return;
        }
        $order->update_meta_data(self::NOTED_META, 1);
        $order->save();
        $order->add_order_note(
            __('UPayments sent a notification for this order, but SUPCheckout could not check it with UPayments yet, so the customer may have paid. The order stays pending instead of being cancelled as unpaid, until UPayments answers or for at most 48 hours after the order was created. Check the API key and the Secret Key (HMAC) in the gateway settings, and look up this payment in the UPayments merchant dashboard.', 'supcheckout')
        );
    }

    private function __construct() {}
}
