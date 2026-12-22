<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderMetaQuery;
use Simplixi\SUPCheckout\Payment\StatusVerifier;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * The WooCommerce order of one automatic renewal, created before the charge is sent so that
 * the charge has its own provider order ID and reference (A1-01).
 *
 * It is stored as on-hold without a status change: WooCommerce then sends no email and
 * reduces no stock for a payment that has not happened. payment_complete() does both later.
 * The customer can never pay it, because the saved card is charged for the same cycle.
 */
final class RenewalOrder {
    /** created_via of these orders. */
    public const CREATED_VIA = 'supcheckout_renewal';
    private const STATUS = 'on-hold';
    /** Statuses in which an order that was never sent may be removed. */
    private const UNSENT_STATUSES = array('on-hold', 'pending');

    /** @return void */
    public static function register() {
        add_filter('woocommerce_order_needs_payment', array(self::class, 'needs_payment'), 10, 2);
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
        return $order instanceof \WC_Order && $order->get_created_via() === self::CREATED_VIA ? false : $needs_payment;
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
        foreach ($parent->get_items(array('line_item', 'shipping', 'fee', 'tax')) as $item) {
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
     * no failure, and another plugin can change an order while it is saved.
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
            && $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META) === StatusVerifier::charge_amount_snapshot($provider_order_id, $amount, $currency);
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
