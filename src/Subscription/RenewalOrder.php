<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderMetaQuery;
use Simplixi\SUPCheckout\Payment\ProviderResult;
use Simplixi\SUPCheckout\Payment\StatusVerifier;
use Simplixi\SUPCheckout\Subscription\Cron\CycleHistory;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * The WooCommerce order of one automatic renewal, created before the charge is sent so that
 * the charge has its own provider order ID and reference (A1-01).
 *
 * It is stored as on-hold without a status change: WooCommerce then sends no email and
 * reduces no stock for a payment that has not happened. payment_complete() does both later.
 * The customer can never pay, cancel or re-order it before it is paid, because the saved card
 * is charged for the same cycle.
 */
final class RenewalOrder {
    /** created_via of these orders. */
    public const CREATED_VIA = 'supcheckout_renewal';
    private const STATUS = 'on-hold';
    /** Capabilities WooCommerce checks with an order ID. */
    private const CUSTOMER_ACTIONS = array('cancel_order', 'pay_for_order', 'order_again');
    private const LINE_TYPES = array('line_item', 'shipping', 'fee', 'tax');
    /** Statuses in which an order that was never sent may be removed. */
    private const UNSENT_STATUSES = array('on-hold', 'pending');

    /** @return void */
    public static function register() {
        add_filter('woocommerce_order_needs_payment', array(self::class, 'needs_payment'), 10, 2);
        add_filter('woocommerce_valid_order_statuses_for_cancel', array(self::class, 'cancel_statuses'), 10, 2);
        // After WooCommerce, which gives the customer these capabilities at 10.
        add_filter('user_has_cap', array(self::class, 'customer_capabilities'), 20, 3);
        add_filter('woocommerce_analytics_is_test_order', array(self::class, 'is_no_sale'), 10, 2);
        add_action('woocommerce_order_status_on-hold_to_processing', array(self::class, 'send_new_order_email'), 20, 2);
        add_action('woocommerce_order_status_on-hold_to_completed', array(self::class, 'send_new_order_email'), 20, 2);
        // While charges are blocked the reports stay as they are.
        if (AutoDeductResultVerifier::can_verify_success()) {
            add_filter('woocommerce_reports_get_order_report_query', array(self::class, 'leave_out_of_reports'));
        }
    }

    /**
     * WooCommerce tells the store about a new order when it becomes on-hold. A renewal order
     * starts that way without an email, so the store is told when it is paid. WooCommerce
     * itself sends this email only once per order, and never from on-hold.
     *
     * @param mixed $order_id Order ID.
     * @param mixed $order    Order.
     * @return void
     */
    public static function send_new_order_email($order_id, $order = null) {
        if (!self::is_renewal($order)) {
            return;
        }
        try {
            $emails = WC()->mailer()->get_emails();
            $email = isset($emails['WC_Email_New_Order']) ? $emails['WC_Email_New_Order'] : null;
            if ($email instanceof \WC_Email_New_Order) {
                $email->trigger($order_id, $order);
            }
        } catch (\Throwable $e) {
            // The payment is being saved: an email must not stop it.
            wc_get_logger()->warning('The New order email of a renewal could not be sent.', array('source' => 'upayments-cron', 'order_id' => $order->get_id()));
        }
    }

    /**
     * WooCommerce > Reports counts on-hold orders as sales and has no filter for one order,
     * only for its whole query, which reads the posts or, since WooCommerce 11.1, the order
     * tables. A query of any other form is left as it is.
     *
     * @param mixed $query SQL clauses by name.
     * @return mixed
     */
    public static function leave_out_of_reports($query) {
        if (!is_array($query) || !isset($query['from'], $query['where']) || !is_string($query['where'])
            || !is_string($query['from']) || preg_match('/ AS (posts|orders)\s*\z/', $query['from'], $alias) !== 1
        ) {
            return $query;
        }
        global $wpdb;
        $waiting = $alias[1] === 'posts'
            ? $wpdb->prepare(
                " AND NOT (posts.post_status = 'wc-on-hold' AND EXISTS (SELECT 1 FROM %i AS renewal WHERE renewal.post_id = posts.ID AND renewal.meta_key = '_created_via' AND renewal.meta_value = %s))",
                $wpdb->prefix . 'postmeta',
                self::CREATED_VIA
            )
            : $wpdb->prepare(
                " AND NOT (orders.status = 'wc-on-hold' AND EXISTS (SELECT 1 FROM %i AS renewal WHERE renewal.order_id = orders.id AND renewal.created_via = %s))",
                $wpdb->prefix . 'wc_order_operational_data',
                self::CREATED_VIA
            );
        // In place: WooCommerce joins the clauses in their order.
        $query['where'] .= $waiting;
        return $query;
    }

    /**
     * No payment link for a renewal order, whatever its status: paying it would charge the
     * same cycle twice.
     *
     * @param mixed $needs_payment WooCommerce's answer.
     * @param mixed $order         Order.
     * @return mixed
     */
    public static function needs_payment($needs_payment, $order) {
        return self::is_renewal($order) ? false : $needs_payment;
    }

    /**
     * No Cancel button and no cancel link: the charge may be on its way.
     *
     * @param mixed $statuses Statuses in which the customer may cancel.
     * @param mixed $order    Order; WooCommerce passes it wherever it asks for one order.
     * @return mixed
     */
    public static function cancel_statuses($statuses, $order = null) {
        return self::is_renewal($order) ? array() : $statuses;
    }

    /**
     * WooCommerce asks for a capability before it cancels, shows the payment page of, or
     * re-orders one order. Re-ordering a paid renewal stays as WooCommerce decides.
     *
     * @param mixed $all_caps The user's capabilities.
     * @param mixed $caps     Required primitive capabilities.
     * @param mixed $args     Capability asked for, user ID, order ID.
     * @return mixed
     */
    public static function customer_capabilities($all_caps, $caps, $args) {
        if (!is_array($all_caps) || !is_array($args) || !isset($args[0], $args[2])
            || !in_array($args[0], self::CUSTOMER_ACTIONS, true) || !is_scalar($args[2])
        ) {
            return $all_caps;
        }
        $order = wc_get_order((int) $args[2]);
        if (!self::is_renewal($order) || ($args[0] === 'order_again' && $order->is_paid())) {
            return $all_caps;
        }
        return array_diff_key($all_caps, array($args[0] => true));
    }

    /**
     * Keeps a renewal order out of the WooCommerce Analytics figures until it is paid:
     * on-hold counts as a sale there. WooCommerce asks again when the order is paid. From
     * then on WooCommerce decides, also when the order is refunded or cancelled later.
     *
     * @param mixed $is_test_order WooCommerce's answer.
     * @param mixed $order         Order.
     * @return mixed
     */
    public static function is_no_sale($is_test_order, $order = null) {
        return self::is_renewal($order) && $order->get_date_paid() === null ? true : $is_test_order;
    }

    /**
     * @param mixed $order Order.
     * @return bool
     * @phpstan-assert-if-true =\WC_Order $order
     */
    public static function is_renewal($order) {
        return $order instanceof \WC_Order && $order->get_created_via() === self::CREATED_VIA;
    }

    /**
     * @param mixed $order Order.
     * @return bool A renewal order whose charge has no final result yet.
     */
    public static function is_waiting($order) {
        return self::is_renewal($order) && $order->has_status(self::STATUS);
    }

    /**
     * @param mixed $order Order.
     * @return bool A renewal order that was closed without a payment.
     */
    public static function is_closed($order) {
        return self::is_renewal($order) && $order->has_status(array('failed', 'cancelled'));
    }

    /**
     * @param mixed $order Order.
     * @return bool A renewal order that WooCommerce still lets a payment complete.
     */
    public static function can_be_paid($order) {
        return self::is_waiting($order) || self::is_closed($order) || (self::is_renewal($order) && $order->has_status('pending'));
    }

    /**
     * Why a capture must not pay this order now. The saved card was charged without the
     * customer, so nobody waits for the result: it has to be final beyond doubt, and the
     * payment must belong to no other order. The order stays as it is; RenewalSettlement asks
     * UPayments again and tells the merchant.
     *
     * Once the cycle has ended nobody asks again. A payment that UPayments reports then is
     * recorded as on any other order, so that it is not lost.
     *
     * @param mixed                $order  Order, read under its lock.
     * @param array<string, mixed> $result A bound StatusVerifier result.
     * @return string|null Reason code. Null for every order that waits for no settlement.
     */
    public static function capture_refusal($order, array $result) {
        if ($result['classification'] !== ProviderResult::CAPTURED || !self::is_renewal($order) || !self::has_open_cycle($order)) {
            return null;
        }
        if ($result['terminal'] !== true) {
            return 'renewal_not_final';
        }
        $is_used = self::is_payment_used($result['transaction']['payment_id'], $order->get_id());
        if ($is_used === null) {
            return 'renewal_not_final';
        }
        return $is_used ? 'renewal_other_payment' : null;
    }

    /**
     * Keeps the track of an answer that UPayments bound to this order, for the next question
     * about it: when the answer to the charge was lost, only the order's cursors have the track,
     * and they end with its checks. In a save of its own, read back, because the caller records
     * a final payment only on an order that can be saved. A track that is already recorded stays.
     *
     * @param \WC_Order $order    Renewal order, read under its lock.
     * @param string    $track_id Track.
     * @return bool Whether the saved order has a track now. WooCommerce reports no failed save.
     */
    public static function keep_track($order, $track_id) {
        if ((string) Keys::read_order_meta($order, 'UPayments_TrackID') !== '') {
            return true;
        }
        try {
            Keys::update_order_meta($order, 'UPayments_TrackID', $track_id);
            $order->save();
            $saved = wc_get_order($order->get_id());
        } catch (\Throwable $e) {
            return false;
        }
        return $saved instanceof \WC_Order && (string) Keys::read_order_meta($saved, 'UPayments_TrackID') !== '';
    }

    /**
     * @param \WC_Order $order Renewal order.
     * @return bool True while the charge of this order can still be settled.
     */
    private static function has_open_cycle($order) {
        if (!self::can_be_paid($order)) {
            return false;
        }
        foreach (CycleHistory::of((int) Keys::read_order_meta($order, 'UPayments_ParentOrderID'))->open as $claim) {
            if ((int) $claim['renewal_order_id'] === $order->get_id()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $payment_id UPayments payment ID.
     * @param int    $order_id   The renewal order it should belong to.
     * @return bool|null True when another order has it. Null when the search gave no answer.
     */
    public static function is_payment_used($payment_id, $order_id) {
        $ids = wc_get_orders(array(
            'limit' => 2,
            'return' => 'ids',
            'type' => 'shop_order',
            'payment_method' => Keys::payment_method_query(),
            'transaction_id' => $payment_id,
        ));
        return is_array($ids) ? array_diff(array_map('intval', $ids), array($order_id)) !== array() : null;
    }

    /** @return string A new provider order ID, unique to one charge. */
    public static function new_provider_order_id() {
        return md5(wp_generate_uuid4());
    }

    /**
     * @param \WC_Order $parent            Subscription parent.
     * @param string    $provider_order_id From new_provider_order_id(), already on the claim.
     * @param string    $amount            Amount of the claim snapshot.
     * @param string    $currency          Currency of the claim snapshot.
     * @return int The saved order's ID, or 0.
     */
    public static function create($parent, $provider_order_id, $amount, $currency) {
        $order = new \WC_Order();
        // The status is part of a new order here, not a change of one (see the class comment).
        $order->set_object_read(false);
        $order->set_status(self::STATUS);
        $order->set_object_read(true);
        $order->set_created_via(self::CREATED_VIA);
        $order->set_customer_id($parent->get_customer_id());
        $order->set_address($parent->get_address('billing'), 'billing');
        $order->set_address($parent->get_address('shipping'), 'shipping');
        $order->set_currency($parent->get_currency());
        $order->set_prices_include_tax($parent->get_prices_include_tax());
        $order->set_payment_method(Keys::gateway_id());
        $order->set_payment_method_title('UPayments Auto Deduction');
        // Not the coupon lines: they would count as another use of the coupon. The line totals
        // already carry the discount.
        foreach ($parent->get_items(self::LINE_TYPES) as $item) {
            $copy = clone $item;
            $copy->set_id(0);
            // WooCommerce's record of the parent's own stock; kept, this order would reduce none.
            $copy->delete_meta_data('_reduced_stock');
            $copy->delete_meta_data('_restock_refunded_items');
            $order->add_item($copy);
        }
        $order->set_discount_total($parent->get_discount_total());
        $order->set_discount_tax($parent->get_discount_tax());
        $order->set_shipping_total($parent->get_shipping_total());
        $order->set_shipping_tax($parent->get_shipping_tax());
        $order->set_cart_tax(wc_format_decimal($parent->get_cart_tax()));
        $order->set_total($amount);
        Keys::update_order_meta($order, 'UPayments_order_id', $provider_order_id);
        Keys::update_order_meta($order, 'UPayments_ParentOrderID', (int) $parent->get_id());
        Keys::update_order_meta($order, 'UPayments_AutoDeduction', 'yes');
        $order->update_meta_data(
            StatusVerifier::CHARGE_AMOUNT_META,
            StatusVerifier::charge_amount_snapshot($provider_order_id, $amount, $currency)
        );
        return (int) $order->save();
    }

    /**
     * Whether the stored order is exactly the one the charge will be sent for. save() reports
     * no failure: when another plugin fails on it, WooCommerce keeps the order without its
     * lines. Another plugin can also change an order while it is saved.
     *
     * @param int       $order_id          Renewal order ID.
     * @param \WC_Order $parent            Subscription parent.
     * @param string    $provider_order_id Its provider order ID.
     * @param string    $amount            Amount of the claim snapshot.
     * @param string    $currency          Currency of the claim snapshot.
     * @return bool
     */
    public static function is_ready($order_id, $parent, $provider_order_id, $amount, $currency) {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        return $order instanceof \WC_Order
            && self::is_unsent($order, (int) $parent->get_id(), $provider_order_id)
            && $order->has_status(self::STATUS)
            && !$order->needs_payment()
            && Keys::is_our_gateway((string) $order->get_payment_method())
            && $order->get_currency() === $parent->get_currency()
            && CycleEconomics::amounts_equal((string) $order->get_total(), $amount)
            && $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META) === StatusVerifier::charge_amount_snapshot($provider_order_id, $amount, $currency)
            && self::content($order) === self::content(wc_get_order($parent->get_id()));
    }

    /**
     * Everything the customer pays for in an order, and who pays, in a form that two stored
     * orders with the same content share.
     *
     * @param mixed $order Order.
     * @return array<string, mixed>|null Null for no order.
     */
    private static function content($order) {
        if (!$order instanceof \WC_Order) {
            return null;
        }
        $lines = array();
        // Coupon lines stay out of the renewal on purpose (see create()).
        foreach (self::LINE_TYPES as $type) {
            $lines[$type] = array();
            foreach ($order->get_items($type) as $item) {
                $lines[$type][] = self::comparable(array_diff_key($item->get_data(), array('id' => 0, 'order_id' => 0, 'meta_data' => 0)));
            }
            sort($lines[$type]);
        }
        return array(
            'lines' => $lines,
            'totals' => self::comparable(array(
                $order->get_total(),
                $order->get_discount_total(),
                $order->get_discount_tax(),
                $order->get_shipping_total(),
                $order->get_shipping_tax(),
                $order->get_cart_tax(),
                (int) $order->get_prices_include_tax(),
            )),
            'currency' => $order->get_currency(),
            'customer' => self::comparable(array($order->get_customer_id(), $order->get_address('billing'), $order->get_address('shipping'))),
        );
    }

    /**
     * @param array<mixed> $values Values.
     * @return string The same text for the same values: "5.000" is 5, and keys are in order.
     */
    private static function comparable(array $values) {
        array_walk_recursive($values, static function (&$value) {
            $value = is_scalar($value) || $value === null ? (string) $value : (string) wp_json_encode($value);
            if (preg_match('/^-?[0-9]+\.[0-9]*\z/', $value) === 1) {
                $value = rtrim(rtrim($value, '0'), '.');
            }
            // No amount at all is stored as an empty text by some setters.
            $value = $value === '' || $value === '-0' ? '0' : $value;
        });
        ksort($values);
        return (string) wp_json_encode($values);
    }

    /**
     * Permanently removes the renewal order of an attempt that was never sent. Call it only
     * while the claim is still `claimed`.
     *
     * @param int      $parent_id         Subscription parent ID.
     * @param string   $provider_order_id Provider order ID on the claim.
     * @param int|null $order_id          Renewal order ID, when known.
     * @return bool True when no such order is left; false when one is and must stay.
     */
    public static function discard_unsent($parent_id, $provider_order_id, $order_id) {
        try {
            // The process may have ended before the claim got the order's ID.
            $ids = $order_id !== null ? array($order_id) : self::ids_of($provider_order_id);
            foreach ($ids as $id) {
                $order = wc_get_order($id);
                if (!$order instanceof \WC_Order) {
                    continue;
                }
                if (!self::is_unsent($order, $parent_id, $provider_order_id)) {
                    return false;
                }
                $order->delete(true);
                if (wc_get_order($id) instanceof \WC_Order) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param \WC_Order $order             Order.
     * @param int       $parent_id         Subscription parent ID.
     * @param string    $provider_order_id Provider order ID.
     * @return bool This attempt's own renewal order, with no sign of a payment.
     */
    private static function is_unsent($order, $parent_id, $provider_order_id) {
        return $order->get_created_via() === self::CREATED_VIA
            && Keys::read_order_meta($order, 'UPayments_order_id') === $provider_order_id
            && (int) Keys::read_order_meta($order, 'UPayments_ParentOrderID') === $parent_id
            && Keys::read_order_meta($order, 'UPayments_AutoDeduction') === 'yes'
            && $order->has_status(self::UNSENT_STATUSES)
            && (string) $order->get_transaction_id() === '';
    }

    /**
     * @param string $provider_order_id Provider order ID.
     * @return list<int>
     * @throws \UnexpectedValueException When WooCommerce answers with no list.
     */
    private static function ids_of($provider_order_id) {
        $same_attempt = array(Keys::meta_clause_any(array('key' => 'UPayments_order_id', 'value' => $provider_order_id)));
        // Whatever its payment method is now: an order that was changed must be found, not missed.
        $ids = wc_get_orders(array(
            'limit' => 5,
            'return' => 'ids',
            'type' => 'shop_order',
            'meta_query' => OrderMetaQuery::hpos($same_attempt),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($same_attempt),
        ));
        if (!is_array($ids)) {
            throw new \UnexpectedValueException('order_search_failed');
        }
        return array_values(array_map('intval', $ids));
    }

    private function __construct() {}
}
