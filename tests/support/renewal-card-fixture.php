<?php
/**
 * Orders, gateway, clock, logger and wc_get_orders() for the renewal-card tests. Load it from
 * a test that runs in a separate process, after wordpress-payment-runtime.php and
 * action-scheduler-stubs.php.
 *
 * wc_get_order() gives a new object with the saved state only, as WooCommerce does, so a
 * change that is never saved is lost. Meta is stored as rows, so duplicates can exist.
 */

namespace Simplixi\SUPCheckout\Subscription {
    function time() {
        return $GLOBALS['supcheckout_test_renewal_now'];
    }

    function wc_get_order_statuses() {
        return array('wc-pending' => 'Pending', 'wc-processing' => 'Processing', 'wc-completed' => 'Completed', 'wc-cancelled' => 'Cancelled', 'wc-failed' => 'Failed');
    }

    /** Every argument that narrows the result must be understood here. */
    function wc_get_orders($args = array()) {
        $GLOBALS['supcheckout_test_order_queries'][] = $args;
        if (isset($GLOBALS['supcheckout_test_order_query_answer'])) {
            if ($GLOBALS['supcheckout_test_order_query_answer'] === 'throws') {
                throw new \RuntimeException('query failed');
            }
            return $GLOBALS['supcheckout_test_order_query_answer'];
        }
        $meta_query = \supcheckout_test_effective_meta_query($args, array(array(\Simplixi\SUPCheckout\Payment\OrderMetaQuery::class, 'filter_posts_query')));
        $found = array();
        foreach (\SUPCheckout_Test_Renewal_Order::$saved as $id => $state) {
            if ((!isset($args['customer_id']) || $state['customer'] === $args['customer_id'])
                && (in_array('wc-' . $state['status'], $args['status'], true) || in_array($state['status'], $args['status'], true))
                && \supcheckout_test_meta_matches($state['meta'], $meta_query)
            ) {
                $found[] = $id;
            }
        }
        return array_slice($found, 0, $args['limit']);
    }
}

namespace {
    if (!function_exists('wc_get_logger')) {
        function wc_get_logger() {
            return new SUPCheckout_Test_Renewal_Logger();
        }
    }

    final class SUPCheckout_Test_Renewal_Logger {
        public function __call($level, $arguments) {
            $GLOBALS['supcheckout_test_renewal_logs'][] = array($level, $arguments[0], isset($arguments[1]) ? $arguments[1] : array());
        }
    }

    final class SUPCheckout_Test_Renewal_Order extends WC_Order {
        /** @var array<int,array<string,mixed>> Saved orders by ID. */
        public static $saved = array();
        /** @var int save() calls. */
        public static $saves = 0;
        /** @var string|null Meta key whose writes the storage loses. */
        public static $lost_key = null;
        /** @var int|null The save() call that the process does not survive. */
        public static $crash_at_save = null;
        /** @var bool Whether that save() ends before it writes anything. */
        public static $crash_writes_nothing = false;

        private $state;

        public static function create($id, array $meta = array(), array $state = array()) {
            self::$saved[$id] = $state + array('id' => $id, 'customer' => 7, 'status' => 'processing', 'method' => 'upayments', 'notes' => array());
            self::$saved[$id]['meta'] = array_map(static function ($value) { return array($value); }, $meta);
        }

        public static function saved_meta($id, $key) {
            return isset(self::$saved[$id]['meta'][$key]) ? self::$saved[$id]['meta'][$key][0] : null;
        }

        public function __construct($id) {
            parent::__construct($id);
            $this->state = self::$saved[$id];
        }

        public function get_id() { return $this->state['id']; }
        public function get_customer_id() { return $this->state['customer']; }
        public function get_user_id() { return $this->state['customer']; }
        public function get_payment_method() { return $this->state['method']; }
        public function has_status($status) { return in_array($this->state['status'], (array) $status, true); }
        public function is_paid() { return $this->has_status(array('processing', 'completed')); }
        public function get_date_paid() { return new DateTime('@' . $GLOBALS['supcheckout_test_renewal_now']); }
        public function get_date_completed() { return null; }
        public function get_date_created() { return $this->get_date_paid(); }
        public function meta_rows($key) { return isset($this->state['meta'][$key]) ? $this->state['meta'][$key] : array(); }
        public function meta_exists($key) { return $this->meta_rows($key) !== array(); }
        public function get_meta($key, $single = true) {
            if (!$single) {
                return array_map(static function ($value) { return (object) array('value' => $value); }, $this->meta_rows($key));
            }
            return $this->meta_exists($key) ? $this->state['meta'][$key][0] : '';
        }
        public function update_meta_data($key, $value) { $this->state['meta'][$key] = array($value); }
        public function add_meta_data($key, $value, $unique = false) { $this->state['meta'][$key][] = $value; }
        public function delete_meta_data_value($key, $value) {
            $this->state['meta'][$key] = array_values(array_diff($this->meta_rows($key), array($value)));
        }
        public function delete_meta_data($key) { unset($this->state['meta'][$key]); }
        public function save() {
            self::$saves++;
            if (self::$saves === self::$crash_at_save) {
                // WooCommerce writes changed rows before new ones.
                $stored = &self::$saved[$this->state['id']]['meta'];
                $stored = self::$crash_writes_nothing ? $stored : array_intersect_key($this->state['meta'], $stored);
                throw new RuntimeException('the process ends here');
            }
            $notes = self::$saved[$this->state['id']]['notes'];
            self::$saved[$this->state['id']] = array('notes' => $notes) + $this->state;
            if (self::$lost_key !== null) {
                unset(self::$saved[$this->state['id']]['meta'][self::$lost_key]);
            }
            return $this->state['id'];
        }
        public function save_meta_data() {
            self::$saved[$this->state['id']]['meta'] = $this->state['meta'];
        }
        public function add_order_note($note, $customer = 0) {
            self::$saved[$this->state['id']]['notes'][] = array((string) $note, $customer);
            return 1;
        }
    }

    /** The order list wc_get_order() reads, always a fresh object. */
    final class SUPCheckout_Test_Renewal_Store implements ArrayAccess {
        public function offsetExists($id): bool { return isset(SUPCheckout_Test_Renewal_Order::$saved[$id]); }
        public function offsetGet($id): mixed { return new SUPCheckout_Test_Renewal_Order($id); }
        public function offsetSet($id, $order): void { throw new LogicException('use create()'); }
        public function offsetUnset($id): void { unset(SUPCheckout_Test_Renewal_Order::$saved[$id]); }
    }

    final class SUPCheckout_Test_Renewal_Gateway {
        public $id = 'upayments';
        public $apiKey = 'test-api-key';
        /** @var list<string>|null Card tokens UPayments lists now; null: the read fails. */
        public $cards = array();
        /** @var int */
        public $reads = 0;
        /** @var callable|null Runs during a card read. */
        public $during_read = null;
        public function getMode() { return true; }
        public function getSavedCards($customer_token) {
            $this->reads++;
            if ($this->during_read !== null) {
                ($this->during_read)();
            }
            return $this->cards === null ? null : array(
                'result' => 'success',
                'data' => array_map(static function ($token) { return array('token' => $token, 'number' => '411111******1111', 'brand' => 'VISA'); }, $this->cards),
            );
        }
    }

    function supcheckout_test_reset_renewal_card() {
        supcheckout_test_reset_payment_runtime();
        supcheckout_test_reset_wp_options();
        SUPCheckout_Test_Renewal_Order::$saved = array();
        SUPCheckout_Test_Renewal_Order::$saves = 0;
        SUPCheckout_Test_Renewal_Order::$lost_key = null;
        SUPCheckout_Test_Renewal_Order::$crash_at_save = null;
        SUPCheckout_Test_Renewal_Order::$crash_writes_nothing = false;
        $gateway = new SUPCheckout_Test_Renewal_Gateway();
        $GLOBALS['supcheckout_test_status_orders'] = new SUPCheckout_Test_Renewal_Store();
        $GLOBALS['supcheckout_test_renewal_now'] = \time();
        $GLOBALS['supcheckout_test_renewal_logs'] = array();
        $GLOBALS['supcheckout_test_order_queries'] = array();
        $GLOBALS['supcheckout_test_order_query_answer'] = null;
        $GLOBALS['supcheckout_test_as_schedule_throws'] = false;
        $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'has' => array(), 'unscheduled' => array());
        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class($gateway) {
            private $gateway;
            public function __construct($gateway) { $this->gateway = $gateway; }
            public function payment_gateways() {
                return new class($this->gateway) {
                    private $gateway;
                    public function __construct($gateway) { $this->gateway = $gateway; }
                    public function payment_gateways() { return array('upayments' => $this->gateway); }
                };
            }
        };
        return $gateway;
    }
}
