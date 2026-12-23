<?php
/**
 * Real-Woo certification of the UPayments notification signature (no live provider).
 *
 * Each notification runs through the real WC-API listeners up to the HTTP answer. Whatever
 * its signature says, the order, its notes and metadata, the provider requests, the
 * scheduled checks and the answer are those of an unsigned one. Only the status-check slots
 * differ: after a flood of made-up callbacks a signed notification still gets its check.
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/support/php-input.php';

use Automattic\WooCommerce\Utilities\OrderUtil;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookSignature;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\Checks;

const SUPCHECKOUT_SIG_SECRET = 'webhook-signature-certification-secret';

/** Thrown where the production code would answer and exit. */
final class Supcheckout_Sig_Answer extends RuntimeException {}

// --- The order storage is proven, not assumed. ---
$sig_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
$sig_expected = getenv('SUPCHECKOUT_HPOS_MODE');
supcheckout_cert_assert(!is_string($sig_expected) || $sig_expected === '' || ($sig_expected === 'hpos') === $sig_hpos, 'the active order storage is the one this run is for');
supcheckout_cert_note('order storage=' . ($sig_hpos ? 'hpos' : 'posts') . ' data store=' . WC_Data_Store::load('order')->get_current_class_name());

supcheckout_cert_identity();
$sig_gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
supcheckout_cert_assert(is_object($sig_gateway), 'the gateway is registered');
$sig_saved = array($sig_gateway->apiKey, $sig_gateway->hmacSecret, $_SERVER, $_GET, $_POST, $_REQUEST);
// A key of its own per run: the status-check slots of a minute are counted per key.
$sig_gateway->apiKey = 'webhook-signature-certification-key-' . wp_generate_password(8, false);
$sig_gateway->hmacSecret = SUPCHECKOUT_SIG_SECRET;
delete_option(WebhookDiagnostics::OPTION);

$GLOBALS['supcheckout_sig'] = array('requests' => array());
// The body of a 401 answer from UPayments, or '' when it answers about the payment.
$GLOBALS['supcheckout_sig_refusal'] = '';
$sig_provider = static function ($preempt, $args, $url) {
    // The track names the order, so one sweep can ask about several.
    $track = (string) preg_replace('~^.*/~', '', $url);
    $order = wc_get_order((int) preg_replace('/^track-sig-/', '', $track));
    if (!is_object($order)) {
        return new WP_Error('http_request_failed', 'not an order of this test');
    }
    $GLOBALS['supcheckout_sig']['requests'][] = $args['method'] . ' ' . str_replace((string) $order->get_id(), '{id}', $url);
    if ($GLOBALS['supcheckout_sig_refusal'] !== '') {
        return array('headers' => array(), 'body' => $GLOBALS['supcheckout_sig_refusal'], 'response' => array('code' => 401, 'message' => 'Unauthorized'), 'cookies' => array(), 'filename' => null);
    }
    return array(
        'headers' => array(),
        'body' => wp_json_encode(array('status' => true, 'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => $track,
            'merchant_requested_order_id' => 'sig-attempt',
            'total_price' => wc_format_decimal($order->get_total(), 3),
            'currency_type' => $order->get_currency(),
            'payment_id' => 'pay-sig-' . $order->get_id(),
            'payment_type' => 'knet',
            'reference' => (string) $order->get_id(),
        )))),
        'response' => array('code' => 201, 'message' => 'Created'),
        'cookies' => array(),
        'filename' => null,
    );
};
$sig_answer = static function ($header, $code) {
    throw new Supcheckout_Sig_Answer((string) $code);
};
add_filter('pre_http_request', $sig_provider, 10, 3);

function supcheckout_sig_order() {
    $fee = new WC_Order_Item_Fee();
    $fee->set_name('Certification');
    $fee->set_total('5');
    $order = wc_create_order();
    $order->add_item($fee);
    $order->set_payment_method(Keys::gateway_id());
    $order->set_currency('KWD');
    $order->calculate_totals();
    $order->update_meta_data('UPayments_order_id', 'sig-attempt');
    $order->save();
    return (int) $order->get_id();
}

/**
 * One notification, exactly as the web server hands it to WordPress.
 *
 * @param int    $order_id Order.
 * @param string $route    WC-API route, or 'adapter' for the gateway's web_hook_handler().
 * @param string $form     none, valid, wrong, expired, malformed, no_signature, other_order or body_changed.
 * @return array<string, mixed> Everything the notification could change, without IDs and times.
 */
function supcheckout_sig_deliver($order_id, $route, $form, callable $answer) {
    // The address checkout sends: CheckoutOrchestrator adds wc_order_id to WooCommerce's URL.
    $address = WC()->api_request_url($route === 'adapter' ? Keys::CALLBACK_ROUTE_LEGACY : $route);
    $url = add_query_arg('wc_order_id', (string) $order_id, $address);
    if ($form === 'other_order') {
        // Correctly signed, but the signed address names no order: the order comes from the body.
        $url = $address;
    }
    $body = ($form === 'other_order' ? 'wc_order_id=' . $order_id . '&' : '') . 'track_id=track-sig-' . $order_id . '&requested_order_id=sig-attempt&result=CAPTURED&gateway_response={"result":"CAPTURED"}&trn_udf=طلب a+b 100%&isTerminalStatus=1';
    $time = (string) (time() - ($form === 'expired' ? 61 : 0));
    $signature = base64_encode(hash_hmac('sha256', $time . 'POST' . $url . $body, SUPCHECKOUT_SIG_SECRET, true));

    $path = (string) preg_replace('~^https?://[^/]+~i', '', $url);
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
    parse_str($body, $fields);
    $_GET = wp_slash($query);
    $_POST = wp_slash($fields);
    $_REQUEST = $_GET + $_POST;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = wp_slash($path);
    $_SERVER['HTTP_HOST'] = 'proxy.invalid';
    unset($_SERVER['HTTP_X_TIMESTAMP'], $_SERVER['HTTP_X_SIGNATURE']);
    if ($form !== 'none') {
        $_SERVER['HTTP_X_TIMESTAMP'] = $time;
        if ($form === 'no_signature') {
            unset($_SERVER['HTTP_X_SIGNATURE']);
        }
    }
    if ($form !== 'none' && $form !== 'no_signature') {
        $_SERVER['HTTP_X_SIGNATURE'] = $form === 'wrong' ? base64_encode(str_repeat('x', 32)) : ($form === 'malformed' ? "it's not a signature" : $signature);
    }

    $GLOBALS['supcheckout_sig'] = array('requests' => array());
    SUPCheckout_Test_Php_Input::set($form === 'body_changed' ? str_replace('a+b', 'a b', $body) : $body);
    // What the check says about this very request; the notification itself is processed below.
    $GLOBALS['supcheckout_sig_result'] = WebhookSignature::check_request(Keys::find_gateway(WC()->payment_gateways()->payment_gateways()), $order_id);
    add_filter('status_header', $answer, 10, 2);
    $code = 'none';
    try {
        if ($route === 'adapter') {
            Keys::find_gateway(WC()->payment_gateways()->payment_gateways())->web_hook_handler();
        } else {
            do_action('woocommerce_api_' . $route);
        }
    } catch (Supcheckout_Sig_Answer $e) {
        $code = $e->getMessage();
    } finally {
        remove_filter('status_header', $answer, 10);
        SUPCheckout_Test_Php_Input::restore();
    }
    return array('http' => $code, 'requests' => $GLOBALS['supcheckout_sig']['requests']) + supcheckout_sig_state($order_id);
}

/** @return array<string, mixed> The stored order, re-read, without IDs and times. */
function supcheckout_sig_state($order_id) {
    $order = wc_get_order($order_id);
    $mask = static function ($text) use ($order_id) {
        return str_replace((string) $order_id, '{id}', (string) preg_replace('/^[0-9]{12}:/', '{minute}:', (string) $text));
    };
    $meta = array();
    foreach ($order->get_meta_data() as $row) {
        $meta[] = $row->key . '=' . $mask(maybe_serialize($row->value));
    }
    sort($meta);
    $scheduled = array();
    foreach (array_merge(Keys::cron_hook_names('simplixpay_upayments_reconcile_order'), Keys::cron_hook_names('simplixpay_upayments_reconcile_secondary')) as $hook) {
        $scheduled[$hook] = wp_next_scheduled($hook, array($order_id)) !== false;
    }
    return array(
        'status' => $order->get_status(),
        'transaction' => $mask($order->get_transaction_id()),
        'notes' => array_map(static function ($note) use ($mask) {
            return $mask($note->content);
        }, wc_get_order_notes(array('order_id' => $order_id, 'orderby' => 'date_created_gmt', 'order' => 'ASC'))),
        'meta' => $meta,
        'scheduled' => $scheduled,
    );
}

/** The rate gate counts by the minute: start early in one. */
function supcheckout_sig_fresh_minute() {
    $second = (int) gmdate('s');
    if ($second > 30) {
        sleep(61 - $second);
    }
}

/** @return int Status-check slots taken in this minute, for this test's API key and any other. */
function supcheckout_sig_slots() {
    global $wpdb;
    $count = 0;
    foreach (Keys::ephemeral_names('simplixpay_upay_status_v1_') as $prefix) {
        $count = max($count, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($prefix) . '%' . $wpdb->esc_like('_' . gmdate('YmdHi') . '_') . '%'
        )));
    }
    return $count;
}

$sig_orders = array();
$sig_routes = array(Keys::CALLBACK_ROUTE_LEGACY, Keys::CALLBACK_ROUTE);
foreach ($sig_routes as $sig_route) {
    supcheckout_sig_fresh_minute();
    $sig_orders[] = $sig_order = supcheckout_sig_order();
    $sig_unsigned = supcheckout_sig_deliver($sig_order, $sig_route, 'none', $sig_answer);
    supcheckout_cert_assert($sig_unsigned['http'] === '200' && in_array($sig_unsigned['status'], wc_get_is_paid_statuses(), true) && count($sig_unsigned['requests']) === 1, $sig_route . ': an unsigned notification is checked with UPayments, pays its order and is answered 200');
    supcheckout_cert_assert(get_option(WebhookDiagnostics::OPTION) === false, $sig_route . ': an unsigned notification stores nothing about signatures');
    foreach (array(
        'wrong' => WebhookSignature::MISMATCH,
        'expired' => WebhookSignature::EXPIRED,
        'malformed' => WebhookSignature::MALFORMED,
        'no_signature' => WebhookSignature::UNSIGNED,
        'body_changed' => WebhookSignature::MISMATCH,
        'other_order' => WebhookSignature::OTHER_ORDER,
        'valid' => WebhookSignature::VALID,
    ) as $sig_form => $sig_expected_result) {
        $sig_orders[] = $sig_order = supcheckout_sig_order();
        $sig_result = supcheckout_sig_deliver($sig_order, $sig_route, $sig_form, $sig_answer);
        supcheckout_cert_assert($sig_result === $sig_unsigned, $sig_route . ': a notification with signature "' . $sig_form . '" gives the same order, notes, metadata, requests, schedule and answer as an unsigned one');
        supcheckout_cert_assert($GLOBALS['supcheckout_sig_result'] === $sig_expected_result, $sig_route . ': signature "' . $sig_form . '" is recognised as ' . $sig_expected_result);
        $sig_status = WebhookDiagnostics::status(get_option(WebhookDiagnostics::OPTION), time());
        supcheckout_cert_assert(($sig_status['valid_at'] > 0) === ($sig_form === 'valid'), $sig_route . ': after signature "' . $sig_form . '" the last valid time is ' . ($sig_form === 'valid' ? 'known' : 'still unknown'));
    }
    $sig_check = Checks::webhook_signature(Environment::from_wordpress(), array());
    supcheckout_cert_assert($sig_check['result'] === 'pass' && $sig_check['data']['last_valid_at'] === $sig_status['valid_at'], $sig_route . ': the setup check shows the last valid notification');
    delete_option(WebhookDiagnostics::OPTION);
}

// --- The legacy adapter is not the notification route: a signature is not even looked at. ---
$sig_orders[] = $sig_order = supcheckout_sig_order();
$sig_result = supcheckout_sig_deliver($sig_order, 'adapter', 'valid', $sig_answer);
supcheckout_cert_assert($sig_result === $sig_unsigned && get_option(WebhookDiagnostics::OPTION) === false, 'the legacy adapter processes a signed notification like an unsigned one and stores nothing');

// --- The setup checks read the option the real gateway reads. ---
supcheckout_cert_assert($sig_gateway->get_option_key() === Keys::settings_option_names()[0], 'the setup checks and the gateway use the same settings option');
supcheckout_cert_assert(Checks::settings(Environment::from_wordpress()) === (array) get_option($sig_gateway->get_option_key(), array()), 'the setup checks read the settings of the gateway');

// --- Only a changed Secret Key (HMAC) ends the warning. ---
$sig_settings_name = supcheckout_cert_identity()['settings'];
$sig_settings = get_option($sig_settings_name);
$sig_warning = array('valid_at' => 0, 'failed_at' => time(), 'failures' => 3, 'reason' => 'mismatch', 'unknown_at' => 0);
update_option(WebhookDiagnostics::OPTION, $sig_warning, false);
update_option($sig_settings_name, array('title' => 'Webhook signature certification', 'hmac_signature_key' => 'first') + (array) $sig_settings);
update_option(WebhookDiagnostics::OPTION, $sig_warning, false);
update_option($sig_settings_name, array('title' => 'Another title', 'hmac_signature_key' => 'first') + (array) $sig_settings);
supcheckout_cert_assert(get_option(WebhookDiagnostics::OPTION) === $sig_warning, 'saving other gateway settings keeps the warning');
supcheckout_cert_assert(Checks::webhook_signature(Environment::from_wordpress(), array())['code'] === 'webhook_signature_unconfirmed', 'the setup check warns');
update_option($sig_settings_name, array('title' => 'Another title', 'hmac_signature_key' => 'second') + (array) $sig_settings);
supcheckout_cert_assert(Checks::webhook_signature(Environment::from_wordpress(), array())['code'] === 'no_signed_notification', 'a changed Secret Key (HMAC) ends the warning');
if ($sig_settings === false) {
    delete_option($sig_settings_name);
} else {
    update_option($sig_settings_name, $sig_settings);
}
delete_option(WebhookDiagnostics::OPTION);

// --- Notifications while the keys are missing or wrong, and the check after the correction. ---
function supcheckout_sig_waiting_checks() {
    return count(as_get_scheduled_actions(array('hook' => ReconciliationSweep::HOOK, 'args' => array('credentials'), 'group' => 'supcheckout', 'status' => 'pending', 'per_page' => 5), 'ids'));
}
$sig_right = array('api_key' => 'webhook-signature-key-' . wp_generate_password(8, false), 'hmac_signature_key' => SUPCHECKOUT_SIG_SECRET, 'test_mode' => 'no') + (array) $sig_settings;
$sig_test_mode = $sig_gateway->testMode;
$sig_save = static function (array $changes) use ($sig_settings_name, $sig_right, $sig_gateway) {
    update_option($sig_settings_name, $changes + $sig_right);
    list($sig_gateway->apiKey, $sig_gateway->hmacSecret, $sig_gateway->testMode) = array_values(array_merge(array('api_key' => '', 'hmac_signature_key' => '', 'test_mode' => ''), array_intersect_key($changes + $sig_right, array('api_key' => 1, 'hmac_signature_key' => 1, 'test_mode' => 1))));
};
foreach (array(
    'no Secret Key' => array(array('hmac_signature_key' => ''), ''),
    'no API key' => array(array('api_key' => ''), ''),
    'INVALID_SIGNATURE' => array(array('hmac_signature_key' => 'a-wrong-secret'), '{"status":false,"message":"INVALID_SIGNATURE"}'),
    'a plain 401' => array(array('api_key' => 'a-wrong-key'), '{"status":false,"message":"Unauthenticated."}'),
) as $sig_case => list($sig_wrong, $sig_refusal)) {
    supcheckout_sig_fresh_minute();
    $sig_save($sig_wrong);
    as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
    delete_option(WebhookDiagnostics::OPTION);
    $GLOBALS['supcheckout_sig_refusal'] = $sig_refusal;
    $sig_held = array();
    foreach (array('none', 'valid', 'wrong') as $sig_form) {
        $sig_orders[] = $sig_order = supcheckout_sig_order();
        $sig_held[$sig_order] = supcheckout_sig_deliver($sig_order, Keys::CALLBACK_ROUTE, $sig_form, $sig_answer);
        supcheckout_cert_assert($sig_held[$sig_order]['status'] === 'pending' && count($sig_held[$sig_order]['requests']) === ($sig_refusal === '' ? 0 : 1), $sig_case . ': the order of a notification with signature "' . $sig_form . '" stays pending');
        supcheckout_cert_assert($sig_held[$sig_order] === reset($sig_held), $sig_case . ': signature "' . $sig_form . '" leaves the same order and answer as an unsigned notification');
        supcheckout_cert_assert(apply_filters('woocommerce_cancel_unpaid_order', true, wc_get_order($sig_order)) === false, $sig_case . ': WooCommerce does not cancel the order of signature "' . $sig_form . '"');
    }
    $sig_state = get_option(WebhookDiagnostics::OPTION);
    supcheckout_cert_assert($sig_state === false || $sig_state['failures'] === 0, $sig_case . ': nothing counts as a failed notification signature');
    supcheckout_cert_assert(supcheckout_sig_waiting_checks() === 0, $sig_case . ': no check waits yet');
    update_option(WebhookDiagnostics::OPTION, $sig_warning, false);

    $GLOBALS['supcheckout_sig_refusal'] = '';
    $sig_save(array());
    supcheckout_cert_assert(supcheckout_sig_waiting_checks() === 1, $sig_case . ': the correction schedules one check');
    supcheckout_cert_assert((get_option(WebhookDiagnostics::OPTION) === $sig_warning) === !isset($sig_wrong['hmac_signature_key']), $sig_case . ': only another Secret Key (HMAC) ends the signature warning');
    $sig_state = get_option(WebhookDiagnostics::OPTION);
    $sig_save(array('title' => 'Another title again'));
    supcheckout_cert_assert(supcheckout_sig_waiting_checks() === 1 && get_option(WebhookDiagnostics::OPTION) === $sig_state, $sig_case . ': another title changes neither');

    $GLOBALS['supcheckout_sig'] = array('requests' => array());
    do_action(ReconciliationSweep::HOOK, 'credentials');
    supcheckout_cert_assert(count($GLOBALS['supcheckout_sig']['requests']) === count($sig_held), $sig_case . ': the check asks once about each order');
    foreach (array_keys($sig_held) as $sig_order) {
        $sig_paid = supcheckout_sig_state($sig_order);
        supcheckout_cert_assert(in_array($sig_paid['status'], wc_get_is_paid_statuses(), true) && $sig_paid['transaction'] === 'pay-sig-{id}', $sig_case . ': the check after the correction pays the held order');
    }
    supcheckout_cert_assert(get_option(WebhookDiagnostics::OPTION) === $sig_state, $sig_case . ': that check says nothing about a notification signature');
}
if ($sig_settings === false) {
    delete_option($sig_settings_name);
} else {
    update_option($sig_settings_name, $sig_settings);
}
as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
delete_option(WebhookDiagnostics::OPTION);
$sig_gateway->hmacSecret = SUPCHECKOUT_SIG_SECRET;
$sig_gateway->testMode = $sig_test_mode;

// --- A flood of made-up callbacks. ---
supcheckout_sig_fresh_minute();
$sig_gateway->apiKey = 'webhook-signature-flood-key-' . wp_generate_password(8, false);
$sig_before = supcheckout_sig_slots();
for ($sig_i = 0; $sig_i < 60; $sig_i++) {
    StatusRateGate::acquire($sig_gateway, 'webhook');
}
$sig_orders[] = $sig_order = supcheckout_sig_order();
$sig_result = supcheckout_sig_deliver($sig_order, Keys::CALLBACK_ROUTE, 'wrong', $sig_answer);
supcheckout_cert_assert($sig_result['requests'] === array() && $sig_result['status'] === 'pending' && in_array(true, $sig_result['scheduled'], true), 'after a flood a made-up signature waits for its re-check, like an unsigned notification');
$sig_orders[] = $sig_order = supcheckout_sig_order();
$sig_result = supcheckout_sig_deliver($sig_order, Keys::CALLBACK_ROUTE, 'valid', $sig_answer);
supcheckout_cert_assert(count($sig_result['requests']) === 1 && in_array($sig_result['status'], wc_get_is_paid_statuses(), true), 'after a flood a signed notification still pays its order at once');
for ($sig_i = 0; $sig_i < 60; $sig_i++) {
    StatusRateGate::acquire($sig_gateway, StatusRateGate::SIGNED_WEBHOOK);
}
supcheckout_cert_assert(StatusRateGate::acquire($sig_gateway, 'reconcile'), 'signed notifications leave slots for the re-checks');
for ($sig_i = 0; $sig_i < 60; $sig_i++) {
    StatusRateGate::acquire($sig_gateway, 'reconcile');
}
supcheckout_cert_assert(supcheckout_sig_slots() - $sig_before === 30, 'all sources together never pass 30 status checks a minute');

// --- Every order is in the proven storage. ---
global $wpdb;
$sig_ids = implode(',', array_map('intval', $sig_orders));
$sig_in_posts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND ID IN ({$sig_ids})");
$sig_in_hpos = $sig_hpos ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN ({$sig_ids})") : 0;
supcheckout_cert_note('orders: wc_orders=' . $sig_in_hpos . ' posts=' . $sig_in_posts . ' of ' . count($sig_orders));
supcheckout_cert_assert(($sig_hpos ? $sig_in_hpos : $sig_in_posts) === count($sig_orders), 'every order of this run is in the active order storage');

remove_filter('pre_http_request', $sig_provider, 10);
list($sig_gateway->apiKey, $sig_gateway->hmacSecret, $_SERVER, $_GET, $_POST, $_REQUEST) = $sig_saved;
delete_option(WebhookDiagnostics::OPTION);
foreach ($sig_orders as $sig_order) {
    foreach (Keys::cron_hook_names('simplixpay_upayments_reconcile_order') as $sig_hook) {
        wp_clear_scheduled_hook($sig_hook, array($sig_order));
    }
    wc_get_order($sig_order)->delete(true);
}
supcheckout_cert_note('webhook signature runtime certification complete');
