<?php
/**
 * The renewal order on real WooCommerce: what creating it on-hold before the charge does to
 * emails, stock, coupons and other plugins, what the customer can do with it, and what happens
 * when the charge is confirmed later. No provider request is made.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Subscription\RenewalOrder;
use Simplixi\SUPCheckout\Takeover\Keys;

if (!class_exists(\Simplixi\SUPCheckout\Subscription\LegacyProductType::class)) {
    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
}
// Scheduler::init() registers this in production.
RenewalOrder::register();

$seen = array('emails' => array(), 'hooks' => array());
add_filter('woocommerce_email_enabled_new_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_on_hold_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_true');
add_action('woocommerce_email_sent', static function ($sent, $id) use (&$seen) {
    $seen['emails'][] = (string) $id;
}, 10, 2);
foreach (array('woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_order_status_on-hold', 'woocommerce_reduce_order_stock', 'woocommerce_payment_complete') as $hook) {
    add_action($hook, static function () use (&$seen, $hook) {
        $seen['hooks'][] = $hook;
    }, 1);
}

$user_id = (int) wp_insert_user(array(
    'user_login' => 'renewal-' . wp_generate_password(8, false, false),
    'user_pass'  => wp_generate_password(16, true, true),
    'user_email' => 'renewal-' . strtolower(wp_generate_password(6, false, false)) . '@example.invalid',
    'role'       => 'customer',
));
$previous_stock_setting = get_option('woocommerce_manage_stock');
update_option('woocommerce_manage_stock', 'yes');
$product = supcheckout_cert_new_subscription_product();
$product->set_name('Renewal Subscription');
$product->set_regular_price('10.00');
$product->set_manage_stock(true);
$product->set_stock_quantity(10);
$product->save();
$coupon = new WC_Coupon();
$coupon->set_code('renewal-' . strtolower(wp_generate_password(6, false, false)));
$coupon->set_discount_type('fixed_cart');
$coupon->set_amount(1);
$coupon->save();

$parent = wc_create_order(array('customer_id' => $user_id));
$parent->add_product($product, 1);
$shipping = new WC_Order_Item_Shipping();
$shipping->set_method_title('Courier');
$shipping->set_total('2');
$parent->add_item($shipping);
$fee = new WC_Order_Item_Fee();
$fee->set_name('Packing');
$fee->set_total('0.5');
$parent->add_item($fee);
$parent->set_payment_method(Keys::gateway_id());
$parent->set_address(array('first_name' => 'Test', 'last_name' => 'Customer', 'email' => 'renewal@example.invalid', 'phone' => '+96550000001', 'country' => 'KW'), 'billing');
$parent->set_currency('KWD');
$parent->apply_coupon($coupon);
$parent->calculate_totals();
$parent->update_status('processing');
$parent = wc_get_order($parent->get_id());
$total = (string) \Simplixi\SUPCheckout\Subscription\CycleEconomics::canonical_decimal($parent->get_total());
$stock = static function () use ($product) {
    return (int) wc_get_product($product->get_id())->get_stock_quantity();
};
$uses = static function () use ($coupon) {
    return (int) (new WC_Coupon($coupon->get_id()))->get_usage_count();
};
supcheckout_cert_assert($stock() === 9, 'the first order reduced the stock');
$uses_before = $uses();
$seen = array('emails' => array(), 'hooks' => array());

// --- Creation: nobody is told, nothing is reserved ---
$provider_order_id = RenewalOrder::new_provider_order_id();
$renewal_id = RenewalOrder::create($parent, $provider_order_id, $total, 'KWD');
supcheckout_cert_assert($renewal_id > 0 && RenewalOrder::is_ready($renewal_id, $parent, $provider_order_id, $total, 'KWD'), 'the renewal order is stored as built');
supcheckout_cert_assert($seen['emails'] === array(), 'creating it sends no email: ' . wp_json_encode($seen['emails']));
supcheckout_cert_assert($seen['hooks'] === array('woocommerce_new_order'), 'other plugins see a new order and no status change: ' . wp_json_encode($seen['hooks']));
supcheckout_cert_assert($stock() === 9, 'creating it reduces no stock');
supcheckout_cert_assert($uses() === $uses_before, 'creating it does not use the coupon again');

$renewal = wc_get_order($renewal_id);
supcheckout_cert_assert($renewal->get_status() === 'on-hold', 'the renewal order is on-hold');
supcheckout_cert_assert($renewal->get_total() === $parent->get_total(), 'its total is the amount charged');
$sum = 0.0;
foreach ($renewal->get_items(array('line_item', 'shipping', 'fee')) as $item) {
    $sum += (float) $item->get_total() + (float) $item->get_total_tax();
}
supcheckout_cert_assert(abs($sum - (float) $renewal->get_total()) < 0.0001, 'its lines add up to its total, sum=' . $sum);
supcheckout_cert_assert(count($renewal->get_items(array('line_item', 'shipping', 'fee'))) === 3, 'it has the product, shipping and fee lines');
supcheckout_cert_assert(count(wc_get_order($parent->get_id())->get_items(array('line_item', 'shipping', 'fee'))) === 3, 'the parent keeps its lines');
supcheckout_cert_assert((int) $renewal->get_customer_id() === $user_id && $renewal->get_billing_email() === 'renewal@example.invalid', 'it belongs to the customer');

// --- The customer cannot pay or cancel it ---
foreach (array('on-hold', 'pending', 'failed') as $status) {
    $view = wc_get_order($renewal_id);
    $view->set_status($status);
    supcheckout_cert_assert(!$view->needs_payment(), 'a renewal order never needs payment: ' . $status);
    supcheckout_cert_assert(!isset(wc_get_account_orders_actions($view)['pay']), 'My Account shows no Pay button: ' . $status);
}
supcheckout_cert_assert(array_keys(wc_get_account_orders_actions(wc_get_order($renewal_id))) === array('view'), 'My Account only lets the customer view it');

// --- A cycle that sent nothing removes its order ---
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id() + 1, $provider_order_id, $renewal_id), "another parent's order is not removed");
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id(), RenewalOrder::new_provider_order_id(), $renewal_id), "another attempt's order is not removed");
supcheckout_cert_assert(RenewalOrder::discard_unsent($parent->get_id(), $provider_order_id, null), 'an unattached order is found by its provider order ID and removed');
supcheckout_cert_assert(!wc_get_order($renewal_id) instanceof WC_Order, 'the order is gone');
supcheckout_cert_assert($stock() === 9 && $seen['emails'] === array(), 'removing it changes no stock and sends no email');

// --- The charge is confirmed later ---
$provider_order_id = RenewalOrder::new_provider_order_id();
$renewal_id = RenewalOrder::create($parent, $provider_order_id, $total, 'KWD');
$seen = array('emails' => array(), 'hooks' => array());
wc_get_order($renewal_id)->payment_complete('renewal-payment-1');
supcheckout_cert_note('payment_complete() on an on-hold renewal order: ' . wp_json_encode($seen));
supcheckout_cert_assert($stock() === 8, 'the confirmed payment reduces the stock once');
supcheckout_cert_assert(in_array('customer_processing_order', $seen['emails'], true), 'the customer is told once it is paid');
supcheckout_cert_assert(!in_array('new_order', $seen['emails'], true), "WooCommerce's New order email to the store is not sent for on-hold to processing");
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id(), $provider_order_id, $renewal_id), 'a paid renewal order is never removed');

wc_get_order($renewal_id)->delete(true);
$parent->delete(true);
$coupon->delete(true);
$product->delete(true);
wp_delete_user($user_id);
update_option('woocommerce_manage_stock', $previous_stock_setting);
echo "Renewal Order Runtime Certification: PASS\n";
