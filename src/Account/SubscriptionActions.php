<?php

namespace Simplixi\SUPCheckout\Account;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Token\CustomerTokenIdentity;

/**
 * My Account pause / resume / unsubscribe POST handler for manual UPayments
 * subscription orders (was the anonymous 'init' closure in the main file).
 */
final class SubscriptionActions {
    // Bounded wait for the order lock (about one second).
    private const LOCK_ATTEMPTS = 4;
    private const LOCK_WAIT_MICROSECONDS = 300000;

    /** @return void */
    public static function register() {
        add_action('init', array(self::class, 'handle'));
    }

    /** @return void */
    public static function handle() {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])))
            : '';
        if ($method !== 'POST') {
            return;
        }

        // WordPress.org readiness B3: the field the form renders now (Keys) wins; the other
        // name of the pair is still accepted for a form rendered before the switch.
        $action = '';
        foreach (Keys::subscription_action_fields() as $field) {
            if (isset($_POST[$field])) {
                $action = is_string($_POST[$field]) ? sanitize_key(wp_unslash($_POST[$field])) : '';
                break;
            }
        }

        $order_id = isset($_POST['order_id'])
            ? absint(wp_unslash($_POST['order_id']))
            : 0;

        if (empty($action) || empty($order_id)) {
            return;
        }

        $allowed_actions = array('unsubscribe', 'pause', 'resume');
        if (!in_array($action, $allowed_actions, true)) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // Authorization: nonce is CSRF protection, never object authorization.
        if (!is_user_logged_in() || get_current_user_id() !== (int) $order->get_user_id()) {
            wc_add_notice(__('Unauthorized request.', 'supcheckout'), 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('orders'));
            exit;
        }

        // Object contract: this customer action belongs only to manual UPayments
        // subscription orders. Auto-deduction orders remain scheduler-controlled.
        $plan = Keys::read_order_meta($order, '_upay_subscription_plan');
        $interval = (int) Keys::read_order_meta($order, '_upay_subscription_interval');
        $allowed_intervals = array(
            'daily' => array(1),
            'weekly' => array(1, 2, 3),
            'monthly' => array(1, 2),
            'quarterly' => array(1, 2, 3),
            'yearly' => array(1),
        );
        if (!Keys::is_our_gateway((string) $order->get_payment_method())
            || Keys::read_order_meta($order, 'UPayments_AutoDeduction') === 'yes'
            || !is_string($plan)
            || !isset($allowed_intervals[$plan])
            || !in_array($interval, $allowed_intervals[$plan], true)
        ) {
            wc_add_notice(__('Invalid subscription request.', 'supcheckout'), 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('orders'));
            exit;
        }

        $refusal = self::refusal($order, $action);
        if ($refusal !== null) {
            wc_add_notice($refusal, 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('view-order') . $order_id);
            exit;
        }

        // Nonce verification: required for every state-changing action.
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce']))
            : '';

        if ($action === 'unsubscribe') {
            $nonce_action = 'upay_unsubscribe_' . $order_id;
        } else {
            $nonce_action = 'upay_' . $action . '_' . $order_id;
        }

        if (empty($nonce) || !wp_verify_nonce($nonce, $nonce_action)) {
            wc_add_notice(__('Invalid request.', 'supcheckout'), 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('orders'));
            exit;
        }

        $refusal = self::change($order, $order_id, $action);
        if ($refusal !== null) {
            wc_add_notice($refusal, 'error');
            wp_safe_redirect(wc_get_account_endpoint_url('view-order') . $order_id);
            exit;
        }

        // R4: explicit customer-transition scheduling contract (best-effort).
        // Payment safety never depends on queue cancellation succeeding.
        if (class_exists('\Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler')) {
            if ($action === 'resume') {
                \Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler::schedule_resume($order);
            // @phpstan-ignore identical.alwaysTrue (the allowlist already narrowed $action; explicit test kept verbatim)
            } elseif ($action === 'pause' || $action === 'unsubscribe') {
                \Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler::cancel_after_state_change($order);
            }
        }

        wp_safe_redirect(wc_get_account_endpoint_url('view-order') . $order_id);
        exit;
    }

    /**
     * Why the order's current state does not allow the action, or null.
     *
     * @param object $order  Order.
     * @param string $action Allowed action.
     * @return string|null Customer notice.
     */
    private static function refusal($order, $action) {
        // Without a renewal card there is nothing to resume (A1-08); unsubscribe still works.
        if ($action !== 'unsubscribe' && RenewalCardCapture::needs_card($order)) {
            return RenewalCardCapture::customer_text();
        }
        $current_status = Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active';
        $transition_allowed = ($action === 'unsubscribe' && in_array($current_status, array('active', 'paused'), true))
            || ($action === 'pause' && $current_status === 'active')
            || ($action === 'resume' && $current_status === 'paused');
        return $transition_allowed ? null : __('Invalid subscription state transition.', 'supcheckout');
    }

    /**
     * Change the subscription under the order lock, on its latest saved state. The background
     * card check writes the same status: neither may overwrite the other.
     *
     * @param object $order    Order.
     * @param int    $order_id Its ID.
     * @param string $action   Allowed action, already authorized.
     * @return string|null Customer notice when nothing was changed.
     */
    private static function change($order, $order_id, $action) {
        $lock = OrderLock::acquire($order_id);
        for ($attempt = 1; $lock === null && $attempt < self::LOCK_ATTEMPTS; $attempt++) {
            usleep(self::LOCK_WAIT_MICROSECONDS);
            $lock = OrderLock::acquire($order_id);
        }
        if ($lock === null) {
            return self::busy_text();
        }
        try {
            if (!CustomerTokenIdentity::force_refresh_order_meta($order)) {
                return self::busy_text();
            }
            $refusal = self::refusal($order, $action);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($action === 'unsubscribe') {
                Keys::update_order_meta($order, '_upay_subscription_status', 'cancelled');
                wc_add_notice(__('Your subscription has been cancelled.', 'supcheckout'), 'success');
            } elseif ($action === 'pause') {
                Keys::update_order_meta($order, '_upay_subscription_status', 'paused');
                wc_add_notice(__('Subscription paused.', 'supcheckout'), 'success');
            } elseif ($action === 'resume') {
                Keys::update_order_meta($order, '_upay_subscription_status', 'active');
                wc_add_notice(__('Subscription resumed.', 'supcheckout'), 'success');
            }
            $order->save();
            return null;
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    private static function busy_text() {
        return __('Your subscription could not be changed just now. Please try again.', 'supcheckout');
    }

    private function __construct() {}
}
