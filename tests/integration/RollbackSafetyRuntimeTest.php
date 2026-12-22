<?php
/**
 * Real-WooCommerce rollback safety: one order that another plugin's hook keeps from being
 * saved (no live provider, no takeover of the store's own records).
 *
 * M1 the order is named and a rerun completes: a PHP Error stops the rollback before the
 * switch back, an exception WooCommerce catches only leaves the clean-up open for that order.
 * M3 a value that did not arrive under the old name keeps its copy until it does. M2 a payment for an order that still carries the
 * other gateway name while the store is `rolled_back` is recorded by the callback, the hourly
 * re-check and the lost-notification lookup. Runs on the order storage of the store, and puts
 * the takeover state, the options and the billing rows back.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\Onboarding;
use Simplixi\SUPCheckout\Takeover\RollbackSystem;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Takeover\WordPressCutoverSystem;

if (!class_exists('Simplixi\SUPCheckout\Gateway\Gateway')) {
    require_once dirname(__DIR__, 2) . '/supcheckout.php';
    \Simplixi\SUPCheckout\Bootstrap\Requirements::check_woocommerce();
}

/** The real system with a clock that sleep() advances, so the 120 s settle time costs nothing. */
final class SUPCheckout_Cert_Fast_System implements RollbackSystem {
    /** @var callable|null function (string $step): void. */
    public $on_step = null;
    private $real;
    private $slept = 0;

    public function __construct() {
        $this->real = new WordPressCutoverSystem();
    }
    public function cron_events() {
        return $this->real->cron_events();
    }
    public function schedule_event($timestamp, $hook, array $args, $schedule) {
        return $this->real->schedule_event($timestamp, $hook, $args, $schedule);
    }
    public function unschedule_event($timestamp, $hook, array $args) {
        return $this->real->unschedule_event($timestamp, $hook, $args);
    }
    public function official_plugin() {
        return $this->real->official_plugin();
    }
    public function installed_official_plugins() {
        return $this->real->installed_official_plugins();
    }
    public function now() {
        return $this->real->now() + $this->slept;
    }
    public function sleep($seconds) {
        $this->slept += (int) $seconds;
    }
    public function purge_caches() {
        return $this->real->purge_caches();
    }
    public function reached($step) {
        if ($this->on_step !== null) {
            call_user_func($this->on_step, $step);
        }
    }
}

function supcheckout_rs_options() {
    global $wpdb;
    $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'supcheckout\\_%' OR option_name = 'woocommerce_supcheckout_settings'", ARRAY_A);
    return array_column($rows, 'option_value', 'option_name');
}

function supcheckout_rs_state($status) {
    supcheckout_cert_store_option_raw(TakeoverState::OPTION, (string) wp_json_encode(array('status' => $status, 'cut_over_at' => time() - DAY_IN_SECONDS, 'cursor' => 0, 'totals' => array())));
    wp_cache_flush();
    TakeoverState::refresh();
}

function supcheckout_rs_order($method, $status = 'pending') {
    $product = new WC_Product_Simple();
    $product->set_name('Rollback safety');
    $product->set_regular_price('5');
    $product->save();
    $GLOBALS['supcheckout_rs_products'][] = $product->get_id();
    $order = wc_create_order();
    $GLOBALS['supcheckout_rs_orders'][] = $order->get_id();
    $order->add_product($product, 1);
    $order->set_payment_method($method);
    $order->set_currency('KWD');
    $order->calculate_totals();
    Keys::update_order_meta($order, 'UPayments_order_id', 'rs-' . $order->get_id());
    $order->set_status($status);
    $order->save();
    return $order->get_id();
}

/** @return array Onboarding::rewind() outcome data: reason, blocked order IDs and lines. */
function supcheckout_rs_rollback($on_step = null) {
    wp_cache_flush();
    $system = new SUPCheckout_Cert_Fast_System();
    $system->on_step = $on_step;
    $outcome = Onboarding::from_wordpress()->rewind('rollback', $system);
    $report = $outcome->data()['result']['report'];
    supcheckout_cert_note('rollback: ' . wp_json_encode(array($outcome->reason(), isset($report['blocked']) ? $report['blocked'] : null)));
    TakeoverState::refresh();
    return array(
        'reason' => $outcome->reason(),
        'orders' => isset($report['blocked']['orders']) ? $report['blocked']['orders'] : null,
        'lines' => implode("\n", $outcome->lines()),
    );
}

global $wpdb;
$legacy_table = $wpdb->prefix . array_keys(Keys::tables())[0];
$new_table = $wpdb->prefix . array_values(Keys::tables())[0];
$state_before = TakeoverState::get()['status'];
supcheckout_cert_assert(!TakeoverState::is_cut_over(), 'the store is not switched before this test: ' . $state_before);
CycleClaim::maybe_install();
$options_before = supcheckout_rs_options();
$rows_before = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i', $legacy_table), ARRAY_A);
$new_table_existed = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new_table))) !== null;
$wpdb->query($wpdb->prepare('DELETE FROM %i', $legacy_table));

$GLOBALS['supcheckout_rs_orders'] = array();
$GLOBALS['supcheckout_rs_products'] = array();
$GLOBALS['supcheckout_rs_broken'] = array();
// Another plugin's hook: 'error' leaves WooCommerce's save(), 'exception' is caught by it.
add_action('woocommerce_before_order_object_save', static function ($order) {
    $broken = $GLOBALS['supcheckout_rs_broken'];
    if (!isset($broken[$order->get_id()])) {
        return;
    }
    if ($broken[$order->get_id()] === 'error') {
        throw new TypeError('Jane Doe');
    }
    throw new Exception('Jane Doe');
});
$logged = array();
add_filter('woocommerce_logger_log_message', static function ($message, $level, $context) use (&$logged) {
    if (isset($context['source']) && $context['source'] === 'supcheckout-takeover') {
        // WooCommerce filters the message once per log handler.
        $logged = array_values(array_unique(array_merge($logged, array($message))));
    }
    return $message;
}, 10, 3);

// --- M1: an order placed after the switch cannot be saved. ---
foreach (array('error', 'exception') as $kind) {
    supcheckout_rs_state('cut_over');
    CycleClaim::maybe_install();
    $good = supcheckout_rs_order('supcheckout', 'processing');
    $bad = supcheckout_rs_order('supcheckout', 'processing');
    $later = supcheckout_rs_order('supcheckout', 'processing');
    $GLOBALS['supcheckout_rs_broken'] = array($bad => $kind);
    for ($run = 1; $run <= 2; $run++) {
        $logged = array();
        $first = supcheckout_rs_rollback();
        supcheckout_cert_assert($first['reason'] === ($kind === 'error' ? 'back_sync_mismatch' : 'removal_unsettled'), "M1 $kind run $run: " . $first['reason']);
        supcheckout_cert_assert(TakeoverState::get()['status'] === ($kind === 'error' ? TakeoverState::CUT_OVER : TakeoverState::ROLLED_BACK), "M1 $kind run $run: only an Error stops before the switch back");
        supcheckout_cert_assert($first['orders'] === array('count' => 1, 'ids' => array($bad), 'exceptions' => $kind === 'error' ? array('TypeError') : array()), "M1 $kind run $run: it names the order");
        supcheckout_cert_assert(strpos($first['lines'], 'next: ') !== false && strpos($first['lines'], 'Jane') === false, "M1 $kind run $run: the next step is printed, the exception message is not");
        supcheckout_cert_assert(count($logged) === 1 && strpos($logged[0], (string) $bad) !== false && strpos($logged[0], 'Jane') === false, "M1 $kind run $run: the WooCommerce log names it: " . wp_json_encode($logged));
        supcheckout_cert_assert(Keys::is_our_gateway('supcheckout') && Keys::is_our_gateway('upayments'), "M1 $kind run $run: the store serves both names");
        supcheckout_cert_assert(wc_get_order($bad)->get_meta('_supcheckout_provider_order_id') === 'rs-' . $bad, "M1 $kind run $run: the order keeps its copies");
        $cleaned = $kind === 'error' ? 'rs-' . $later : '';
        supcheckout_cert_assert(wc_get_order($later)->get_payment_method() === 'upayments' && wc_get_order($later)->get_meta('_supcheckout_provider_order_id') === $cleaned, "M1 $kind run $run: the orders after it are done");
    }
    $GLOBALS['supcheckout_rs_broken'] = array();
    $again = supcheckout_rs_rollback();
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::PREFLIGHT_OK && $again['orders'] === null, "M1 $kind: a rerun completes");
    foreach (array($good, $bad, $later) as $order_id) {
        $order = wc_get_order($order_id);
        supcheckout_cert_assert($order->get_payment_method() === 'upayments' && $order->get_meta('UPayments_order_id') === 'rs-' . $order_id && $order->get_meta('_supcheckout_provider_order_id') === '', "M1 $kind: order $order_id is back under the old names");
    }
}

// --- M3: a value that exists only under the new name, and a save that is lost. ---
supcheckout_rs_state('cut_over');
$only_new = supcheckout_rs_order('upayments', 'processing');
$order = wc_get_order($only_new);
$order->delete_meta_data('UPayments_order_id');
$order->update_meta_data('_supcheckout_provider_order_id', 'rs-only-new');
$order->save();
$GLOBALS['supcheckout_rs_broken'] = array($only_new => 'exception');
$first = supcheckout_rs_rollback();
supcheckout_cert_assert($first['reason'] === 'removal_unsettled' && $first['orders']['ids'] === array($only_new), 'M3: a value that did not arrive leaves the clean-up open');
supcheckout_cert_assert(wc_get_order($only_new)->get_meta('_supcheckout_provider_order_id') === 'rs-only-new', 'M3: its copy is kept');
$GLOBALS['supcheckout_rs_broken'] = array();
supcheckout_rs_rollback();
$order = wc_get_order($only_new);
supcheckout_cert_assert($order->get_meta('UPayments_order_id') === 'rs-only-new' && $order->get_meta('_supcheckout_provider_order_id') === '', 'M3: the rerun moves the value');

// --- M2: orders of requests that were still running when the store was rolled back. ---
supcheckout_rs_state('cut_over');
$late = array();
$first = supcheckout_rs_rollback(static function ($step) use (&$late) {
    if ($step !== 'orders_synced') {
        return;
    }
    $late = array('callback' => supcheckout_rs_order('supcheckout'), 'recheck' => supcheckout_rs_order('supcheckout'), 'lookup' => supcheckout_rs_order('supcheckout'));
    $order = wc_get_order($late['recheck']);
    Keys::update_order_meta($order, '_simplixpay_upayments_unverified_track_v1', 'trk' . $late['recheck']);
    Keys::update_order_meta($order, '_simplixpay_upayments_unverified_requested_v1', 'rs-' . $late['recheck']);
    $order->save();
    $order = wc_get_order($late['lookup']);
    ChargeLookup::remember($order, 'rs-' . $late['lookup'], array('session' => null, 'track' => 'trk' . $late['lookup']), time() - HOUR_IN_SECONDS);
    $order->save();
    $GLOBALS['supcheckout_rs_broken'] = array($late['callback'] => 'error', $late['recheck'] => 'exception', $late['lookup'] => 'exception');
});
supcheckout_cert_assert($first['reason'] === 'removal_incomplete' && $first['orders']['ids'] === array_values($late), 'M2: the clean-up names the orders');
supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::ROLLED_BACK, 'M2: the store is rolled back');
foreach ($late as $path => $order_id) {
    supcheckout_cert_assert(wc_get_order($order_id)->get_payment_method() === 'supcheckout', "M2 $path: the order still carries the other name");
}
$GLOBALS['supcheckout_rs_broken'] = array();
add_filter('pre_http_request', static function ($preempt, $args, $url) use ($late) {
    preg_match('/trk(\d+)/', (string) $url, $m);
    $order = isset($m[1]) ? wc_get_order((int) $m[1]) : false;
    if (!$order) {
        return new WP_Error('blocked', 'no provider traffic');
    }
    $tx = array('result' => 'CAPTURED', 'track_id' => 'trk' . $m[1], 'merchant_requested_order_id' => 'rs-' . $m[1], 'total_price' => wc_format_decimal($order->get_total(), 3),
        'currency_type' => 'KWD', 'payment_id' => 'pay' . $m[1], 'payment_type' => 'cc', 'reference' => $m[1], 'isTerminalStatus' => true);
    return array('headers' => array(), 'body' => wp_json_encode(array('status' => true, 'data' => array('transaction' => $tx))), 'response' => array('code' => 201, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
}, 99, 3);
$gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
supcheckout_cert_assert($gateway instanceof \Simplixi\SUPCheckout\Gateway\Gateway, 'M2: the gateway is registered');
$gateway->hmacSecret = 'rs-certification-hmac-secret';
if (empty($gateway->apiKey)) {
    $gateway->apiKey = 'rs-certification-key';
}
$paid = static function ($path) use ($late) {
    $order = wc_get_order($late[$path]);
    return $order->is_paid() && $order->get_transaction_id() === 'pay' . $late[$path] && $order->get_payment_method() === 'supcheckout';
};
$outcome = PaymentLifecycle::route_callback($gateway, wc_get_order($late['callback']), 'trk' . $late['callback'], 'rs-' . $late['callback'], 'webhook');
supcheckout_cert_assert($paid('callback'), 'M2: the callback records the payment at once: ' . wp_json_encode($outcome));
ReconciliationSweep::run();
supcheckout_cert_assert($paid('recheck'), 'M2: the hourly re-check records the payment');
supcheckout_cert_assert($paid('lookup'), 'M2: the lost-notification lookup records the payment');
supcheckout_rs_rollback();
supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::PREFLIGHT_OK, 'M2: the rerun completes');
foreach ($late as $path => $order_id) {
    $order = wc_get_order($order_id);
    supcheckout_cert_assert($order->is_paid() && $order->get_transaction_id() === 'pay' . $order_id && $order->get_payment_method() === 'upayments', "M2 $path: still paid, now under upayments");
    supcheckout_cert_assert($order->get_meta('UPayments_order_id') === 'rs-' . $order_id, "M2 $path: the provider order ID is kept");
}

// --- Put the store back. ---
foreach ($GLOBALS['supcheckout_rs_orders'] as $order_id) {
    $order = wc_get_order($order_id);
    if ($order) {
        $order->delete(true);
    }
}
foreach ($GLOBALS['supcheckout_rs_products'] as $product_id) {
    wp_delete_post($product_id, true);
}
foreach (array_diff_key(supcheckout_rs_options(), $options_before) as $name => $value) {
    delete_option($name);
}
foreach ($options_before as $name => $value) {
    supcheckout_cert_store_option_raw($name, maybe_unserialize($value));
}
foreach ($rows_before as $row) {
    $wpdb->insert($legacy_table, $row);
}
if (!$new_table_existed) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $new_table));
}
wp_cache_flush();
TakeoverState::refresh();
supcheckout_cert_assert(TakeoverState::get()['status'] === $state_before, 'the takeover state is back to ' . $state_before);
supcheckout_cert_assert(count($wpdb->get_results($wpdb->prepare('SELECT 1 FROM %i', $legacy_table))) === count($rows_before), 'the billing rows are back');

supcheckout_cert_note('Rollback safety certification complete.');
