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
// WooCommerce remembers a New order email only when it was sent, and a CI runner has no mail program.
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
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

// --- Its content is the parent's ---
$failing = static function () {
    throw new Exception('another plugin fails');
};
add_action('woocommerce_new_order', $failing);
$broken_provider_id = RenewalOrder::new_provider_order_id();
$broken_id = RenewalOrder::create($parent, $broken_provider_id, $total, 'KWD');
remove_action('woocommerce_new_order', $failing);
supcheckout_cert_assert($broken_id > 0 && count(wc_get_order($broken_id)->get_items()) === 0, 'WooCommerce keeps an order without its lines when a plugin fails on it');
supcheckout_cert_assert(!RenewalOrder::is_ready($broken_id, $parent, $broken_provider_id, $total, 'KWD'), 'an order without its lines is never charged');
supcheckout_cert_assert(RenewalOrder::discard_unsent($parent->get_id(), $broken_provider_id, $broken_id), 'and it is removed');
$line = array_values($renewal->get_items())[0];
$line->set_total((string) ((float) $line->get_total() - 1));
$line->save();
supcheckout_cert_assert(!RenewalOrder::is_ready($renewal_id, $parent, $provider_order_id, $total, 'KWD'), 'an order with a changed line is never charged');
$line->set_total(array_values($parent->get_items())[0]->get_total());
$line->save();
supcheckout_cert_assert(RenewalOrder::is_ready($renewal_id, $parent, $provider_order_id, $total, 'KWD'), 'the same content is recognised after a change back');

// --- The customer cannot pay, cancel or re-order it: buttons, links and the Store API ---
$redirect = '';
add_filter('wp_redirect', static function ($location) use (&$redirect) {
    // WooCommerce ends the request after a redirect.
    $redirect = $location;
    throw new RuntimeException('redirected');
}, 1);
$visit = static function (array $query, callable $handler) use (&$redirect) {
    $redirect = '';
    $_GET = $query;
    $_REQUEST = $query;
    try {
        return $handler();
    } catch (RuntimeException $e) {
        supcheckout_cert_assert($e->getMessage() === 'redirected', 'only the redirect ends the request: ' . $e->getMessage());
        return null;
    } finally {
        $_GET = array();
        $_REQUEST = array();
    }
};
$cancel = static function ($order) use ($visit) {
    // Newer WooCommerce handles an order's link once per request; every check here is its own request.
    if (property_exists(WC_Form_Handler::class, 'handled_cancel_order_ids')) {
        $handled = new ReflectionProperty(WC_Form_Handler::class, 'handled_cancel_order_ids');
        if (PHP_VERSION_ID < 80100) {
            $handled->setAccessible(true);
        }
        $handled->setValue(null, array());
    }
    $visit(array(
        'cancel_order' => 'true', 'order' => $order->get_order_key(), 'order_id' => (string) $order->get_id(),
        '_wpnonce' => wp_create_nonce('woocommerce-cancel_order'),
    ), static function () { WC_Form_Handler::cancel_order(); });
    return wc_get_order($order->get_id())->get_status();
};
$cart_from = static function ($order) use ($visit) {
    WC()->cart->empty_cart();
    $visit(array('order_again' => (string) $order->get_id(), '_wpnonce' => wp_create_nonce('woocommerce-order_again')), static function () {
        (new WC_Cart_Session(WC()->cart))->get_cart_from_session();
    });
    return count(WC()->cart->get_cart_contents());
};
$pay_page = static function ($order) use ($visit) {
    $GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
    ob_start();
    $visit(array('pay_for_order' => 'true', 'key' => $order->get_order_key()), static function () { WC_Shortcode_Checkout::output(array()); });
    unset($GLOBALS['wp']->query_vars['order-pay']);
    return (string) ob_get_clean();
};
// No request may leave, and an order that gets as far as its payment stops there.
add_filter('pre_http_request', static function () { return new WP_Error('blocked', 'No provider request in this test.'); }, 1);
add_action('woocommerce_store_api_checkout_order_processed', static function () {
    throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('about_to_pay', 'about to pay', 400);
}, 1);
$store_api = static function ($order) {
    $request = new WP_REST_Request('POST', '/wc/store/v1/checkout/' . $order->get_id());
    $request->set_header('Nonce', wp_create_nonce('wc_store_api'));
    $request->set_query_params(array('key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email()));
    $request->set_body_params(array('payment_method' => Keys::gateway_id(), 'billing_address' => array(
        'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => 'Street 1', 'city' => 'Kuwait City', 'state' => 'KW', 'postcode' => '13001',
        'country' => 'KW', 'email' => 'renewal@example.invalid', 'phone' => '+96550000001', 'company' => '', 'address_2' => '',
    )));
    $data = rest_do_request($request)->get_data();
    return isset($data['code']) ? (string) $data['code'] : wp_json_encode($data);
};
wp_set_current_user($user_id);
if (!WC()->cart instanceof WC_Cart) {
    wc_load_cart();
}
if (!has_action('woocommerce_init') || !did_action('rest_api_init')) {
    rest_get_server();
}
// The same customer's ordinary order, so every check below is known to work.
$ordinary = wc_create_order(array('customer_id' => $user_id));
$ordinary->add_product($product, 1);
$ordinary->set_address($parent->get_address('billing'), 'billing');
$ordinary->set_payment_method(Keys::gateway_id());
$ordinary->calculate_totals();
$ordinary->save();
add_filter('woocommerce_valid_order_statuses_for_order_again', static function () {
    // The most a store can allow.
    return array('pending', 'failed', 'on-hold', 'completed');
});
$set_status = static function ($id, $status) {
    $order = wc_get_order($id);
    $order->set_status($status);
    $order->save();
    return wc_get_order($id);
};
foreach (array('pending', 'failed', 'on-hold') as $status) {
    $view = $set_status($renewal_id, $status);
    supcheckout_cert_assert(!$view->needs_payment(), 'a renewal order never needs payment: ' . $status);
    supcheckout_cert_assert(array_keys(wc_get_account_orders_actions($view)) === array('view'), 'My Account only lets the customer view it: ' . $status . ' ' . wp_json_encode(array_keys(wc_get_account_orders_actions($view))));
    supcheckout_cert_assert($cancel($view) === $status, 'the cancel link leaves it as it is: ' . $status);
    supcheckout_cert_assert($cart_from($view) === 0, 'the order-again link puts nothing in the cart: ' . $status);
    supcheckout_cert_assert(strpos($pay_page($view), 'id="order_review"') === false, 'the payment page has no payment form: ' . $status);
    $code = $store_api($view);
    supcheckout_cert_assert($code === 'invalid_order_update_status', 'the Store API does not let the customer pay it: ' . $status . ' ' . $code);
    supcheckout_cert_assert(wc_get_order($renewal_id)->get_status() === $status, 'nothing changed it: ' . $status);

    $other = $set_status($ordinary->get_id(), $status);
    if ($status !== 'on-hold') {
        supcheckout_cert_assert($other->needs_payment() && isset(wc_get_account_orders_actions($other)['pay'], wc_get_account_orders_actions($other)['cancel']), 'an ordinary order keeps its buttons: ' . $status);
        supcheckout_cert_assert(strpos($pay_page($other), 'id="order_review"') !== false, 'an ordinary order keeps its payment form: ' . $status);
        $code = $store_api($other);
        // The gateway is not set up in every run of this test; either answer comes after the check above.
        supcheckout_cert_assert(in_array($code, array('about_to_pay', 'woocommerce_rest_checkout_payment_method_disabled'), true), 'an ordinary order gets to its payment through the Store API: ' . $status . ' ' . $code);
        supcheckout_cert_assert($cancel($other) === 'cancelled', 'an ordinary order keeps its cancel link: ' . $status);
        $set_status($ordinary->get_id(), $status);
    }
    supcheckout_cert_assert($cart_from($other) === 1, 'an ordinary order keeps its order-again link: ' . $status);
}
WC()->cart->empty_cart();
wp_set_current_user(0);
$ordinary = wc_get_order($ordinary->get_id());

// --- An unpaid renewal is no sale in WooCommerce Analytics ---
$sales = static function ($id) {
    global $wpdb;
    \Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler::import($id);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    return $wpdb->get_var($wpdb->prepare('SELECT total_sales FROM %i WHERE order_id = %d', $wpdb->prefix . 'wc_order_stats', $id));
};
supcheckout_cert_assert($sales($renewal_id) === null, 'a renewal order that is not paid is not in the sales figures');
$set_status($ordinary->get_id(), 'on-hold');
supcheckout_cert_assert((float) $sales($ordinary->get_id()) > 0, 'an ordinary on-hold order is, as WooCommerce decides');
$set_status($renewal_id, 'on-hold');

// --- Nor in the older WooCommerce > Reports, on either order storage ---
require_once WC()->plugin_path() . '/includes/admin/reports/class-wc-admin-report.php';
// Production registers this only once automatic charges are possible.
add_filter('woocommerce_reports_get_order_report_query', array(RenewalOrder::class, 'leave_out_of_reports'));
$old_report = static function () {
    global $wpdb;
    $report = new WC_Admin_Report();
    $report->start_date = strtotime('-2 days', strtotime(current_time('Y-m-d')));
    $report->end_date = strtotime(current_time('Y-m-d'));
    $ids = array();
    foreach (array('total_sales' => 'meta', 'product' => 'order_item_meta') as $what => $type) {
        $data = $what === 'total_sales'
            ? array('_order_total' => array('type' => 'meta', 'function' => 'SUM', 'name' => 'total'), 'ID' => array('type' => 'post_data', 'function' => 'COUNT', 'name' => 'orders', 'distinct' => true))
            : array('_qty' => array('type' => 'order_item_meta', 'order_item_type' => 'line_item', 'function' => 'SUM', 'name' => 'total'), 'ID' => array('type' => 'post_data', 'function' => 'COUNT', 'name' => 'orders', 'distinct' => true));
        $row = $report->get_order_report_data(array('data' => $data, 'query_type' => 'get_row', 'filter_range' => true, 'nocache' => true, 'order_types' => array('shop_order')));
        supcheckout_cert_assert($wpdb->last_error === '', 'the report query is valid: ' . $wpdb->last_error);
        $ids[$what] = array((float) $row->total, (int) $row->orders);
    }
    return $ids;
};
// Reports of WooCommerce before 11.1 always read the posts table.
$reports_see_orders = !\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() || version_compare(WC()->version, '11.1', '>=');
$without = $old_report();
$set_status($renewal_id, 'completed');
$with = $old_report();
$set_status($renewal_id, 'on-hold');
supcheckout_cert_note('WooCommerce > Reports without and with the renewal: ' . wp_json_encode(array($without, $with)));
if ($reports_see_orders) {
    supcheckout_cert_assert($with['total_sales'][1] === $without['total_sales'][1] + 1 && $with['product'][1] === $without['product'][1] + 1, 'only a renewal order that waits is left out');
    supcheckout_cert_assert($without['total_sales'][1] >= 2, 'the parent and the ordinary on-hold order stay in: ' . $without['total_sales'][1]);
}
supcheckout_cert_assert($old_report() === $without, 'and it is left out again on-hold');

// --- A cycle that sent nothing removes its order ---
$seen = array('emails' => array(), 'hooks' => array());
$stock_before = $stock();
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id() + 1, $provider_order_id, $renewal_id), "another parent's order is not removed");
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id(), RenewalOrder::new_provider_order_id(), $renewal_id), "another attempt's order is not removed");
supcheckout_cert_assert(RenewalOrder::discard_unsent($parent->get_id(), $provider_order_id, null), 'an unattached order is found by its provider order ID and removed');
supcheckout_cert_assert(!wc_get_order($renewal_id) instanceof WC_Order, 'the order is gone');
supcheckout_cert_assert($stock() === $stock_before && $seen['emails'] === array(), 'removing it changes no stock and sends no email');

// --- The charge is confirmed later ---
$provider_order_id = RenewalOrder::new_provider_order_id();
$renewal_id = RenewalOrder::create($parent, $provider_order_id, $total, 'KWD');
$seen = array('emails' => array(), 'hooks' => array());
wc_get_order($renewal_id)->payment_complete('renewal-payment-1');
supcheckout_cert_note('payment_complete() on an on-hold renewal order: ' . wp_json_encode($seen));
supcheckout_cert_assert($stock() === $stock_before - 1, 'the confirmed payment reduces the stock once');
supcheckout_cert_assert((float) $sales($renewal_id) > 0, 'a paid renewal order is in the sales figures');
supcheckout_cert_assert(in_array('customer_processing_order', $seen['emails'], true), 'the customer is told once it is paid');
supcheckout_cert_assert(count(array_keys($seen['emails'], 'new_order', true)) === 1, 'the store gets one New order email: ' . wp_json_encode($seen['emails']));
supcheckout_cert_assert(count(array_keys($seen['emails'], 'customer_processing_order', true)) === 1, 'and the customer one email');
wc_get_order($renewal_id)->update_status('on-hold');
wc_get_order($renewal_id)->update_status('processing');
supcheckout_cert_assert(count(array_keys($seen['emails'], 'new_order', true)) === 1, 'the store is told only once');

// --- The charge is declined, and paid after all ---
$late_id = RenewalOrder::create($parent, RenewalOrder::new_provider_order_id(), $total, 'KWD');
$seen = array('emails' => array(), 'hooks' => array());
wc_get_order($late_id)->update_status('failed');
supcheckout_cert_note('a renewal order that failed: ' . wp_json_encode($seen['emails']));
supcheckout_cert_assert(!in_array('new_order', $seen['emails'], true), 'a decline is no new order');
$seen = array('emails' => array(), 'hooks' => array());
wc_get_order($late_id)->payment_complete('renewal-payment-late');
supcheckout_cert_assert(count(array_keys($seen['emails'], 'new_order', true)) === 1, 'a payment after a decline sends one New order email: ' . wp_json_encode($seen['emails']));
wc_get_order($late_id)->delete(true);
supcheckout_cert_assert(!RenewalOrder::discard_unsent($parent->get_id(), $provider_order_id, $renewal_id), 'a paid renewal order is never removed');

// --- A refunded renewal is reported as WooCommerce reports any refunded order ---
// The same order as a customer would have placed it.
$twin_id = RenewalOrder::create($parent, RenewalOrder::new_provider_order_id(), $total, 'KWD');
$twin = wc_get_order($twin_id);
$twin->set_created_via('checkout');
$twin->save();
wc_get_order($twin_id)->payment_complete('ordinary-payment-1');
$report = static function ($id) use ($sales) {
    global $wpdb;
    $sales($id);
    foreach (wc_get_order($id)->get_refunds() as $refund) {
        $sales($refund->get_id());
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    return $wpdb->get_results($wpdb->prepare(
        'SELECT status, total_sales, net_total, num_items_sold FROM %i WHERE order_id = %d OR parent_id = %d ORDER BY order_id',
        $wpdb->prefix . 'wc_order_stats',
        $id,
        $id
    ), ARRAY_A);
};
foreach (array('partly' => '1', 'fully' => '') as $how => $amount) {
    foreach (array($renewal_id, $twin_id) as $id) {
        $refund = wc_create_refund(array('order_id' => $id, 'amount' => $amount === '' ? wc_get_order($id)->get_remaining_refund_amount() : $amount));
        supcheckout_cert_assert(!is_wp_error($refund), 'refunded: ' . (is_wp_error($refund) ? $refund->get_error_message() : $how));
    }
    $expected = $report($twin_id);
    supcheckout_cert_note($how . ' refunded, in the figures: ' . wp_json_encode($expected));
    supcheckout_cert_assert(count($expected) === ($how === 'partly' ? 2 : 3) && (float) $expected[1]['total_sales'] < 0, 'an ordinary refund is in the figures: ' . $how);
    supcheckout_cert_assert($report($renewal_id) === $expected, 'a renewal order that is ' . $how . ' refunded has the same figures: ' . wp_json_encode($report($renewal_id)));
}
supcheckout_cert_assert(wc_get_order($renewal_id)->get_status() === 'refunded', 'the renewal order is refunded');

wc_get_order($renewal_id)->delete(true);
wc_get_order($twin_id)->delete(true);
$ordinary->delete(true);
$parent->delete(true);
$coupon->delete(true);
$product->delete(true);
wp_delete_user($user_id);
update_option('woocommerce_manage_stock', $previous_stock_setting);
echo "Renewal Order Runtime Certification: PASS\n";
