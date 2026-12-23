<?php
/**
 * Orders, gateway, WP-Cron and wc_get_orders() for the lost-callback tests. Load it from a
 * test that runs in a separate process, after wordpress-payment-runtime.php.
 *
 * An order keeps saved state apart from the object: wc_get_order() gives a new object with
 * the saved state only, as WooCommerce does, so a change that is never saved is lost.
 */

final class SUPCheckout_Test_Lost_Callback_Order {
    /** @var array<int,array<string,mixed>> Saved orders by ID. */
    public static $saved = array();
    /** @var callable|null Runs in payment_complete() with the order, as WooCommerce's hooks do. */
    public static $on_complete = null;
    /** @var int|null How many more saves reach the database before the process is killed; null for all. */
    public static $saves_left = null;
    /** @var list<int> Orders another plugin stops from being saved. */
    public static $refuse_save = array();
    /** @var bool Whether add_order_note() throws, as a failing comment hook does. */
    public static $notes_throw = false;

    private $state;
    private $changed = array();

    public static function create($id, $requested, array $state = array()) {
        self::$saved[$id] = $state + array(
            'id' => (int) $id,
            'status' => 'pending',
            'payment_method' => 'upayments',
            'transaction_id' => '',
            'created' => time() - 3600,
            'meta' => array(),
            'notes' => array(),
            'completed_with' => array(),
        );
        self::$saved[$id]['meta'] += array('UPayments_order_id' => $requested);
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][$id]['_order_total'] = '10.000';
    }

    public function __construct($id) { $this->state = self::$saved[$id]; }

    public function get_id() { return $this->state['id']; }
    public function get_status() { return $this->state['status']; }
    public function get_payment_method() { return $this->state['payment_method']; }
    public function get_currency() { return 'KWD'; }
    public function get_total($context = 'view') { return '10.000'; }
    public function get_transaction_id() { return $this->state['transaction_id']; }
    public function get_date_created() { return new DateTime('@' . $this->state['created']); }
    public function has_status($status) { return in_array($this->state['status'], (array) $status, true); }
    public function is_paid() { return $this->has_status(array('processing', 'completed')); }
    public function needs_payment() { return $this->has_status(array('pending', 'failed')); }
    public function get_meta($key) { return array_key_exists($key, $this->state['meta']) ? $this->state['meta'][$key] : ''; }
    public function meta_exists($key) { return array_key_exists($key, $this->state['meta']); }
    public function update_meta_data($key, $value) {
        $this->state['meta'][$key] = $value;
        $this->changed[$key] = true;
    }
    public function delete_meta_data($key) {
        unset($this->state['meta'][$key]);
        $this->changed[$key] = true;
    }
    /** WooCommerce writes only the meta rows this object changed. */
    public function save() {
        $id = $this->state['id'];
        if (in_array($id, self::$refuse_save, true)) {
            return $id;
        }
        if (self::$saves_left !== null && --self::$saves_left < 0) {
            return $id;
        }
        foreach (array_keys($this->changed) as $key) {
            if (array_key_exists($key, $this->state['meta'])) {
                self::$saved[$id]['meta'][$key] = $this->state['meta'][$key];
            } else {
                unset(self::$saved[$id]['meta'][$key]);
            }
        }
        $this->changed = array();
        foreach (array('status', 'transaction_id', 'completed_with') as $field) {
            self::$saved[$id][$field] = $this->state[$field];
        }
        return $id;
    }
    public function add_order_note($note, $customer = 0) {
        if (self::$notes_throw) {
            throw new RuntimeException('the note was refused');
        }
        self::$saved[$this->state['id']]['notes'][] = (string) $note;
    }
    public function set_transaction_id($id) { $this->state['transaction_id'] = (string) $id; }
    public function payment_complete($transaction_id = '') {
        $this->state['completed_with'][] = (string) $transaction_id;
        $this->state['transaction_id'] = (string) $transaction_id;
        $this->state['status'] = 'processing';
        $this->save();
        if (self::$on_complete !== null) {
            (self::$on_complete)($this);
        }
    }
    public function update_status($status, $note = '') {
        $this->state['status'] = $status;
        $this->add_order_note($note);
        $this->save();
    }
}

/** The order list wc_get_order() reads (supcheckout_test_status_orders), always a fresh object. */
final class SUPCheckout_Test_Lost_Callback_Store implements ArrayAccess {
    public function offsetExists($id): bool { return isset(SUPCheckout_Test_Lost_Callback_Order::$saved[$id]); }
    public function offsetGet($id): mixed { return new SUPCheckout_Test_Lost_Callback_Order($id); }
    public function offsetSet($id, $order): void { throw new LogicException('use create()'); }
    public function offsetUnset($id): void { unset(SUPCheckout_Test_Lost_Callback_Order::$saved[$id]); }
}

final class SUPCheckout_Test_Lost_Callback_Gateway {
    public $id = 'upayments';
    public $apiKey = 'test-api-key-secret';
    public $hmacSecret = 'test-hmac-secret';
    public $sandbox = true;
    public function getMode() { return $this->sandbox; }
    public function getAPIUrl($route = '') { return 'https://sandboxapi.upayments.com/api/v1/' . $route; }
    public function getCurrencyCode($currency) { return strtoupper((string) $currency); }
    public function getIsOrderComplete() { return false; }
}

final class SUPCheckout_Test_Lost_Callback_WC {
    public $gateway;
    /** @var bool Whether another plugin's gateway class throws while WooCommerce loads them all. */
    public $gateways_throw = false;
    public $session = null;
    public $cart = null;
    public function __construct() { $this->gateway = new SUPCheckout_Test_Lost_Callback_Gateway(); }
    public function payment_gateways() {
        if ($this->gateways_throw) {
            throw new Error('another gateway is broken');
        }
        return new class($this->gateway) {
            private $gateway;
            public function __construct($gateway) { $this->gateway = $gateway; }
            public function payment_gateways() { return $this->gateway === null ? array() : array('upayments' => $this->gateway); }
        };
    }
}

/** After the takeover only SUPCheckout's own gateway class counts (Keys::find_gateway_id()). */
function supcheckout_test_load_own_gateway() {
    if (!class_exists('WC_Payment_Gateway', false)) {
        class_alias(stdClass::class, 'WC_Payment_Gateway');
    }
    $gateway = (new ReflectionClass(\Simplixi\SUPCheckout\Gateway\Gateway::class))->newInstanceWithoutConstructor();
    $gateway->apiKey = 'test-api-key-secret';
    $gateway->hmacSecret = 'test-hmac-secret';
    $gateway->testMode = 'yes';
    WC()->gateway = $gateway;
}

function supcheckout_test_reset_lost_callback() {
    supcheckout_test_reset_payment_runtime();
    supcheckout_test_reset_wp_options();
    supcheckout_test_reset_wp_http();
    SUPCheckout_Test_Lost_Callback_Order::$saved = array();
    SUPCheckout_Test_Lost_Callback_Order::$on_complete = null;
    SUPCheckout_Test_Lost_Callback_Order::$notes_throw = false;
    SUPCheckout_Test_Lost_Callback_Order::$saves_left = null;
    SUPCheckout_Test_Lost_Callback_Order::$refuse_save = array();
    $GLOBALS['supcheckout_test_status_orders'] = new SUPCheckout_Test_Lost_Callback_Store();
    $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new SUPCheckout_Test_Lost_Callback_WC();
    $GLOBALS['supcheckout_test_cron'] = array();
    $GLOBALS['supcheckout_test_order_queries'] = array();
    $GLOBALS['supcheckout_test_filters'] = array();
}

if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = array()) {
        $key = $hook . json_encode($args);
        return isset($GLOBALS['supcheckout_test_cron'][$key]) ? $GLOBALS['supcheckout_test_cron'][$key] : false;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = array()) {
        $GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)] = $timestamp;
        return true;
    }
}
if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event($timestamp, $hook, $args = array()) {
        unset($GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)]);
        return true;
    }
}
require_once __DIR__ . '/lost-callback-order-query.php';

supcheckout_test_reset_lost_callback();
