<?php
/**
 * N6 on real WooCommerce: the real Rollback removes one of the two billing copies. A
 * subscription whose copies differ is held afterwards, also when its cycle was not due before.
 * An order that cannot be saved (N7) does not keep the store from going back.
 * The store's own options are put back at the end. No request leaves the store.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\RollbackSystem;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Takeover\WordPressCutoverSystem;

if (!class_exists(\Simplixi\SUPCheckout\Subscription\LegacyProductType::class)) {
    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
}

/** The real system, but waiting takes no time. */
$system = new class() implements RollbackSystem {
    /** @var WordPressCutoverSystem */
    private $real;
    /** @var int */
    private $slept = 0;
    public function __construct() { $this->real = new WordPressCutoverSystem(); }
    public function cron_events() { return $this->real->cron_events(); }
    public function schedule_event($timestamp, $hook, array $args, $schedule) { return $this->real->schedule_event($timestamp, $hook, $args, $schedule); }
    public function unschedule_event($timestamp, $hook, array $args) { return $this->real->unschedule_event($timestamp, $hook, $args); }
    public function official_plugin() { return $this->real->official_plugin(); }
    public function installed_official_plugins() { return $this->real->installed_official_plugins(); }
    public function now() { return $this->real->now() + $this->slept; }
    public function sleep($seconds) { $this->slept += (int) $seconds; }
    public function purge_caches() { return $this->real->purge_caches(); }
    public function reached($step) {}
};

$requests = array();
$block_http = static function ($answer, $args, $url) use (&$requests) {
    $requests[] = $url;
    return new WP_Error('blocked', 'No request leaves this test.');
};
add_filter('pre_http_request', $block_http, 10, 3);

/** @return list<array<string, string>> Every option the rollback may touch. */
$read_options = static function () {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    return $wpdb->get_results($wpdb->prepare(
        'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name IN (%s, %s, %s)',
        $wpdb->options,
        '%supcheckout%',
        '%upay%',
        'cron',
        'woocommerce_gateway_order',
        'woocommerce_default_gateway'
    ), ARRAY_A);
};
$put_back = static function (array $before) use ($read_options) {
    global $wpdb;
    foreach ($read_options() as $row) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $wpdb->delete($wpdb->options, array('option_name' => $row['option_name']));
    }
    foreach ($before as $row) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $wpdb->insert($wpdb->options, $row);
    }
    wp_cache_flush();
    TakeoverState::refresh();
};
$claims = static function ($id) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    return $wpdb->get_results($wpdb->prepare('SELECT state, hold_reason FROM %i WHERE parent_order_id = %d', CycleClaim::table_name(), $id), ARRAY_A);
};
/** One pass with the gate forced open, as the takeover matrix does it. */
$pass = static function ($id, $when) {
    // The gateway takes its identity from the takeover state when it is made.
    WC()->payment_gateways()->payment_gateways = array();
    WC()->payment_gateways()->init();
    $gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
    supcheckout_cert_assert(is_object($gateway), 'the gateway is registered as ' . Keys::gateway_id());
    $gateway->settings['enable_subscriptions'] = 'yes';
    $gateway->apiKey = 'test-key';
    $gateway->hmacSecret = 'test-secret';
    CycleClaim::maybe_install();
    $outcome = new ReflectionProperty(Scheduler::class, 'last_outcome');
    $engine = new ReflectionMethod(Scheduler::class, 'process_one_order');
    if (PHP_VERSION_ID < 80100) {
        $outcome->setAccessible(true);
        $engine->setAccessible(true);
    }
    $outcome->setValue(null, Scheduler::OUTCOME_NOT_ELIGIBLE);
    $engine->invoke(null, wc_get_order($id), new DateTime($when, new DateTimeZone('UTC')), array('source' => 'upayments-cron'));
    return (string) $outcome->getValue();
};
$notes = static function ($id) {
    return array_values(array_filter(wp_list_pluck(wc_get_order_notes(array('order_id' => $id)), 'content'), static function ($text) {
        return strpos($text, 'on hold') !== false;
    }));
};

/** The rows that other certifications leave would stop the rollback (their orders are gone). */
$empty_claims = static function () {
    global $wpdb;
    foreach (Keys::tables() as $legacy => $new) {
        foreach (array($wpdb->prefix . $legacy, $wpdb->prefix . $new) as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
                $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
            }
        }
    }
};

$options_before = $read_options();
$created = array();
$empty_claims();
try {
    update_option(TakeoverState::OPTION, wp_json_encode(array('status' => 'cut_over', 'cut_over_at' => time() - DAY_IN_SECONDS, 'cursor' => 0, 'totals' => new stdClass())));
    TakeoverState::refresh();
    supcheckout_cert_assert(TakeoverState::get()['status'] === 'cut_over', 'the store is cut over');
    CycleClaim::maybe_install();

    $product = supcheckout_cert_new_subscription_product();
    $product->set_name('Rollback Subscription');
    $product->set_regular_price('10.00');
    $product->save();
    $created[] = $product;
    /** @param array<string, string|null> $change Meta key => value, on top of two equal copies. */
    $parent = static function (array $change) use ($product, &$created) {
        $order = wc_create_order();
        $order->add_product($product, 1);
        $order->set_payment_method(Keys::gateway_id());
        $order->set_currency('KWD');
        $order->set_address(array('first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.invalid', 'phone' => '+96550000001'), 'billing');
        $order->calculate_totals();
        $meta = array(
            'UPayments_AutoDeduction' => 'no', '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A', '_upay_last_billed_at' => '2026-11-01 09:00:00',
        );
        foreach ($meta as $key => $value) {
            Keys::update_order_meta($order, $key, $value);
        }
        foreach ($change as $key => $value) {
            $value === null ? $order->delete_meta_data($key) : $order->update_meta_data($key, $value);
        }
        $order->set_date_paid('2026-10-01 09:00:00');
        $order->set_status('processing');
        $order->save();
        $created[] = $order;
        return $order->get_id();
    };
    $later = $parent(array('_supcheckout_last_billed_at' => '2026-12-01 09:00:00'));
    $cancelled = $parent(array('_supcheckout_subscription_status' => 'cancelled'));
    $unreadable = $parent(array('_supcheckout_subscription_status' => array('x')));
    $stuck = $parent(array('_supcheckout_last_billed_at' => '2026-12-01 09:00:00'));
    $after_stuck = $parent(array('_supcheckout_last_billed_at' => '2026-12-01 09:00:00'));
    $only_new = $parent(array('_supcheckout_last_billed_at' => '2026-12-01 09:00:00', '_upay_last_billed_at' => null));
    $equal = $parent(array());
    supcheckout_cert_assert($pass($later, '2026-12-20 09:00:00') === 'not_due' && $claims($later) === array(), 'the cycle is not due before the rollback, so nothing holds it');

    // Another plugin's hook throws before this one order is saved; WooCommerce swallows that.
    $refuse = static function ($order) use ($stuck, $only_new) {
        if (in_array($order->get_id(), array($stuck, $only_new), true)) {
            throw new Exception('third party');
        }
    };
    add_action('woocommerce_before_order_object_save', $refuse);
    $result = (new Rollback(null, $system))->run();
    supcheckout_cert_assert($result['error'] === 'removal_unsettled' && TakeoverState::get()['status'] === 'rolled_back', 'the store is rolled back, only the clean-up is open: ' . wp_json_encode($result));
    supcheckout_cert_assert(in_array('order_meta:' . $stuck . '/_upay_last_billed_at', array_column($result['conflicts'], 'path'), true), 'its difference is reported');
    supcheckout_cert_assert($result['report']['blocked']['orders']['ids'] === array($stuck, $only_new), 'the orders that cannot be saved are named: ' . wp_json_encode($result['report']));
    supcheckout_cert_assert(wc_get_order($only_new)->get_meta('_supcheckout_last_billed_at') === '2026-12-01 09:00:00', 'a date that is only under the new name stays there');
    $order = wc_get_order($stuck);
    supcheckout_cert_assert($order->get_meta('_supcheckout_last_billed_at') === '2026-12-01 09:00:00' && $order->get_meta(BillingStateDivergence::RECORD_META) === '', 'it keeps both copies');
    supcheckout_cert_assert($pass($stuck, '2026-12-22 09:00:00') === 'held', 'and its cycle is held');
    supcheckout_cert_assert(wc_get_order($after_stuck)->get_meta('_supcheckout_last_billed_at') === '', 'the orders after it are cleaned up');
    remove_action('woocommerce_before_order_object_save', $refuse);

    $result = (new Rollback(null, $system))->run();
    supcheckout_cert_assert($result['error'] === null && TakeoverState::get()['status'] === 'preflight_ok', 'the rollback is complete: ' . wp_json_encode($result));
    foreach (array($later, $cancelled, $unreadable, $after_stuck) as $id) {
        $order = wc_get_order($id);
        supcheckout_cert_assert(count($order->get_meta(BillingStateDivergence::RECORD_META, false)) === 1, 'the difference is recorded once');
        supcheckout_cert_assert($order->get_meta('_supcheckout_last_billed_at') === '' && $order->get_meta('_upay_last_billed_at') === '2026-11-01 09:00:00', 'only the copy under the old name is left');
        supcheckout_cert_assert($claims($id) === array(), 'the subscription has no open claim');
        for ($run = 0; $run < 3; $run++) {
            supcheckout_cert_assert($pass($id, '2026-12-22 09:00:00') === 'held', 'the cycle is held');
        }
        supcheckout_cert_assert($claims($id) === array(array('state' => 'held', 'hold_reason' => 'copies_differ')), 'one held claim: ' . wp_json_encode($claims($id)));
        supcheckout_cert_assert(count($notes($id)) === 1 && strpos($notes($id)[0], 'during a switch or a rollback') !== false, 'one note: ' . wp_json_encode($notes($id)));
    }
    supcheckout_cert_assert($requests === array(), 'nothing was sent to UPayments: ' . wp_json_encode($requests));
    supcheckout_cert_assert(count(wc_get_order($stuck)->get_meta(BillingStateDivergence::RECORD_META, false)) === 1 && wc_get_order($stuck)->get_meta('_supcheckout_last_billed_at') === '', 'the order that could not be saved is recorded and cleaned up now');
    supcheckout_cert_assert($pass($stuck, '2026-12-22 09:00:00') === 'held' && count($notes($stuck)) === 1, 'it stays held, with one note');
    $order = wc_get_order($only_new);
    supcheckout_cert_assert($order->get_meta('_upay_last_billed_at') === '2026-12-01 09:00:00' && $order->get_meta('_supcheckout_last_billed_at') === '', 'the date that was only under the new name is moved');
    supcheckout_cert_assert(count($order->get_meta(BillingStateDivergence::RECORD_META, false)) === 1 && $pass($only_new, '2027-01-10 09:00:00') === 'held', 'and its cycle is held');
    $record = json_decode((string) wc_get_order($later)->get_meta(BillingStateDivergence::RECORD_META), true);
    supcheckout_cert_assert($record === array('_upay_last_billed_at' => array(array('2026-11-01 09:00:00'), array('2026-12-01 09:00:00'))), 'the removed date stays readable: ' . wp_json_encode($record));

    supcheckout_cert_assert(wc_get_order($equal)->get_meta(BillingStateDivergence::RECORD_META, false) === array(), 'equal copies record nothing');
    supcheckout_cert_assert($pass($equal, '2026-12-22 09:00:00') !== 'held' && $requests !== array(), 'equal copies hold nothing: the engine goes on to the card lookup');
} finally {
    foreach ($created as $object) {
        $object->delete(true);
    }
    $empty_claims();
    $put_back($options_before);
    remove_filter('pre_http_request', $block_http, 10);
}
echo "Rollback Billing Hold Runtime Certification: PASS\n";
