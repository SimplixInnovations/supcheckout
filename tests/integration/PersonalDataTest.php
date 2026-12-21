<?php
/**
 * Real WordPress/WooCommerce certification of the personal data exporter and eraser
 * (src/Privacy/PersonalData.php), in the cell's order storage (legacy or HPOS): both are
 * registered through core's filters, export masks the tokens, erase removes them under
 * both names, keeps an active subscription's tokens and the payment references, and
 * leaves WooCommerce's own order data alone.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Privacy\PersonalData;

$exporters = apply_filters('wp_privacy_personal_data_exporters', array());
$erasers = apply_filters('wp_privacy_personal_data_erasers', array());
supcheckout_cert_assert(isset($exporters[PersonalData::ID]['callback']) && is_callable($exporters[PersonalData::ID]['callback']), 'the SUPCheckout exporter is registered with core');
supcheckout_cert_assert(isset($erasers[PersonalData::ID]['callback']) && is_callable($erasers[PersonalData::ID]['callback']), 'the SUPCheckout eraser is registered with core');

$email = 'privacy.shopper@example.test';
$user_id = wp_insert_user(array('user_login' => 'privacy_shopper', 'user_pass' => wp_generate_password(), 'user_email' => $email, 'role' => 'customer'));
supcheckout_cert_assert(is_int($user_id), 'privacy shopper created');
$record_key = '_upay_customer_token_v2_b' . get_current_blog_id() . '_' . str_repeat('a', 32);
update_user_meta($user_id, $record_key, array('version' => 3, 'kind' => 'canonical', 'token' => '45871236', 'established_at_gmt' => 1767323045));

$make_order = static function (array $meta) use ($user_id, $email) {
    $order = wc_create_order(array('customer_id' => $user_id));
    $order->set_billing_email($email);
    $order->set_billing_phone('+96599990000');
    $order->set_payment_method('upayments');
    foreach ($meta as $key => $value) {
        $order->update_meta_data($key, $value);
    }
    $order->save();
    return (int) $order->get_id();
};
$one_time = $make_order(array('_upay_credit_card_token' => 'card-token-one-1111', '_supcheckout_card_token' => 'card-token-one-1111', '_upay_customer_unique_token' => '45871236', 'UPayments_order_id' => 'provider-one'));
$subscription = $make_order(array('_upay_credit_card_token' => 'card-token-sub-2222', '_upay_customer_unique_token' => '45871236', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1'));

$export = PersonalData::export($email, 1);
$flat = wp_json_encode($export['data']);
supcheckout_cert_assert($export['done'] === true && count($export['data']) === 3, 'export lists the customer token record and both orders');
supcheckout_cert_assert(strpos($flat, 'card-token-one-1111') === false && strpos($flat, '45871236') === false, 'export never carries an unmasked token');
supcheckout_cert_assert(strpos($flat, '****1111') !== false && strpos($flat, '****1236') !== false, 'export shows the masked tokens');
supcheckout_cert_assert(strpos($flat, '2026-01-02 03:04:05') !== false, 'export shows when the customer token was saved, from the int timestamp production stores');

$erase = PersonalData::erase($email, 1);
wp_cache_flush();
supcheckout_cert_assert($erase['done'] === true && $erase['items_removed'] === true && $erase['items_retained'] === true, 'erase removes what it can and reports what it keeps');
$after_one = wc_get_order($one_time);
supcheckout_cert_assert('' === $after_one->get_meta('_upay_credit_card_token') && '' === $after_one->get_meta('_supcheckout_card_token') && '' === $after_one->get_meta('_upay_customer_unique_token'), 'the one-time order loses its tokens under both names');
supcheckout_cert_assert('provider-one' === $after_one->get_meta('UPayments_order_id'), 'the payment reference stays');
supcheckout_cert_assert('+96599990000' === $after_one->get_billing_phone() && $email === $after_one->get_billing_email(), 'WooCommerce order data is left to WooCommerce');
$after_sub = wc_get_order($subscription);
supcheckout_cert_assert('card-token-sub-2222' === $after_sub->get_meta('_upay_credit_card_token'), 'the active subscription keeps its card token');
supcheckout_cert_assert(array() !== get_user_meta($user_id, $record_key, false), 'the customer token record stays while the subscription is active');
supcheckout_cert_assert(strpos(implode("\n", $erase['messages']), '#' . $after_sub->get_order_number()) !== false, 'the report names the subscription order');

// Cancel the subscription: the next erase removes the rest.
$after_sub->update_meta_data('_upay_subscription_status', 'cancelled');
$after_sub->save();
$again = PersonalData::erase($email, 1);
wp_cache_flush();
supcheckout_cert_assert('' === wc_get_order($subscription)->get_meta('_upay_credit_card_token'), 'a cancelled subscription gives up its tokens');
supcheckout_cert_assert(array() === get_user_meta($user_id, $record_key, false), 'the customer token record goes once no subscription needs it');
supcheckout_cert_assert($again['items_removed'] === true, 'the second erase reports removals');

if (!function_exists('wp_delete_user')) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
}
foreach (array($one_time, $subscription) as $order_id) {
    wc_get_order($order_id)->delete(true);
}
wp_delete_user($user_id);
supcheckout_cert_note('personal data exporter and eraser certified');
