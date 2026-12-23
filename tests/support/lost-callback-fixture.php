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
    /**
     * @var int|null How many more single writes (an order row, a note, a WP-Cron event) reach
     * the database before the process is killed; null for all.
     */
    public static $writes_left = null;
    /** @var array{0:int,1:callable}|null After how many more single writes another process does its work. */
    public static $meanwhile = null;
    /** @var bool Whether WooCommerce keeps orders in its own tables. */
    public static $hpos = false;
    /**
     * @var bool Whether the rows that exist are written in the opposite order. WooCommerce
     * promises no order for the rows of its own tables.
     */
    public static $reverse_rows = false;
    /** @var int How often an order was saved. */
    public static $saves = 0;
    /** @var int|null The save that throws, as a failing hook does; null for none. */
    public static $throw_at_save = null;
    /** @var string|null The track whose arrival in the queue of checks makes a save throw. */
    public static $throw_when_queued = null;
    /** @var list<int> Orders another plugin stops from being saved. */
    public static $refuse_save = array();
    /** @var bool Whether another plugin stops every save that would change the status of an order. */
    public static $refuse_status = false;
    /** @var array{id:int,state:array<string,mixed>,saves:int}|null An order as this process has read it before. */
    private static $memory = null;
    /** @var bool Whether add_order_note() throws, as a failing comment hook does. */
    public static $notes_throw = false;

    private $state;
    /** @var array<string,mixed> As it was loaded or last saved: WooCommerce writes only what differs. */
    private $loaded;
    private $changed = array();
    /** @var array<string,true> Keys deleted and then added: WooCommerce deletes the row and inserts another. */
    private $added = array();

    public static function create($id, $requested, array $state = array()) {
        self::$saved[$id] = $state + array(
            'id' => (int) $id,
            'status' => 'pending',
            'payment_method' => 'upayments',
            'transaction_id' => '',
            'total' => '10.000',
            'created' => time() - 3600,
            'meta' => array(),
            'notes' => array(),
            'completed_with' => array(),
        );
        self::$saved[$id]['meta'] += array('UPayments_order_id' => $requested);
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][$id]['_order_total'] = '10.000';
    }

    /** Another process has changed the order, but WooCommerce remembers it as it was. */
    public static function remember($id, array $state) {
        $GLOBALS['supcheckout_test_cache_deletes'] = array();
        self::$memory = array('id' => $id, 'state' => $state, 'saves' => self::$saves);
    }

    /** The next process remembers nothing. */
    public static function end_process() { self::$memory = null; }

    /** What WooCommerce remembers until this process forgets the order or saves it. */
    public static function remembered($id) {
        if (self::$memory === null || self::$memory['id'] !== (int) $id) {
            return null;
        }
        if (self::$memory['saves'] !== self::$saves || in_array(array((int) $id, 'posts'), $GLOBALS['supcheckout_test_cache_deletes'], true)) {
            self::$memory = null;
            return null;
        }
        return self::$memory['state'];
    }

    /** A merchant changes the total of a saved order. */
    public static function change_total($id, $total) {
        self::$saved[$id]['total'] = $total;
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][$id]['_order_total'] = $total;
    }

    public function __construct($id) { $this->loaded = $this->state = self::remembered($id) ?? self::$saved[$id]; }

    public function get_id() { return $this->state['id']; }
    public function get_status() { return $this->state['status']; }
    public function get_payment_method() { return $this->state['payment_method']; }
    public function get_currency() { return 'KWD'; }
    public function get_total($context = 'view') { return $this->state['total']; }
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
    public function add_meta_data($key, $value, $unique = false) {
        if ($this->meta_exists($key)) {
            throw new LogicException('This store keeps one row per key.');
        }
        unset($this->changed[$key]);
        $this->update_meta_data($key, $value);
        $this->added[$key] = true;
    }
    /** A later update_meta_data() of the key uses the deleted row again, as WooCommerce does. */
    public function delete_meta_data($key) {
        unset($this->state['meta'][$key], $this->added[$key]);
        $this->changed[$key] = true;
    }
    /** Whether the next single write still reaches the database. */
    public static function write() {
        if (self::$meanwhile !== null && self::$meanwhile[0]-- === 0) {
            $other_process = self::$meanwhile[1];
            self::$meanwhile = null;
            $other_process();
        }
        if (self::$writes_left === null) {
            return true;
        }
        if (self::$writes_left === 0) {
            return false;
        }
        self::$writes_left--;
        return true;
    }
    /**
     * WooCommerce writes only the meta rows this object changed, one by one: first the rows
     * that exist, then the new ones in the order they were added. With HPOS the status and the
     * transaction ID come first, with the posts storage they come last.
     */
    public function save() {
        if (++self::$saves === self::$throw_at_save) {
            throw new RuntimeException('a hook failed');
        }
        $id = $this->state['id'];
        $queue = '_simplixpay_upayments_secondary_pending_v1';
        if (self::$throw_when_queued !== null && isset($this->changed[$queue]) && in_array(self::$throw_when_queued, array_column((array) $this->get_meta($queue), 'track'), true)) {
            throw new RuntimeException('a hook failed');
        }
        if (in_array($id, self::$refuse_save, true) || (self::$refuse_status && $this->state['status'] !== self::$saved[$id]['status'])) {
            return $id;
        }
        if (self::$saves_left !== null && --self::$saves_left < 0) {
            return $id;
        }
        if (self::$hpos) {
            $this->save_fields($id);
        }
        $this->write_meta($id);
        if (!self::$hpos) {
            $this->save_fields($id);
        }
        return $id;
    }
    /** Only the meta rows, as WooCommerce does. */
    public function save_meta_data() {
        self::$saves++;
        $this->write_meta($this->state['id']);
    }
    private function write_meta($id) {
        $meta = $this->state['meta'];
        $rows = array_keys(array_intersect_key(self::$saved[$id]['meta'], $this->changed));
        foreach (self::$reverse_rows ? array_reverse($rows) : $rows as $key) {
            $is_kept = array_key_exists($key, $meta) && !isset($this->added[$key]);
            if (($is_kept && self::$saved[$id]['meta'][$key] === $meta[$key]) || !self::write()) {
                continue;
            }
            if ($is_kept) {
                self::$saved[$id]['meta'][$key] = $meta[$key];
            } else {
                unset(self::$saved[$id]['meta'][$key]);
            }
        }
        foreach (array_keys($this->changed) as $key) {
            $is_new = !in_array($key, $rows, true) || isset($this->added[$key]);
            if ($is_new && array_key_exists($key, $meta) && self::write()) {
                self::$saved[$id]['meta'][$key] = $meta[$key];
            }
        }
        $this->changed = array();
        $this->added = array();
    }
    private function save_fields($id) {
        foreach (array(array('status', 'completed_with'), array('transaction_id')) as $row) {
            foreach ($row as $i => $field) {
                if ($this->loaded[$field] === $this->state[$field]) {
                    continue;
                }
                if ($i === 0 && !self::write()) {
                    break;
                }
                self::$saved[$id][$field] = $this->state[$field];
            }
        }
        $this->loaded = $this->state;
    }
    public function add_order_note($note, $customer = 0) {
        if (self::$notes_throw) {
            throw new RuntimeException('the note was refused');
        }
        if (self::write()) {
            self::$saved[$this->state['id']]['notes'][] = (string) $note;
        }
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

/** The order list wc_get_order() reads (supcheckout_test_status_orders), a fresh object unless the order is remembered. */
final class SUPCheckout_Test_Lost_Callback_Store implements ArrayAccess {
    public function offsetExists($id): bool { return SUPCheckout_Test_Lost_Callback_Order::remembered($id) !== null || isset(SUPCheckout_Test_Lost_Callback_Order::$saved[$id]); }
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
    SUPCheckout_Test_Lost_Callback_Order::end_process();
    SUPCheckout_Test_Lost_Callback_Order::$on_complete = null;
    SUPCheckout_Test_Lost_Callback_Order::$notes_throw = false;
    SUPCheckout_Test_Lost_Callback_Order::$saves_left = null;
    SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
    SUPCheckout_Test_Lost_Callback_Order::$meanwhile = null;
    SUPCheckout_Test_Lost_Callback_Order::$hpos = false;
    SUPCheckout_Test_Lost_Callback_Order::$reverse_rows = false;
    SUPCheckout_Test_Lost_Callback_Order::$saves = 0;
    SUPCheckout_Test_Lost_Callback_Order::$throw_at_save = null;
    SUPCheckout_Test_Lost_Callback_Order::$refuse_save = array();
    SUPCheckout_Test_Lost_Callback_Order::$refuse_status = false;
    SUPCheckout_Test_Lost_Callback_Order::$throw_when_queued = null;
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
        if (SUPCheckout_Test_Lost_Callback_Order::write()) {
            $GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)] = $timestamp;
        }
        return true;
    }
}
if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event($timestamp, $hook, $args = array()) {
        if (SUPCheckout_Test_Lost_Callback_Order::write()) {
            unset($GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)]);
        }
        return true;
    }
}
require_once __DIR__ . '/lost-callback-order-query.php';

supcheckout_test_reset_lost_callback();
