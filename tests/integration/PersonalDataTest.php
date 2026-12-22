<?php
/**
 * Real WordPress/WooCommerce certification of the personal data exporter and eraser
 * (src/Privacy/PersonalData.php), in the cell's order storage (legacy or HPOS): both are
 * registered through core's filters, export masks the tokens, erase removes them under
 * both names, keeps an active subscription's tokens and the payment references, and
 * leaves WooCommerce's own order data alone. The customer token the UPayments plugin saved
 * in the user profile is exported masked and kept (final review F10).
 *
 * Names come from Keys, so the same file certifies a legacy store and a fresh install
 * (WordPress.org readiness B3), where SUPCheckout writes its own names and the gateway ID
 * is `supcheckout`.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Privacy\PersonalData;
use Simplixi\SUPCheckout\Takeover\Keys;

$exporters = apply_filters('wp_privacy_personal_data_exporters', array());
$erasers = apply_filters('wp_privacy_personal_data_erasers', array());
supcheckout_cert_assert(isset($exporters[PersonalData::ID]['callback']) && is_callable($exporters[PersonalData::ID]['callback']), 'the SUPCheckout exporter is registered with core');
supcheckout_cert_assert(isset($erasers[PersonalData::ID]['callback']) && is_callable($erasers[PersonalData::ID]['callback']), 'the SUPCheckout eraser is registered with core');

$email = 'privacy.shopper@example.test';
$user_id = wp_insert_user(array('user_login' => 'privacy_shopper', 'user_pass' => wp_generate_password(), 'user_email' => $email, 'role' => 'customer'));
supcheckout_cert_assert(is_int($user_id), 'privacy shopper created');
$record_key = Keys::write_key('_upay_customer_token_v2_b' . get_current_blog_id() . '_' . str_repeat('a', 32));
update_user_meta($user_id, $record_key, array('version' => 3, 'kind' => 'canonical', 'token' => '45871236', 'established_at_gmt' => 1767323045));
// Another plugin's customer token (its data, never ours to erase). The key is not
// namespaced, so it is called the UPayments plugin's only with other evidence of that plugin.
$official_key = Keys::official_only()['user_meta'][0];
update_user_meta($user_id, $official_key, 'official-customer-5566');
$card_key = Keys::write_key('_upay_credit_card_token');
$customer_key = Keys::write_key('_upay_customer_unique_token');
list($card_new, $card_legacy) = Keys::meta_names('_upay_credit_card_token');

$make_order = static function (array $meta) use ($user_id, $email) {
    $order = wc_create_order(array('customer_id' => $user_id));
    $order->set_billing_email($email);
    $order->set_billing_phone('+96599990000');
    $order->set_payment_method(Keys::gateway_id());
    foreach ($meta as $key => $value) {
        $order->update_meta_data($key, $value);
    }
    $order->save();
    return (int) $order->get_id();
};
// The one-time order carries the card token under both names (a store mid-takeover).
$one_time = $make_order(array($card_legacy => 'card-token-one-1111', $card_new => 'card-token-one-1111', $customer_key => '45871236', Keys::write_key('UPayments_order_id') => 'provider-one'));
$subscription = $make_order(array($card_key => 'card-token-sub-2222', $customer_key => '45871236', Keys::write_key('_upay_subscription_plan') => 'monthly', Keys::write_key('_upay_subscription_interval') => '1'));

$evidence_option = 'upayments_maat';
$evidence_before = get_option($evidence_option, null);
$evidenced = static function () {
    return \Simplixi\SUPCheckout\Takeover\Preflight::official_evidence(\Simplixi\SUPCheckout\Takeover\Environment::from_wordpress());
};
if (!$evidenced()) {
    $neutral = wp_json_encode(PersonalData::export($email, 1)['data']);
    supcheckout_cert_assert(strpos($neutral, '****5566') !== false && strpos($neutral, 'supcheckout-profile-customer-token') !== false && strpos($neutral, 'UPayments plugin') === false, 'without evidence of the UPayments plugin its customer token is exported under a neutral label');
    update_option($evidence_option, 'yes', false);
}
supcheckout_cert_assert($evidenced(), 'the store shows evidence of the UPayments plugin');

$export = PersonalData::export($email, 1);
$flat = wp_json_encode($export['data']);
supcheckout_cert_assert($export['done'] === true && count($export['data']) === 4, 'export lists the customer token record, the UPayments plugin\'s customer token and both orders');
supcheckout_cert_assert(strpos($flat, 'card-token-one-1111') === false && strpos($flat, '45871236') === false && strpos($flat, 'official-customer-5566') === false, 'export never carries an unmasked token');
supcheckout_cert_assert(strpos($flat, '****1111') !== false && strpos($flat, '****1236') !== false && strpos($flat, '****5566') !== false, 'export shows the masked tokens');
supcheckout_cert_assert(strpos($flat, 'supcheckout-upayments-plugin-customer-token') !== false, 'the UPayments plugin\'s customer token is its own, labelled item');
supcheckout_cert_assert(strpos($flat, '2026-01-02 03:04:05') !== false, 'export shows when the customer token was saved, from the int timestamp production stores');

$erase = PersonalData::erase($email, 1);
wp_cache_flush();
supcheckout_cert_assert($erase['done'] === true && $erase['items_removed'] === true && $erase['items_retained'] === true, 'erase removes what it can and reports what it keeps');
$after_one = wc_get_order($one_time);
supcheckout_cert_assert('' === $after_one->get_meta($card_legacy) && '' === $after_one->get_meta($card_new) && '' === $after_one->get_meta($customer_key), 'the one-time order loses its tokens under both names');
supcheckout_cert_assert('provider-one' === $after_one->get_meta(Keys::write_key('UPayments_order_id')), 'the payment reference stays');
supcheckout_cert_assert('+96599990000' === $after_one->get_billing_phone() && $email === $after_one->get_billing_email(), 'WooCommerce order data is left to WooCommerce');
$after_sub = wc_get_order($subscription);
supcheckout_cert_assert('card-token-sub-2222' === $after_sub->get_meta($card_key), 'the active subscription keeps its card token');
supcheckout_cert_assert(array() !== get_user_meta($user_id, $record_key, false), 'the customer token record stays while the subscription is active');
supcheckout_cert_assert(strpos(implode("\n", $erase['messages']), '#' . $after_sub->get_order_number()) !== false, 'the report names the subscription order');
supcheckout_cert_assert('official-customer-5566' === get_user_meta($user_id, $official_key, true), 'the UPayments plugin\'s customer token is never erased');
supcheckout_cert_assert(strpos(implode("\n", $erase['messages']), 'UPayments plugin') !== false, 'the report says the UPayments plugin\'s customer token was kept');

// Cancel the subscription: the next erase removes the rest.
$after_sub->update_meta_data(Keys::write_key('_upay_subscription_status'), 'cancelled');
$after_sub->save();
$again = PersonalData::erase($email, 1);
wp_cache_flush();
supcheckout_cert_assert('' === wc_get_order($subscription)->get_meta($card_key), 'a cancelled subscription gives up its tokens');
supcheckout_cert_assert(array() === get_user_meta($user_id, $record_key, false), 'the customer token record goes once no subscription needs it');
supcheckout_cert_assert($again['items_removed'] === true, 'the second erase reports removals');
supcheckout_cert_assert($again['items_retained'] === true && 'official-customer-5566' === get_user_meta($user_id, $official_key, true), 'the UPayments plugin\'s customer token is still kept and reported');

if ($evidence_before === null) {
    delete_option($evidence_option);
}
if (!function_exists('wp_delete_user')) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
}
foreach (array($one_time, $subscription) as $order_id) {
    wc_get_order($order_id)->delete(true);
}
wp_delete_user($user_id);
supcheckout_cert_note('personal data exporter and eraser certified');
