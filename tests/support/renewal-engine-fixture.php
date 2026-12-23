<?php
/**
 * The renewal engine behind the closed gate: WooCommerce orders, the UPayments gateway, the
 * logger and the billing table. Load it from a test that runs in a separate process.
 *
 * Orders behave as WooCommerce's do where the engine depends on it. wc_get_order() gives a new
 * object with the saved state only. A status set on a loaded order is a transition when it is
 * saved, and WooCommerce answers a transition with emails and stock changes; a status set
 * while the object is still being filled (set_object_read(false)) is not. The real behaviour
 * is certified by tests/integration/RenewalOrderRuntimeTest.php.
 */

require_once __DIR__ . '/billing-table-wpdb.php';
require_once __DIR__ . '/action-scheduler-stubs.php';
require_once __DIR__ . '/renewal-engine-order-query.php';

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

final class SUPCheckout_Test_Meta_Row {
    private $value;
    public function __construct($value) { $this->value = $value; }
    public function get_data() { return array('value' => $this->value); }
}

final class SUPCheckout_Test_Order_Item {
    public $id;
    public $type;
    public $product_type;
    public $meta;
    /** @var array<string, mixed> What WC_Order_Item::get_data() gives beside the IDs and the meta. */
    public $data;
    public function __construct($id, $type, $product_type = null, array $meta = array(), array $data = array()) {
        list($this->id, $this->type, $this->product_type, $this->meta) = array($id, $type, $product_type, $meta);
        $this->data = $data + array('name' => $type . ' ' . $id, 'total' => '5.000', 'taxes' => array('total' => array(1 => '0.250')));
    }
    public function get_data() { return array('id' => $this->id, 'order_id' => 0, 'meta_data' => $this->meta) + $this->data; }
    public function get_id() { return $this->id; }
    public function set_id($id) { $this->id = $id; }
    public function get_type() { return $this->type; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function get_product() {
        if ($this->product_type === null) {
            return false;
        }
        return new class($this->product_type) {
            private $type;
            public function __construct($type) { $this->type = $type; }
            public function get_type() { return $this->type; }
        };
    }
}

class WC_Order {
    /** @var array<int, array<string, mixed>> Saved orders by ID. */
    public static $saved = array();
    /** @var list<string> Status changes WooCommerce acts on: "id from>to". */
    public static $transitions = array();
    /** @var list<int> */
    public static $deleted = array();
    /** @var int */
    public static $next_id = 501;
    /** @var callable|null function (WC_Order $order): void, before an order is first saved. */
    public static $before_insert = null;
    /** @var callable|null function (int $id): void, after an order is first saved. */
    public static $after_insert = null;
    /** @var bool */
    public static $refuse_delete = false;
    /** @var bool WC_Order::save() caught an exception from a hook: the order is stored without its lines. */
    public static $lose_items = false;
    /** @var bool */
    public static $refuse_notes = false;
    /** @var bool WooCommerce caught an error while it recorded a payment: nothing is saved. */
    public static $refuse_payment = false;
    /** @var string|null What a plugin makes of every order total that is read for display. */
    public static $filtered_total = null;
    /** @var int ID of an order that is not saved: WC_Order::save() caught an exception from a hook. */
    public static $refuse_save = 0;
    /** @var callable|null function (WC_Order $order): void, before an order that exists is saved. */
    public static $before_save = null;

    private $state = array(
        'id' => 0, 'status' => 'pending', 'method' => '', 'title' => '', 'total' => '0', 'currency' => 'KWD', 'customer' => 0, 'via' => '',
        'transaction' => '', 'address' => array('billing' => array(), 'shipping' => array()), 'props' => array(), 'meta' => array(), 'items' => array(),
        'paid' => null,
    );
    private $object_read = true;
    private $transition = null;

    public static function create(int $id, array $meta, array $state = array()): void {
        self::$saved[$id] = $state + array('id' => $id, 'status' => 'processing', 'method' => 'upayments', 'total' => '10.000', 'customer' => 7)
            + (new self())->state;
        self::$saved[$id]['meta'] = array_map(static function ($value) { return is_array($value) && isset($value['rows']) ? $value['rows'] : array($value); }, $meta);
        if (!isset($state['items'])) {
            self::$saved[$id]['items'] = array(new SUPCheckout_Test_Order_Item(11, 'line_item', 'custom_type', array('_reduced_stock' => 1, 'Size' => 'L')), new SUPCheckout_Test_Order_Item(12, 'shipping'));
        }
    }

    public static function meta(int $id, string $key) {
        return isset(self::$saved[$id]['meta'][$key][0]) ? self::$saved[$id]['meta'][$key][0] : null;
    }

    public function __construct($id = 0) {
        if ($id) {
            $this->state = self::$saved[$id];
        }
    }

    public function get_id() { return $this->state['id']; }
    public function get_status() { return $this->state['status']; }
    public function has_status($status) { return in_array($this->state['status'], (array) $status, true); }
    public function is_paid() { return in_array($this->state['status'], array('processing', 'completed'), true); }
    public function get_payment_method() { return $this->state['method']; }
    public function get_total($context = 'view') { return $context === 'view' && self::$filtered_total !== null ? self::$filtered_total : $this->state['total']; }
    public function get_currency() { return $this->state['currency']; }
    public function get_customer_id() { return $this->state['customer']; }
    public function get_user_id() { return $this->state['customer']; }
    public function get_transaction_id() { return $this->state['transaction']; }
    public function get_created_via() { return $this->state['via']; }
    public function get_address($type) { return $this->state['address'][$type]; }
    private function billing($field, $default) { return isset($this->state['address']['billing'][$field]) ? $this->state['address']['billing'][$field] : $default; }
    public function get_billing_phone() { return $this->billing('phone', '+965 5000 0001'); }
    public function get_billing_first_name() { return $this->billing('first_name', 'Test'); }
    public function get_billing_last_name() { return $this->billing('last_name', 'Customer'); }
    public function get_billing_email() { return $this->billing('email', 'customer@example.test'); }
    public function get_date_created() { return new DateTime(isset($this->state['created']) ? '@' . $this->state['created'] : '2026-01-01 00:00:00', new DateTimeZone('UTC')); }
    public function get_date_paid() { return $this->state['paid'] === null && $this->state['via'] !== 'supcheckout_renewal' ? $this->get_date_created() : $this->state['paid']; }
    public function get_edit_order_url() { return 'https://store.test/edit/' . $this->state['id']; }
    public function get_date_completed() { return null; }
    public function needs_payment() { return in_array($this->state['status'], array('pending', 'failed'), true) && $this->state['total'] > 0; }
    public function get_items($types = 'line_item') {
        return array_values(array_filter($this->state['items'], static function ($item) use ($types) { return in_array($item->get_type(), (array) $types, true); }));
    }

    public function get_meta($key, $single = true, $context = 'view') {
        $rows = isset($this->state['meta'][$key]) ? $this->state['meta'][$key] : array();
        if (!$single) {
            return array_map(static function ($value) { return new SUPCheckout_Test_Meta_Row($value); }, $rows);
        }
        return $rows === array() ? '' : $rows[0];
    }
    public function meta_exists($key) { return !empty($this->state['meta'][$key]); }
    public function update_meta_data($key, $value) { $this->state['meta'][$key] = array($value); }
    public function delete_meta_data($key) { unset($this->state['meta'][$key]); }

    public function set_object_read($read = true) { $this->object_read = (bool) $read; }
    public function set_status($status) {
        if ($this->object_read && $this->state['status'] !== $status) {
            $this->transition = $this->state['status'] . '>' . $status;
        }
        $this->state['status'] = $status;
    }
    /** WooCommerce accepts a payment in these statuses only, and answers false in any other. */
    public function payment_complete($transaction_id = '') {
        if (!in_array($this->state['status'], array('on-hold', 'pending', 'failed', 'cancelled'), true) || self::$refuse_payment) {
            return false;
        }
        $this->state['transaction'] = (string) $transaction_id;
        $this->state['paid'] = new DateTime('now', new DateTimeZone('UTC'));
        $this->set_status('processing');
        $this->save();
        return true;
    }
    public function update_status($status, $note = '') {
        $this->set_status($status);
        $this->save();
        self::$saved[$this->state['id']]['notes'][] = $note;
        return true;
    }
    public function set_transaction_id($id) { $this->state['transaction'] = (string) $id; }
    public function set_customer_id($id) { $this->state['customer'] = $id; }
    public function set_created_via($via) { $this->state['via'] = $via; }
    public function set_currency($currency) { $this->state['currency'] = $currency; }
    public function set_total($total) { $this->state['total'] = (string) $total; }
    public function set_payment_method($method) { $this->state['method'] = $method; }
    public function set_payment_method_title($title) { $this->state['title'] = $title; }
    public function set_address(array $address, $type) { $this->state['address'][$type] = $address; }
    public function add_item($item) { $this->state['items'][] = $item; }
    /** The totals the engine copies one by one. */
    public function __call($name, $arguments) {
        if (preg_match('/^(get|set)_(prices_include_tax|discount_total|discount_tax|shipping_total|shipping_tax|cart_tax)$/', $name, $prop) !== 1) {
            throw new BadMethodCallException($name);
        }
        if ($prop[1] === 'get') {
            return isset($this->state['props'][$prop[2]]) ? $this->state['props'][$prop[2]] : '0';
        }
        $this->state['props'][$prop[2]] = $arguments[0];
        return null;
    }
    /** @var list<bool> Whether each note names the person who is logged in. */
    public static $notes_by_user = array();
    public function add_order_note($note, $is_customer_note = 0, $added_by_user = false) {
        if (self::$refuse_notes) {
            throw new RuntimeException('no notes');
        }
        self::$notes_by_user[] = $added_by_user;
        self::$saved[$this->state['id']]['notes'][] = $note;
    }

    public function save() {
        $insert = $this->state['id'] === 0;
        if ($insert) {
            if (self::$before_insert !== null) {
                (self::$before_insert)($this);
            }
            $this->state['id'] = self::$next_id++;
        }
        if (!$insert && self::$before_save !== null) {
            (self::$before_save)($this);
        }
        if (!$insert && self::$refuse_save === $this->state['id']) {
            return $this->state['id'];
        }
        $notes = isset(self::$saved[$this->state['id']]['notes']) ? self::$saved[$this->state['id']]['notes'] : array();
        self::$saved[$this->state['id']] = array('notes' => $notes) + ($insert && self::$lose_items ? array('items' => array()) : array()) + $this->state;
        // The stored total, read without the request's price decimals.
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][$this->state['id']]['_order_total'] = $this->state['total'];
        if ($this->transition !== null) {
            self::$transitions[] = $this->state['id'] . ' ' . $this->transition;
            $this->transition = null;
        }
        if ($insert && self::$after_insert !== null) {
            (self::$after_insert)($this->state['id']);
        }
        return $this->state['id'];
    }

    /** Only the meta rows, as WooCommerce does. */
    public function save_meta_data() {
        self::$saved[$this->state['id']]['meta'] = $this->state['meta'];
    }

    public function delete($force = false) {
        if (self::$refuse_delete) {
            return false;
        }
        self::$deleted[] = $this->state['id'];
        unset(self::$saved[$this->state['id']]);
        return true;
    }
}

/** The order list wc_get_order() reads, always a fresh object. */
final class SUPCheckout_Test_Engine_Orders implements ArrayAccess {
    public function offsetExists($id): bool { return isset(WC_Order::$saved[$id]); }
    public function offsetGet($id): mixed { return new WC_Order($id); }
    public function offsetSet($id, $order): void { throw new LogicException('use create()'); }
    public function offsetUnset($id): void { unset(WC_Order::$saved[$id]); }
}

if (!class_exists('WC_Payment_Gateway', false)) {
    class WC_Payment_Gateway {
        public $id = '';
    }
}

/** After a cutover only SUPCheckout's own gateway class counts as ours. */
final class SUPCheckout_Test_Engine_Gateway extends \Simplixi\SUPCheckout\Gateway\Gateway {
    /** @var int */
    public $card_reads = 0;
    public function __construct() {
        $this->apiKey = 'merchant-key';
        $this->hmacSecret = 'merchant-secret';
    }
    public function get_option($key, $default = '') { return $key === 'enable_subscriptions' ? ($GLOBALS['supcheckout_test_gateway_subscriptions'] ?? 'yes') : $default; }
    public function getSavedCards($customer_token) {
        ++$this->card_reads;
        return array('result' => 'success', 'data' => array(array('token' => 'card-A')));
    }
    public function getCurrencyCode($currency) { return (string) $currency; }
    public function getAPIUrl($path = '') { return ($GLOBALS['supcheckout_test_api_base'] ?? 'https://apiv2api.upayments.com/api/v1/') . $path; }
    public function getUserAgent() { return 'RenewalEngineTest/1'; }
}

if (!function_exists('wc_get_logger')) {
    function wc_get_logger() {
        return new class() {
            public function __call($level, $arguments) {
                $GLOBALS['supcheckout_test_engine_logs'][] = $level . ' ' . $arguments[0] . ' ' . json_encode(isset($arguments[1]) ? $arguments[1] : array());
            }
        };
    }
}
if (!function_exists('_x')) {
    function _x($text, $context, $domain = 'default') { return $text; }
}
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL); }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
}
if (!function_exists('wc_get_is_paid_statuses')) {
    function wc_get_is_paid_statuses() { return array('processing', 'completed'); }
}
/** @return SUPCheckout_Test_Engine_Gateway */
function supcheckout_test_reset_renewal_engine() {
    supcheckout_test_reset_wp_options();
    supcheckout_test_reset_wp_http();
    supcheckout_test_reset_subscription_presentation();
    WC_Order::$saved = array();
    WC_Order::$transitions = array();
    WC_Order::$deleted = array();
    WC_Order::$next_id = 501;
    WC_Order::$before_insert = null;
    WC_Order::$after_insert = null;
    WC_Order::$refuse_delete = false;
    WC_Order::$lose_items = false;
    WC_Order::$refuse_notes = false;
    WC_Order::$refuse_payment = false;
    WC_Order::$refuse_save = 0;
    WC_Order::$filtered_total = null;
    WC_Order::$before_save = null;
    $GLOBALS['supcheckout_test_status_orders'] = new SUPCheckout_Test_Engine_Orders();
    $GLOBALS['supcheckout_test_engine_logs'] = array();
    $GLOBALS['supcheckout_test_order_queries'] = array();
    // A monthly parent paid on 2026-01-01 is due, and no period was missed.
    $GLOBALS['supcheckout_test_engine_now'] = '2026-02-10 00:00:00';
    $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'unscheduled' => array(), 'unscheduled_all' => array(), 'did_action' => array());
    ActionScheduler::$initialized = true;
    TakeoverState::flush_cache();
    $GLOBALS['wpdb'] = new SUPCheckout_Test_Billing_WPDB();
    $gateway = new SUPCheckout_Test_Engine_Gateway();
    $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class($gateway) {
        public $payment_gateways;
        public function __construct($gateway) {
            $this->payment_gateways = new class($gateway) {
                private $gateway;
                public function __construct($gateway) { $this->gateway = $gateway; }
                public function payment_gateways() {
                    $this->gateway->id = \Simplixi\SUPCheckout\Takeover\Keys::gateway_id();
                    return array($this->gateway->id => $this->gateway);
                }
            };
        }
        public function payment_gateways() { return $this->payment_gateways; }
    };
    return $gateway;
}

function supcheckout_test_takeover_state(string $status): void {
    $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => $status, 'cut_over_at' => in_array($status, array('cut_over', 'finalized'), true) ? 1 : 0, 'cursor' => 0, 'totals' => array()));
    TakeoverState::flush_cache();
}

/**
 * One pass over a parent with the gate forced open: Scheduler::process_one_order() by
 * reflection, as the takeover matrix does. Production has no way to open the gate.
 */
function supcheckout_test_renew_gate_open(int $parent_id): string {
    CycleClaim::maybe_install();
    $outcome = new ReflectionProperty(Scheduler::class, 'last_outcome');
    $engine = new ReflectionMethod(Scheduler::class, 'process_one_order');
    if (PHP_VERSION_ID < 80100) {
        $outcome->setAccessible(true);
        $engine->setAccessible(true);
    }
    $outcome->setValue(null, Scheduler::OUTCOME_NOT_ELIGIBLE);
    $engine->invoke(null, wc_get_order($parent_id), new DateTime($GLOBALS['supcheckout_test_engine_now'], wp_timezone()), array('source' => 'upayments-cron'));
    return (string) $outcome->getValue();
}

/** What happens to a parent's open claims when its subscription ends, with the gate forced open. */
function supcheckout_test_close_ended(int $parent_id): void {
    $close = new ReflectionMethod(\Simplixi\SUPCheckout\Subscription\Cron\OpenCycles::class, 'close_unsent');
    if (PHP_VERSION_ID < 80100) {
        $close->setAccessible(true);
    }
    $close->invoke(null, wc_get_order($parent_id));
}

/** @return list<array<string, mixed>> The auto-deduct POSTs sent. */
function supcheckout_test_auto_deduct_posts(): array {
    return array_values(array_filter($GLOBALS['supcheckout_test_http_calls'], static function ($call) {
        return strpos((string) $call['url'], 'auto-deduct') !== false;
    }));
}
