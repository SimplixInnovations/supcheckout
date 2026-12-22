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
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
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
$sig_saved = array($sig_gateway->apiKey, $sig_gateway->hmacSecret, $_SERVER, $_GET, $_POST);
$sig_gateway->apiKey = 'webhook-signature-certification-key';
$sig_gateway->hmacSecret = SUPCHECKOUT_SIG_SECRET;
delete_option(WebhookDiagnostics::OPTION);

$GLOBALS['supcheckout_sig'] = array('order' => null, 'requests' => array());
$sig_provider = static function ($preempt, $args, $url) {
    $order = wc_get_order($GLOBALS['supcheckout_sig']['order']);
    $GLOBALS['supcheckout_sig']['requests'][] = $args['method'] . ' ' . $url;
    return array(
        'headers' => array(),
        'body' => wp_json_encode(array('status' => true, 'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-sig',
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
 * @param string $route    WC-API route.
 * @param string $form     none, valid, wrong, expired, malformed, other_order or body_changed.
 * @return array<string, mixed> Everything the notification could change, without IDs and times.
 */
function supcheckout_sig_deliver($order_id, $route, $form, callable $answer) {
    // The address checkout sends: CheckoutOrchestrator adds wc_order_id to WooCommerce's URL.
    $url = add_query_arg('wc_order_id', (string) $order_id, WC()->api_request_url($route));
    $signed_url = $form === 'other_order' ? add_query_arg('wc_order_id', (string) ($order_id + 1), WC()->api_request_url($route)) : $url;
    $body = 'track_id=track-sig&requested_order_id=sig-attempt&result=CAPTURED&gateway_response={"result":"CAPTURED"}&trn_udf=طلب a+b 100%&isTerminalStatus=1';
    $time = (string) (time() - ($form === 'expired' ? 61 : 0));
    $signature = base64_encode(hash_hmac('sha256', $time . 'POST' . $signed_url . $body, SUPCHECKOUT_SIG_SECRET, true));

    $path = (string) preg_replace('~^https?://[^/]+~i', '', $url);
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
    parse_str($body, $fields);
    $_GET = wp_slash($query);
    $_POST = wp_slash($fields);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = wp_slash($path);
    $_SERVER['HTTP_HOST'] = 'proxy.invalid';
    unset($_SERVER['HTTP_X_TIMESTAMP'], $_SERVER['HTTP_X_SIGNATURE']);
    if ($form !== 'none') {
        $_SERVER['HTTP_X_TIMESTAMP'] = $time;
        $_SERVER['HTTP_X_SIGNATURE'] = $form === 'wrong' ? base64_encode(str_repeat('x', 32)) : ($form === 'malformed' ? "it's not a signature" : $signature);
    }

    $GLOBALS['supcheckout_sig'] = array('order' => $order_id, 'requests' => array());
    SUPCheckout_Test_Php_Input::set($form === 'body_changed' ? str_replace('a+b', 'a b', $body) : $body);
    add_filter('status_header', $answer, 10, 2);
    $code = 'none';
    try {
        do_action('woocommerce_api_' . $route);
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
    foreach (array('wrong', 'expired', 'malformed', 'body_changed', 'other_order', 'valid') as $sig_form) {
        $sig_orders[] = $sig_order = supcheckout_sig_order();
        $sig_result = supcheckout_sig_deliver($sig_order, $sig_route, $sig_form, $sig_answer);
        supcheckout_cert_assert($sig_result === $sig_unsigned, $sig_route . ': a notification with signature "' . $sig_form . '" gives the same order, notes, metadata, requests, schedule and answer as an unsigned one');
        $sig_status = WebhookDiagnostics::status(get_option(WebhookDiagnostics::OPTION));
        supcheckout_cert_assert(($sig_status['valid_at'] > 0) === ($sig_form === 'valid'), $sig_route . ': signature "' . $sig_form . '" ' . ($sig_form === 'valid' ? 'is recognised as valid' : 'is not taken for valid'));
    }
    $sig_check = Checks::webhook_signature(Environment::from_wordpress());
    supcheckout_cert_assert($sig_check['result'] === 'pass' && $sig_check['data']['last_valid_at'] === $sig_status['valid_at'], $sig_route . ': the setup check shows the last valid notification');
    delete_option(WebhookDiagnostics::OPTION);
}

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
list($sig_gateway->apiKey, $sig_gateway->hmacSecret, $_SERVER, $_GET, $_POST) = $sig_saved;
delete_option(WebhookDiagnostics::OPTION);
foreach ($sig_orders as $sig_order) {
    foreach (Keys::cron_hook_names('simplixpay_upayments_reconcile_order') as $sig_hook) {
        wp_clear_scheduled_hook($sig_hook, array($sig_order));
    }
    wc_get_order($sig_order)->delete(true);
}
supcheckout_cert_note('webhook signature runtime certification complete');
