<?php

namespace Simplixi\SUPCheckout\Payment {
    \define('ABSPATH', __DIR__ . '/');

    $GLOBALS['splx_state'] = array();

    function &state() { return $GLOBALS['splx_state']; }

    function reset_state() {
        $GLOBALS['splx_state'] = array(
            'options' => array(),
            'orders' => array(),
            'gateway' => null,
            'scheduled' => array(),
            'schedule_calls' => array(),
            'filters' => array(),
            'actions' => array(),
            'remote_get_calls' => 0,
            'remote_response' => array('code' => 201, 'body' => ''),
            'remote_mutator' => null,
            // Optional per-URL provider response: function ($url) { return array('code' => .., 'body' => ..); }.
            'remote_responder' => null,
            // Optional order loader: function ($id) { return order|false; } (for example a
            // fresh copy of the last persisted state, as a real wc_get_order() would give).
            'order_loader' => null,
            'db_query_mutator' => null,
            // WP-Cron refusing an event (pre_schedule_event filter, cron option write failure).
            'schedule_fails' => false,
            // WP-Cron refusing an unschedule: wp_unschedule_event() returns this value
            // (false, or a WP_Error stand-in) and keeps the event (batch 5 review M-3).
            'unschedule_result' => true,
            'unschedule_calls' => array(),
            // Real WordPress add_option() is check-then-upsert (INSERT ... ON DUPLICATE KEY
            // UPDATE): two racing callers can both "succeed". 'wp_add_option_race' makes the
            // fake behave like the losing side of that race.
            'wp_add_option_race' => false,
            'logs' => array(),
        );
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
        state()['actions'][] = array($hook, $callback, $priority, $accepted_args);
        return true;
    }
    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {
        if (!isset(state()['filters'][$hook])) { state()['filters'][$hook] = array(); }
        state()['filters'][$hook][] = array($callback, $priority, $accepted_args);
        return true;
    }
    function remove_filter($hook, $callback, $priority = 10) {
        if (empty(state()['filters'][$hook])) { return false; }
        foreach (state()['filters'][$hook] as $i => $entry) {
            if ($entry[0] === $callback && $entry[1] === $priority) {
                unset(state()['filters'][$hook][$i]);
                return true;
            }
        }
        return false;
    }
    function apply_test_filter($hook, $value) {
        $args = func_get_args();
        array_shift($args);
        if (empty(state()['filters'][$hook])) { return $value; }
        usort(state()['filters'][$hook], function ($a, $b) { return $a[1] <=> $b[1]; });
        foreach (state()['filters'][$hook] as $entry) {
            $call_args = array_slice($args, 0, $entry[2]);
            $value = call_user_func_array($entry[0], $call_args);
            $args[0] = $value;
        }
        return $value;
    }

    function get_option($name, $default = false) {
        return array_key_exists($name, state()['options']) ? state()['options'][$name] : $default;
    }
    function add_option($name, $value = '', $deprecated = '', $autoload = 'yes') {
        if (state()['wp_add_option_race']) {
            state()['options'][$name] = $value;
            return true;
        }
        if (array_key_exists($name, state()['options'])) { return false; }
        state()['options'][$name] = $value;
        return true;
    }
    function update_option($name, $value, $autoload = null) {
        state()['options'][$name] = $value;
        return true;
    }
    function delete_option($name) {
        unset(state()['options'][$name]);
        return true;
    }
    function wp_salt($scheme = 'auth') { return 'unit-test-wordpress-salt'; }
    function wp_parse_url($url, $component = -1) { return \parse_url((string) $url, $component); }

    function wp_remote_get($url, $args = array()) {
        state()['remote_get_calls']++;
        if (is_callable(state()['remote_mutator'])) {
            call_user_func(state()['remote_mutator']);
            state()['remote_mutator'] = null;
        }
        $response = is_callable(state()['remote_responder']) ? call_user_func(state()['remote_responder'], $url) : state()['remote_response'];
        return array(
            'response' => array('code' => (int) $response['code']),
            'body' => (string) $response['body'],
            'request_url' => $url,
            'request_args' => $args,
        );
    }
    function is_wp_error($value) { return $value instanceof FakeWpError; }
    function wp_remote_retrieve_response_code($response) { return isset($response['response']['code']) ? (int) $response['response']['code'] : 0; }
    function wp_remote_retrieve_body($response) { return isset($response['body']) ? (string) $response['body'] : ''; }

    function wc_get_price_decimals() { return 3; }
    function wc_format_decimal($value, $decimals = false) {
        if (!is_string($value) && !is_int($value) && !is_float($value)) { return ''; }
        $decimals = ($decimals === false) ? 3 : (int) $decimals;
        return number_format((float) $value, $decimals, '.', '');
    }
    function wc_get_order($id) {
        $id = (int) $id;
        if (is_callable(state()['order_loader'])) { return call_user_func(state()['order_loader'], $id); }
        return isset(state()['orders'][$id]) ? state()['orders'][$id] : false;
    }

    // Minimal wc_get_orders() for the reconciliation sweep over in-memory orders, in
    // insertion order (models 'date ASC'): honours status, payment_method, limit,
    // date_created ('>ts' or 'ts...ts', only for orders with a $created time) and a
    // nested meta_query (relation AND/OR; EXISTS, NOT EXISTS, IN, NOT IN, <).
    // 'wc_get_orders_calls' counts queries. Like WooCommerce, the order storage decides
    // how a meta query arrives: HPOS ('hpos' true) reads the meta_query argument, while the
    // legacy post storage ignores it and applies woocommerce_order_data_store_cpt_get_orders_query.
    function fake_meta_clause_matches($order, array $clause) {
        if (isset($clause['key']) && is_array($clause['key'])) {
            // compare_key IN: one meta row under any of the names satisfies the clause.
            foreach ($clause['key'] as $name) {
                if (fake_meta_clause_matches($order, array('key' => $name) + $clause)) { return true; }
            }
            return false;
        }
        if (isset($clause['key'])) {
            $exists = array_key_exists($clause['key'], $order->meta);
            $value = $exists ? $order->meta[$clause['key']] : null;
            $compare = isset($clause['compare']) ? $clause['compare'] : '=';
            switch ($compare) {
                case 'EXISTS': return $exists;
                case 'NOT EXISTS': return !$exists;
                case 'IN': return $exists && in_array((string) $value, array_map('strval', (array) $clause['value']), true);
                case 'NOT IN': return $exists && !in_array((string) $value, array_map('strval', (array) $clause['value']), true);
                case '<': return $exists && (float) $value < (float) $clause['value'];
                case '<=': return $exists && (float) $value <= (float) $clause['value'];
                default: return $exists && (string) $value === (string) $clause['value'];
            }
        }
        $relation = isset($clause['relation']) ? strtoupper($clause['relation']) : 'AND';
        $children = array_filter($clause, 'is_array');
        foreach ($children as $child) {
            $matched = fake_meta_clause_matches($order, $child);
            if ($relation === 'OR' && $matched) { return true; }
            if ($relation !== 'OR' && !$matched) { return false; }
        }
        return $relation !== 'OR';
    }
    function wc_get_orders($args = array()) {
        state()['wc_get_orders_calls'] = (isset(state()['wc_get_orders_calls']) ? state()['wc_get_orders_calls'] : 0) + 1;
        $ids = array();
        $meta_query = isset($args['meta_query']) ? $args['meta_query'] : array();
        if (empty(state()['hpos'])) {
            state()['cpt_meta_query_args'] = (isset(state()['cpt_meta_query_args']) ? state()['cpt_meta_query_args'] : 0) + (empty($args['meta_query']) ? 0 : 1);
            $wp_query = apply_test_filter('woocommerce_order_data_store_cpt_get_orders_query', array('meta_query' => array()), $args);
            $meta_query = $wp_query['meta_query'];
        }
        foreach (state()['orders'] as $id => $order) {
            if (isset($args['status']) && !in_array($order->status, (array) $args['status'], true)) { continue; }
            if (isset($args['payment_method']) && !in_array($order->get_payment_method(), (array) $args['payment_method'], true)) { continue; }
            if (isset($args['date_created']) && $order->created !== null) {
                $range = (string) $args['date_created'];
                if ($range[0] === '>' && !($order->created > (int) substr($range, 1))) { continue; }
                if (strpos($range, '...') !== false) {
                    list($from, $to) = array_map('intval', explode('...', $range));
                    if ($order->created < $from || $order->created > $to) { continue; }
                }
            }
            if ($meta_query !== array() && !fake_meta_clause_matches($order, $meta_query)) { continue; }
            $ids[] = $id;
        }
        return array_slice($ids, 0, isset($args['limit']) ? (int) $args['limit'] : 10);
    }
    function wp_next_scheduled($hook, $args = array()) {
        $key = $hook . '|' . json_encode(array_values($args));
        return isset(state()['scheduled'][$key]) ? state()['scheduled'][$key] : false;
    }
    function wp_schedule_single_event($timestamp, $hook, $args = array()) {
        state()['schedule_calls'][] = array($hook, $args);
        $key = $hook . '|' . json_encode(array_values($args));
        if (!empty(state()['schedule_fails'])) { return false; }
        if (isset(state()['scheduled'][$key])) { return false; }
        state()['scheduled'][$key] = (int) $timestamp;
        return true;
    }
    function wp_unschedule_event($timestamp, $hook, $args = array()) {
        $key = $hook . '|' . json_encode(array_values($args));
        state()['unschedule_calls'][] = $key;
        if (state()['unschedule_result'] !== true) {
            return state()['unschedule_result'];
        }
        unset(state()['scheduled'][$key]);
        return true;
    }
    function clear_scheduled_for_order($order_id) {
        $key = 'simplixpay_upayments_reconcile_order|' . json_encode(array((int) $order_id));
        unset(state()['scheduled'][$key]);
    }

    function __($text, $domain = 'default') { return $text; }
    function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
    function wc_get_logger() { return new FakeLogger(); }

    class FakeWpError {}
    class FakeLogger {
        public function info($message, $context = array()) { state()['logs'][] = array('info', $message); }
        public function warning($message, $context = array()) { state()['logs'][] = array('warning', $message); }
    }

    class FakeWpdb {
        public $options = 'wp_options';
        public $prefix = 'wp_';
        // StatusVerifier's stored-total read on HPOS: the order ID is the last argument.
        public function get_var($prepared) {
            $id = (int) end($prepared['args']);
            return isset(state()['orders'][$id]) ? (string) state()['orders'][$id]->total : null;
        }
        public function prepare($query) {
            $args = func_get_args();
            array_shift($args);
            return array('query' => $query, 'args' => $args);
        }
        public function query($prepared) {
            if (is_callable(state()['db_query_mutator'])) {
                call_user_func(state()['db_query_mutator']);
                state()['db_query_mutator'] = null;
            }
            if (!is_array($prepared) || !isset($prepared['query'], $prepared['args'])) { return false; }
            $query = ltrim((string) $prepared['query']);
            $args = $prepared['args'];
            if (stripos($query, 'INSERT IGNORE ') === 0 && count($args) === 3) {
                list($name, $value) = $args;
                if (array_key_exists($name, state()['options'])) { return 0; }
                state()['options'][$name] = $value;
                return 1;
            }
            if (stripos($query, 'UPDATE ') === 0 && count($args) === 3) {
                list($replacement, $name, $expected) = $args;
                if (array_key_exists($name, state()['options']) && state()['options'][$name] === $expected) {
                    state()['options'][$name] = $replacement;
                    return 1;
                }
                return 0;
            }
            if (stripos($query, 'DELETE FROM ') === 0 && count($args) === 2) {
                list($name, $expected) = $args;
                if (array_key_exists($name, state()['options']) && state()['options'][$name] === $expected) {
                    unset(state()['options'][$name]);
                    return 1;
                }
                return 0;
            }
            return false;
        }
    }

    class FakeGateway {
        public $apiKey = 'test-api-key';
        // UPayments request signing: the status GET is signed with this Secret Key (HMAC).
        public $hmacSecret = 'test-hmac-secret';
        public $test_mode = true;
        public $force_complete = false;
        public $host = 'sandboxapi.upayments.com';
        public $url_suffix = '';
        public function getMode() { return $this->test_mode; }
        public function getAPIUrl($route = '') { return 'https://' . $this->host . '/api/v1/' . $route . $this->url_suffix; }
        public function getCurrencyCode($currency) { return strtoupper((string) $currency); }
        public function getIsOrderComplete() { return $this->force_complete; }
    }

    class FakePaymentGateways {
        public function payment_gateways() {
            return is_object(state()['gateway']) ? array('upayments' => state()['gateway']) : array();
        }
    }
    class FakeWooRuntime {
        public $cart = null;
        public function payment_gateways() { return new FakePaymentGateways(); }
    }

    class FakeOrder {
        public $id;
        public $status = 'pending';
        public $payment_method = 'upayments';
        public $currency = 'KWD';
        public $total = '10.000';
        public $meta = array();
        public $transaction_id = '';
        public $payment_complete_calls = 0;
        public $update_status_calls = 0;
        public $save_calls = 0;
        public $notes = array();
        // Creation time for the sweep's date_created filter; null matches any range.
        public $created = null;
        public function __construct($id, $upay_order_id) {
            $this->id = (int) $id;
            $this->meta['UPayments_order_id'] = $upay_order_id;
        }
        public function get_id() { return $this->id; }
        public function get_status() { return $this->status; }
        public function get_date_created() { return $this->created === null ? null : new \DateTime('@' . (int) $this->created); }
        public function get_payment_method() { return $this->payment_method; }
        public function get_currency() { return $this->currency; }
        public function get_total() { return $this->total; }
        public function get_meta($key) { return array_key_exists($key, $this->meta) ? $this->meta[$key] : ''; }
        public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
        public function delete_meta_data($key) { unset($this->meta[$key]); }
        public function save() { $this->save_calls++; return $this->id; }
        public function save_meta_data() { $this->save_calls++; }
        public function has_status($status) { return $this->status === $status; }
        public function is_paid() { return in_array($this->status, array('processing', 'completed'), true); }
        public function get_transaction_id() { return $this->transaction_id; }
        public function set_transaction_id($id) { $this->transaction_id = (string) $id; }
        public function payment_complete($transaction_id = '') {
            $this->payment_complete_calls++;
            if ($transaction_id !== '') { $this->transaction_id = (string) $transaction_id; }
            $this->status = (string) apply_test_filter('woocommerce_payment_complete_order_status', 'processing', $this->id, $this);
            $this->save();
        }
        public function update_status($status, $note = '') {
            $this->update_status_calls++;
            $this->status = (string) $status;
            if ($note !== '') { $this->notes[] = (string) $note; }
            $this->save();
            return true;
        }
        public function add_order_note($note) { $this->notes[] = (string) $note; return true; }
    }

    reset_state();
}

namespace Automattic\WooCommerce\Utilities {
    // WooCommerce's storage switch: state()['hpos'].
    final class OrderUtil {
        public static function custom_orders_table_usage_is_enabled() { return !empty(\Simplixi\SUPCheckout\Payment\state()['hpos']); }
    }
}

namespace Simplixi\SUPCheckout\Gateway {
    // Stand-in for the registered gateway class (scenario T1). After cutover
    // Keys::find_gateway() accepts only an instance of this class (0b Task 2), never
    // another plugin's object registered under 'upayments'.
    class Gateway extends \Simplixi\SUPCheckout\Payment\FakeGateway {
        public function get_return_url($order = null) {
            return 'https://shop.test/checkout/order-received/' . (is_object($order) ? (int) $order->get_id() : 0) . '/';
        }
    }
}

namespace {
    function WC() { return new \Simplixi\SUPCheckout\Payment\FakeWooRuntime(); }
    function wp_cache_delete($key, $group = '') { return true; }
    function wc_get_price_decimals() { return 3; }
    // PaymentLifecycle::log() guards on the global function, so the namespaced fake
    // above is never reached without this. Records into state()['logs'] (A6-05).
    function wc_get_logger() { return new \Simplixi\SUPCheckout\Payment\FakeLogger(); }
    // StatusVerifier reads the stored order total on every bind (R-1). The stored order
    // is the one in the fake order store, which a test may change under the lock.
    function get_post_meta($id, $key = '', $single = false) {
        if (!empty(\Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'])) { return ''; }
        $orders = \Simplixi\SUPCheckout\Payment\state()['orders'];
        return ($key === '_order_total' && isset($orders[(int) $id])) ? (string) $orders[(int) $id]->total : '';
    }
    // Takeover\TakeoverState and Takeover\LegacyCallbackListener call the global WordPress
    // functions; both read and record through the same fake store as the payment code.
    function get_option($name, $default = false) { return \Simplixi\SUPCheckout\Payment\get_option($name, $default); }
    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return \Simplixi\SUPCheckout\Payment\add_action($hook, $callback, $priority, $accepted_args); }

    require_once __DIR__ . '/../../src/Takeover/TakeoverState.php';
    require_once __DIR__ . '/../../src/Takeover/Keys.php';
    require_once __DIR__ . '/../../src/Takeover/StoredObject.php';
    require_once __DIR__ . '/../../src/Payment/ProviderResult.php';
    require_once __DIR__ . '/../../src/Payment/StatusRateGate.php';
    require_once __DIR__ . '/../../src/Payment/OrderLock.php';
    require_once __DIR__ . '/../../src/Provider/EndpointResolver.php';
    require_once __DIR__ . '/../../src/Provider/RequestSigner.php';
    require_once __DIR__ . '/../../src/Provider/SigningSecret.php';
    require_once __DIR__ . '/../../src/Provider/SigningDiagnostics.php';
    require_once __DIR__ . '/../../src/Payment/StatusVerifier.php';
    require_once __DIR__ . '/../../src/Payment/OrderMetaQuery.php';
    require_once __DIR__ . '/../../src/Payment/PaymentLifecycle.php';

    use Simplixi\SUPCheckout\Payment\FakeGateway;
    use Simplixi\SUPCheckout\Payment\FakeOrder;
    use Simplixi\SUPCheckout\Payment\OrderLock;
    use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
    use Simplixi\SUPCheckout\Payment\ProviderResult;
    use Simplixi\SUPCheckout\Payment\StatusRateGate;
    use Simplixi\SUPCheckout\Payment\StatusVerifier;

    $pass = 0;
    $fail = 0;

    function ok($condition, $description) {
        global $pass, $fail;
        if ($condition) { $pass++; echo "PASS: $description\n"; }
        else { $fail++; echo "FAIL: $description\n"; }
    }
    function same($actual, $expected, $description) {
        ok($actual === $expected, $description . ' expected=' . var_export($expected, true) . ' got=' . var_export($actual, true));
    }
    function reset_fixture($id = 501) {
        \Simplixi\SUPCheckout\Payment\reset_state();
        \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
        $order = new FakeOrder($id, 'merchant-order-' . $id);
        $gateway = new FakeGateway();
        \Simplixi\SUPCheckout\Payment\state()['orders'][$id] = $order;
        \Simplixi\SUPCheckout\Payment\state()['gateway'] = $gateway;
        return array($gateway, $order);
    }
    function transaction_for(FakeOrder $order, $result = 'CAPTURED', $track = 'track-abc', $payment_id = 'pay-123') {
        $tx = array(
            'result' => $result,
            'track_id' => $track,
            'merchant_requested_order_id' => $order->get_meta('UPayments_order_id'),
            'total_price' => $order->get_total(),
            'currency_type' => $order->get_currency(),
            'reference' => (string) $order->get_id(),
            'payment_type' => 'KNET',
        );
        if ($payment_id !== null) { $tx['payment_id'] = $payment_id; }
        return $tx;
    }
    function set_provider_transaction(array $tx, $code = 201) {
        \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array(
            'code' => $code,
            'body' => json_encode(array('status' => true, 'data' => array('transaction' => $tx))),
        );
    }
    function private_call($class, $method, array $args = array()) {
        $r = new \ReflectionMethod($class, $method);
        if (\PHP_VERSION_ID < 80100) {
            $r->setAccessible(true);
        }
        return $r->invokeArgs(null, $args);
    }

    // Scenario T1 (0b Task 8, Review Focus 3): a pre-switch order, legacy keys only and
    // payment_method 'upayments', paid by a webhook that arrives after cutover.
    const T1_ORDER = 600;
    const T1_TRACK = 'track-t1';
    const T1_PAYMENT = 'pay-t1';

    function t1_fixture() {
        list(, $order) = reset_fixture(T1_ORDER);
        $gateway = new \Simplixi\SUPCheckout\Gateway\Gateway();
        \Simplixi\SUPCheckout\Payment\state()['gateway'] = $gateway;
        \Simplixi\SUPCheckout\Payment\state()['options'][\Simplixi\SUPCheckout\Takeover\TakeoverState::OPTION] = json_encode(array(
            'status' => 'cut_over',
            'cut_over_at' => 1700000000,
            'cursor' => 0,
            'totals' => array(),
        ));
        \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
        set_provider_transaction(transaction_for($order, 'CAPTURED', T1_TRACK, T1_PAYMENT));
        return array($gateway, $order);
    }

    /**
     * T1 route child: one real WC-API dispatch of woocommerce_api_{route}, every listener
     * PaymentLifecycle::bootstrap() attached in priority order, through the production
     * exit(). The response lines and, at shutdown, the order state are printed so the
     * parent can compare the two routes byte for byte.
     *
     * @param string $route      wc_upayments or supcheckout.
     * @param string $mode       webhook (POST) or browser (GET with the page marker). A webhook can have
     *                           a signature form after a hyphen (valid, wrong, expired, malformed), and
     *                           "-flood" at the end takes every slot unsigned callbacks may use first.
     *                           browser-valid is a browser return by POST with a valid signature.
     * @param string $state_file JSON order state of an earlier child, '' for a fresh order.
     */
    function t1_route_child($route, $mode, $state_file) {
        function status_header($code) { echo 'STATUS:' . (int) $code . "\n"; }
        function wp_safe_redirect($url) { echo 'REDIRECT:' . $url . "\n"; return true; }
        function wc_nocache_headers() { echo "NOCACHE_HEADERS\n"; }
        function wp_unslash($value) { return $value; }
        function is_user_logged_in() { return false; }
        function home_url($path = '') { return 'https://shop.test' . $path; }
        function site_url($path = '') { return 'https://shop.test' . $path; }
        function sanitize_text_field($text) { return trim(strip_tags((string) $text)); }
        function esc_url_raw($url) { return (string) $url; }
        function update_option($name, $value, $autoload = null) { return \Simplixi\SUPCheckout\Payment\update_option($name, $value, $autoload); }
        function wc_get_page_permalink($page) { return 'https://shop.test/' . $page . '/'; }
        function add_query_arg($key, $value, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . $key . '=' . $value; }
        eval('namespace Simplixi\SUPCheckout\Takeover; function header($line) { echo "HEADER:" . $line . "\n"; } function headers_sent() { return false; }');

        list(, $order) = t1_fixture();
        if ($state_file !== '') {
            $saved = json_decode((string) file_get_contents($state_file), true);
            $order->status = $saved['status'];
            $order->transaction_id = $saved['transaction_id'];
            $order->payment_complete_calls = $saved['payment_complete_calls'];
            $order->notes = $saved['notes'];
            $order->meta = $saved['meta'];
        }
        register_shutdown_function(function () use ($order) {
            $meta = $order->meta;
            ksort($meta);
            foreach ($meta as $key => $value) {
                // The per-minute callback lookup bucket (gmdate('YmdHi')) is the only clock value.
                $meta[$key] = is_string($value) ? preg_replace('/^[0-9]{12}:/', 'MINUTE:', $value) : $value;
            }
            $signature = \Simplixi\SUPCheckout\Provider\WebhookDiagnostics::status(get_option(\Simplixi\SUPCheckout\Provider\WebhookDiagnostics::OPTION), time());
            echo 'SIGNATURE:' . ($signature['valid_at'] > 0 ? 'valid' : ($signature['unknown_format'] ? 'unknown_format' : $signature['reason'])) . "\n";
            echo 'REMOTE_CALLS:' . \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'] . "\n";
            echo 'ORDER_STATE:' . json_encode(array(
                'status' => $order->status,
                'transaction_id' => $order->transaction_id,
                'payment_complete_calls' => $order->payment_complete_calls,
                'notes' => $order->notes,
                'meta' => $meta,
            )) . "\n";
        });

        PaymentLifecycle::bootstrap();
        $keys = array('wc_order_id' => (string) T1_ORDER, 'track_id' => T1_TRACK, 'requested_order_id' => 'merchant-order-' . T1_ORDER);
        if (strpos($mode, 'webhook') === 0) {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_GET = array();
            $_POST = $keys;
            t1_sign_request($route, $mode, $keys);
        } else {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_GET = array('page' => 'success') + $keys;
            $_POST = array();
            if ($mode === 'browser-valid') {
                $_SERVER['REQUEST_METHOD'] = 'POST';
                t1_sign_request($route, $mode, $keys);
            }
        }

        $queue = array();
        foreach (\Simplixi\SUPCheckout\Payment\state()['actions'] as $index => $action) {
            if ($action[0] === 'woocommerce_api_' . $route) {
                $queue[] = array((int) $action[2], $index, $action[1]);
            }
        }
        usort($queue, function ($left, $right) {
            return $left[0] === $right[0] ? $left[1] <=> $right[1] : $left[0] <=> $right[0];
        });
        echo 'LISTENERS:' . count($queue) . "\n";
        foreach ($queue as $entry) {
            call_user_func($entry[2]);
        }
        echo "ROUTE_RETURNED_UNEXPECTEDLY\n";
        exit(65);
    }

    /** The signature headers and raw body of a "webhook-..." mode, and the slots a "-flood" uses up. */
    function t1_sign_request($route, $mode, array $keys) {
        $body = 'track_id=' . $keys['track_id'] . '&requested_order_id=' . $keys['requested_order_id'] . '&trn_udf=a+b% c';
        $_SERVER['REQUEST_URI'] = '/wc-api/' . $route . '/?wc_order_id=' . T1_ORDER;
        require_once __DIR__ . '/../support/php-input.php';
        \SUPCheckout_Test_Php_Input::set($body);
        $time = (string) (time() - (strpos($mode, '-expired') !== false ? 3600 : 0));
        $signature = base64_encode(hash_hmac('sha256', $time . 'POSThttps://shop.test' . $_SERVER['REQUEST_URI'] . $body, 'test-hmac-secret', true));
        if (preg_match('/-(valid|wrong|expired|malformed)/', $mode, $form) === 1) {
            $_SERVER['HTTP_X_TIMESTAMP'] = $time;
            $_SERVER['HTTP_X_SIGNATURE'] = $form[1] === 'wrong' ? base64_encode(str_repeat('x', 32)) : ($form[1] === 'malformed' ? 'x' : $signature);
        }
        for ($i = 0; substr($mode, -6) === '-flood' && $i < 40; $i++) {
            StatusRateGate::acquire(\Simplixi\SUPCheckout\Payment\state()['gateway'], 'webhook');
        }
    }

    function t1_run_route_child($route, $mode, $state_file = '') {
        $command = escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 ' . escapeshellarg(__FILE__)
            . ' --t1-route ' . escapeshellarg($route) . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg($state_file);
        $pipes = array();
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($process)) {
            return array('exit' => 127, 'stdout' => '', 'stderr' => 'proc_open failed', 'state' => null);
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $state = null;
        // What the setup checks learned is reported apart: it is the one thing a signature may change.
        $signature = preg_match('/^SIGNATURE:(.*)\n/m', $stdout, $match) === 1 ? $match[1] : null;
        $stdout = (string) preg_replace('/^SIGNATURE:.*\n/m', '', $stdout);
        if (preg_match('/^ORDER_STATE:(.*)$/m', $stdout, $match) === 1) {
            $state = json_decode($match[1], true);
        }
        return array('exit' => (int) $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'state' => $state, 'signature' => $signature);
    }

    if (isset($argv[1]) && $argv[1] === '--t1-route') {
        t1_route_child((string) $argv[2], (string) $argv[3], isset($argv[4]) ? (string) $argv[4] : '');
    }

    // Exact provider result table, including fail-closed future values.
    $class_cases = array(
        'CAPTURED' => ProviderResult::CAPTURED,
        'PENDING' => ProviderResult::PENDING,
        'AUTHORIZED' => ProviderResult::PENDING,
        'APPROVED' => ProviderResult::PENDING,
        'NOT CAPTURED' => ProviderResult::FAILED,
        'FAILED' => ProviderResult::FAILED,
        'ERROR' => ProviderResult::FAILED,
        'CANCELED' => ProviderResult::CANCELLED,
        'REFUND' => ProviderResult::INDETERMINATE,
        'VOIDED' => ProviderResult::INDETERMINATE,
        'Processing' => ProviderResult::INDETERMINATE,
        'captured' => ProviderResult::INDETERMINATE,
        'FUTURE_STATUS' => ProviderResult::INDETERMINATE,
    );
    foreach ($class_cases as $input => $expected) { same(ProviderResult::classify($input), $expected, 'classifier ' . $input); }
    same(ProviderResult::classify(null), ProviderResult::INDETERMINATE, 'classifier NULL fail closed');
    same(ProviderResult::classify(''), ProviderResult::INDETERMINATE, 'classifier empty fail closed');

    // Conflict-safe GET/POST merge.
    same(PaymentLifecycle::merge_request_value(array('x' => '1'), array(), 'x')['value'], '1', 'GET-only request value');
    same(PaymentLifecycle::merge_request_value(array(), array('x' => '2'), 'x')['value'], '2', 'POST-only request value');
    ok(PaymentLifecycle::merge_request_value(array('x' => '1'), array('x' => '1'), 'x')['valid'], 'identical GET/POST accepted');
    ok(!PaymentLifecycle::merge_request_value(array('x' => '1'), array('x' => '2'), 'x')['valid'], 'conflicting GET/POST rejected');
    ok(!PaymentLifecycle::merge_request_value(array('x' => array('1')), array(), 'x')['valid'], 'array GET rejected');

    // UPayments appends its return query with "?" to a URL that already has one,
    // so wc_order_id arrives as "<id>?payment_id=..." (sandbox, 2026-10-15).
    same(PaymentLifecycle::parse_callback_order_id('11577'), 11577, 'callback order id: plain digits');
    same(PaymentLifecycle::parse_callback_order_id('11577?payment_id=100628810000033571&result=CAPTURED'), 11577, 'callback order id: provider-glued query keeps the leading id');
    same(PaymentLifecycle::parse_callback_order_id('11577?'), 11577, 'callback order id: bare trailing question mark');
    same(PaymentLifecycle::parse_callback_order_id('11577x'), null, 'callback order id: other trailing text still rejected');
    same(PaymentLifecycle::parse_callback_order_id('?11577'), null, 'callback order id: leading question mark rejected');
    same(PaymentLifecycle::parse_callback_order_id('0?payment_id=1'), null, 'callback order id: zero rejected');
    same(PaymentLifecycle::parse_callback_order_id('1157 7?x'), null, 'callback order id: spaces rejected');
    same(PaymentLifecycle::parse_callback_order_id(array('11577')), null, 'callback order id: array rejected');
    same(PaymentLifecycle::parse_callback_order_id(str_repeat('9', 19) . '?x'), null, 'callback order id: over-long id rejected');
    ok(!PaymentLifecycle::merge_request_value(array(), array('x' => array('1')), 'x')['valid'], 'array POST rejected');
    ok(!PaymentLifecycle::merge_request_value(array(), array(), 'x')['present'], 'missing request field remains missing');

    // Binding contract and null/processing semantics.
    list($gateway, $order) = reset_fixture(510);
    $base_tx = transaction_for($order);
    $bound = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $base_tx);
    ok($bound['bound'], 'captured transaction binds');
    same($bound['classification'], ProviderResult::CAPTURED, 'captured classification after bind');
    $variants = array(
        'track_id' => array('different', 'binding_track_id'),
        'merchant_requested_order_id' => array('different', 'binding_merchant_requested_order_id'),
        'reference' => array('999', 'binding_reference'),
        'currency_type' => array('USD', 'binding_currency'),
        'total_price' => array('9.000', 'binding_amount'),
    );
    foreach ($variants as $field => $case) {
        $tx = $base_tx; $tx[$field] = $case[0];
        $r = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $tx);
        ok(!$r['bound'], 'binding mismatch rejects ' . $field);
        same($r['reason'], $case[1], 'binding mismatch reason ' . $field);
    }
    $tx = $base_tx; unset($tx['payment_id']);
    same(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $tx)['reason'], 'captured_payment_id_missing', 'CAPTURED requires payment id');
    $pending = transaction_for($order, 'PENDING', 'track-abc', null);
    $r = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $pending);
    ok($r['bound'], 'PENDING binds without payment id');
    same($r['classification'], ProviderResult::PENDING, 'PENDING remains pending');
    $null_result = transaction_for($order, null, 'track-abc', null);
    $r = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $null_result);
    ok($r['bound'], 'documented NULL result still binds identity');
    same($r['classification'], ProviderResult::INDETERMINATE, 'documented NULL result is indeterminate');
    $processing = transaction_for($order, 'Processing', 'track-abc', null);
    $r = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $processing);
    ok($r['bound'], 'Processing result binds identity');
    same($r['classification'], ProviderResult::INDETERMINATE, 'Processing remains indeterminate');
    $bad_result = $base_tx; $bad_result['result'] = array('CAPTURED');
    same(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $bad_result)['reason'], 'result_not_string_or_null', 'non-scalar result rejected');
    $missing_result = $base_tx; unset($missing_result['result']);
    same(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $missing_result)['reason'], 'missing_field_result', 'missing result rejected');
    $exp = $base_tx; $exp['total_price'] = '1e1';
    same(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $exp)['reason'], 'amount_invalid', 'exponent amount rejected');

    // Exact provider host/path validation and 30/min gate.
    list($gateway, $order) = reset_fixture(520);
    $gateway->host = 'attacker.example'; set_provider_transaction(transaction_for($order));
    $r = StatusVerifier::verify($gateway, $order, 'track-abc');
    same($r['reason'], 'status_url_invalid', 'non-UPayments host rejected');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 0, 'invalid host makes zero HTTP calls');
    same(count(\Simplixi\SUPCheckout\Payment\state()['options']), 0, 'invalid host consumes zero rate slots');
    list($gateway, $order) = reset_fixture(521);
    $gateway->url_suffix = '?leak=1'; set_provider_transaction(transaction_for($order));
    same(StatusVerifier::verify($gateway, $order, 'track-abc')['reason'], 'status_url_invalid', 'query-bearing status URL rejected');
    list($gateway, $order) = reset_fixture(522);
    $acquired = 0; for ($i = 0; $i < 62; $i++) { if (StatusRateGate::acquire($gateway, $i < 31 ? 'reconcile' : 'webhook')) { $acquired++; } }
    same($acquired, 30, 'status rate gate allows exactly 30 slots');
    same(StatusRateGate::limit_per_minute(), 30, 'status rate contract is 30/min');

    // CAPTURED canonical Woo completion + replay barrier.
    list($gateway, $order) = reset_fixture(530);
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'captured', 'CAPTURED outcome');
    same($order->payment_complete_calls, 1, 'CAPTURED calls payment_complete once');
    same($order->update_status_calls, 0, 'CAPTURED does not direct-update paid status');
    same($order->get_transaction_id(), 'pay-123', 'Woo transaction ID is provider payment ID');
    same($order->get_status(), 'processing', 'Woo default paid status retained');
    same((string) $order->get_meta('_upay_verified_capture'), '1', 'verified capture flag set');
    same($order->get_meta('UPayments_PaymentID'), 'pay-123', 'legacy payment ID retained');
    same($order->get_meta('UPayments_TrackID'), 'track-abc', 'legacy track retained');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-abc', 'trusted cursor retained');
    $calls = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    $out2 = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out2['state'], 'captured', 'duplicate CAPTURED sees verified state');
    same($order->payment_complete_calls, 1, 'duplicate does not re-fire payment_complete');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], $calls, 'duplicate makes zero provider calls');

    // Merchant force-complete still uses Woo filter.
    list($gateway, $order) = reset_fixture(531); $gateway->force_complete = true;
    set_provider_transaction(transaction_for($order));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'browser');
    same($order->get_status(), 'completed', 'force-complete uses Woo completion filter');
    same($order->update_status_calls, 0, 'force-complete avoids direct paid update_status');

    // Existing paid state and transaction conflict.
    list($gateway, $order) = reset_fixture(532); $order->status = 'processing';
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'captured', 'existing paid order recognizes authenticated capture');
    same($order->payment_complete_calls, 0, 'existing paid order does not re-fire completion');
    same($order->get_transaction_id(), 'pay-123', 'existing paid order receives transaction ID');
    same((string) $order->get_meta('_upay_verified_capture'), '1', 'existing paid order gains verified barrier');
    list($gateway, $order) = reset_fixture(533); $order->status = 'processing'; $order->transaction_id = 'other-payment';
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'unchanged', 'transaction conflict fails closed');
    same((string) $order->get_meta('_upay_verified_capture'), '', 'transaction conflict never sets verified barrier');

    // Terminal and unresolved states.
    list($gateway, $order) = reset_fixture(540); set_provider_transaction(transaction_for($order, 'FAILED'));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'failed', 'authenticated FAILED becomes Woo failed');
    same($order->get_status(), 'failed', 'Woo failed status');
    same($order->payment_complete_calls, 0, 'FAILED never completes payment');
    list($gateway, $order) = reset_fixture(541); set_provider_transaction(array('isTerminalStatus' => true) + transaction_for($order, 'CANCELED'));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'cancelled', 'authenticated final CANCELED becomes Woo cancelled');
    same($order->get_status(), 'cancelled', 'Woo cancelled status');
    list($gateway, $order) = reset_fixture(542); set_provider_transaction(transaction_for($order, 'PENDING', 'track-pending', null));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-pending', 'webhook');
    same($out['state'], 'pending', 'PENDING remains unresolved');
    same($order->get_status(), 'pending', 'PENDING stays unpaid');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'PENDING schedules first reconciliation');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(542)) !== false, 'PENDING event scheduled');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(542);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-pending', 'pay-final'));
    PaymentLifecycle::reconcile_order(542);
    same($order->get_status(), 'processing', 'reconciliation CAPTURED reaches paid state');
    same($order->get_transaction_id(), 'pay-final', 'reconciliation stores final payment ID');
    same((string) $order->get_meta('_upay_verified_capture'), '1', 'reconciliation sets verified capture');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(542)) === false, 'terminal capture clears reconciliation');

    // NULL result is persisted as non-terminal evidence and reconciled.
    list($gateway, $order) = reset_fixture(543); set_provider_transaction(transaction_for($order, null, 'track-null', null));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-null', 'webhook');
    same($out['state'], 'pending', 'NULL result remains unresolved');
    same($order->get_status(), 'pending', 'NULL result stays unpaid');
    same($order->get_meta('_simplixpay_upayments_provider_result_v1'), 'NULL', 'NULL evidence is explicit');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'NULL result schedules reconciliation');

    // Paid/refunded orders cannot be downgraded/resurrected.
    list($gateway, $order) = reset_fixture(544); $order->status = 'processing'; $order->transaction_id = 'pay-existing';
    set_provider_transaction(transaction_for($order, 'FAILED', 'track-abc', 'pay-existing'));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['state'], 'unchanged', 'terminal result cannot downgrade paid order');
    same($order->get_status(), 'processing', 'paid state preserved');
    list($gateway, $order) = reset_fixture(545); $order->status = 'refunded';
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['reason'], 'refunded', 'refunded preflight result');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 0, 'refunded order makes zero provider calls');

    // Initial transient status failure survives via separate unverified cursor.
    list($gateway, $order) = reset_fixture(546);
    ok(private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-transient', $order->get_meta('UPayments_order_id'))), 'locally preflighted callback cursor can be remembered');
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-transient', 'webhook');
    same($out['reason'], 'unexpected_http_500', 'initial transient status failure remains unpaid');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), 'track-transient', 'unverified cursor retained for retry');
    same($order->get_meta('_simplixpay_upayments_unverified_requested_v1'), $order->get_meta('UPayments_order_id'), 'unverified cursor is paired to current provider order identity');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'transient failure schedules reconciliation');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(546)) !== false, 'transient failure has scheduled retry');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(546);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-transient', 'pay-recovered'));
    PaymentLifecycle::reconcile_order(546);
    same($order->get_status(), 'processing', 'unverified cursor reconciliation can recover capture');
    same($order->get_transaction_id(), 'pay-recovered', 'recovered capture stores payment ID');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'unverified cursor erased after authenticated bind');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-transient', 'cursor promoted to trusted after bind');
    same($order->get_meta('_simplixpay_upayments_status_requested_v1'), $order->get_meta('UPayments_order_id'), 'trusted cursor is paired to provider order identity');

    // Authenticated binding mismatch discards untrusted retry cursor.
    list($gateway, $order) = reset_fixture(547);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-bad', $order->get_meta('UPayments_order_id')));
    $bad = transaction_for($order, 'PENDING', 'track-bad', null); $bad['reference'] = '999';
    set_provider_transaction($bad);
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-bad', 'webhook');
    same($out['reason'], 'binding_reference', 'authenticated binding mismatch rejected');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'binding mismatch clears unverified cursor');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(547)) === false, 'binding mismatch leaves no retry event');
    // U1 (A1-04): a reference mismatch is not this order's transaction, so the
    // unbound-transaction note stays limited to amount and currency mismatches.
    same(count($order->notes), 0, 'U1 A1-04 a reference mismatch adds no unbound-transaction note');

    // A new Charge attempt on the same Woo order rotates provider order identity.
    // Stale unpaid cursor state must not pin the new attempt to the old track.
    list($gateway, $order) = reset_fixture(548);
    set_provider_transaction(transaction_for($order, 'PENDING', 'track-old', null));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-old', 'webhook');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-old', 'old attempt establishes trusted cursor');
    same($order->get_meta('_simplixpay_upayments_status_requested_v1'), 'merchant-order-548', 'old attempt trusted requested identity stored');
    $order->update_meta_data('UPayments_order_id', 'merchant-order-548-new');
    $order->save();
    ok(private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-new', 'merchant-order-548-new')), 'new Charge identity can rotate stale unpaid cursor state');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), '', 'old trusted track cleared for new Charge attempt');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), 'track-new', 'new attempt owns unverified cursor');
    $new_tx = transaction_for($order, 'CAPTURED', 'track-new', 'pay-new');
    set_provider_transaction($new_tx);
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-new', 'webhook');
    same($out['state'], 'captured', 'new same-order Charge attempt can capture');
    same($order->get_transaction_id(), 'pay-new', 'new attempt payment ID becomes canonical Woo transaction ID');

    // R-1: a stored total changed while the status request was in flight is caught by
    // the first bind, which reads the persisted total after the provider response.
    list($gateway, $order) = reset_fixture(549); set_provider_transaction(transaction_for($order));
    \Simplixi\SUPCheckout\Payment\state()['remote_mutator'] = function () use ($order) {
        $fresh = clone $order; $fresh->total = '11.000';
        \Simplixi\SUPCheckout\Payment\state()['orders'][$order->get_id()] = $fresh;
    };
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['reason'], 'binding_amount', 'R-1 the first bind sees a stored total changed during the status request');
    same($order->payment_complete_calls, 0, 'R-1 a stored-total change never completes the original order');

    // TOCTOU: provider binds original snapshot, fresh order changes under lock (after
    // the first bind, as the lock is taken).
    list($gateway, $order) = reset_fixture(550); set_provider_transaction(transaction_for($order));
    \Simplixi\SUPCheckout\Payment\state()['remote_mutator'] = function () use ($order) {
        \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($order) {
            $fresh = clone $order; $fresh->total = '11.000';
            \Simplixi\SUPCheckout\Payment\state()['orders'][$order->get_id()] = $fresh;
        };
    };
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['reason'], 'binding_changed_under_lock', 'fresh-order rebind catches TOCTOU total change');
    same($order->payment_complete_calls, 0, 'TOCTOU change never completes original order');

    // Atomic lock contention and stale-lock CAS recovery.
    list($gateway, $order) = reset_fixture(551); set_provider_transaction(transaction_for($order));
    $lock_record = private_call(OrderLock::class, 'encode_record', array(str_repeat('a', 32), time() + 30));
    \Simplixi\SUPCheckout\Payment\state()['options']['simplixpay_upay_order_lock_v1_551'] = $lock_record;
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out['reason'], 'order_lock_contention', 'live order lock contention fails closed');
    same($out['state'], 'capture_in_progress', 'B2 lock contention after a verified CAPTURED reports a capture in progress');
    same($order->payment_complete_calls, 0, 'lock contention prevents completion');

    \Simplixi\SUPCheckout\Payment\reset_state();
    $stale_name = 'simplixpay_upay_order_lock_v1_570';
    $stale_record = private_call(OrderLock::class, 'encode_record', array(str_repeat('b', 32), time() - 5));
    \Simplixi\SUPCheckout\Payment\state()['options'][$stale_name] = $stale_record;
    $token = OrderLock::acquire(570);
    ok(is_string($token) && $token !== '', 'stale lock is recovered atomically');
    OrderLock::release(570, $token);
    ok(!array_key_exists($stale_name, \Simplixi\SUPCheckout\Payment\state()['options']), 'owner releases exact recovered lock');

    \Simplixi\SUPCheckout\Payment\reset_state();
    $race_name = 'simplixpay_upay_order_lock_v1_571';
    $old = private_call(OrderLock::class, 'encode_record', array(str_repeat('c', 32), time() - 5));
    $new = private_call(OrderLock::class, 'encode_record', array(str_repeat('d', 32), time() + 30));
    \Simplixi\SUPCheckout\Payment\state()['options'][$race_name] = $old;
    \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($race_name, $new) {
        \Simplixi\SUPCheckout\Payment\state()['options'][$race_name] = $new;
    };
    same(OrderLock::acquire(571), null, 'stale recovery loses CAS when newer owner wins');
    same(\Simplixi\SUPCheckout\Payment\state()['options'][$race_name], $new, 'stale recovery never deletes newer owner lock');

    // Bounded retry/exhaustion: initial schedule + four cron opportunities max.
    list($gateway, $order) = reset_fixture(560); set_provider_transaction(transaction_for($order, 'PENDING', 'track-retry', null));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-retry', 'webhook');
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(560);
        PaymentLifecycle::reconcile_order(560);
    }
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 4, 'reconciliation attempts capped at four');
    same((string) $order->get_meta('_simplixpay_upayments_reconcile_exhausted_v1'), '1', 'reconciliation exhaustion is durable');
    ok(count($order->notes) === 1, 'reconciliation exhaustion note emitted once');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(560)) === false, 'no event remains after exhaustion');

    // C1: acquisition must be atomic even where WordPress add_option() is not.
    \Simplixi\SUPCheckout\Payment\reset_state();
    \Simplixi\SUPCheckout\Payment\state()['wp_add_option_race'] = true;
    $first = OrderLock::acquire(880);
    ok(is_string($first) && $first !== '', 'C1 first worker acquires the order lock');
    same(OrderLock::acquire(880), null, 'C1 a racing second worker never acquires a held order lock');
    OrderLock::release(880, $first);
    ok(is_string(OrderLock::acquire(880)), 'C1 the lock is acquirable again after release');
    \Simplixi\SUPCheckout\Payment\reset_state();
    \Simplixi\SUPCheckout\Payment\state()['wp_add_option_race'] = true;
    $race_gateway = new FakeGateway();
    $granted = 0; for ($i = 0; $i < 80; $i++) { if (StatusRateGate::acquire($race_gateway, $i < 40 ? 'reconcile' : 'webhook')) { $granted++; } }
    same($granted, 30, 'C1 the status rate gate grants exactly 30 slots under add_option races');
    \Simplixi\SUPCheckout\Payment\reset_state();

    // ---- Lifecycle hardening (2026-10-10 review) ----
    $prior_meta = '_simplixpay_upayments_prior_requested_v1';
    $rotate = function (FakeOrder $order, $new_requested) use ($prior_meta) {
        $order->meta[$prior_meta] = array($order->get_meta('UPayments_order_id'));
        $order->meta['UPayments_order_id'] = $new_requested;
    };
    $prior_tx = function (FakeOrder $order, $requested, $result, $track, $payment_id) {
        $tx = transaction_for($order, $result, $track, $payment_id);
        $tx['merchant_requested_order_id'] = $requested;
        return $tx;
    };

    // H1: a capture on a superseded Charge attempt pays the still-unpaid order.
    list($gateway, $order) = reset_fixture(580);
    $rotate($order, 'merchant-order-580-b');
    set_provider_transaction($prior_tx($order, 'merchant-order-580', 'CAPTURED', 'track-a', 'pay-a'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-580', 'webhook');
    same($out['state'], 'captured', 'H1 superseded-attempt capture completes unpaid order');
    same($order->get_status(), 'processing', 'H1 order reaches Woo paid state');
    same($order->get_transaction_id(), 'pay-a', 'H1 superseded payment ID becomes Woo transaction ID');
    same((string) $order->get_meta('_upay_verified_capture'), '1', 'H1 verified capture barrier set');
    same($order->get_meta('UPayments_WHS'), 'completed', 'H1 public status poll reports completed');
    same($order->get_meta('UPayments_order_id'), 'merchant-order-580-b', 'H1 current provider identity is not rewritten');

    // H1: an identity that never belonged to this order is refused before any provider call.
    list($gateway, $order) = reset_fixture(581);
    $rotate($order, 'merchant-order-581-b');
    set_provider_transaction($prior_tx($order, 'foreign-order', 'CAPTURED', 'track-x', 'pay-x'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-x', 'foreign-order', 'webhook');
    same($out['reason'], 'unknown_attempt', 'H1 foreign provider identity refused');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 0, 'H1 foreign identity makes zero provider calls');

    // H1: a non-captured result for a superseded attempt never changes the order.
    list($gateway, $order) = reset_fixture(582);
    $rotate($order, 'merchant-order-582-b');
    set_provider_transaction(array('isTerminalStatus' => true) + $prior_tx($order, 'merchant-order-582', 'NOT CAPTURED', 'track-f', null));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-f', 'merchant-order-582', 'webhook');
    same($out['reason'], 'secondary_not_captured', 'H1 superseded failure is ignored');
    same($order->get_status(), 'pending', 'H1 superseded failure leaves order pending');
    same($order->update_status_calls, 0, 'H1 superseded failure makes no status change');

    // H1: a second capture on an already-paid order is flagged for manual refund, once.
    list($gateway, $order) = reset_fixture(583);
    $rotate($order, 'merchant-order-583-b');
    set_provider_transaction($prior_tx($order, 'merchant-order-583-b', 'CAPTURED', 'track-b', 'pay-b'));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-b', 'webhook');
    same($order->get_transaction_id(), 'pay-b', 'H1 current attempt paid the order first');
    set_provider_transaction($prior_tx($order, 'merchant-order-583', 'CAPTURED', 'track-a', 'pay-a'));
    $notes_before = count($order->notes);
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-583', 'webhook');
    same($out['state'], 'duplicate_capture', 'H1 duplicate capture detected');
    same($order->get_transaction_id(), 'pay-b', 'H1 duplicate never replaces the canonical transaction');
    same($order->payment_complete_calls, 1, 'H1 duplicate never re-completes the order');
    same(count($order->notes), $notes_before + 1, 'H1 duplicate adds one admin note');
    ok(strpos(end($order->notes), 'pay-a') !== false, 'H1 duplicate note names the extra payment ID');
    PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-583', 'webhook');
    same(count($order->notes), $notes_before + 1, 'H1 repeated duplicate callback adds no further note');

    // H4: within one attempt, a later CAPTURED track overrides an earlier bound non-captured track.
    list($gateway, $order) = reset_fixture(584);
    set_provider_transaction(transaction_for($order, 'NOT CAPTURED', 'track-1', null));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-1', 'webhook');
    same($order->get_status(), 'failed', 'H4 first track failed the order');
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-2', 'pay-2'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-2', 'merchant-order-584', 'webhook');
    same($out['state'], 'captured', 'H4 later captured track in the same attempt is applied');
    same($order->get_transaction_id(), 'pay-2', 'H4 captured track payment ID recorded');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-2', 'H4 trusted cursor moves to the captured track');
    // A later non-captured track cannot downgrade a verified capture.
    set_provider_transaction(transaction_for($order, 'NOT CAPTURED', 'track-3', null));
    PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-3', 'merchant-order-584', 'webhook');
    same($order->get_status(), 'processing', 'H4 later failed track cannot downgrade paid order');

    // H2: callback lookups are throttled per order and cannot drain the reconcile reserve.
    list($gateway, $order) = reset_fixture(585);
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    $reasons = array();
    for ($i = 0; $i < 5; $i++) {
        $reasons[] = PaymentLifecycle::process_order_status($gateway, $order, 'track-h2', 'webhook')['reason'];
    }
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 3, 'H2 one order gets at most 3 callback lookups per minute');
    same(end($reasons), 'callback_rate_limited', 'H2 excess callback lookup is refused locally');
    list($gateway, $order) = reset_fixture(586);
    $callback_slots = 0;
    for ($i = 0; $i < 40; $i++) { if (StatusRateGate::acquire($gateway, 'webhook')) { $callback_slots++; } }
    same($callback_slots, 24, 'H2 callback sources may use at most 24 of 30 global slots');
    $reconcile_slots = 0;
    for ($i = 0; $i < 40; $i++) { if (StatusRateGate::acquire($gateway, 'reconcile')) { $reconcile_slots++; } }
    same($reconcile_slots, 6, 'H2 six global slots stay reserved for reconciliation');
    // Review finding 12: a burst of declines must not push real callbacks out of the gate.
    list($gateway, $order) = reset_fixture(588);
    for ($i = 0; $i < 40; $i++) { StatusRateGate::acquire($gateway, 'reconcile'); }
    $callback_slots = 0;
    for ($i = 0; $i < 40; $i++) { if (StatusRateGate::acquire($gateway, 'webhook')) { $callback_slots++; } }
    same($callback_slots, 12, 'H2 twelve global slots stay reserved for callbacks');

    // H3: a verified CAPTURED that WooCommerce fails to record is retried and surfaced.
    list($gateway, $order) = reset_fixture(587);
    $throwing = new class(587, 'merchant-order-587') extends FakeOrder {
        public $throw = true;
        public function payment_complete($transaction_id = '') {
            if ($this->throw) { throw new \RuntimeException('simulated completion failure'); }
            parent::payment_complete($transaction_id);
        }
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][587] = $throwing;
    set_provider_transaction(transaction_for($throwing, 'CAPTURED', 'track-h3', 'pay-h3'));
    $out = PaymentLifecycle::process_order_status($gateway, $throwing, 'track-h3', 'webhook');
    same($out['state'], 'unchanged', 'H3 failed completion stays unpaid');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(587)) !== false, 'H3 failed completion schedules reconciliation');
    same(count($throwing->notes), 1, 'H3 failed completion adds one admin note');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(587);
    $throwing->throw = false;
    PaymentLifecycle::reconcile_order(587);
    same($throwing->get_status(), 'processing', 'H3 reconciliation recovers the capture');
    same($throwing->get_transaction_id(), 'pay-h3', 'H3 recovered capture stores payment ID');

    list($gateway, $order) = reset_fixture(588);
    $no_paid = new class(588, 'merchant-order-588') extends FakeOrder {
        public function payment_complete($transaction_id = '') { $this->payment_complete_calls++; }
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][588] = $no_paid;
    set_provider_transaction(transaction_for($no_paid, 'CAPTURED', 'track-h3b', 'pay-h3b'));
    $out = PaymentLifecycle::process_order_status($gateway, $no_paid, 'track-h3b', 'webhook');
    same($out['reason'], 'payment_complete_failed', 'H3 completion postcondition failure reported');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(588)) !== false, 'H3 postcondition failure schedules reconciliation');
    same(count($no_paid->notes), 1, 'H3 postcondition failure adds one admin note');

    // H1: a capture that arrives after the customer switched the order to another
    // gateway is surfaced for manual review and never marks the order paid.
    list($gateway, $order) = reset_fixture(589);
    $order->payment_method = 'cod';
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-sw', 'pay-sw'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-sw', 'merchant-order-589', 'webhook');
    same($out['state'], 'unapplied_capture', 'H1 capture after gateway switch is not applied');
    same($order->get_status(), 'pending', 'H1 gateway-switched order stays unpaid');
    same($order->payment_complete_calls, 0, 'H1 gateway-switched order is never completed');
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'pay-sw') !== false, 'H1 gateway-switched capture adds one note naming the payment');
    list($gateway, $order) = reset_fixture(592);
    $order->payment_method = 'cod';
    unset($order->meta['UPayments_order_id']);
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-sw', 'merchant-order-592', 'webhook');
    same($out['reason'], 'local_preflight_failed', 'H1 non-UPayments order without provider identity is refused');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 0, 'H1 refused order makes zero provider calls');

    // R1: once an earlier attempt paid the order, a capture on the current attempt is still recorded.
    list($gateway, $order) = reset_fixture(593);
    $rotate($order, 'merchant-order-593-b');
    set_provider_transaction($prior_tx($order, 'merchant-order-593', 'CAPTURED', 'track-a', 'pay-a'));
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-593', 'webhook');
    same($order->get_transaction_id(), 'pay-a', 'R1 earlier attempt paid the order');
    set_provider_transaction($prior_tx($order, 'merchant-order-593-b', 'CAPTURED', 'track-2', 'pay-2'));
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-2', 'merchant-order-593-b', 'webhook');
    same($out['state'], 'duplicate_capture', 'R1 current-attempt capture on paid order is recorded');
    ok(strpos(end($order->notes), 'pay-2') !== false, 'R1 duplicate note names the current-attempt payment');
    same($order->get_transaction_id(), 'pay-a', 'R1 canonical transaction unchanged');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-a', 'R1 paid order keeps its trusted cursor');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'R1 paid order gains no unverified cursor');
    // The paid track itself is answered locally.
    list($gateway, $order) = reset_fixture(597);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-p', 'pay-p'));
    PaymentLifecycle::route_callback($gateway, $order, 'track-p', 'merchant-order-597', 'webhook');
    $calls = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-p', 'merchant-order-597', 'browser');
    same($out['state'], 'captured', 'R1 replay of the paid track reports captured');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], $calls, 'R1 replay of the paid track makes zero provider calls');

    // R2: a secondary capture whose lookup is deferred is retried by bounded reconciliation.
    list($gateway, $order) = reset_fixture(594);
    $rotate($order, 'merchant-order-594-b');
    $order->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-594', 'webhook');
    same($out['reason'], 'callback_rate_limited', 'R2 throttled secondary lookup deferred');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_secondary', array(594)) !== false, 'R2 deferred secondary lookup scheduled');
    same(\Simplixi\SUPCheckout\Takeover\TakeoverState::get()['status'], 'idle', 'R2 runs on an idle store');
    same(\Simplixi\SUPCheckout\Payment\state()['schedule_calls'], array(array('simplixpay_upayments_reconcile_secondary', array(594))), 'R2 idle schedule_secondary schedules the legacy hook with one int order id');
    set_provider_transaction($prior_tx($order, 'merchant-order-594', 'CAPTURED', 'track-a', 'pay-a'));
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    PaymentLifecycle::reconcile_secondary(594);
    same($order->get_status(), 'processing', 'R2 secondary reconciliation completes the order');
    same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'R2 resolved secondary cursor cleared');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_secondary', array(594)) === false, 'R2 nothing left scheduled');

    list($gateway, $order) = reset_fixture(595);
    $rotate($order, 'merchant-order-595-b');
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-595', 'webhook');
    for ($attempt = 0; $attempt < 6; $attempt++) {
        \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
        PaymentLifecycle::reconcile_secondary(595);
    }
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], 5, 'R2 secondary retries are capped at four after the callback');
    same(count($order->notes), 1, 'R2 secondary exhaustion adds one note');
    ok(strpos($order->notes[0], 'track-a') !== false, 'R2 exhaustion note names the unverified track');
    same($order->get_status(), 'pending', 'R2 exhausted secondary leaves order unpaid');

    // R2b: a callback track is untrusted input. Markup in it must reach the admin
    // order note as inert text (WooCommerce renders notes through wp_kses_post).
    list($gateway, $order) = reset_fixture(598);
    $rotate($order, 'merchant-order-598-b');
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    $hostile_track = '<a/href=//evil.example>refund</a>';
    $remote_calls_before = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    PaymentLifecycle::route_callback($gateway, $order, $hostile_track, 'merchant-order-598', 'webhook');
    for ($attempt = 0; $attempt < 6; $attempt++) {
        \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
        PaymentLifecycle::reconcile_secondary(598);
    }
    // HMAC Round 1 (L-5): a track outside the provider's track ID characters is refused
    // before the status URL is built, so it reaches neither UPayments nor a note.
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], $remote_calls_before, 'R2b a hostile callback track never reaches UPayments');
    same(count($order->notes), 0, 'R2b a hostile callback track adds no note');
    // The exhaustion note still escapes any track it names (defense in depth).
    private_call(PaymentLifecycle::class, 'notify_expired_secondary', array($order, array(
        array('track' => $hostile_track, 'requested' => 'merchant-order-598', 'runs' => 4, 'kind' => 'unknown'),
    )));
    same(count($order->notes), 1, 'R2b hostile-track exhaustion adds one note');
    ok(isset($order->notes[0]) && strpos($order->notes[0], '<a') === false, 'R2b exhaustion note never carries markup from a callback track');
    ok(isset($order->notes[0]) && strpos($order->notes[0], '&lt;a/href=//evil.example&gt;') !== false, 'R2b exhaustion note shows the track as escaped text');

    // I-6: the callback boundary accepts exactly the track IDs StatusVerifier can ask
    // UPayments about (StatusVerifier::TRACK_ID_PATTERN). A dot-segment track with a
    // matching requested_order_id is refused before anything is written: no callback
    // limiter, no sweep cursor, no reconciliation, no egress. (Characterized first:
    // before I-6 the same track was accepted and wrote both metas.)
    list($gateway, $order) = reset_fixture(599);
    $dot_track = 'track..599';
    $remote_calls_before = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    same(private_call(PaymentLifecycle::class, 'parse_track_id', array($dot_track)), null, 'I-6 parse_track_id refuses a dot-segment track');
    PaymentLifecycle::route_callback($gateway, $order, $dot_track, 'merchant-order-599', 'webhook');
    ok(!array_key_exists('_simplixpay_upayments_unverified_track_v1', $order->meta), 'I-6 a dot-segment track is never stored as the sweep cursor');
    ok(!array_key_exists('_simplixpay_upayments_callback_lookups_v1', $order->meta), 'I-6 a dot-segment track writes no callback limiter');
    same(\Simplixi\SUPCheckout\Payment\state()['scheduled'], array(), 'I-6 a dot-segment track schedules no reconciliation');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], $remote_calls_before, 'I-6 a dot-segment track never reaches UPayments');
    foreach (array('track/599', 'track%2e599', '-track', 'track 599', str_repeat('a', 256)) as $refused_track) {
        same(private_call(PaymentLifecycle::class, 'parse_track_id', array($refused_track)), null, 'I-6 parse_track_id refuses ' . substr($refused_track, 0, 12));
    }
    foreach (array('track-599', 'TRACK_599', '0', str_repeat('a', 255)) as $accepted_track) {
        same(private_call(PaymentLifecycle::class, 'parse_track_id', array($accepted_track)), $accepted_track, 'I-6 parse_track_id keeps ' . substr($accepted_track, 0, 12));
    }

    // R4: races between provider verification and the order lock. The mutator runs
    // just before OrderLock's INSERT, i.e. after this callback verified its track.
    // R4a: another track completes the order first; this second CAPTURED is a
    // duplicate charge and must be recorded, not dropped as "already verified".
    list($gateway, $order) = reset_fixture(610);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-2', 'pay-2'));
    \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($order) {
        $order->meta['_upay_verified_capture'] = '1';
        $order->meta['UPayments_TrackID'] = 'track-1';
        $order->transaction_id = 'pay-1';
        $order->status = 'processing';
    };
    PaymentLifecycle::route_callback($gateway, $order, 'track-2', 'merchant-order-610', 'webhook');
    $dup_notes = array_values(array_filter($order->notes, function ($note) { return strpos($note, 'pay-2') !== false; }));
    same(count($dup_notes), 1, 'R4a a second capture landing just after the first is recorded as a duplicate charge');
    same($order->get_transaction_id(), 'pay-1', 'R4a the canonical transaction is unchanged');

    // R4b: another track became the trusted cursor first (still pending); this
    // track's verified CAPTURED must go to the secondary path and complete the order.
    list($gateway, $order) = reset_fixture(611);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-2', 'pay-2'));
    \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($order) {
        $order->meta['_simplixpay_upayments_status_track_v1'] = 'track-1';
        $order->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-611';
    };
    PaymentLifecycle::route_callback($gateway, $order, 'track-2', 'merchant-order-611', 'webhook');
    same($order->get_status(), 'processing', 'R4b a verified capture on a second track of the same attempt is not lost to a cursor conflict');
    same($order->get_transaction_id(), 'pay-2', 'R4b the order records the captured payment');

    // R5: reconciliation that finds the attempt rotated must not forget the
    // pending verification of the earlier attempt.
    list($gateway, $order) = reset_fixture(612);
    $order->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-a';
    $order->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-612';
    $rotate($order, 'merchant-order-612-b');
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    PaymentLifecycle::reconcile_order(612);
    $pending = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
    ok(is_array($pending) && count($pending) === 1 && $pending[0]['track'] === 'track-a' && $pending[0]['requested'] === 'merchant-order-612', 'R5 the rotated attempt\'s track is queued for secondary verification');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_secondary', array(612)) !== false, 'R5 secondary verification is scheduled');
    // R6: a secondary capture WooCommerce cannot record (a payment_complete hook
    // throws) is queued and retried, not silently dropped.
    list($gateway, $order) = reset_fixture(613);
    $rotate($order, 'merchant-order-613-b');
    set_provider_transaction($prior_tx($order, 'merchant-order-613', 'CAPTURED', 'track-a', 'pay-a'));
    \Simplixi\SUPCheckout\Payment\state()['filters']['woocommerce_payment_complete_order_status'][] = array(function () { throw new \RuntimeException('third-party hook failure'); }, 10, 1);
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-613', 'webhook');
    $pending = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
    ok(is_array($pending) && count($pending) === 1 && $pending[0]['track'] === 'track-a', 'R6 an unrecordable secondary capture is queued for retry');
    ok(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_secondary', array(613)) !== false, 'R6 the retry is scheduled');
    \Simplixi\SUPCheckout\Payment\state()['filters'] = array();
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    PaymentLifecycle::reconcile_secondary(613);
    same($order->get_status(), 'processing', 'R6 the retry completes the order once the hook recovers');

    // R7: a webhook that queues another track while reconciliation is mid-run must
    // not have its entry overwritten by the reconciliation's final write.
    list($gateway, $order) = reset_fixture(614);
    $rotate($order, 'merchant-order-614-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-a', 'requested' => 'merchant-order-614'));
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($gateway, $order) {
        // Disarm first: the simulated webhook makes database calls of its own.
        \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = null;
        PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-b', 'merchant-order-614', 'webhook');
    };
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    PaymentLifecycle::reconcile_secondary(614);
    $pending = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
    $tracks = is_array($pending) ? array_map(function ($entry) { return $entry['track']; }, $pending) : array();
    sort($tracks);
    same($tracks, array('track-a', 'track-b'), 'R7 a track queued during reconciliation survives its final write');

    // R8: when WP-Cron refuses the reconciliation event, the attempt is not consumed
    // and the merchant is told once to verify the payment manually.
    list($gateway, $order) = reset_fixture(615);
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = true;
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-615', 'webhook');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 0, 'R8 a refused reconciliation event does not consume an attempt');
    $schedule_notes = array_values(array_filter($order->notes, function ($note) { return strpos($note, 'could not schedule') !== false; }));
    same(count($schedule_notes), 1, 'R8 the merchant is told once that the automatic payment check could not be scheduled');
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-615', 'webhook');
    $schedule_notes = array_values(array_filter($order->notes, function ($note) { return strpos($note, 'could not schedule') !== false; }));
    same(count($schedule_notes), 1, 'R8 the scheduling note is not repeated');
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = false;
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-615', 'webhook');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'R8 once WP-Cron accepts the event the first attempt is counted');

    // S1: the hourly safety-net sweep re-checks pending orders whose reconciliation
    // event was lost (low-traffic WP-Cron, a refused event) and leaves alone orders
    // that already have a check scheduled or are already paid.
    list($gateway, $lost) = reset_fixture(620);
    $lost->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-lost';
    $lost->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-620';
    $waiting = new FakeOrder(621, 'merchant-order-621');
    $waiting->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-waiting';
    $waiting->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-621';
    \Simplixi\SUPCheckout\Payment\state()['orders'][621] = $waiting;
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[621]'] = time() + 60;
    set_provider_transaction(transaction_for($lost, 'CAPTURED', 'track-lost', 'pay-lost'));
    $calls_before = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
    same($lost->get_status(), 'processing', 'S1 a pending order whose check was lost is completed by the sweep');
    same($lost->get_transaction_id(), 'pay-lost', 'S1 the sweep records the verified payment');
    same($waiting->get_status(), 'pending', 'S1 an order that already has a check scheduled is left to it');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'] - $calls_before, 1, 'S1 the sweep makes exactly one provider lookup for one candidate');
    $calls_before = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'] - $calls_before, 0, 'S1 a paid order is never swept again');

    // R3: an authenticated capture that cannot bind to the current order economics is surfaced once.
    list($gateway, $order) = reset_fixture(596);
    $rotate($order, 'merchant-order-596-b');
    $mismatch = $prior_tx($order, 'merchant-order-596', 'CAPTURED', 'track-a', 'pay-a');
    $mismatch['total_price'] = '12.000';
    set_provider_transaction($mismatch);
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-596', 'webhook');
    PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-596', 'webhook');
    same($order->get_status(), 'pending', 'R3 unbound capture never pays the order');
    same(count($order->notes), 1, 'R3 unbound secondary capture adds one note');

    // B1: where a returning browser lands. A verified failure or cancellation sends the
    // customer back to pay the same order with a message, not to the home page.
    if (!function_exists('home_url')) { function home_url($path = '') { return 'https://shop.test' . $path; } }
    if (!function_exists('is_user_logged_in')) { function is_user_logged_in() { return false; } }
    if (!function_exists('wc_get_page_permalink')) { function wc_get_page_permalink($page) { return 'https://shop.test/' . $page . '/'; } }
    if (!function_exists('wc_get_checkout_url')) { function wc_get_checkout_url() { return 'https://shop.test/checkout/'; } }
    if (!function_exists('add_query_arg')) { function add_query_arg($key, $value, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . $key . '=' . $value; } }
    $payable = new class(595, 'merchant-order-595') extends FakeOrder {
        public $needs = true;
        public function needs_payment() { return $this->needs; }
        public function get_checkout_payment_url() { return 'https://shop.test/checkout/order-pay/595/?pay_for_order=true&key=wc_order_k'; }
    };
    $gw_with_return = new class extends FakeGateway {
        public function get_return_url($order) { return 'https://shop.test/checkout/order-received/595/'; }
    };
    $r = PaymentLifecycle::browser_redirect(true, array('state' => 'captured', 'reason' => 'captured'), $gw_with_return, $payable);
    same($r['url'], 'https://shop.test/checkout/order-received/595/', 'B1 captured return lands on order-received');
    same($r['notice'], null, 'B1 captured return adds no notice');
    $r = PaymentLifecycle::browser_redirect(false, array('state' => 'failed', 'reason' => 'provider_failed'), $gw_with_return, $payable);
    same($r['url'], 'https://shop.test/checkout/order-pay/595/?pay_for_order=true&key=wc_order_k', 'B1 verified failure goes back to pay the same order');
    same(is_array($r['notice']) ? $r['notice']['type'] : null, 'error', 'B1 verified failure shows an error notice');
    // A cancelled WooCommerce order no longer needs payment; like official 3.1.1, the
    // customer returns to checkout (the cart is still there) with a notice.
    $cancelled = new class(596, 'merchant-order-596') extends FakeOrder {
        public $status = 'cancelled';
        public function needs_payment() { return false; }
        public function get_checkout_payment_url() { return 'https://shop.test/checkout/order-pay/596/'; }
    };
    $r = PaymentLifecycle::browser_redirect(false, array('state' => 'cancelled', 'reason' => 'provider_cancelled'), $gw_with_return, $cancelled);
    same($r['url'], 'https://shop.test/checkout/', 'B1 verified cancellation returns to checkout');
    same(is_array($r['notice']) ? $r['notice']['type'] : null, 'notice', 'B1 verified cancellation shows a notice');
    $r = PaymentLifecycle::browser_redirect(false, array('state' => 'capture_in_progress', 'reason' => 'order_lock_contention'), $gw_with_return, $payable);
    same($r['url'], 'https://shop.test/checkout/order-received/595/', 'B2 verified capture still completing lands on order-received');
    same($r['notice'], null, 'B2 capture in progress adds no notice');
    $r = PaymentLifecycle::browser_redirect(false, array('state' => 'pending', 'reason' => 'pending'), $gw_with_return, $payable);
    same($r['url'], 'https://shop.test/?upayments_verification=pending', 'B1 pending return keeps the neutral page');
    same(is_array($r['notice']) ? $r['notice']['type'] : null, 'notice', 'B1 provider-pending return says the payment is being confirmed');
    $payable->needs = false;
    $r = PaymentLifecycle::browser_redirect(false, array('state' => 'failed', 'reason' => 'provider_failed'), $gw_with_return, $payable);
    same($r['url'], 'https://shop.test/?upayments_verification=pending', 'B1 failed attempt on an order that no longer needs payment stays neutral');
    $r = PaymentLifecycle::browser_redirect(false, null, null, null);
    same($r['url'], 'https://shop.test/?upayments_verification=pending', 'B1 unrouted return stays neutral');
    same($r['notice'], null, 'B1 unrouted return reveals nothing');

    // H6: authenticated terminal results reach the historical public status poll.
    list($gateway, $order) = reset_fixture(590); set_provider_transaction(transaction_for($order, 'NOT CAPTURED'));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($order->get_meta('UPayments_WHS'), 'failed', 'H6 failed result reaches status poll');
    list($gateway, $order) = reset_fixture(591); set_provider_transaction(transaction_for($order, 'CANCELED'));
    PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($order->get_meta('UPayments_WHS'), 'cancelled', 'H6 cancelled result reaches status poll');

    // T1 (0b Task 8, Review Focus 3): a webhook for a pre-switch payment arrives after
    // cutover. The order holds only legacy keys and payment_method 'upayments'. The
    // authenticated CAPTURED binds through the legacy identity (read with fallback), the
    // order completes once, and every runtime write follows the window model: in cut_over
    // both names are written (Keys::write_keys()), the legacy identity is never rewritten
    // and payment_method stays 'upayments'.
    list($gateway, $order) = t1_fixture();
    ok(\Simplixi\SUPCheckout\Takeover\TakeoverState::is_cut_over(), 'T1 the store is cut over');
    same($order->get_meta('_supcheckout_provider_order_id'), '', 'T1 the pre-switch order has no new provider identity');
    $out = PaymentLifecycle::route_callback($gateway, $order, T1_TRACK, 'merchant-order-' . T1_ORDER, 'webhook');
    same($out['state'], 'captured', 'T1 the provider CAPTURED binds to the pre-switch order');
    same($order->payment_complete_calls, 1, 'T1 the order completes once');
    same($order->get_status(), 'processing', 'T1 the order is paid');
    same($order->get_transaction_id(), T1_PAYMENT, 'T1 the provider payment ID is the transaction ID');
    same($order->get_meta('_supcheckout_payment_id'), T1_PAYMENT, 'T1 the payment ID is written under the new key');
    same($order->get_meta('UPayments_PaymentID'), T1_PAYMENT, 'T1 the window model mirrors the payment ID under the legacy key');
    same((string) $order->get_meta('_supcheckout_verified_capture'), '1', 'T1 the verified-capture barrier is written under the new key');
    same((string) $order->get_meta('_upay_verified_capture'), '1', 'T1 and mirrored under the legacy key');
    same($order->get_meta('UPayments_order_id'), 'merchant-order-' . T1_ORDER, 'T1 the legacy provider identity is unchanged');
    same($order->get_meta('_supcheckout_provider_order_id'), '', 'T1 the provider identity is read through the legacy fallback, never copied by the callback');
    same($order->get_payment_method(), 'upayments', 'T1 historical payment_method is never rewritten');
    $t1_calls = \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'];
    same($t1_calls, 1, 'T1 exactly one authenticated status lookup');
    $replay = PaymentLifecycle::route_callback($gateway, $order, T1_TRACK, 'merchant-order-' . T1_ORDER, 'webhook');
    same($replay['state'], 'captured', 'T1 a replayed webhook sees the verified capture');
    same($order->payment_complete_calls, 1, 'T1 a replayed webhook never completes the order again');
    same(\Simplixi\SUPCheckout\Payment\state()['remote_get_calls'], $t1_calls, 'T1 a replayed webhook makes no provider call');

    // T1 route parity: the same webhook, its replay and the browser return, dispatched
    // through the real woocommerce_api_{route} listeners on each route, produce
    // byte-identical responses and order state; a webhook on one route and its replay on
    // the other still complete the order once.
    $t1_dir = sys_get_temp_dir() . '/supcheckout-t1-' . getmypid();
    @mkdir($t1_dir, 0777, true);
    $t1_save = function ($name, $state) use ($t1_dir) {
        $path = $t1_dir . '/' . $name . '.json';
        file_put_contents($path, json_encode($state));
        return $path;
    };
    $t1_runs = array();
    foreach (array('wc_upayments', 'supcheckout') as $route) {
        $first = t1_run_route_child($route, 'webhook');
        $again = t1_run_route_child($route, 'webhook', $t1_save($route . '-first', $first['state']));
        $browser = t1_run_route_child($route, 'browser', $t1_save($route . '-again', $again['state']));
        $t1_runs[$route] = array($first, $again, $browser);
        foreach (array('webhook' => $first, 'replayed webhook' => $again, 'browser return' => $browser) as $label => $run) {
            if ($run['stderr'] !== '' || $run['exit'] !== 0) {
                echo '  child [' . $route . ' ' . $label . '] exit=' . $run['exit'] . ' stderr: ' . trim($run['stderr']) . "\n  stdout: " . trim($run['stdout']) . "\n";
            }
            ok($run['exit'] === 0 && $run['stderr'] === '', "T1 {$route} {$label} terminates through the production exit");
            ok(strpos($run['stdout'], "LISTENERS:1\n") !== false, "T1 {$route} {$label} has one priority-5 lifecycle listener (the gateway's priority-10 fallback is not constructed here)");
            ok(strpos($run['stdout'], 'ROUTE_RETURNED_UNEXPECTEDLY') === false && strpos($run['stdout'], 'HEADER:') === false, "T1 {$route} {$label} is a callback, not a probe");
            ok(is_array($run['state']), "T1 {$route} {$label} reports the order state");
        }
        ok(strpos($first['stdout'], "NOCACHE_HEADERS\nSTATUS:200\n") !== false, "T1 {$route} webhook answers 200 under the no-cache policy");
        same(is_array($first['state']) ? $first['state']['status'] : null, 'processing', "T1 {$route} webhook pays the pre-switch order");
        same(is_array($first['state']) ? $first['state']['payment_complete_calls'] : null, 1, "T1 {$route} webhook completes it once");
        same(is_array($first['state']) ? $first['state']['meta']['_supcheckout_payment_id'] : null, T1_PAYMENT, "T1 {$route} webhook writes the new payment ID");
        same(is_array($first['state']) ? $first['state']['meta']['UPayments_PaymentID'] : null, T1_PAYMENT, "T1 {$route} webhook mirrors the legacy payment ID");
        same(is_array($first['state']) ? $first['state']['meta']['UPayments_order_id'] : null, 'merchant-order-' . T1_ORDER, "T1 {$route} webhook keeps the legacy provider identity");
        ok(strpos($first['stdout'], 'REMOTE_CALLS:1') !== false, "T1 {$route} webhook makes one authenticated status lookup");
        ok(strpos($again['stdout'], "NOCACHE_HEADERS\nSTATUS:200\n") !== false && strpos($again['stdout'], 'REMOTE_CALLS:0') !== false, "T1 {$route} replayed webhook answers locally with no provider call");
        same(is_array($again['state']) ? $again['state']['payment_complete_calls'] : null, 1, "T1 {$route} replayed webhook never completes again");
        ok(strpos($browser['stdout'], "NOCACHE_HEADERS\nREDIRECT:https://shop.test/checkout/order-received/600/\n") !== false, "T1 {$route} browser return reaches order-received under the no-cache policy");
        same($again['state'], $browser['state'], "T1 {$route} browser return leaves the paid order unchanged");
    }
    foreach (array(0 => 'webhook', 1 => 'replayed webhook', 2 => 'browser return') as $step => $label) {
        same($t1_runs['supcheckout'][$step]['stdout'], $t1_runs['wc_upayments'][$step]['stdout'], "T1 route parity: the {$label} is byte-identical on wc_upayments and supcheckout (response and order state)");
    }
    // The UPayments signature of a notification never changes the response, the order or the
    // number of requests. After a flood of made-up callbacks only a valid one gets its lookup now.
    foreach (array('wc_upayments', 'supcheckout') as $route) {
        same($t1_runs[$route][0]['signature'], '', "SIG {$route} an unsigned notification stores nothing");
        foreach (array('valid' => 'valid', 'wrong' => 'mismatch', 'expired' => 'expired', 'malformed' => 'unknown_format') as $form => $recorded) {
            $signed = t1_run_route_child($route, 'webhook-' . $form);
            same($signed['stdout'] . $signed['stderr'], $t1_runs[$route][0]['stdout'], "SIG {$route} a notification whose signature is {$form} is processed and answered exactly like an unsigned one");
            same($signed['signature'], $recorded, "SIG {$route} the setup checks learn that a signature was {$form}");
        }
        same(t1_run_route_child($route, 'browser-valid')['signature'], '', "SIG {$route} the browser return is never checked, not even with a valid signature");
        $unsigned = t1_run_route_child($route, 'webhook-flood');
        $flooded = t1_run_route_child($route, 'webhook-wrong-flood');
        ok(strpos($unsigned['stdout'], 'REMOTE_CALLS:0') !== false && strpos($unsigned['stdout'], "STATUS:200\n") !== false, "SIG {$route} after a flood an unsigned notification waits for its re-check, as before");
        same($flooded['stdout'], $unsigned['stdout'], "SIG {$route} after a flood a wrong signature earns nothing");
        $signed = t1_run_route_child($route, 'webhook-valid-flood');
        same($signed['stdout'] . $signed['stderr'], $t1_runs[$route][0]['stdout'], "SIG {$route} after a flood a signed notification still pays its order at once");
    }
    $cross = t1_run_route_child('supcheckout', 'webhook', $t1_save('cross', $t1_runs['wc_upayments'][0]['state']));
    same(is_array($cross['state']) ? $cross['state']['payment_complete_calls'] : null, 1, 'T1 a webhook paid on wc_upayments and replayed on supcheckout completes the order once');
    ok(strpos($cross['stdout'], 'REMOTE_CALLS:0') !== false, 'T1 the cross-route replay makes no provider call');
    array_map('unlink', (array) glob($t1_dir . '/*.json'));
    @rmdir($t1_dir);
    \Simplixi\SUPCheckout\Payment\reset_state();
    \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();

    // ---- A6-05: characterization of the untested money-bearing branches ----
    // These cases pin TODAY's behaviour, defects included, so the U1/U2 fixes
    // (A1-04, A1-05, A1-06, A3-03, A6-03) change it deliberately. A case named
    // "characterizes A1-0x/A6-03 ... (to be changed by U1)" is expected to flip.
    $c_state = function () { return \Simplixi\SUPCheckout\Payment\state(); };
    $c_logged = function ($code) {
        foreach (\Simplixi\SUPCheckout\Payment\state()['logs'] as $entry) {
            if ($entry[1] === 'Payment lifecycle: ' . $code) { return true; }
        }
        return false;
    };
    $c_reconcile_scheduled = function ($id) {
        return \Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array((int) $id)) !== false;
    };
    $c_secondary_scheduled = function ($id) {
        return \Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_secondary', array((int) $id)) !== false;
    };
    $c_lock_free = function ($id) {
        return !array_key_exists('simplixpay_upay_order_lock_v1_' . (int) $id, \Simplixi\SUPCheckout\Payment\state()['options']);
    };
    $c_hold_lock = function ($id) {
        $record = private_call(OrderLock::class, 'encode_record', array(str_repeat('e', 32), time() + 30));
        \Simplixi\SUPCheckout\Payment\state()['options']['simplixpay_upay_order_lock_v1_' . (int) $id] = $record;
        return $record;
    };
    // Queue entries carry per-entry retry state (runs, kind) since U1 review M-1/M-2;
    // identity assertions compare only the (track, requested) pairs.
    $c_queue_pairs = function ($order) {
        $raw = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
        if (!is_array($raw)) { return $raw; }
        return array_map(function ($entry) { return array('track' => $entry['track'], 'requested' => $entry['requested']); }, $raw);
    };
    $c_trust = function (FakeOrder $order, $track, $requested) {
        $order->meta['_simplixpay_upayments_status_track_v1'] = $track;
        $order->meta['_simplixpay_upayments_status_requested_v1'] = $requested;
    };

    // C1 (PaymentLifecycle reconcile_order, trusted branch): the cursor is trusted
    // for an earlier attempt, so that attempt's track is queued for the
    // capture-only path and the attempt cursor state is reset.
    list($gateway, $order) = reset_fixture(700);
    $c_trust($order, 'track-a', 'merchant-order-700');
    $order->meta['_simplixpay_upayments_provider_result_v1'] = 'NULL';
    $order->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 2;
    $order->meta['_simplixpay_upayments_reconcile_reason_v1'] = 'indeterminate';
    $rotate($order, 'merchant-order-700-b');
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[700]'] = time() + 60;
    PaymentLifecycle::reconcile_order(700);
    $pending = $c_queue_pairs($order);
    same($pending, array(array('track' => 'track-a', 'requested' => 'merchant-order-700')), 'A6-05 C1 reconcile_stale_trusted_attempt queues the earlier trusted track for the capture-only path');
    ok($c_secondary_scheduled(700), 'A6-05 C1 reconcile_stale_trusted_attempt schedules the secondary check');
    ok(!$c_reconcile_scheduled(700), 'A6-05 C1 reconcile_stale_trusted_attempt unschedules the primary reconciliation');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), '', 'A6-05 C1 reconcile_stale_trusted_attempt resets the trusted track');
    same($order->get_meta('_simplixpay_upayments_status_requested_v1'), '', 'A6-05 C1 reconcile_stale_trusted_attempt resets the trusted requested identity');
    same($order->get_meta('_simplixpay_upayments_provider_result_v1'), '', 'A6-05 C1 reconcile_stale_trusted_attempt resets the stored provider result');
    same($order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), '', 'A6-05 C1 reconcile_stale_trusted_attempt resets the attempt counter');
    same($c_state()['remote_get_calls'], 0, 'A6-05 C1 reconcile_stale_trusted_attempt makes no provider call');
    same(array($order->get_status(), count($order->notes), $order->payment_complete_calls), array('pending', 0, 0), 'A6-05 C1 reconcile_stale_trusted_attempt leaves the order pending with no note');
    ok($c_logged('reconcile_stale_trusted_attempt'), 'A6-05 C1 reconcile_stale_trusted_attempt is logged');

    // C1b: a trusted track with no requested identity is reset without queueing.
    list($gateway, $order) = reset_fixture(701);
    $order->meta['_simplixpay_upayments_status_track_v1'] = 'track-a';
    PaymentLifecycle::reconcile_order(701);
    same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'A6-05 C1b a trusted track without a requested identity is not queued');
    ok(!$c_secondary_scheduled(701), 'A6-05 C1b no secondary check is scheduled');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), '', 'A6-05 C1b the orphan trusted track is reset');
    ok($c_logged('reconcile_stale_trusted_attempt'), 'A6-05 C1b reconcile_stale_trusted_attempt is logged');

    // C1c, flipped by U1 (A1-05): a queued earlier attempt whose bound result is
    // still NULL (the KNET cron can flip it to CAPTURED ~13 min later) stays
    // queued for the bounded secondary retry instead of being dropped after one
    // lookup, so the late capture is seen.
    $c_run_secondary = function ($id) {
        unset(\Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_secondary|' . json_encode(array((int) $id))]);
        PaymentLifecycle::reconcile_secondary($id);
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][700] = $order700 = new FakeOrder(700, 'merchant-order-700-b');
    $order700->meta[$prior_meta] = array('merchant-order-700');
    $order700->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-a', 'requested' => 'merchant-order-700'));
    \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
    \Simplixi\SUPCheckout\Payment\state()['remote_get_calls'] = 0;
    set_provider_transaction($prior_tx($order700, 'merchant-order-700', null, 'track-a', null));
    PaymentLifecycle::reconcile_secondary(700);
    same($c_state()['remote_get_calls'], 1, 'A6-05 C1c a queued earlier-attempt track is looked up once per secondary run');
    same($c_queue_pairs($order700), array(array('track' => 'track-a', 'requested' => 'merchant-order-700')), 'U1 A1-05 C1c a NULL earlier-attempt track stays queued (was dropped before U1)');
    ok($c_secondary_scheduled(700), 'U1 A1-05 C1c a NULL earlier-attempt track is rescheduled for the bounded secondary retry (was not before U1)');
    same((int) $order700->get_meta('_simplixpay_upayments_secondary_attempt_v1'), 1, 'U1 A1-05 C1c the retry consumes the first secondary attempt');
    same(array($order700->get_status(), count($order700->notes), $order700->payment_complete_calls), array('pending', 0, 0), 'U1 A1-05 C1c a still-pending earlier attempt leaves the order pending with no note and no completion');
    set_provider_transaction($prior_tx($order700, 'merchant-order-700', 'CAPTURED', 'track-a', 'pay-late'));
    $c_run_secondary(700);
    same(array($order700->payment_complete_calls, $order700->get_transaction_id(), (string) $order700->get_meta('_upay_verified_capture')), array(1, 'pay-late', '1'), 'U1 A1-05 C1c the late KNET capture of the earlier attempt is applied exactly once');
    same($order700->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'U1 A1-05 C1c the applied track leaves the queue');
    ok(!$c_secondary_scheduled(700), 'U1 A1-05 C1c nothing is rescheduled after the capture');
    $c_run_secondary(700);
    same($order700->payment_complete_calls, 1, 'U1 A1-05 C1c a stray later run never completes the order twice');

    // C1d (U1 A1-05): the recheck is bounded. A track that stays NULL is looked up
    // once per run for MAX_RECONCILE_ATTEMPTS runs, then dropped with the one-time
    // merchant note; nothing polls it afterwards.
    list($gateway, $order723) = reset_fixture(723);
    $rotate($order723, 'merchant-order-723-b');
    $order723->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-n', 'requested' => 'merchant-order-723'));
    set_provider_transaction($prior_tx($order723, 'merchant-order-723', null, 'track-n', null));
    for ($i = 0; $i < 6; $i++) { $c_run_secondary(723); }
    same($c_state()['remote_get_calls'], 4, 'U1 A1-05 C1d a still-NULL track gets at most MAX_RECONCILE_ATTEMPTS secondary lookups');
    same($order723->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'U1 A1-05 C1d the exhausted track leaves the queue');
    ok(!$c_secondary_scheduled(723), 'U1 A1-05 C1d nothing is scheduled after exhaustion');
    ok(count($order723->notes) === 1 && strpos($order723->notes[0], 'track-n') !== false, 'U1 A1-05 C1d exhaustion leaves exactly one merchant note naming the track');
    ok(isset($order723->notes[0]) && strpos($order723->notes[0], 'still reports another payment attempt') !== false && strpos($order723->notes[0], 'could not verify') === false, 'U1 review I-3 C1d a still-pending track on an unpaid order gets the calmer not-completed note');
    same(array($order723->get_status(), $order723->payment_complete_calls), array('pending', 0), 'U1 A1-05 C1d exhaustion never completes the order');
    $order723->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-n', 'requested' => 'merchant-order-723'));
    for ($i = 0; $i < 6; $i++) { $c_run_secondary(723); }
    same(array($c_state()['remote_get_calls'], count($order723->notes)), array(8, 1), 'U1 review I-3 C1d a re-queued track gets a new bounded window but no second exhaustion note');

    $c_drain_secondary = function ($id, $max, $before_run = null) use ($c_secondary_scheduled, $c_run_secondary) {
        $runs = 0;
        while ($c_secondary_scheduled($id) && $runs < $max) {
            if (is_callable($before_run)) { $before_run($runs); }
            $c_run_secondary($id);
            $runs++;
        }
        return $runs;
    };
    // Provider double that answers every track of $requested with a bound NULL result.
    $c_null_responder = function (FakeOrder $order, $requested, array &$lookups) {
        return function ($url) use ($order, $requested, &$lookups) {
            $track = rawurldecode(substr((string) parse_url($url, PHP_URL_PATH), strlen('/api/v1/get-payment-status/')));
            $lookups[$track] = isset($lookups[$track]) ? $lookups[$track] + 1 : 1;
            $tx = transaction_for($order, null, $track, null);
            $tx['merchant_requested_order_id'] = $requested;
            return array('code' => 201, 'body' => json_encode(array('status' => true, 'data' => array('transaction' => $tx))));
        };
    };

    // C1f (U1 review I-3): on an already-paid order a still-pending second track
    // expires silently (log only): the merchant has nothing to act on.
    list($gateway, $order) = reset_fixture(733);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-1', 'pay-1'));
    PaymentLifecycle::route_callback($gateway, $order, 'track-1', 'merchant-order-733', 'webhook');
    ok($order->is_paid(), 'U1 review I-3 C1f the first track paid the order');
    $notes_before = count($order->notes);
    set_provider_transaction(transaction_for($order, null, 'track-2', null));
    PaymentLifecycle::route_callback($gateway, $order, 'track-2', 'merchant-order-733', 'webhook');
    ok($c_secondary_scheduled(733), 'U1 review I-3 C1f the pending second track on a paid order is queued');
    $c_drain_secondary(733, 10);
    ok(!$c_secondary_scheduled(733) && $order->get_meta('_simplixpay_upayments_secondary_pending_v1') === '', 'U1 review I-3 C1f the paid order\'s pending track expires');
    same(count($order->notes) - $notes_before, 0, 'U1 review I-3 C1f a paid order gets no exhaustion note for a still-pending track');
    ok($c_logged('secondary_pending_exhausted'), 'U1 review I-3 C1f the silent expiry is logged');
    same(array($order->payment_complete_calls, $order->get_transaction_id()), array(1, 'pay-1'), 'U1 review I-3 C1f the paid order is untouched');

    // C1g (U1 review I-3): a track that failed for transport reasons keeps the
    // original "could not verify" note, once per track across cycles.
    list($gateway, $order) = reset_fixture(734);
    $rotate($order, 'merchant-order-734-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-x', 'requested' => 'merchant-order-734'));
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    for ($i = 0; $i < 6; $i++) { $c_run_secondary(734); }
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'could not verify') !== false && strpos($order->notes[0], 'track-x') !== false, 'U1 review I-3 C1g a transport-failed track gets the could-not-verify note naming it');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-x', 'requested' => 'merchant-order-734'));
    for ($i = 0; $i < 6; $i++) { $c_run_secondary(734); }
    same(count($order->notes), 1, 'U1 review I-3 C1g the could-not-verify note is once per track');

    // C1h (U1 review M-1): the 4-run window is per track. A track queued late gets
    // its own 4 lookups instead of expiring with the earlier track.
    list($gateway, $order) = reset_fixture(729);
    $rotate($order, 'merchant-order-729-b');
    $lookups729 = array();
    \Simplixi\SUPCheckout\Payment\state()['remote_responder'] = $c_null_responder($order, 'merchant-order-729', $lookups729);
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-a', 'requested' => 'merchant-order-729'));
    for ($i = 0; $i < 3; $i++) { $c_run_secondary(729); }
    $queued = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
    $queued[] = array('track' => 'track-b', 'requested' => 'merchant-order-729');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = $queued;
    $c_drain_secondary(729, 12);
    same(array($lookups729['track-a'], isset($lookups729['track-b']) ? $lookups729['track-b'] : 0), array(4, 4), 'U1 review M-1 C1h each queued track gets its own MAX_RECONCILE_ATTEMPTS lookups');
    ok(!$c_secondary_scheduled(729), 'U1 review M-1 C1h nothing stays scheduled once both windows end');
    \Simplixi\SUPCheckout\Payment\state()['remote_responder'] = null;

    // C1i (U1 review M-1): an order-level hard cap of 2 x MAX_RECONCILE_ATTEMPTS
    // runs per cycle holds even when new tracks keep arriving.
    list($gateway, $order) = reset_fixture(730);
    $rotate($order, 'merchant-order-730-b');
    $lookups730 = array();
    \Simplixi\SUPCheckout\Payment\state()['remote_responder'] = $c_null_responder($order, 'merchant-order-730', $lookups730);
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(array('track' => 'track-0', 'requested' => 'merchant-order-730'));
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_secondary|' . json_encode(array(730))] = time() + 60;
    $runs730 = $c_drain_secondary(730, 20, function ($run) use ($order) {
        $queued = $order->get_meta('_simplixpay_upayments_secondary_pending_v1');
        $queued = is_array($queued) ? $queued : array();
        $queued[] = array('track' => 'track-' . ($run + 1), 'requested' => 'merchant-order-730');
        $order->meta['_simplixpay_upayments_secondary_pending_v1'] = $queued;
    });
    same($runs730, 8, 'U1 review M-1 C1i a cycle stops after 2 x MAX_RECONCILE_ATTEMPTS runs');
    ok(!$c_secondary_scheduled(730) && $order->get_meta('_simplixpay_upayments_secondary_pending_v1') === '', 'U1 review M-1 C1i the hard cap empties the queue and schedules nothing');
    same(array($order->get_status(), $order->payment_complete_calls), array('pending', 0), 'U1 review M-1 C1i the hard cap never completes the order');
    \Simplixi\SUPCheckout\Payment\state()['remote_responder'] = null;

    // C1j (U1 review M-2): a full queue evicts a provider-pending entry before one
    // whose state is unknown, and the eviction is noted, never silent. Since U2 (N-1)
    // the note is one generic per-order note and each evicted track is logged.
    list($gateway, $order) = reset_fixture(731);
    $rotate($order, 'merchant-order-731-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(
        array('track' => 'track-r1', 'requested' => 'merchant-order-731', 'runs' => 1, 'kind' => 'retry'),
        array('track' => 'track-p1', 'requested' => 'merchant-order-731', 'runs' => 1, 'kind' => 'pending'),
        array('track' => 'track-p2', 'requested' => 'merchant-order-731', 'runs' => 1, 'kind' => 'pending'),
    );
    $order->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
    PaymentLifecycle::route_callback($gateway, $order, 'track-n', 'merchant-order-731', 'webhook');
    same(array_column((array) $order->get_meta('_simplixpay_upayments_secondary_pending_v1'), 'track'), array('track-r1', 'track-p2', 'track-n'), 'U1 review M-2 C1j the oldest provider-pending entry is evicted first');
    same($order->notes, array('SUPCheckout dropped some queued UPayments payment checks for this order; review the UPayments merchant dashboard.'), 'U2 N-1 C1j the eviction leaves one generic per-order note naming no caller-chosen track (named track-p1 before U2)');
    ok($c_logged('secondary_evicted_track-p1'), 'U2 N-1 C1j the evicted track is logged');

    // C1k (U1 review M-2): the 3-track cap also holds when a webhook queues a track
    // while a secondary run is in flight (the run's final merge is trimmed too).
    list($gateway, $order) = reset_fixture(732);
    $rotate($order, 'merchant-order-732-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(
        array('track' => 'track-a', 'requested' => 'merchant-order-732'),
        array('track' => 'track-b', 'requested' => 'merchant-order-732'),
        array('track' => 'track-c', 'requested' => 'merchant-order-732'),
    );
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 500, 'body' => '');
    \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () use ($gateway, $order) {
        \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = null;
        PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-d', 'merchant-order-732', 'webhook');
    };
    $c_run_secondary(732);
    $tracks732 = array_column((array) $order->get_meta('_simplixpay_upayments_secondary_pending_v1'), 'track');
    same(count($tracks732), 3, 'U1 review M-2 C1k the queue stays within MAX_SECONDARY_PENDING after a concurrent enqueue');
    ok(in_array('track-d', $tracks732, true), 'U1 review M-2 C1k the newly queued track survives the trim');
    same($order->notes, array('SUPCheckout dropped some queued UPayments payment checks for this order; review the UPayments merchant dashboard.'), 'U2 N-1 C1k the eviction after a concurrent enqueue leaves one generic per-order note (named track-a before U2)');
    ok($c_logged('secondary_evicted_track-a'), 'U2 N-1 C1k the evicted oldest track is logged');

    // C1e (U1 A1-05 control): a bound FAILED or CANCELLED secondary result that UPayments
    // flags as final is still dropped without a retry.
    foreach (array('NOT CAPTURED', 'CANCELLED') as $terminal_result) {
        list($gateway, $order) = reset_fixture(724);
        $rotate($order, 'merchant-order-724-b');
        set_provider_transaction(array('isTerminalStatus' => true) + $prior_tx($order, 'merchant-order-724', $terminal_result, 'track-f', null));
        $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-f', 'merchant-order-724', 'webhook');
        same($out, array('state' => 'unchanged', 'reason' => 'secondary_not_captured'), "U1 A1-05 C1e a {$terminal_result} secondary track reports secondary_not_captured");
        same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', "U1 A1-05 C1e a {$terminal_result} secondary track is not queued");
        ok(!$c_secondary_scheduled(724), "U1 A1-05 C1e a {$terminal_result} secondary track schedules no retry");
    }

    // C2 (process_order_status :378-381): lock contention with a matching cursor
    // re-schedules reconciliation; a verified CAPTURED reports capture in progress.
    list($gateway, $order) = reset_fixture(702);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-702'));
    set_provider_transaction(transaction_for($order));
    $held = $c_hold_lock(702);
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'capture_in_progress', 'reason' => 'order_lock_contention'), 'A6-05 C2 contention after a verified CAPTURED reports a capture in progress');
    ok($c_reconcile_scheduled(702), 'A6-05 C2 contention with a matching cursor schedules reconciliation');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'A6-05 C2 contention consumes the first reconciliation attempt');
    same($order->get_meta('_simplixpay_upayments_reconcile_reason_v1'), 'order_lock_contention', 'A6-05 C2 contention records its reconciliation reason');
    same(array($order->get_status(), $order->payment_complete_calls, count($order->notes)), array('pending', 0, 0), 'A6-05 C2 contention never completes the order and adds no note');
    same($c_state()['options']['simplixpay_upay_order_lock_v1_702'], $held, 'A6-05 C2 contention never touches the other worker\'s lock');
    // C2b: without a matching cursor nothing is scheduled; PENDING reports unchanged.
    list($gateway, $order) = reset_fixture(703);
    set_provider_transaction(transaction_for($order, 'PENDING', 'track-abc', null));
    $c_hold_lock(703);
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'order_lock_contention'), 'A6-05 C2b contention after a PENDING result reports unchanged');
    ok(!$c_reconcile_scheduled(703), 'A6-05 C2b contention without a matching cursor schedules nothing');
    same($order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), '', 'A6-05 C2b contention without a matching cursor consumes no attempt');

    // C3 (route_callback :254-258): the unverified cursor cannot be stored and no
    // trusted cursor exists, so the callback stops at callback_cursor_conflict.
    list($gateway, $order) = reset_fixture(704);
    $unsaved = new class(704, 'merchant-order-704') extends FakeOrder {
        public function save() { $this->save_calls++; return 0; }
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][704] = $unsaved;
    set_provider_transaction(transaction_for($unsaved));
    $out = PaymentLifecycle::route_callback($gateway, $unsaved, 'track-abc', 'merchant-order-704', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'callback_cursor_conflict'), 'A6-05 C3 an unstorable cursor without a trusted cursor stops at callback_cursor_conflict');
    same($c_state()['remote_get_calls'], 0, 'A6-05 C3 callback_cursor_conflict makes no provider call');
    same(array($unsaved->get_status(), $unsaved->payment_complete_calls, count($unsaved->notes)), array('pending', 0, 0), 'A6-05 C3 callback_cursor_conflict leaves the order pending with no note');
    ok(!$c_reconcile_scheduled(704) && !$c_secondary_scheduled(704), 'A6-05 C3 callback_cursor_conflict schedules nothing');
    ok($c_logged('callback_cursor_conflict'), 'A6-05 C3 callback_cursor_conflict is logged');
    // C3b: a requested identity that parses as invalid also stops there.
    list($gateway, $order) = reset_fixture(705);
    $order->meta['UPayments_order_id'] = 'merchant order 705';
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-abc', 'merchant order 705', 'webhook');
    same($out['reason'], 'callback_cursor_conflict', 'A6-05 C3b an unparseable requested identity stops at callback_cursor_conflict');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'A6-05 C3b no unverified cursor is stored');

    // C4, flipped by U1 (A1-05) (route_callback :254-256): a second track of an
    // attempt with a trusted cursor goes to the capture-only path; its NULL result
    // is now queued for the bounded secondary retry, so a late KNET capture of
    // that track is applied.
    list($gateway, $order) = reset_fixture(706);
    set_provider_transaction(transaction_for($order, 'NOT CAPTURED', 'track-1', null));
    PaymentLifecycle::route_callback($gateway, $order, 'track-1', 'merchant-order-706', 'webhook');
    same($order->get_status(), 'failed', 'A6-05 C4 the trusted first track failed the order');
    $calls_before = $c_state()['remote_get_calls'];
    set_provider_transaction(transaction_for($order, null, 'track-2', null));
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-2', 'merchant-order-706', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'secondary_pending'), 'U1 A1-05 C4 a NULL second track under a trusted cursor reports secondary_pending (was secondary_not_captured before U1)');
    same($c_state()['remote_get_calls'] - $calls_before, 1, 'A6-05 C4 the second track is looked up once by the callback');
    same($c_queue_pairs($order), array(array('track' => 'track-2', 'requested' => 'merchant-order-706')), 'U1 A1-05 C4 a NULL second track is queued (was not before U1)');
    ok($c_secondary_scheduled(706), 'U1 A1-05 C4 a NULL second track schedules the bounded secondary check (was not before U1)');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-1', 'A6-05 C4 the trusted cursor stays on the first track');
    $calls_before = $c_state()['remote_get_calls'];
    \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
    same($c_state()['remote_get_calls'] - $calls_before, 0, 'U2 A1-06(b) C4 the sweep does not select this failed order because its trusted cursor is terminal (NOT CAPTURED); the queued second track is owned by the bounded secondary check (verify-P correction; was the A1-06(b) defect pin before U2, which excluded every failed order)');
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-2', 'pay-2'));
    $c_run_secondary(706);
    same(array($order->payment_complete_calls, $order->get_transaction_id(), (string) $order->get_meta('_upay_verified_capture')), array(1, 'pay-2', '1'), 'U1 A1-05 C4 a later capture of the second track is applied exactly once (was never seen before U1)');
    same(array($order->get_status(), count($order->notes)), array('processing', 1), 'U1 A1-05 C4 the failed order is completed by the late capture; only the earlier failure note exists');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-2', 'U1 A1-05 C4 the capturing track now owns the trusted cursor');

    // C5 (process_order_status :394-395): the fresh read under the lock is no
    // longer a UPayments order.
    list($gateway, $order) = reset_fixture(707);
    set_provider_transaction(transaction_for($order));
    $fresh707 = null;
    \Simplixi\SUPCheckout\Payment\state()['remote_mutator'] = function () use ($order, &$fresh707) {
        $fresh707 = clone $order; $fresh707->payment_method = 'cod';
        \Simplixi\SUPCheckout\Payment\state()['orders'][$order->get_id()] = $fresh707;
    };
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'fresh_order_preflight_failed'), 'A6-05 C5 fresh_order_preflight_failed when the order changed gateway under the lock');
    same(array($order->payment_complete_calls, $fresh707->payment_complete_calls), array(0, 0), 'A6-05 C5 fresh_order_preflight_failed completes neither snapshot');
    same($fresh707->get_meta('_simplixpay_upayments_status_track_v1'), '', 'A6-05 C5 fresh_order_preflight_failed promotes no trusted cursor');
    ok($c_lock_free(707), 'A6-05 C5 fresh_order_preflight_failed releases the order lock');
    ok(!$c_reconcile_scheduled(707), 'A6-05 C5 fresh_order_preflight_failed schedules nothing');

    // C6 (:409-411): refunded under the lock clears reconciliation, never pays.
    list($gateway, $order) = reset_fixture(708);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-708'));
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[708]'] = time() + 60;
    set_provider_transaction(transaction_for($order));
    $fresh708 = null;
    \Simplixi\SUPCheckout\Payment\state()['remote_mutator'] = function () use ($order, &$fresh708) {
        $fresh708 = clone $order; $fresh708->status = 'refunded';
        \Simplixi\SUPCheckout\Payment\state()['orders'][$order->get_id()] = $fresh708;
    };
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'refunded'), 'A6-05 C6 an order refunded under the lock reports refunded');
    same(array($fresh708->get_status(), $fresh708->payment_complete_calls), array('refunded', 0), 'A6-05 C6 the refunded order is never completed');
    same($fresh708->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'A6-05 C6 refunded under the lock clears the unverified cursor');
    ok(!$c_reconcile_scheduled(708), 'A6-05 C6 refunded under the lock unschedules reconciliation');
    ok($c_lock_free(708), 'A6-05 C6 refunded under the lock releases the order lock');

    // C7 (:424-426): the fresh order's current requested identity does not parse.
    list($gateway, $order) = reset_fixture(709);
    $order->meta['UPayments_order_id'] = 'merchant order 709';
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'reconcile');
    same($out, array('state' => 'unchanged', 'reason' => 'fresh_requested_order_invalid'), 'A6-05 C7 fresh_requested_order_invalid for an unparseable current requested identity');
    same(array($order->get_status(), $order->payment_complete_calls), array('pending', 0), 'A6-05 C7 fresh_requested_order_invalid never completes the order');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), '', 'A6-05 C7 fresh_requested_order_invalid promotes no trusted cursor');
    ok($c_lock_free(709) && !$c_reconcile_scheduled(709), 'A6-05 C7 fresh_requested_order_invalid releases the lock and schedules nothing');

    // C8 (:430-434): a trusted track without its requested identity fails closed.
    list($gateway, $order) = reset_fixture(710);
    $order->meta['_simplixpay_upayments_status_track_v1'] = 'track-abc';
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'reconcile');
    same($out, array('state' => 'unchanged', 'reason' => 'trusted_cursor_requested_missing'), 'A6-05 C8 trusted_cursor_requested_missing fails closed');
    same(array($order->get_status(), $order->payment_complete_calls, $order->get_transaction_id()), array('pending', 0, ''), 'A6-05 C8 trusted_cursor_requested_missing never completes the order');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-abc', 'A6-05 C8 trusted_cursor_requested_missing keeps the trusted track as it was');
    ok($c_logged('trusted_cursor_requested_missing') && $c_lock_free(710), 'A6-05 C8 trusted_cursor_requested_missing is logged and the lock released');

    // C9 (:435-440): an earlier attempt's trusted cursor found under the lock is
    // reset; the current attempt's track is promoted and starts a fresh schedule.
    // The earlier attempt's track is NOT queued for the capture-only path here.
    list($gateway, $order) = reset_fixture(711);
    $c_trust($order, 'track-old', 'merchant-order-711-old');
    $order->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 3;
    $order->meta['_simplixpay_upayments_reconcile_exhausted_v1'] = 1;
    set_provider_transaction(transaction_for($order, 'PENDING', 'track-new', null));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-new', 'reconcile');
    same($out, array('state' => 'pending', 'reason' => 'pending'), 'A6-05 C9 a stale-attempt trusted cursor under the lock does not block the current attempt');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-new', 'A6-05 C9 the current track becomes trusted');
    same($order->get_meta('_simplixpay_upayments_status_requested_v1'), 'merchant-order-711', 'A6-05 C9 the trusted cursor is paired to the current attempt');
    same($order->get_meta('_simplixpay_upayments_reconcile_exhausted_v1'), '', 'A6-05 C9 the stale attempt\'s exhaustion flag is reset');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'A6-05 C9 the current attempt starts its own first reconciliation attempt');
    ok($c_reconcile_scheduled(711), 'A6-05 C9 the current attempt is scheduled for reconciliation');
    same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'A6-05 C9 the earlier attempt\'s track is not queued for the capture-only path');

    // C10, flipped by U1 (A6-03a) (:489-499): a non-capture exception under the
    // lock returns lifecycle_exception and now schedules a bounded reconciliation
    // retry for the matching cursor (it scheduled nothing before U1).
    list($gateway, $order) = reset_fixture(712);
    $throwing_save = new class(712, 'merchant-order-712') extends FakeOrder {
        public $throw_on_save = false;
        public function save() {
            // Throws once: a transient failure, so the retry's own save succeeds.
            if ($this->throw_on_save) { $this->throw_on_save = false; throw new \RuntimeException('simulated save failure'); }
            return parent::save();
        }
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][712] = $throwing_save;
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($throwing_save, 'track-abc', 'merchant-order-712'));
    $throwing_save->throw_on_save = true;
    set_provider_transaction(transaction_for($throwing_save, 'PENDING', 'track-abc', null));
    $out = PaymentLifecycle::process_order_status($gateway, $throwing_save, 'track-abc', 'reconcile');
    same($out, array('state' => 'unchanged', 'reason' => 'lifecycle_exception'), 'A6-05 C10 a throw under the lock reports lifecycle_exception');
    ok($c_reconcile_scheduled(712), 'U1 A6-03 C10 a non-capture exception schedules a reconciliation retry (scheduled nothing before U1)');
    same(array($throwing_save->get_status(), count($throwing_save->notes), $throwing_save->payment_complete_calls), array('pending', 0, 0), 'U1 A6-03 C10 the scheduled retry is the signal: the order stays pending, uncompleted and without a note');
    ok($c_logged('lifecycle_exception') && $c_lock_free(712), 'A6-05 C10 lifecycle_exception is logged and the lock released');
    // C10b (U1 A6-03a bound): the retry reuses MAX_RECONCILE_ATTEMPTS, so an
    // exhausted cursor schedules nothing more.
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(712);
    $throwing_save->throw_on_save = false;
    $throwing_save->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 4;
    $throwing_save->throw_on_save = true;
    $out = PaymentLifecycle::process_order_status($gateway, $throwing_save, 'track-abc', 'reconcile');
    same($out['reason'], 'lifecycle_exception', 'U1 A6-03 C10b a repeated throw still reports lifecycle_exception');
    ok(!$c_reconcile_scheduled(712), 'U1 A6-03 C10b an exhausted cursor schedules no further retry after a throw');
    ok($c_lock_free(712), 'U1 A6-03 C10b the lock is released');
    // C10c (U1 review I-1): a save that ALWAYS throws must not reschedule forever.
    // wc_get_order() returns a copy of the last persisted state, so nothing the
    // failing request writes survives. The retry event must be withdrawn when its
    // attempt counter cannot be saved, so cron stops after one run.
    list($gateway, $order) = reset_fixture(726);
    $persisted726 = new class(726, 'merchant-order-726') extends FakeOrder {
        public function save() { $this->save_calls++; throw new \RuntimeException('simulated persistent save failure'); }
    };
    $persisted726->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-abc';
    $persisted726->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-726';
    \Simplixi\SUPCheckout\Payment\state()['order_loader'] = function ($id) use ($persisted726) { return (int) $id === 726 ? clone $persisted726 : false; };
    set_provider_transaction(transaction_for($persisted726, 'PENDING', 'track-abc', null));
    PaymentLifecycle::reconcile_order(726);
    $cron_runs = 1;
    while ($c_reconcile_scheduled(726) && $cron_runs < 7) {
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(726);
        PaymentLifecycle::reconcile_order(726);
        $cron_runs++;
    }
    ok(!$c_reconcile_scheduled(726), 'U1 review I-1 C10c an unsavable retry leaves no reconcile event behind');
    same($c_state()['remote_get_calls'], 1, 'U1 review I-1 C10c an always-failing save makes exactly one provider lookup (no endless cron loop)');
    ok($c_lock_free(726), 'U1 review I-1 C10c the lock is released');
    \Simplixi\SUPCheckout\Payment\state()['order_loader'] = null;

    // C11 (attempt_secondary_capture :775-776): secondary lock contention is
    // re-queued for the bounded secondary retry.
    list($gateway, $order) = reset_fixture(713);
    $rotate($order, 'merchant-order-713-b');
    set_provider_transaction($prior_tx($order, 'merchant-order-713', 'CAPTURED', 'track-a', 'pay-a'));
    $c_hold_lock(713);
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-713', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'order_lock_contention'), 'A6-05 C11 secondary lock contention reports order_lock_contention');
    same($c_queue_pairs($order), array(array('track' => 'track-a', 'requested' => 'merchant-order-713')), 'A6-05 C11 secondary lock contention re-queues the track');
    ok($c_secondary_scheduled(713), 'A6-05 C11 secondary lock contention schedules the secondary retry');
    same(array($order->get_status(), $order->payment_complete_calls, $order->get_transaction_id()), array('pending', 0, ''), 'A6-05 C11 secondary lock contention never completes the order');

    // C12 (:807-809): a second track carrying the paid order's own payment ID is
    // answered as already verified, with no note and no unapplied record.
    list($gateway, $order) = reset_fixture(714);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-1', 'pay-a'));
    PaymentLifecycle::route_callback($gateway, $order, 'track-1', 'merchant-order-714', 'webhook');
    $notes_before = count($order->notes);
    set_provider_transaction(transaction_for($order, 'CAPTURED', 'track-2', 'pay-a'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-2', 'merchant-order-714', 'webhook');
    same($out, array('state' => 'captured', 'reason' => 'already_verified'), 'A6-05 C12 the same payment ID on a paid order is answered as already verified');
    same(array(count($order->notes) - $notes_before, $order->payment_complete_calls, $order->get_transaction_id()), array(0, 1, 'pay-a'), 'A6-05 C12 the same payment ID adds no note and never re-completes');
    same($order->get_meta('_simplixpay_upayments_unapplied_captures_v1'), '', 'A6-05 C12 the same payment ID records no unapplied capture');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-1', 'A6-05 C12 the paid order keeps its trusted track');

    // C13 (:815-817): an UNPAID order already carrying a different transaction ID
    // records the capture as a duplicate and stays unpaid.
    list($gateway, $order) = reset_fixture(715);
    $rotate($order, 'merchant-order-715-b');
    $order->transaction_id = 'pay-other';
    set_provider_transaction($prior_tx($order, 'merchant-order-715', 'CAPTURED', 'track-a', 'pay-a'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-715', 'webhook');
    same($out, array('state' => 'duplicate_capture', 'reason' => 'duplicate_capture'), 'A6-05 C13 an unpaid order with a different transaction ID gets duplicate_capture');
    same(array($order->get_status(), $order->payment_complete_calls, $order->get_transaction_id()), array('pending', 0, 'pay-other'), 'A6-05 C13 duplicate_capture leaves the unpaid order and its transaction ID unchanged');
    same($order->get_meta('_simplixpay_upayments_unapplied_captures_v1'), array('pay-a'), 'A6-05 C13 duplicate_capture records the payment ID once');
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'pay-a') !== false && strpos($order->notes[0], 'already-paid') !== false, 'A6-05 C13 duplicate_capture adds one note naming the payment, in the already-paid wording');
    same((string) $order->get_meta('_upay_verified_capture'), '', 'A6-05 C13 duplicate_capture never sets the verified barrier');
    PaymentLifecycle::process_secondary_capture($gateway, $order, 'track-a', 'merchant-order-715', 'webhook');
    same(count($order->notes), 1, 'A6-05 C13 a replayed duplicate adds no second note');

    // C14 (:820-822): a secondary postcondition failure WITHOUT a throw (payment
    // complete leaves the order unpaid) is surfaced once and re-queued.
    list($gateway, $order) = reset_fixture(716);
    $silent = new class(716, 'merchant-order-716-b') extends FakeOrder {
        public function payment_complete($transaction_id = '') { $this->payment_complete_calls++; }
    };
    $silent->meta[$prior_meta] = array('merchant-order-716');
    \Simplixi\SUPCheckout\Payment\state()['orders'][716] = $silent;
    set_provider_transaction($prior_tx($silent, 'merchant-order-716', 'CAPTURED', 'track-a', 'pay-a'));
    $out = PaymentLifecycle::process_secondary_capture($gateway, $silent, 'track-a', 'merchant-order-716', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'payment_complete_failed'), 'A6-05 C14 a silent secondary postcondition failure reports payment_complete_failed');
    same(array($silent->get_status(), $silent->payment_complete_calls), array('pending', 1), 'A6-05 C14 the order stays unpaid after one completion call');
    same((string) $silent->get_meta('_simplixpay_upayments_capture_apply_failed_v1'), '1', 'A6-05 C14 the apply failure is recorded');
    same(count($silent->notes), 1, 'A6-05 C14 the apply failure adds one note');
    same(array($silent->get_meta('UPayments_Result'), $silent->get_meta('UPayments_PaymentID'), (string) $silent->get_meta('_upay_verified_capture')), array('', '', ''), 'A6-05 C14 staged legacy capture meta is removed and no verified barrier is set');
    same($c_queue_pairs($silent), array(array('track' => 'track-a', 'requested' => 'merchant-order-716')), 'A6-05 C14 the failed secondary capture is re-queued');
    ok($c_secondary_scheduled(716) && !$c_reconcile_scheduled(716), 'A6-05 C14 only the secondary retry is scheduled');

    // C15 (apply_captured :1185-1192): a primary postcondition failure restores
    // legacy capture meta that existed before the attempt to its exact old values.
    list($gateway, $order) = reset_fixture(717);
    $silent_primary = new class(717, 'merchant-order-717') extends FakeOrder {
        public function payment_complete($transaction_id = '') { $this->payment_complete_calls++; }
    };
    $old_legacy = array(
        'UPayments_Result' => 'NOT CAPTURED',
        'UPayments_PaymentID' => 'pay-old',
        'UPayments_TrackID' => 'track-old',
        'UPayments_Ref' => 'ref-old',
        'UPayments_payment_type' => 'CC',
    );
    foreach ($old_legacy as $key => $value) { $silent_primary->meta[$key] = $value; }
    \Simplixi\SUPCheckout\Payment\state()['orders'][717] = $silent_primary;
    set_provider_transaction(transaction_for($silent_primary, 'CAPTURED', 'track-abc', 'pay-new'));
    $out = PaymentLifecycle::process_order_status($gateway, $silent_primary, 'track-abc', 'reconcile');
    same($out['reason'], 'payment_complete_failed', 'A6-05 C15 a primary postcondition failure reports payment_complete_failed');
    $restored = array();
    foreach (array_keys($old_legacy) as $key) { $restored[$key] = $silent_primary->get_meta($key); }
    same($restored, $old_legacy, 'A6-05 C15 pre-existing legacy capture meta is restored to its exact prior values');
    same((string) $silent_primary->get_meta('_upay_verified_capture'), '', 'A6-05 C15 no verified barrier survives the failure');
    same(array($silent_primary->get_status(), count($silent_primary->notes)), array('pending', 1), 'A6-05 C15 the order stays unpaid with one apply-failure note');

    // C16, flipped by U1 (A6-03b) (schedule_secondary :905-907): a refused
    // secondary schedule is logged and now tells the merchant once, like the
    // primary path (it was only logged before U1).
    list($gateway, $order) = reset_fixture(718);
    $rotate($order, 'merchant-order-718-b');
    $order->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = true;
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-a', 'merchant-order-718', 'webhook');
    same($out['reason'], 'callback_rate_limited', 'A6-05 C16 the throttled secondary lookup is deferred');
    same($c_queue_pairs($order), array(array('track' => 'track-a', 'requested' => 'merchant-order-718')), 'A6-05 C16 the deferred track is still queued');
    ok(!$c_secondary_scheduled(718), 'A6-05 C16 the refused secondary schedule leaves nothing scheduled');
    ok($c_logged('secondary_schedule_failed'), 'A6-05 C16 secondary_schedule_failed is logged');
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'could not schedule') !== false, 'U1 A6-03 C16 a refused secondary schedule adds one merchant note (added none before U1)');
    same((string) $order->get_meta('_supcheckout_reconcile_schedule_failed_v1'), '1', 'U1 A6-03 C16 the refused secondary schedule is flagged on the order (review M-4: the flag is shared with the primary path)');
    same((string) $order->get_meta('_supcheckout_secondary_schedule_failed_v1'), '', 'review M-4 C16 the separate secondary flag is no longer written');
    $order->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
    PaymentLifecycle::route_callback($gateway, $order, 'track-b', 'merchant-order-718', 'webhook');
    same(count($order->get_meta('_simplixpay_upayments_secondary_pending_v1')), 2, 'U1 A6-03 C16 a second deferred track is queued and its schedule refused again');
    same(count($order->notes), 1, 'U1 A6-03 C16 a second refused secondary schedule adds no second note');
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = false;

    // R1-1 (batch-2 final review round 1): the shared "could not schedule" flag belongs to one
    // failure episode. Clearing the reconciliation (the order is paid, or the track is done)
    // ends the episode, so a later and unrelated refused schedule is reported again; inside one
    // episode the flag still keeps the note to one.
    list($gateway, $order) = reset_fixture(720);
    private_call(PaymentLifecycle::class, 'note_reconciliation_unschedulable', array($order));
    private_call(PaymentLifecycle::class, 'note_reconciliation_unschedulable', array($order));
    same(count($order->notes), 1, 'R1-1 two refused schedules inside one failure episode add one note');
    private_call(PaymentLifecycle::class, 'clear_reconciliation', array($order));
    same((string) $order->get_meta('_supcheckout_reconcile_schedule_failed_v1'), '', 'R1-1 clearing the reconciliation ends the episode and deletes the shared flag');
    private_call(PaymentLifecycle::class, 'note_reconciliation_unschedulable', array($order));
    same(count($order->notes), 2, 'R1-1 a later, independent refused schedule is noted again after the reconciliation cleared');
    private_call(PaymentLifecycle::class, 'note_reconciliation_unschedulable', array($order));
    same(count($order->notes), 2, 'R1-1 and that new episode is again noted only once');

    // C17 (StatusVerifier :55-57): status_rate_limited from verify() is a
    // retryable reason, so a matching cursor schedules reconciliation.
    list($gateway, $order) = reset_fixture(719);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-719'));
    for ($i = 0; $i < 24; $i++) { StatusRateGate::acquire($gateway, 'webhook'); }
    set_provider_transaction(transaction_for($order));
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'status_rate_limited'), 'A6-05 C17 an exhausted global rate gate reports status_rate_limited');
    same($c_state()['remote_get_calls'], 0, 'A6-05 C17 status_rate_limited makes no provider call');
    ok($c_reconcile_scheduled(719), 'A6-05 C17 status_rate_limited schedules reconciliation for the matching cursor');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'A6-05 C17 status_rate_limited consumes the first attempt');
    same($order->get_meta('_simplixpay_upayments_reconcile_reason_v1'), 'status_rate_limited', 'A6-05 C17 status_rate_limited is recorded as the reconciliation reason');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), 'track-abc', 'A6-05 C17 status_rate_limited keeps the unverified cursor');

    // N2: a re-check that the local rate gate refused asked UPayments nothing, so it does not
    // use up one of its four attempts. Only once in a row: a gate that stays full still ends.
    $c_fill_gate = function ($gateway) { for ($i = 0; $i < 18; $i++) { StatusRateGate::acquire($gateway, 'reconcile'); } };
    $c_attempt = '_simplixpay_upayments_reconcile_attempt_v1';
    foreach (array(1, 4) as $n2_used) {
        list($gateway, $order) = reset_fixture(723);
        private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-723'));
        $order->meta[$c_attempt] = $n2_used;
        $c_fill_gate($gateway);
        PaymentLifecycle::reconcile_order(723);
        same(array($c_state()['remote_get_calls'], (int) $order->get_meta($c_attempt), $c_reconcile_scheduled(723)), array(0, $n2_used, true), "N2 a refused re-check is scheduled again and keeps attempt $n2_used of 4");
        same($order->get_meta('_simplixpay_upayments_reconcile_exhausted_v1'), '', "N2 attempt $n2_used is not exhausted by a refusal");
    }
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(723);
    PaymentLifecycle::reconcile_order(723);
    same((string) $order->get_meta('_simplixpay_upayments_reconcile_exhausted_v1'), '1', 'N2 a second refusal in a row counts, so the re-checks still end');
    // The re-checks have ended with the merchant's note: a later refusal never reopens them.
    list($gateway, $order) = reset_fixture(723);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-723'));
    $order->meta[$c_attempt] = 4;
    $order->meta['_simplixpay_upayments_reconcile_exhausted_v1'] = 1;
    $c_fill_gate($gateway);
    PaymentLifecycle::reconcile_order(723);
    same(array((int) $order->get_meta($c_attempt), $c_reconcile_scheduled(723), count($order->notes)), array(4, false, 0), 'N2 a refused check of an exhausted order gives no attempt back');

    list($gateway, $order) = reset_fixture(724);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-724'));
    $order->meta[$c_attempt] = 1;
    $c_fill_gate($gateway);
    for ($n2_runs = 1; $n2_runs <= 20; $n2_runs++) {
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(724);
        PaymentLifecycle::reconcile_order(724);
        if (!$c_reconcile_scheduled(724)) { break; }
    }
    same($n2_runs, 8, 'N2 a gate that never opens ends after eight runs, two for each attempt');

    list($gateway, $order) = reset_fixture(725);
    $n2_queue = '_simplixpay_upayments_secondary_pending_v1';
    $order->meta['_simplixpay_upayments_prior_requested_v1'] = array('merchant-prior');
    $order->meta[$n2_queue] = array(array('track' => 'track-p', 'requested' => 'merchant-prior', 'runs' => 3, 'kind' => 'retry'));
    $c_fill_gate($gateway);
    for ($n2_cycle = 1; $n2_cycle <= 20; $n2_cycle++) {
        \Simplixi\SUPCheckout\Payment\state()['scheduled'] = array();
        PaymentLifecycle::reconcile_secondary(725);
        if ($n2_cycle === 1) {
            $n2_left = $order->get_meta($n2_queue);
            same(is_array($n2_left) ? $n2_left[0]['runs'] : 'dropped', 3, 'N2 a refused capture-only check keeps its last run');
        }
        if ($order->get_meta($n2_queue) === '') { break; }
    }
    same(array($n2_cycle, count($order->notes)), array(8, 1), 'N2 the cycle cap still ends a queue the gate always refuses, with one note');

    // R-1 review round 1: a stored total that cannot be read (a passing DB error) is
    // not an amount mismatch. It stays retryable, so the bounded reconcile schedule of
    // an order the provider captured is kept, and the order is never marked paid.
    list($gateway, $order) = reset_fixture(722);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-722'));
    set_provider_transaction(transaction_for($order));
    \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = true;
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'binding_persisted_total_unreadable'), 'R-1 an unreadable stored total reports its own reason');
    ok($c_reconcile_scheduled(722), 'R-1 an unreadable stored total keeps the reconcile schedule');
    same($order->get_meta('_simplixpay_upayments_reconcile_reason_v1'), 'binding_persisted_total_unreadable', 'R-1 the reconcile reason names the unreadable total');
    same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), 'track-abc', 'R-1 an unreadable stored total keeps the unverified cursor');
    same($order->payment_complete_calls, 0, 'R-1 an unreadable stored total never completes the order');
    same($order->status, 'pending', 'R-1 an unreadable stored total leaves the order unpaid');
    same((string) $order->get_meta('_upay_verified_capture'), '', 'R-1 an unreadable stored total sets no verified-capture barrier');
    \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = false;
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(722);
    PaymentLifecycle::reconcile_order(722);
    same($order->status, 'processing', 'R-1 once the stored total reads again, reconciliation completes the captured order');

    // C18, flipped by U1 (A1-04): an authenticated amount or currency mismatch on
    // the current attempt stays fail-closed (pending, never completed, cursor
    // cleared, no re-check), and now leaves ONE private merchant note naming the
    // track and what did not bind, plus a log entry. A replay adds no second note.
    // The re-check stays off by design: the verifier's fix is note-only, and a
    // mismatch is not a transient failure.
    foreach (array('amount' => array('total_price', '10.001', 'binding_amount'), 'currency' => array('currency_type', 'AED', 'binding_currency')) as $label => $case) {
        list($gateway, $order) = reset_fixture($label === 'amount' ? 720 : 721);
        $tx = transaction_for($order);
        $tx[$case[0]] = $case[1];
        set_provider_transaction($tx);
        $first = PaymentLifecycle::route_callback($gateway, $order, 'track-abc', $order->get_meta('UPayments_order_id'), 'webhook');
        $second = PaymentLifecycle::route_callback($gateway, $order, 'track-abc', $order->get_meta('UPayments_order_id'), 'webhook');
        same(array($first['reason'], $second['reason']), array($case[2], $case[2]), "A6-05 C18 an authenticated {$label} mismatch reports {$case[2]}");
        same(array($order->get_status(), $order->payment_complete_calls, $order->get_transaction_id(), (string) $order->get_meta('_upay_verified_capture')), array('pending', 0, '', ''), "A6-05 C18 the {$label} mismatch stays fail-closed: pending, never completed");
        same(count($order->notes), 1, "U1 A1-04 C18 the {$label} mismatch leaves exactly one note across a replay (left none before U1)");
        ok(isset($order->notes[0]) && strpos($order->notes[0], 'track-abc') !== false && strpos($order->notes[0], $label) !== false, "U1 A1-04 C18 the {$label} mismatch note names the track and the {$label}");
        ok(isset($order->notes[0]) && strpos($order->notes[0], 'another payment attempt') === false, "U1 A1-04 C18 the {$label} mismatch note uses current-attempt wording");
        ok(isset($order->notes[0]) && strpos($order->notes[0], 'test-api-key') === false && strpos($order->notes[0], 'pay-123') === false, "U1 A1-04 C18 the {$label} mismatch note carries no secret or provider payment detail");
        ok($c_logged('current_attempt_unbound_' . $case[2]), "U1 A1-04 C18 the {$label} mismatch is logged as an unbound current-attempt transaction");
        same($order->get_meta('_simplixpay_upayments_unverified_track_v1'), '', "A6-05 C18 the {$label} mismatch clears the unverified cursor");
        ok(!$c_reconcile_scheduled($order->get_id()), "A6-05 C18 the {$label} mismatch schedules no re-check (note-only fix, by design)");
    }
    // C18b, flipped by U1 (A1-04, verify-P gap): the trusted-cursor variant through
    // reconcile_order keeps the cursor and schedules nothing, and now writes one
    // note; a repeated reconcile (for example the hourly sweep) adds no second one.
    list($gateway, $order) = reset_fixture(722);
    set_provider_transaction(transaction_for($order, 'PENDING', 'track-t', null));
    PaymentLifecycle::route_callback($gateway, $order, 'track-t', 'merchant-order-722', 'webhook');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(722);
    $tx = transaction_for($order, 'CAPTURED', 'track-t', 'pay-t');
    $tx['total_price'] = '10.001';
    set_provider_transaction($tx);
    PaymentLifecycle::reconcile_order(722);
    PaymentLifecycle::reconcile_order(722);
    same(array($order->get_status(), $order->payment_complete_calls, $order->get_transaction_id()), array('pending', 0, ''), 'A6-05 C18b a trusted-cursor amount mismatch stays fail-closed: pending, never completed');
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'track-t') !== false && strpos($order->notes[0], 'amount') !== false, 'U1 A1-04 C18b a trusted-cursor amount mismatch leaves exactly one note naming the track and the amount (left none before U1)');
    same($order->get_meta('_simplixpay_upayments_status_track_v1'), 'track-t', 'A6-05 C18b the trusted cursor is kept');
    ok(!$c_reconcile_scheduled(722), 'A6-05 C18b a trusted-cursor mismatch schedules no re-check (note-only fix, by design)');
    // C18c (U1 A1-04): a track already noted on the secondary path is not noted
    // again on the primary path (shared per-track idempotency).
    list($gateway, $order) = reset_fixture(725);
    $order->meta['_simplixpay_upayments_secondary_noted_v1'] = array('track-abc');
    $tx = transaction_for($order);
    $tx['total_price'] = '10.001';
    set_provider_transaction($tx);
    PaymentLifecycle::route_callback($gateway, $order, 'track-abc', 'merchant-order-725', 'webhook');
    same(count($order->notes), 0, 'U1 A1-04 C18c the per-track note is shared with the secondary path and never repeated');
    // C18d (U1 review I-2): a webhook and a browser return each hold their own
    // stale order object loaded before the provider round trip. The once-per-track
    // claim is taken on a fresh read under the order lock, so only one note results.
    list($gateway, $order) = reset_fixture(727);
    $order->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-abc';
    $order->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-727';
    $stale_webhook = clone $order;
    $stale_browser = clone $order;
    $tx = transaction_for($order);
    $tx['total_price'] = '10.001';
    set_provider_transaction($tx);
    PaymentLifecycle::process_order_status($gateway, $stale_webhook, 'track-abc', 'reconcile');
    PaymentLifecycle::process_order_status($gateway, $stale_browser, 'track-abc', 'reconcile');
    same(count($order->notes) + count($stale_webhook->notes) + count($stale_browser->notes), 1, 'U1 review I-2 C18d two requests on stale order objects write exactly one note');
    same(count($order->notes), 1, 'U1 review I-2 C18d the note is written on the fresh order read');
    ok($c_lock_free(727), 'U1 review I-2 C18d the order lock is released after noting');
    // C18e (U1 review I-2): when the lock is busy the claim still uses a fresh read.
    list($gateway, $order) = reset_fixture(728);
    $order->meta['_simplixpay_upayments_unverified_track_v1'] = 'track-abc';
    $order->meta['_simplixpay_upayments_unverified_requested_v1'] = 'merchant-order-728';
    $stale = clone $order;
    $tx = transaction_for($order);
    $tx['currency_type'] = 'AED';
    set_provider_transaction($tx);
    $held728 = $c_hold_lock(728);
    PaymentLifecycle::process_order_status($gateway, $stale, 'track-abc', 'reconcile');
    same(array(count($order->notes), count($stale->notes)), array(1, 0), 'U1 review I-2 C18e a busy lock falls back to a fresh read for the note');
    same($c_state()['options']['simplixpay_upay_order_lock_v1_728'], $held728, 'U1 review I-2 C18e the other worker\'s lock is untouched');
    \Simplixi\SUPCheckout\Payment\reset_state();

    // ---- U2: sweep rotation, failed orders, missing callbacks, isolation, evictions ----
    // A provider responder keyed by track; every lookup is recorded in 'u2_lookups'.
    $u2_provider = function (array $by_track) {
        \Simplixi\SUPCheckout\Payment\state()['u2_lookups'] = array();
        \Simplixi\SUPCheckout\Payment\state()['remote_responder'] = function ($url) use ($by_track) {
            $track = rawurldecode((string) substr((string) $url, strrpos((string) $url, '/') + 1));
            \Simplixi\SUPCheckout\Payment\state()['u2_lookups'][] = $track;
            $tx = isset($by_track[$track]) ? $by_track[$track] : null;
            return $tx === null
                ? array('code' => 500, 'body' => '')
                : array('code' => 201, 'body' => json_encode(array('status' => true, 'data' => array('transaction' => $tx))));
        };
    };
    $u2_sweep = function () {
        \Simplixi\SUPCheckout\Payment\state()['u2_lookups'] = array();
        \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
        return \Simplixi\SUPCheckout\Payment\state()['u2_lookups'];
    };
    $u2_order = function ($id, $status = 'pending') {
        $order = new FakeOrder($id, 'merchant-order-' . $id);
        $order->status = $status;
        \Simplixi\SUPCheckout\Payment\state()['orders'][$id] = $order;
        return $order;
    };
    $u2_unverified = function (FakeOrder $order, $track, $requested = null) {
        $order->meta['_simplixpay_upayments_unverified_track_v1'] = $track;
        $order->meta['_simplixpay_upayments_unverified_requested_v1'] = $requested === null ? $order->get_meta('UPayments_order_id') : $requested;
    };
    $u2_reset = function () {
        \Simplixi\SUPCheckout\Payment\reset_state();
        \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
        $gateway = new FakeGateway();
        \Simplixi\SUPCheckout\Payment\state()['gateway'] = $gateway;
        return $gateway;
    };
    $u2_checked = '_supcheckout_sweep_checked_at_v1';

    // S2 (A1-06(a) = A3-03): ten older orders stuck at an INDETERMINATE result with an
    // exhausted per-order schedule, and one newer order whose check was lost. The
    // sweep rotates: the newer order is reached by the second run and no order is
    // looked up in two consecutive runs. Before U2 both runs looked up the same ten.
    $gateway = $u2_reset();
    $s2_tx = array();
    for ($id = 800; $id < 810; $id++) {
        $stuck = $u2_order($id);
        $u2_unverified($stuck, 'track-s' . $id);
        $stuck->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 4;
        $stuck->meta['_simplixpay_upayments_reconcile_exhausted_v1'] = 1;
        $s2_tx['track-s' . $id] = transaction_for($stuck, null, 'track-s' . $id, null);
    }
    $newer = $u2_order(810);
    $u2_unverified($newer, 'track-new');
    $s2_tx['track-new'] = transaction_for($newer, 'CAPTURED', 'track-new', 'pay-new');
    $u2_provider($s2_tx);
    $run1 = $u2_sweep();
    $run2 = $u2_sweep();
    ok(count($run1) <= 10 && count($run2) <= 10, 'U2 A3-03 S2 each sweep run stays within the batch of 10 provider lookups');
    ok(in_array('track-new', array_merge($run1, $run2), true), 'U2 A3-03 S2 the newer order with a lost check is looked up within two runs (starved before U2)');
    same(array_values(array_intersect($run1, $run2)), array(), 'U2 A3-03 S2 no order is looked up in two consecutive runs (the same ten were before U2)');
    same(array($newer->get_status(), $newer->payment_complete_calls), array('processing', 1), 'U2 A3-03 S2 the newer order is completed once by the sweep');
    $s2_marked = 0;
    for ($id = 800; $id < 810; $id++) {
        if ((int) \Simplixi\SUPCheckout\Payment\state()['orders'][$id]->get_meta($u2_checked) > 0) { $s2_marked++; }
    }
    same($s2_marked, 10, 'U2 A3-03 S2 every swept order records when it was swept');
    for ($id = 800; $id < 810; $id++) {
        \Simplixi\SUPCheckout\Payment\state()['orders'][$id]->meta[$u2_checked] = time() - 7 * 3600;
    }
    // Seven hours later the gate counts a new minute.
    foreach (array_keys(\Simplixi\SUPCheckout\Payment\state()['options']) as $s2_option) {
        if (strpos($s2_option, 'simplixpay_upay_status_v1_') === 0) { unset(\Simplixi\SUPCheckout\Payment\state()['options'][$s2_option]); }
    }
    same(count($u2_sweep()), 10, 'U2 A3-03 S2 a stuck order is re-checked once its recheck window has passed (a late capture is still seen)');
    same(count($u2_sweep()), 0, 'U2 A3-03 S2 re-checked orders wait out the window again');
    ok(\Simplixi\SUPCheckout\Payment\state()['wc_get_orders_calls'] <= 4 * 9, 'U2 A3-03 S2 each run makes a bounded number of order queries (six candidate, one quiet-order, one lookup, one lookup upkeep)');

    // S3 (A1-06(b), verify-P correction): a failed order is swept only with an
    // unverified cursor or a trusted cursor whose result is not terminal. A failed
    // order with a terminal trusted cursor is not. A non-terminal trusted cursor of an
    // earlier attempt takes reconcile_order()'s existing stale-attempt path (U2 review
    // M-1, option B): queued once on the bounded capture-only check, cursor reset.
    $gateway = $u2_reset();
    $f1 = $u2_order(820, 'failed');
    $u2_unverified($f1, 'track-f1');
    $f2 = $u2_order(821, 'failed');
    $f2->meta['_simplixpay_upayments_status_track_v1'] = 'track-f2';
    $f2->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-821';
    $f2->meta['_simplixpay_upayments_provider_result_v1'] = 'NULL';
    $f3 = $u2_order(822, 'failed');
    $f3->meta['_simplixpay_upayments_status_track_v1'] = 'track-f3';
    $f3->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-822';
    $f3->meta['_simplixpay_upayments_provider_result_v1'] = 'NOT CAPTURED';
    $f3->meta['_supcheckout_provider_terminal_v1'] = 'track-f3';
    $f3->meta['_supcheckout_sweep_parked_v1'] = 'track-f3';
    $f4 = $u2_order(823, 'failed');
    $f4->meta['_simplixpay_upayments_status_track_v1'] = 'track-f4';
    $f4->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-823-old';
    $f4->meta['_simplixpay_upayments_provider_result_v1'] = 'NULL';
    $f4->meta[$prior_meta] = array('merchant-order-823-old');
    $f5 = $u2_order(824, 'failed');
    $f5->created = time() - 7200;
    $u2_provider(array(
        'track-f1' => transaction_for($f1, 'CAPTURED', 'track-f1', 'pay-f1'),
        'track-f2' => transaction_for($f2, null, 'track-f2', null),
    ));
    $s3 = $u2_sweep();
    sort($s3);
    same($s3, array('track-f1', 'track-f2'), 'U2 A1-06(b) S3 the sweep looks up a failed order with an unverified or a non-terminal current-attempt cursor, and no other failed order');
    same(array($f1->get_status(), $f1->payment_complete_calls, $f1->get_transaction_id()), array('processing', 1, 'pay-f1'), 'U2 A1-06(b) S3 a retried failed order whose capture was missed is completed once');
    same(array($f3->get_status(), $f3->get_meta($u2_checked)), array('failed', ''), 'U2 A1-06(b) S3 a failed order with a terminal trusted cursor is not selected (control)');
    same($c_queue_pairs($f4), array(array('track' => 'track-f4', 'requested' => 'merchant-order-823-old')), 'U2 review M-1 S3 an earlier attempt\'s non-terminal trusted track on a failed order is queued once on the capture-only check (was left alone at cf2a31b)');
    same($f4->get_meta('_simplixpay_upayments_status_track_v1'), '', 'U2 review M-1 S3 the stale-attempt trusted cursor is reset, so the order leaves the sweep');
    ok($c_secondary_scheduled(823), 'U2 review M-1 S3 the bounded secondary check is scheduled');
    same(array($f4->get_status(), $f4->payment_complete_calls), array('failed', 0), 'U2 review M-1 S3 queueing changes no payment state');
    same(count($u2_sweep()), 0, 'U2 review M-1 S3 a second run looks nothing up (the secondary check owns track-f4)');
    same(count($f5->notes), 0, 'U2 A1-06(b) S3 a failed order without a cursor gets no sweep note');

    // S4 (A1-04 trusted-cursor path, now noted once by U1): an order whose trusted
    // cursor's authenticated transaction does not bind on amount is parked out of the
    // sweep instead of being re-checked every run for 48 h. A new attempt unparks it.
    $gateway = $u2_reset();
    $parked = $u2_order(825);
    set_provider_transaction(transaction_for($parked, 'PENDING', 'track-t', null));
    PaymentLifecycle::route_callback($gateway, $parked, 'track-t', 'merchant-order-825', 'webhook');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(825);
    $tx = transaction_for($parked, 'CAPTURED', 'track-t', 'pay-t');
    $tx['total_price'] = '10.001';
    $u2_provider(array('track-t' => $tx));
    PaymentLifecycle::reconcile_order(825);
    same(count($parked->notes), 1, 'U2 A1-04 S4 the trusted-cursor mismatch is noted once (U1)');
    same($u2_sweep(), array(), 'U2 A1-04 S4 a trusted-cursor mismatch is not swept again (re-swept every run before U2)');
    same(array($parked->get_status(), $parked->payment_complete_calls, count($parked->notes)), array('pending', 0, 1), 'U2 A1-04 S4 the parked order stays fail-closed with its single note');
    $rotate($parked, 'merchant-order-825-b');
    $u2_provider(array('track-n2' => transaction_for($parked, 'PENDING', 'track-n2', null)));
    PaymentLifecycle::route_callback($gateway, $parked, 'track-n2', 'merchant-order-825-b', 'webhook');
    same($parked->get_meta('_supcheckout_sweep_parked_v1'), '', 'U2 A1-04 S4 a new payment attempt clears the park');

    // S5 (A1-09): a pending order charged at UPayments that never got a callback has
    // no cursor; the sweep leaves one neutral note after 30 minutes, makes no provider
    // call, and never repeats it.
    $gateway = $u2_reset();
    $quiet = $u2_order(830);
    $quiet->created = time() - 7200;
    $fresh = $u2_order(831);
    $fresh->created = time() - 300;
    $old = $u2_order(832);
    $old->created = time() - 3 * 86400;
    $cursor = $u2_order(833);
    $cursor->created = time() - 7200;
    $u2_unverified($cursor, 'track-c');
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[833]'] = time() + 60;
    $uncharged = $u2_order(834);
    $uncharged->created = time() - 7200;
    unset($uncharged->meta['UPayments_order_id']);
    $failed_quiet = $u2_order(835, 'failed');
    $failed_quiet->created = time() - 7200;
    $u2_provider(array());
    $s5 = array_merge($u2_sweep(), $u2_sweep());
    same($s5, array(), 'U2 A1-09 S5 the missing-callback check makes no provider call');
    same(count($quiet->notes), 1, 'U2 A1-09 S5 a quiet charged order gets exactly one note across two runs');
    ok(isset($quiet->notes[0]) && strpos($quiet->notes[0], 'callback') !== false && strpos($quiet->notes[0], 'if the customer reports paying') !== false, 'U2 A1-09 S5 the note is neutral: no callback was received; check the dashboard if the customer reports paying');
    same($quiet->status, 'pending', 'U2 A1-09 S5 the note changes nothing else');
    same(array(count($fresh->notes), count($old->notes), count($cursor->notes), count($uncharged->notes), count($failed_quiet->notes)), array(0, 0, 0, 0, 0), 'U2 A1-09 S5 no note before 30 minutes, after 48 hours, with a cursor, without a Charge, or on a failed order');

    // S5b (U2 review I-2): a first callback whose amount does not bind clears the
    // unverified cursor, which used to make the order look like "no callback". The
    // sweep must leave only U1's mismatch note.
    $gateway = $u2_reset();
    $mismatch = $u2_order(836);
    $mismatch->created = time() - 7200;
    $tx = transaction_for($mismatch, 'CAPTURED', 'track-m', 'pay-m');
    $tx['total_price'] = '10.001';
    set_provider_transaction($tx);
    PaymentLifecycle::route_callback($gateway, $mismatch, 'track-m', 'merchant-order-836', 'webhook');
    same(count($mismatch->notes), 1, 'U2 review I-2 S5b the first callback leaves the mismatch note (U1)');
    same($mismatch->get_meta('_simplixpay_upayments_unverified_track_v1'), '', 'U2 review I-2 S5b the mismatch clears the unverified cursor (U1)');
    $u2_sweep();
    $u2_sweep();
    same(count($mismatch->notes), 1, 'U2 review I-2 S5b two sweeps leave only the mismatch note (a no-callback note was added at cf2a31b)');
    ok(isset($mismatch->notes[0]) && strpos($mismatch->notes[0], 'amount') !== false, 'U2 review I-2 S5b the remaining note is the mismatch note');
    // A permanent rejection on the PHP side also sets the flag, so the order is not
    // re-selected every run for 48 h.
    $paid_pending = $u2_order(837);
    $paid_pending->created = time() - 7200;
    $paid_pending->meta['_upay_verified_capture'] = '1';
    $u2_sweep();
    same(array(count($paid_pending->notes), $paid_pending->get_meta('_supcheckout_no_callback_noted_v1')), array(0, 1), 'U2 review I-2 S5b a rejected candidate gets no note but is flagged, so it is not selected again');

    // S5d (batch 4, N-2): a run where the gateway is unavailable skips the note for a
    // transient reason. The order must stay eligible (no flag), so a later run inside
    // the 30 min to 48 h window still notes it exactly once.
    $gateway = $u2_reset();
    $transient = $u2_order(838);
    $transient->created = time() - 7200;
    \Simplixi\SUPCheckout\Payment\state()['gateway'] = null;
    $u2_sweep();
    same(array(count($transient->notes), $transient->get_meta('_supcheckout_no_callback_noted_v1')), array(0, ''), 'batch 4 N-2 S5d a run without the gateway adds no note and leaves the order unflagged');
    \Simplixi\SUPCheckout\Payment\state()['gateway'] = $gateway;
    $u2_sweep();
    $u2_sweep();
    same(array(count($transient->notes), $transient->get_meta('_supcheckout_no_callback_noted_v1')), array(1, 1), 'batch 4 N-2 S5d once the gateway is back the order is noted exactly once and flagged');
    // A permanent non-qualification is still flagged on the first call (S5b covers a
    // verified capture through the sweep; the sweep query never selects another
    // gateway's order, so the entry point is called directly).
    $foreign = $u2_order(839);
    $foreign->created = time() - 7200;
    $foreign->payment_method = 'cod';
    PaymentLifecycle::note_missing_callback(839);
    same(array(count($foreign->notes), $foreign->get_meta('_supcheckout_no_callback_noted_v1')), array(0, 1), 'batch 4 N-2 S5d an order paid by another gateway is a permanent rejection: flagged, no note');

    // S5c (U2 review M-3): an order whose reconcile event is not overdue takes no place in
    // the batch, and since review finding 17 it keeps its own six-hour slot too; an event
    // overdue by more than an hour is treated as lost and the order is swept.
    $gateway = $u2_reset();
    foreach (range(1060, 1071) as $id) {
        $u2_unverified($u2_order($id), 'track-' . $id);
        \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[' . $id . ']'] = time() + 60;
    }
    $due = $u2_order(838);
    $u2_unverified($due, 'track-due');
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[838]'] = time() + 60;
    $lost_event = $u2_order(839);
    $u2_unverified($lost_event, 'track-lost-event');
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[839]'] = time() - 2 * 3600;
    $u2_provider(array('track-lost-event' => transaction_for($lost_event, 'CAPTURED', 'track-lost-event', 'pay-lost-event')));
    same($u2_sweep(), array('track-lost-event'), 'U2 review M-3 S5c only the order whose event is overdue by more than an hour is looked up');
    same($due->get_meta($u2_checked), '', 'review finding 17 S5c an order with a pending event is not marked swept, and 13 of them do not hold the batch');
    same(array($due->get_status(), $due->payment_complete_calls), array('pending', 0), 'U2 review M-3 S5c the order with a pending event is left to that event');
    same(array($lost_event->get_status(), $lost_event->payment_complete_calls), array('processing', 1), 'U2 review M-3 S5c the order whose event was lost is completed once by the sweep (skipped at cf2a31b)');

    // S5e (batch 5, U2 N-1): a lost event used to stay scheduled, so schedule_reconciliation()
    // kept answering "already scheduled" and the order's retry budget froze; only the 6 h
    // sweep re-checked it. The sweep now unschedules the lost event, and the order's normal
    // bounded scheduling resumes from its stored attempt count.
    $gateway = $u2_reset();
    $frozen = $u2_order(842);
    $u2_unverified($frozen, 'track-frozen');
    $frozen->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 1;
    $lost_at = time() - 2 * 3600;
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[842]'] = $lost_at;
    $u2_provider(array('track-frozen' => transaction_for($frozen, 'PENDING', 'track-frozen', null)));
    same($u2_sweep(), array('track-frozen'), 'batch 5 N-1 S5e the order whose event was lost is looked up once');
    $resumed_at = \Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(842));
    ok($resumed_at !== false && $resumed_at !== $lost_at && $resumed_at >= time() + 100 && $resumed_at <= time() + 125, 'batch 5 N-1 S5e the lost event is replaced by the next bounded check (attempt 2, 120 s)');
    same((int) $frozen->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 2, 'batch 5 N-1 S5e the retry budget advances again (it stayed at 1 before batch 5)');
    same(array($frozen->get_status(), $frozen->payment_complete_calls), array('pending', 0), 'batch 5 N-1 S5e a non-terminal result changes no payment state');
    same($u2_sweep(), array(), 'batch 5 N-1 S5e the resumed check owns the order; the next sweep makes no lookup');

    // At the end of the budget a lost event ends in the one-time exhausted note, never a
    // fifth check.
    $gateway = $u2_reset();
    $spent = $u2_order(843);
    $u2_unverified($spent, 'track-spent');
    $spent->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 4;
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[843]'] = time() - 2 * 3600;
    $u2_provider(array('track-spent' => transaction_for($spent, 'PENDING', 'track-spent', null)));
    same($u2_sweep(), array('track-spent'), 'batch 5 N-1 S5e an exhausted order with a lost event is looked up once');
    same(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(843)), false, 'batch 5 N-1 S5e no check beyond the bounded budget is scheduled');
    same(array((int) $spent->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), $spent->get_meta('_simplixpay_upayments_reconcile_exhausted_v1')), array(4, 1), 'batch 5 N-1 S5e the budget stays at its bound and the order is marked exhausted');
    same(array($spent->get_status(), $spent->payment_complete_calls), array('pending', 0), 'batch 5 N-1 S5e exhaustion changes no payment state');

    $u2_lost_logs = function () {
        return count(array_filter(\Simplixi\SUPCheckout\Payment\state()['logs'], function ($entry) {
            return strpos($entry[1], 'reconcile_lost_event_unscheduled') !== false;
        }));
    };

    // S5f (batch 5 review M-6a): inside the takeover window both hook names are live. A
    // lost event under the legacy name is removed; its twin under the new name is still
    // pending and is never touched, so it keeps owning the next bounded check.
    $gateway = $u2_reset();
    \Simplixi\SUPCheckout\Payment\state()['options'][\Simplixi\SUPCheckout\Takeover\TakeoverState::OPTION] = json_encode(array(
        'status' => 'cut_over',
        'cut_over_at' => 1700000000,
        'cursor' => 0,
        'totals' => array(),
    ));
    \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
    // After the cutover only SUPCheckout's own gateway class counts as loaded, and without a
    // loaded gateway the sweep checks nothing.
    if (!class_exists('WC_Payment_Gateway', false)) {
        class_alias('stdClass', 'WC_Payment_Gateway');
    }
    $own_gateway = (new \ReflectionClass(\Simplixi\SUPCheckout\Gateway\Gateway::class))->newInstanceWithoutConstructor();
    $own_gateway->apiKey = 'test-api-key';
    $own_gateway->hmacSecret = 'test-hmac-secret';
    \Simplixi\SUPCheckout\Payment\state()['gateway'] = $own_gateway;
    $twin = $u2_order(844);
    $u2_unverified($twin, 'track-twin');
    $twin->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 1;
    $twin_pending_at = time() + 90;
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[844]'] = time() - 2 * 3600;
    \Simplixi\SUPCheckout\Payment\state()['scheduled']['supcheckout_reconcile_order|[844]'] = $twin_pending_at;
    $u2_provider(array('track-twin' => transaction_for($twin, 'PENDING', 'track-twin', null)));
    $u2_sweep();
    same(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(844)), false, 'batch 5 review M-6a S5f the lost legacy-name event is unscheduled');
    same(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('supcheckout_reconcile_order', array(844)), $twin_pending_at, 'batch 5 review M-6a S5f the pending new-name twin is kept at its own time');
    same(\Simplixi\SUPCheckout\Payment\state()['unschedule_calls'], array('simplixpay_upayments_reconcile_order|[844]'), 'batch 5 review M-6a S5f only the lost event is unscheduled');
    same($u2_lost_logs(), 1, 'batch 5 review M-6a S5f the removal is logged once');
    same((int) $twin->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'batch 5 review M-6a S5f the pending twin owns the next check, so no attempt is consumed');
    same(array($twin->get_status(), $twin->payment_complete_calls), array('pending', 0), 'batch 5 review M-6a S5f no payment state changes');

    // S5g (batch 5 review M-3, M-6b): WP-Cron refuses the unschedule (false, or a
    // WP_Error). Nothing is logged as removed, the loop stops at the first refusal, and
    // the sweep still re-checks the order once, as it did before batch 5.
    foreach (array('false' => false, 'WP_Error' => new \Simplixi\SUPCheckout\Payment\FakeWpError()) as $refusal_label => $refusal) {
        $gateway = $u2_reset();
        \Simplixi\SUPCheckout\Payment\state()['unschedule_result'] = $refusal;
        $refused = $u2_order(845);
        $u2_unverified($refused, 'track-refused');
        $refused->meta['_simplixpay_upayments_reconcile_attempt_v1'] = 1;
        $refused_at = time() - 2 * 3600;
        \Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_order|[845]'] = $refused_at;
        $u2_provider(array('track-refused' => transaction_for($refused, 'PENDING', 'track-refused', null)));
        same($u2_sweep(), array('track-refused'), 'batch 5 review M-6b S5g (' . $refusal_label . ') the sweep still re-checks the order once');
        same(count(\Simplixi\SUPCheckout\Payment\state()['unschedule_calls']), 1, 'batch 5 review M-6b S5g (' . $refusal_label . ') the refused unschedule is tried once, not retried in a loop');
        same($u2_lost_logs(), 0, 'batch 5 review M-3 S5g (' . $refusal_label . ') a refused unschedule is not logged as removed');
        same(\Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array(845)), $refused_at, 'batch 5 review M-6b S5g (' . $refusal_label . ') the refused event stays as it was');
        same(array($refused->get_status(), $refused->payment_complete_calls), array('pending', 0), 'batch 5 review M-6b S5g (' . $refusal_label . ') no payment state changes');
    }

    // S6 (A6-04): one order whose save() throws (for example an ERP-sync hook) no
    // longer aborts the sweep, and a throwing callback still returns an outcome.
    $gateway = $u2_reset();
    $thrower = new class(840, 'merchant-order-840-b') extends FakeOrder {
        public function save() { throw new \RuntimeException('synthetic order save failure'); }
    };
    $thrower->meta[$prior_meta] = array('merchant-order-840');
    $u2_unverified($thrower, 'track-x', 'merchant-order-840');
    \Simplixi\SUPCheckout\Payment\state()['orders'][840] = $thrower;
    $after = $u2_order(841);
    $u2_unverified($after, 'track-y');
    $u2_provider(array('track-y' => transaction_for($after, 'CAPTURED', 'track-y', 'pay-y')));
    $escaped = null;
    try { \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run(); } catch (\Throwable $e) { $escaped = get_class($e); }
    same($escaped, null, 'U2 A6-04 S6 a throwing order does not abort the sweep run');
    same(array($after->get_status(), $after->payment_complete_calls), array('processing', 1), 'U2 A6-04 S6 the next order in the batch is still reconciled');
    ok($c_logged('sweep_order_exception'), 'U2 A6-04 S6 the isolated failure is logged');
    $cb_thrower = new class(845, 'merchant-order-845') extends FakeOrder {
        public function save() { throw new \RuntimeException('synthetic order save failure'); }
    };
    \Simplixi\SUPCheckout\Payment\state()['orders'][845] = $cb_thrower;
    $escaped = null;
    $out = null;
    try { $out = PaymentLifecycle::route_callback($gateway, $cb_thrower, 'track-z', 'merchant-order-845', 'webhook'); } catch (\Throwable $e) { $escaped = get_class($e); }
    same(array($escaped, $out), array(null, array('state' => 'unchanged', 'reason' => 'lifecycle_exception')), 'U2 A6-04 S6 a throwing callback returns lifecycle_exception instead of a fatal error');
    same(array($cb_thrower->get_status(), $cb_thrower->payment_complete_calls), array('pending', 0), 'U2 A6-04 S6 the throwing callback changes no payment state');
    ok($c_logged('callback_exception'), 'U2 A6-04 S6 the callback failure is logged');

    // S7 (U1 re-review N-1): evictions from the secondary queue can happen at callback
    // rate with caller-chosen tracks, so each evicted track is logged and the order
    // gets one generic eviction note, ever. Window exhaustion keeps its per-track notes.
    $gateway = $u2_reset();
    $evict = $u2_order(850);
    $rotate($evict, 'merchant-order-850-b');
    $evict->meta['_simplixpay_upayments_secondary_pending_v1'] = array(
        array('track' => 'track-q1', 'requested' => 'merchant-order-850', 'runs' => 1, 'kind' => 'retry'),
        array('track' => 'track-q2', 'requested' => 'merchant-order-850', 'runs' => 1, 'kind' => 'retry'),
        array('track' => 'track-q3', 'requested' => 'merchant-order-850', 'runs' => 1, 'kind' => 'retry'),
    );
    foreach (array('track-e1', 'track-e2', 'track-e3', 'track-e4') as $evicting_track) {
        $evict->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
        PaymentLifecycle::route_callback($gateway, $evict, $evicting_track, 'merchant-order-850', 'webhook');
    }
    same($evict->notes, array('SUPCheckout dropped some queued UPayments payment checks for this order; review the UPayments merchant dashboard.'), 'U2 N-1 S7 four evictions at callback rate leave one generic eviction note naming no track');
    same($evict->get_meta('_supcheckout_secondary_evicted_noted_v1'), 1, 'U2 N-1 S7 the per-order eviction note is guarded by its own flag');
    same(count(array_filter($c_state()['logs'], function ($entry) { return strpos($entry[1], 'secondary_evicted') !== false; })), 4, 'U2 N-1 S7 every evicted track is logged');
    \Simplixi\SUPCheckout\Payment\reset_state();

    // ---- Batch 2 final whole-branch review ----
    // S8 (I-1): the sweep's own stale-attempt reset used to leave the order with no
    // cursor and no flag, so the same run then noted "no callback received" on an
    // order whose earlier attempt did get one (and was just queued for a capture check).
    foreach (array('unverified' => 860, 'trusted' => 861) as $i1_kind => $i1_id) {
        $gateway = $u2_reset();
        $i1 = $u2_order($i1_id);
        $i1->created = time() - 7200;
        if ($i1_kind === 'unverified') {
            $u2_unverified($i1, 'track-a1');
        } else {
            $i1->meta['_simplixpay_upayments_status_track_v1'] = 'track-a1';
            $i1->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-' . $i1_id;
            $i1->meta['_simplixpay_upayments_provider_result_v1'] = 'NULL';
        }
        // The customer retried; the second attempt was abandoned (no callback).
        $rotate($i1, 'merchant-order-' . $i1_id . '-b');
        $u2_provider(array());
        same($u2_sweep(), array(), 'review I-1 S8 ' . $i1_kind . ': the stale-attempt run makes no lookup');
        same($c_queue_pairs($i1), array(array('track' => 'track-a1', 'requested' => 'merchant-order-' . $i1_id)), 'review I-1 S8 ' . $i1_kind . ': the earlier attempt\'s track is queued on the capture-only check');
        ok($c_secondary_scheduled($i1_id), 'review I-1 S8 ' . $i1_kind . ': the bounded secondary check is scheduled');
        same($i1->notes, array(), 'review I-1 S8 ' . $i1_kind . ': the same run adds no "no callback received" note (it did before the fix)');
        same($i1->get_meta('_supcheckout_no_callback_noted_v1'), 1, 'review I-1 S8 ' . $i1_kind . ': the cursor reset records that a callback arrived');
        $u2_sweep();
        same($i1->notes, array(), 'review I-1 S8 ' . $i1_kind . ': a later run adds no note either');
    }
    // A cursor stored from a real callback records it at once.
    $gateway = $u2_reset();
    $i1c = $u2_order(862);
    $u2_provider(array());
    PaymentLifecycle::route_callback($gateway, $i1c, 'track-c1', 'merchant-order-862', 'webhook');
    same($i1c->get_meta('_simplixpay_upayments_unverified_track_v1'), 'track-c1', 'review I-1 S8c the callback stored its unverified cursor');
    same($i1c->get_meta('_supcheckout_no_callback_noted_v1'), 1, 'review I-1 S8c storing the first cursor records that a callback arrived');

    // S9 (M-1): the under-lock rebind's stored-total read can fail too (a passing
    // database error). It is now retried within the bounds, like the first read,
    // instead of being reported as binding_changed_under_lock and dropped.
    $m1_unreadable_under_lock = function () {
        \Simplixi\SUPCheckout\Payment\state()['remote_mutator'] = function () {
            \Simplixi\SUPCheckout\Payment\state()['db_query_mutator'] = function () {
                \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = true;
            };
        };
    };
    list($gateway, $order) = reset_fixture(863);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-863'));
    set_provider_transaction(transaction_for($order));
    $m1_unreadable_under_lock();
    $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same($out, array('state' => 'unchanged', 'reason' => 'binding_persisted_total_unreadable'), 'review M-1 S9 primary: an unreadable stored total under the lock reports its own reason (was binding_changed_under_lock)');
    ok($c_reconcile_scheduled(863), 'review M-1 S9 primary: the bounded reconcile check is scheduled');
    same((int) $order->get_meta('_simplixpay_upayments_reconcile_attempt_v1'), 1, 'review M-1 S9 primary: the retry consumes one bounded attempt');
    same(array($order->status, $order->payment_complete_calls, (string) $order->get_meta('_upay_verified_capture')), array('pending', 0, ''), 'review M-1 S9 primary: the order stays unpaid');
    \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = false;
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(863);
    PaymentLifecycle::reconcile_order(863);
    same(array($order->status, $order->payment_complete_calls), array('processing', 1), 'review M-1 S9 primary: the retry completes the captured order once the total reads again');

    list($gateway, $order) = reset_fixture(864);
    $rotate($order, 'merchant-order-864-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(
        array('track' => 'track-a', 'requested' => 'merchant-order-864', 'runs' => 0, 'kind' => 'retry'),
    );
    set_provider_transaction($prior_tx($order, 'merchant-order-864', 'CAPTURED', 'track-a', 'pay-a'));
    $m1_unreadable_under_lock();
    PaymentLifecycle::reconcile_secondary(864);
    same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), array(array('track' => 'track-a', 'requested' => 'merchant-order-864', 'runs' => 1, 'kind' => 'retry')), 'review M-1 S9 secondary: the captured track stays queued with one run used (it was dropped silently)');
    ok($c_secondary_scheduled(864), 'review M-1 S9 secondary: the next bounded run is scheduled');
    same(array($order->status, $order->payment_complete_calls, $order->notes), array('pending', 0, array()), 'review M-1 S9 secondary: the order stays unpaid and un-noted while the window runs');
    \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = false;
    unset(\Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_secondary|[864]']);
    PaymentLifecycle::reconcile_secondary(864);
    same(array($order->status, $order->get_transaction_id()), array('processing', 'pay-a'), 'review M-1 S9 secondary: the next run completes the captured order');
    // Bounded: a total that never reads again ends the track's window with the U1 note.
    list($gateway, $order) = reset_fixture(865);
    $rotate($order, 'merchant-order-865-b');
    $order->meta['_simplixpay_upayments_secondary_pending_v1'] = array(
        array('track' => 'track-a', 'requested' => 'merchant-order-865', 'runs' => 0, 'kind' => 'retry'),
    );
    set_provider_transaction($prior_tx($order, 'merchant-order-865', 'CAPTURED', 'track-a', 'pay-a'));
    for ($m1_run = 0; $m1_run < 4; $m1_run++) {
        $m1_unreadable_under_lock();
        unset(\Simplixi\SUPCheckout\Payment\state()['scheduled']['simplixpay_upayments_reconcile_secondary|[865]']);
        PaymentLifecycle::reconcile_secondary(865);
        \Simplixi\SUPCheckout\Payment\state()['persisted_total_unreadable'] = false;
    }
    same($order->get_meta('_simplixpay_upayments_secondary_pending_v1'), '', 'review M-1 S9 secondary: the track leaves the queue after its bounded window');
    ok(count($order->notes) === 1 && strpos($order->notes[0], 'could not verify a callback for another payment attempt') !== false, 'review M-1 S9 secondary: the track that left unresolved is noted once (U1)');
    same(array($order->status, $order->payment_complete_calls), array('pending', 0), 'review M-1 S9 secondary: never marked paid');

    // S10 (M-2): a woocommerce_order_get_total filter. The provider amount equals the
    // stored total (or the filtered one), so "amount does not match the order total"
    // would send the merchant after a mismatch they cannot see. Own reason, own note,
    // still fail-closed; a trusted cursor is parked like any deterministic non-bind.
    $m2_order = function ($id) {
        $order = new class($id, 'merchant-order-' . $id) extends FakeOrder {
            public $filtered_total = null;
            public function get_total($context = 'view') {
                return ($context === 'view' && $this->filtered_total !== null) ? $this->filtered_total : $this->total;
            }
        };
        \Simplixi\SUPCheckout\Payment\state()['orders'][$id] = $order;
        return $order;
    };
    $gateway = $u2_reset();
    $m2 = $m2_order(866);
    set_provider_transaction(transaction_for($m2, 'PENDING', 'track-f', null));
    PaymentLifecycle::route_callback($gateway, $m2, 'track-f', 'merchant-order-866', 'webhook');
    same($m2->get_meta('_simplixpay_upayments_status_track_v1'), 'track-f', 'review M-2 S10 trusted: the cursor was trusted before the filter was added');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order(866);
    $m2->filtered_total = '11.000';
    $tx = transaction_for($m2, 'CAPTURED', 'track-f', 'pay-f');
    $tx['total_price'] = '10.000';
    set_provider_transaction($tx);
    $out = PaymentLifecycle::process_order_status($gateway, $m2, 'track-f', 'reconcile');
    same($out, array('state' => 'unchanged', 'reason' => 'binding_total_filtered'), 'review M-2 S10 trusted: a filtered total reports binding_total_filtered');
    same(array($m2->status, $m2->payment_complete_calls, (string) $m2->get_meta('_upay_verified_capture')), array('pending', 0, ''), 'review M-2 S10 trusted: never marked paid');
    ok(count($m2->notes) === 1 && strpos($m2->notes[0], 'a plugin changes the order total') !== false && strpos($m2->notes[0], 'does not match the order total') === false, 'review M-2 S10 trusted: one note names the filtered total, not an amount mismatch');
    same($m2->get_meta('_supcheckout_sweep_parked_v1'), 'track-f', 'review M-2 S10 trusted: the trusted cursor is parked out of the sweep');
    ok(!$c_reconcile_scheduled(866), 'review M-2 S10 trusted: no re-check is scheduled');
    ok($c_logged('current_attempt_unbound_binding_total_filtered'), 'review M-2 S10 trusted: the reason is logged');
    PaymentLifecycle::process_order_status($gateway, $m2, 'track-f', 'reconcile');
    same(count($m2->notes), 1, 'review M-2 S10 trusted: a repeat check adds no second note');

    $gateway = $u2_reset();
    $m2u = $m2_order(867);
    $m2u->filtered_total = '11.000';
    set_provider_transaction(transaction_for($m2u, 'CAPTURED', 'track-g', 'pay-g'));
    $out = PaymentLifecycle::route_callback($gateway, $m2u, 'track-g', 'merchant-order-867', 'webhook');
    same($out['reason'], 'binding_total_filtered', 'review M-2 S10 first callback: a Charge of the filtered total reports binding_total_filtered');
    same(array($m2u->status, $m2u->payment_complete_calls), array('pending', 0), 'review M-2 S10 first callback: never marked paid');
    ok(count($m2u->notes) === 1 && strpos($m2u->notes[0], 'a plugin changes the order total') !== false, 'review M-2 S10 first callback: one filtered-total note');
    same(array($m2u->get_meta('_simplixpay_upayments_unverified_track_v1'), $m2u->get_meta('_supcheckout_no_callback_noted_v1')), array('', 1), 'review M-2 S10 first callback: the cursor is cleared and the order is not later called "no callback"');

    $gateway = $u2_reset();
    $m2s = $m2_order(868);
    $rotate($m2s, 'merchant-order-868-b');
    $m2s->filtered_total = '11.000';
    $tx = $prior_tx($m2s, 'merchant-order-868', 'CAPTURED', 'track-h', 'pay-h');
    $tx['total_price'] = '10.000';
    set_provider_transaction($tx);
    $out = PaymentLifecycle::process_secondary_capture($gateway, $m2s, 'track-h', 'merchant-order-868', 'webhook');
    same($out['reason'], 'binding_total_filtered', 'review M-2 S10 other attempt: binding_total_filtered');
    ok(count($m2s->notes) === 1 && strpos($m2s->notes[0], 'a plugin changes the order total') !== false && strpos($m2s->notes[0], 'another payment attempt') !== false, 'review M-2 S10 other attempt: one filtered-total note for the other attempt');
    same(array($m2s->status, $m2s->payment_complete_calls, $m2s->get_meta('_simplixpay_upayments_secondary_pending_v1')), array('pending', 0, ''), 'review M-2 S10 other attempt: never paid and not re-queued');

    // S11 (M-4): the primary and the capture-only path share one "could not schedule"
    // flag, so an order gets that note once, whichever path is refused first.
    list($gateway, $order) = reset_fixture(869);
    private_call(PaymentLifecycle::class, 'remember_unverified_cursor', array($order, 'track-abc', 'merchant-order-869'));
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = true;
    \Simplixi\SUPCheckout\Payment\state()['remote_response'] = array('code' => 503, 'body' => '');
    PaymentLifecycle::process_order_status($gateway, $order, 'track-abc', 'webhook');
    same(count($order->notes), 1, 'review M-4 S11 the refused primary check adds the note');
    $rotate($order, 'merchant-order-869-b');
    $order->meta['_simplixpay_upayments_callback_lookups_v1'] = gmdate('YmdHi') . ':3';
    PaymentLifecycle::route_callback($gateway, $order, 'track-old', 'merchant-order-869', 'webhook');
    same(count($order->get_meta('_simplixpay_upayments_secondary_pending_v1')), 1, 'review M-4 S11 the other attempt\'s track is queued and its schedule refused');
    same(count($order->notes), 1, 'review M-4 S11 the refused capture-only check adds no second identical note');
    \Simplixi\SUPCheckout\Payment\state()['schedule_fails'] = false;
    \Simplixi\SUPCheckout\Payment\reset_state();

    // ---- NT: provider results UPayments documents as not final ----
    // UPayments' public docs (Get Payment Status, Payment State Reference): a result is
    // final only when data.transaction.isTerminalStatus is the JSON boolean true.
    \Simplixi\SUPCheckout\Payment\reset_state();
    $nt_state = function &() { return \Simplixi\SUPCheckout\Payment\state(); };
    $nt_scheduled = function ($id) {
        return \Simplixi\SUPCheckout\Payment\wp_next_scheduled('simplixpay_upayments_reconcile_order', array((int) $id)) !== false;
    };
    // $flag 'absent' leaves the field out; any other value is sent as it is.
    $nt_tx = function (FakeOrder $order, $result, $flag = 'absent', $track = 'track-nt', $payment_id = null) {
        $tx = transaction_for($order, $result, $track, $payment_id);
        if ($flag !== 'absent') { $tx['isTerminalStatus'] = $flag; }
        return $tx;
    };
    $nt_webhook = function ($gateway, FakeOrder $order, array $tx) {
        set_provider_transaction($tx);
        return PaymentLifecycle::route_callback($gateway, $order, $tx['track_id'], $order->get_meta('UPayments_order_id'), 'webhook');
    };
    $nt_result_meta = '_simplixpay_upayments_provider_result_v1';
    $nt_attempt_meta = '_simplixpay_upayments_reconcile_attempt_v1';

    // NT-0 (P1): every documented value on a fresh pending order. Columns: outcome state,
    // outcome reason, Woo status, re-check scheduled, stored result, public status, number
    // of order notes, and whether the hourly sweep re-checks the order once no check is
    // scheduled any more and a decline's payment link has settled. The rows are for a missing or false flag; $nt_final lists what a
    // true flag changes (C2).
    $nt_matrix = array(
        array('CAPTURED', 'captured', 'captured', 'processing', false, 'CAPTURED', 'completed', 0, false),
        array('AUTHORIZED', 'pending', 'pending', 'pending', true, 'AUTHORIZED', '', 0, true),
        array('APPROVED', 'pending', 'pending', 'pending', true, 'APPROVED', '', 0, true),
        array('PENDING', 'pending', 'pending', 'pending', true, 'PENDING', '', 0, true),
        array('AUTHENTICATION_INITIATED', 'pending', 'indeterminate', 'pending', true, 'AUTHENTICATION_INITIATED', '', 0, true),
        array(null, 'pending', 'indeterminate', 'pending', true, 'NULL', '', 0, true),
        array('Processing', 'pending', 'indeterminate', 'pending', true, 'Processing', '', 0, true),
        array('NOT CAPTURED', 'failed', 'provider_failed', 'failed', true, 'NOT CAPTURED', 'failed', 1, true),
        array('FAILED', 'failed', 'provider_failed', 'failed', true, 'FAILED', 'failed', 1, true),
        array('ERROR', 'failed', 'provider_failed', 'failed', true, 'ERROR', 'failed', 1, true),
        array('CANCELED', 'cancelled', 'provider_cancelled', 'failed', true, 'CANCELED', 'cancelled', 1, true),
        array('VOIDED', 'pending', 'indeterminate', 'pending', true, 'VOIDED', '', 0, true),
        array('Partially Captured', 'pending', 'indeterminate', 'pending', true, 'Partially Captured', '', 0, true),
        array('REFUND', 'pending', 'indeterminate', 'pending', true, 'REFUND', '', 0, true),
        array('Partially Refunded', 'pending', 'indeterminate', 'pending', true, 'Partially Refunded', '', 0, true),
        array('REFUND CANCELLED', 'pending', 'indeterminate', 'pending', true, 'REFUND CANCELLED', '', 0, true),
        // Not in the UPayments docs (the official plugin's spellings, and unknown values).
        array('FAILURE', 'failed', 'provider_failed', 'failed', true, 'FAILURE', 'failed', 1, true),
        array('CANCELLED', 'cancelled', 'provider_cancelled', 'failed', true, 'CANCELLED', 'cancelled', 1, true),
        array('SUCCESS', 'pending', 'indeterminate', 'pending', true, 'SUCCESS', '', 0, true),
        array('captured', 'pending', 'indeterminate', 'pending', true, 'captured', '', 0, true),
    );
    $nt_final = array();
    foreach (array('NOT CAPTURED', 'FAILED', 'ERROR', 'CANCELED', 'FAILURE', 'CANCELLED') as $nt_result) {
        $nt_final[$nt_result] = array(4 => false, 8 => false);
    }
    // C3: only a final cancellation cancels the WooCommerce order.
    $nt_final['CANCELED'][3] = 'cancelled';
    $nt_final['CANCELLED'][3] = 'cancelled';
    // C6: a final refund of an order that was never paid ends the checks with one note.
    foreach (array('REFUND', 'Partially Refunded') as $nt_result) {
        $nt_final[$nt_result] = array(1 => 'unchanged', 2 => 'provider_refunded', 4 => false, 7 => 1, 8 => false);
    }
    $nt_run_row = function ($id, $result, $flag) use ($nt_state, $nt_tx, $nt_webhook, $nt_scheduled, $nt_result_meta) {
        list($gateway, $order) = reset_fixture($id);
        $order->created = time() - 600;
        $payment_id = in_array($result, array('CAPTURED', 'Partially Captured'), true) ? 'pay-nt' : null;
        $out = $nt_webhook($gateway, $order, $nt_tx($order, $result, $flag, 'track-nt', $payment_id));
        $row = array($result, $out['state'], $out['reason'], $order->get_status(), $nt_scheduled($id),
            $order->get_meta($nt_result_meta), $order->get_meta('UPayments_WHS'), count($order->notes));
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($id);
        // A decline is swept once its payment link has settled.
        if ($order->get_meta('_supcheckout_provider_negative_since_v1') !== '') {
            $order->meta['_supcheckout_provider_negative_since_v1'] = time() - 2701;
        }
        $calls = $nt_state()['remote_get_calls'];
        \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
        $row[] = $nt_state()['remote_get_calls'] > $calls;
        return $row;
    };
    $nt_id = 900;
    foreach ($nt_matrix as $nt_expected) {
        foreach (array('absent', false, true) as $nt_flag) {
            $nt_row = $nt_flag === true && isset($nt_final[(string) $nt_expected[0]])
                ? array_replace($nt_expected, $nt_final[(string) $nt_expected[0]])
                : $nt_expected;
            same($nt_run_row(++$nt_id, $nt_expected[0], $nt_flag), $nt_row,
                'NT-0 ' . var_export($nt_expected[0], true) . ' with isTerminalStatus ' . var_export($nt_flag, true));
        }
    }

    // NT-1 (P4): a late CAPTURED webhook for the same track still pays a failed or cancelled order.
    foreach (array('NOT CAPTURED' => 'failed', 'FAILED' => 'failed', 'ERROR' => 'failed', 'CANCELED' => 'failed') as $nt_result => $nt_status) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $nt_webhook($gateway, $order, $nt_tx($order, $nt_result));
        same($order->get_status(), $nt_status, "NT-1 {$nt_result} leaves the order {$nt_status}");
        $out = $nt_webhook($gateway, $order, $nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late'));
        same(array($out['state'], $order->get_status(), $order->get_transaction_id(), $order->payment_complete_calls),
            array('captured', 'processing', 'pay-late', 1), "NT-1 a late CAPTURED webhook after {$nt_result} pays the order once");
    }

    // NT-2 (C5): an answer that is not final never replaces a stored final result (for
    // example a lookup that was in flight), and never restarts the re-checks.
    foreach (array('NOT CAPTURED' => 'failed', 'FAILED' => 'failed', 'CANCELED' => 'cancelled') as $nt_result => $nt_status) {
        foreach (array('PENDING', null, 'FAILED', 'CANCELED') as $nt_stale) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $nt_webhook($gateway, $order, $nt_tx($order, $nt_result, true));
            $nt_notes = $order->notes;
            foreach (array('reconcile', 'webhook') as $nt_source) {
                set_provider_transaction($nt_tx($order, $nt_stale, false));
                $out = PaymentLifecycle::process_order_status($gateway, $order, 'track-nt', $nt_source);
                same(array($out, $order->get_status(), $order->get_meta($nt_result_meta), $order->get_meta('_supcheckout_provider_terminal_v1'), $order->get_meta($nt_attempt_meta), $nt_scheduled($nt_id), $order->notes),
                    array(array('state' => $nt_status, 'reason' => 'final_result_kept'), $nt_status, $nt_result, 'track-nt', '', false, $nt_notes),
                    "NT-2 a final {$nt_result} is kept when a {$nt_source} lookup answers " . var_export($nt_stale, true));
            }
        }
    }
    // A capture WooCommerce could not record yet keeps its result and its own retries.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $c_trust($order, 'track-nt', 'merchant-order-' . $nt_id);
    $order->meta[$nt_result_meta] = 'CAPTURED';
    $order->meta['_supcheckout_provider_terminal_v1'] = 'track-nt';
    $nt_webhook($gateway, $order, $nt_tx($order, 'PENDING', false));
    same(array($order->get_status(), $order->get_meta($nt_result_meta), $order->get_meta($nt_attempt_meta), $order->get_meta('_simplixpay_upayments_reconcile_reason_v1'), $nt_scheduled($nt_id)),
        array('pending', 'CAPTURED', 1, 'capture_apply_failed', true), 'NT-2 a stored capture that is not recorded yet stays, with its retries');
    // A stale PENDING after a decline that is not final shares its budget of four.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED', false));
    $nt_runs = 0;
    while ($nt_scheduled($nt_id) && $nt_runs < 20) {
        $nt_runs++;
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($nt_id);
        set_provider_transaction($nt_tx($order, $nt_runs % 2 ? 'PENDING' : 'FAILED', false));
        PaymentLifecycle::reconcile_order($nt_id);
    }
    $nt_webhook($gateway, $order, $nt_tx($order, 'PENDING', false));
    same(array($nt_runs, $order->get_meta($nt_attempt_meta), $nt_scheduled($nt_id), $order->get_status()), array(4, 4, false, 'failed'), 'NT-2 PENDING answers after a non-final decline cannot extend the four re-checks');

    // NT-3 (P7): "Transaction not found" (HTTP 404) changes nothing and is re-checked.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_state()['remote_response'] = array('code' => 404, 'body' => '{"status":false,"message":"Transaction not found","data":[]}');
    $out = PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
    same(array($out['state'], $out['reason'], $order->get_status(), $nt_scheduled($nt_id)),
        array('unchanged', 'unexpected_http_404', 'pending', true), 'NT-3 an unknown transaction leaves the order pending and schedules a re-check');

    // NT-4 (C4): an earlier attempt's negative result stays on the capture-only path's
    // bounded window until UPayments flags it as final.
    $nt_secondary_meta = '_simplixpay_upayments_secondary_pending_v1';
    $nt_prior = function ($id, $result, $flag, $payment_id = null) use ($nt_tx) {
        $order = \Simplixi\SUPCheckout\Payment\state()['orders'][$id];
        $tx = $nt_tx($order, $result, $flag, 'track-nt', $payment_id);
        $tx['merchant_requested_order_id'] = 'merchant-order-' . $id;
        return $tx;
    };
    foreach (array('NOT CAPTURED', 'FAILED', 'ERROR', 'CANCELED', 'FAILURE', 'CANCELLED') as $nt_result) {
        foreach (array('absent', false, true) as $nt_flag) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $rotate($order, 'merchant-order-' . $nt_id . '-b');
            set_provider_transaction($nt_prior($nt_id, $nt_result, $nt_flag));
            $out = PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
            same(array($out['reason'], is_array($order->get_meta($nt_secondary_meta)), $c_secondary_scheduled($nt_id), $order->get_status(), $order->update_status_calls),
                $nt_flag === true ? array('secondary_not_captured', false, false, 'pending', 0) : array('secondary_pending', true, true, 'pending', 0),
                "NT-4 an earlier attempt's {$nt_result} with the flag " . var_export($nt_flag, true));
        }
    }
    // The window is the existing one: four runs, then one note; a capture inside it pays.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    set_provider_transaction($nt_prior($nt_id, 'FAILED', false));
    PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
    $nt_runs = 0;
    while (is_array($order->get_meta($nt_secondary_meta)) && $nt_runs < 20) {
        $nt_runs++;
        $c_run_secondary($nt_id);
    }
    same(array($nt_runs, count($order->notes), $order->get_status()), array(4, 1, 'pending'), 'NT-4 a queued negative track gets four runs and one note');
    list($gateway, $order) = reset_fixture(++$nt_id);
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    set_provider_transaction($nt_prior($nt_id, 'FAILED', false));
    PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
    set_provider_transaction($nt_prior($nt_id, 'CAPTURED', true, 'pay-late'));
    $c_run_secondary($nt_id);
    same(array($order->get_status(), $order->get_transaction_id(), $order->payment_complete_calls), array('processing', 'pay-late', 1), 'NT-4 an earlier attempt that captures inside the window pays the order');
    // Already paid by another attempt: the late capture is recorded for a manual refund.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    set_provider_transaction($nt_prior($nt_id, 'FAILED', false));
    PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
    $order->status = 'processing';
    $order->transaction_id = 'pay-second';
    $order->meta['_upay_verified_capture'] = 1;
    set_provider_transaction($nt_prior($nt_id, 'CAPTURED', true, 'pay-late'));
    $c_run_secondary($nt_id);
    same(array($order->get_transaction_id(), $order->payment_complete_calls, $order->get_meta('_simplixpay_upayments_unapplied_captures_v1')), array('pay-second', 0, array('pay-late')), 'NT-4 a late capture on an order paid by another attempt is recorded, never applied');

    // NT-4b: the customer pays again while the declined attempt is still being re-checked.
    // The new attempt's callback replaces the cursor; the old track moves to the
    // capture-only window unless it was finally declined. PENDING can still be captured,
    // whatever the flag says.
    foreach (array('FAILED', 'PENDING') as $nt_result) {
        foreach (array(false, true) as $nt_flag) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $nt_webhook($gateway, $order, $nt_tx($order, $nt_result, $nt_flag, 'track-first'));
            $rotate($order, 'merchant-order-' . $nt_id . '-b');
            $nt_webhook($gateway, $order, $nt_tx($order, 'CAPTURED', true, 'track-second', 'pay-second'));
            same(array($order->get_transaction_id(), $c_queue_pairs($order)),
                array('pay-second', $nt_flag && $nt_result === 'FAILED' ? '' : array(array('track' => 'track-first', 'requested' => 'merchant-order-' . $nt_id))),
                "NT-4b the first attempt's {$nt_result} track after a second attempt, final " . var_export($nt_flag, true));
        }
    }

    // A capture WooCommerce could not record yet is final, but its money is not applied:
    // it moves to the window too.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $c_trust($order, 'track-first', 'merchant-order-' . $nt_id);
    $order->meta[$nt_result_meta] = 'CAPTURED';
    $order->meta['_supcheckout_provider_terminal_v1'] = 'track-first';
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    $nt_webhook($gateway, $order, $nt_tx($order, 'PENDING', false, 'track-second'));
    same($c_queue_pairs($order), array(array('track' => 'track-first', 'requested' => 'merchant-order-' . $nt_id)), 'NT-4b an unapplied capture of the first attempt is not lost when a second attempt starts');

    // NT-4c (review finding 4): the customer pays the declined order with another gateway.
    // The first payment can still be captured, so its track moves to the capture-only
    // check, which records a late capture and never touches the order's status or payment.
    foreach (array('trusted', 'unverified') as $nt_kind) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        if ($nt_kind === 'trusted') {
            $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
        } else {
            $nt_state()['remote_response'] = array('code' => 500, 'body' => '');
            PaymentLifecycle::route_callback($gateway, $order, 'track-nt', 'merchant-order-' . $nt_id, 'webhook');
        }
        same($nt_scheduled($nt_id), true, "NT-4c the {$nt_kind} track has a re-check scheduled");
        $order->payment_method = 'cod';
        $order->status = 'processing';
        $order->transaction_id = 'cod-1';
        $nt_notes = count($order->notes);
        $nt_updates = $order->update_status_calls;
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($nt_id);
        PaymentLifecycle::reconcile_order($nt_id);
        same(array($c_queue_pairs($order), $c_secondary_scheduled($nt_id), $order->get_meta('_simplixpay_upayments_status_track_v1'), $order->get_meta('_simplixpay_upayments_unverified_track_v1')),
            array(array(array('track' => 'track-nt', 'requested' => 'merchant-order-' . $nt_id)), true, '', ''), "NT-4c the {$nt_kind} track of an order paid with another gateway moves to the capture-only check");
        set_provider_transaction($nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late'));
        $c_run_secondary($nt_id);
        same(array($order->get_status(), $order->get_transaction_id(), $order->get_payment_method(), $order->payment_complete_calls, $order->update_status_calls - $nt_updates, count($order->notes) - $nt_notes, $order->get_meta('_simplixpay_upayments_unapplied_captures_v1')),
            array('processing', 'cod-1', 'cod', 0, 0, 1, array('pay-late')), "NT-4c a late capture of the {$nt_kind} track is noted once and changes nothing else");
    }
    // A decline that was final has nothing left to check.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED', true));
    $order->payment_method = 'cod';
    PaymentLifecycle::reconcile_order($nt_id);
    same(array($c_queue_pairs($order), $c_secondary_scheduled($nt_id)), array('', false), 'NT-4c a final decline is not checked again after a gateway change');

    // NT-4d (review finding 5): attempt one's lookup failed, then attempt two reports. The
    // unverified track is queued like a replaced trusted one, so its capture is still found.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_state()['remote_response'] = array('code' => 500, 'body' => '');
    PaymentLifecycle::route_callback($gateway, $order, 'track-first', 'merchant-order-' . $nt_id, 'webhook');
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    $nt_webhook($gateway, $order, $nt_tx($order, 'PENDING', false, 'track-second'));
    same(array($c_queue_pairs($order), $c_secondary_scheduled($nt_id), $order->get_meta('_simplixpay_upayments_status_track_v1')),
        array(array(array('track' => 'track-first', 'requested' => 'merchant-order-' . $nt_id)), true, 'track-second'), 'NT-4d a replaced unverified track is queued for the capture-only check');
    // The same gap under the order lock: a trusted cursor of the earlier attempt appears
    // between the callback and the lock.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $rotate($order, 'merchant-order-' . $nt_id . '-b');
    $u2_unverified($order, 'track-second');
    set_provider_transaction($nt_tx($order, 'PENDING', false, 'track-second'));
    $nt_state()['remote_mutator'] = function () use ($order, $c_trust, $nt_id, $nt_result_meta) {
        $c_trust($order, 'track-first', 'merchant-order-' . $nt_id);
        $order->meta[$nt_result_meta] = 'FAILED';
    };
    PaymentLifecycle::process_order_status($gateway, $order, 'track-second', 'webhook');
    same(array($c_queue_pairs($order), $c_secondary_scheduled($nt_id), $order->get_meta('_simplixpay_upayments_status_track_v1'), $c_lock_free($nt_id)),
        array(array(array('track' => 'track-first', 'requested' => 'merchant-order-' . $nt_id)), true, 'track-second', true), 'NT-4d a trusted track replaced under the order lock is queued too, and the lock is released');

    // NT-5 (C2): a negative result without the flag fails the order as before, but stays
    // inside the bounded re-checks and the hourly sweep until the payment link has settled.
    $nt_final_meta = '_supcheckout_provider_terminal_v1';
    $nt_since_meta = '_supcheckout_provider_negative_since_v1';
    $nt_parked_meta = '_supcheckout_sweep_parked_v1';
    $nt_checked_meta = '_supcheckout_sweep_checked_at_v1';
    $nt_recheck = function ($id, array $tx) {
        \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($id);
        set_provider_transaction($tx);
        PaymentLifecycle::reconcile_order($id);
    };
    $nt_sweep = function (array $tx) use ($nt_state) {
        set_provider_transaction($tx);
        $calls = $nt_state()['remote_get_calls'];
        \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
        return $nt_state()['remote_get_calls'] - $calls;
    };
    // 1 and 2: re-checked, and a later CAPTURED pays the failed order.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'NOT CAPTURED'));
    same(array($order->get_status(), $nt_scheduled($nt_id), $order->get_meta($nt_attempt_meta), $order->get_meta('_simplixpay_upayments_reconcile_reason_v1'), $order->get_meta($nt_final_meta)),
        array('failed', true, 1, 'provider_negative_nonterminal', ''), 'NT-5.1 a non-final NOT CAPTURED fails the order and schedules a re-check');
    ok(abs((int) $order->get_meta($nt_since_meta) - time()) <= 2, 'NT-5.1 the time of the first non-final negative result is stored');
    ok(strpos($order->notes[0], 'not final') !== false && strpos($order->notes[0], 'terminal failure') === false, 'NT-5.1 the order note does not call the result final');
    $nt_recheck($nt_id, $nt_tx($order, 'NOT CAPTURED', false));
    same(array($order->get_meta($nt_attempt_meta), $order->update_status_calls, count($order->notes)), array(2, 1, 1), 'NT-5.1 a repeated negative uses the next re-check and adds no transition or note');
    $nt_recheck($nt_id, $nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late'));
    same(array($order->get_status(), $order->get_transaction_id(), $order->payment_complete_calls, (string) $order->get_meta('_upay_verified_capture'), $nt_scheduled($nt_id)),
        array('processing', 'pay-late', 1, '1', false), 'NT-5.2 a re-check that finds CAPTURED pays the failed order once');
    // 3: final, as before C2.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 7200;
    $nt_webhook($gateway, $order, $nt_tx($order, 'NOT CAPTURED', false));
    $nt_recheck($nt_id, $nt_tx($order, 'NOT CAPTURED', true));
    same(array($order->get_status(), $nt_scheduled($nt_id), $order->get_meta($nt_attempt_meta), $order->get_meta($nt_final_meta), $order->get_meta($nt_parked_meta)),
        array('failed', false, '', 'track-nt', 'track-nt'), 'NT-5.3 a final NOT CAPTURED ends the re-checks');
    same($nt_sweep($nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late')), 0, 'NT-5.3 a final negative result is not swept');
    // 4 and 5: swept once the link has settled, then parked. Before that it is not swept.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 1200;
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
    $order->meta[$nt_attempt_meta] = 4;
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($nt_id);
    same(array($nt_sweep($nt_tx($order, 'FAILED')), $order->get_meta($nt_parked_meta), $order->get_meta($nt_checked_meta)), array(0, '', ''), 'NT-5.4 the sweep leaves a decline to its scheduled re-checks while the link can still be paid, and does not park it');
    same(count($order->notes), 1, 'NT-5.4 an ordinary decline gets no exhaustion note while the sweep still checks it');
    $order->meta[$nt_since_meta] = time() - 2701;
    $order->meta[$nt_checked_meta] = time() - 7 * 3600;
    same(array($nt_sweep($nt_tx($order, 'FAILED')), $order->get_meta($nt_parked_meta)), array(1, 'track-nt'), 'NT-5.5 a sweep after the link settled that still finds a negative result parks the order');
    $order->meta[$nt_checked_meta] = time() - 7 * 3600;
    same($nt_sweep($nt_tx($order, 'FAILED')), 0, 'NT-5.5 a parked order is not swept again');
    same(array($order->get_status(), $order->payment_complete_calls, count($order->notes)), array('failed', 0, 1), 'NT-5.5 parking changes no payment state and adds no note');
    // A sweep that got no answer does not park the order.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 7200;
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
    $order->meta[$nt_attempt_meta] = 4;
    $order->meta[$nt_since_meta] = time() - 7200;
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($nt_id);
    $nt_state()['remote_response'] = array('code' => 500, 'body' => '');
    \Simplixi\SUPCheckout\Payment\ReconciliationSweep::run();
    same(array($order->get_meta($nt_parked_meta), (int) $order->get_meta($nt_checked_meta) > 0), array('', true), 'NT-5.5 a sweep without an answer does not park the order');
    // 6: the whole life of one decline, with every check run and a sweep every 6 hours.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 1200;
    $nt_webhook($gateway, $order, $nt_tx($order, 'ERROR'));
    $nt_checks = 0;
    while ($nt_scheduled($nt_id) && $nt_checks < 20) {
        $nt_checks++;
        $nt_recheck($nt_id, $nt_tx($order, 'ERROR'));
    }
    same($nt_checks, 4, 'NT-5.6 a decline uses at most four scheduled re-checks');
    $nt_sweeps = 0;
    for ($i = 0; $i < 8; $i++) {
        unset($order->meta[$nt_checked_meta]);
        $nt_sweeps += $nt_sweep($nt_tx($order, 'ERROR'));
        $order->meta[$nt_since_meta] = (int) $order->get_meta($nt_since_meta) - 6 * 3600;
    }
    same(array($nt_sweeps, $nt_scheduled($nt_id)), array(1, false), 'NT-5.6 a decline is swept once, after its link settled');
    // 7: a refunded or paid order is never touched by a non-final negative result.
    foreach (array('refunded', 'processing', 'completed') as $nt_status) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $order->status = $nt_status;
        $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
        same(array($order->get_status(), $order->update_status_calls, $nt_scheduled($nt_id), count($order->notes)), array($nt_status, 0, false, 0), "NT-5.7 a {$nt_status} order is not touched or re-checked");
    }
    // 8: once the decline has been applied, a re-check never moves an order that someone
    // moved on since: cancelled, put on hold, or set back to pending for a new payment.
    foreach (array('cancelled', 'on-hold', 'pending') as $nt_status) {
        foreach (array(false, true) as $nt_flag) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
            $order->status = $nt_status;
            $nt_recheck($nt_id, $nt_tx($order, 'FAILED', $nt_flag));
            same(array($order->get_status(), $order->update_status_calls, $nt_scheduled($nt_id)), array($nt_status, 1, !$nt_flag), "NT-5.8 a re-check leaves an order that is {$nt_status} since the decline alone, flag " . var_export($nt_flag, true));
        }
        $nt_recheck($nt_id, $nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late'));
        same(array($order->get_status(), $order->payment_complete_calls), array('processing', 1), "NT-5.8 a late capture is still applied to an order that is {$nt_status} since the decline");
    }
    // 9: an order that failed before this version has no marker: its finality is unknown,
    // so it is swept, and parked like any other once it has been seen negative long enough.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->status = 'failed';
    $order->created = time() - 7200;
    $order->meta['_simplixpay_upayments_status_track_v1'] = 'track-nt';
    $order->meta['_simplixpay_upayments_status_requested_v1'] = $order->get_meta('UPayments_order_id');
    $order->meta[$nt_result_meta] = 'FAILED';
    same(array($nt_sweep($nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-old')), $order->get_status()), array(1, 'processing'), 'NT-5.9 a capture missed before the update is found by the sweep');

    // 10: a busy hour of declines never keeps a pending order that is due from its re-check.
    $gateway = $u2_reset();
    $nt_txs = array();
    foreach (range(1000, 1011) as $id) {
        $order = $u2_order($id, 'failed');
        $order->meta['_simplixpay_upayments_status_track_v1'] = 'track-' . $id;
        $order->meta['_simplixpay_upayments_status_requested_v1'] = 'merchant-order-' . $id;
        $order->meta[$nt_result_meta] = 'FAILED';
        $nt_txs['track-' . $id] = transaction_for($order, 'FAILED', 'track-' . $id, null);
    }
    $order = $u2_order(1012);
    $u2_unverified($order, 'track-due');
    $order->meta[$nt_checked_meta] = time() - 7 * 3600;
    $nt_txs['track-due'] = transaction_for($order, 'CAPTURED', 'track-due', 'pay-due');
    $u2_provider($nt_txs);
    $nt_lookups = $u2_sweep();
    same(array(count($nt_lookups), in_array('track-due', $nt_lookups, true), $order->get_status()), array(10, true, 'processing'), 'NT-5.10 a pending order that is due is swept before failed orders, inside the batch of 10');

    // 11 (review finding 2): declines never take a slot from a failed order whose callback
    // could not be verified, however old they are, and wait until their link has settled.
    $gateway = $u2_reset();
    $nt_txs = array();
    foreach (range(1040, 1051) as $id) {
        $order = $u2_order($id, 'failed');
        $order->created = time() - 10000;
        $c_trust($order, 'track-' . $id, 'merchant-order-' . $id);
        $order->meta[$nt_result_meta] = 'FAILED';
        $order->meta[$nt_since_meta] = time() - 7200;
        $nt_txs['track-' . $id] = transaction_for($order, 'FAILED', 'track-' . $id, null);
    }
    $order = $u2_order(1052, 'failed');
    $order->created = time() - 3600;
    $u2_unverified($order, 'track-unverified');
    $nt_txs['track-unverified'] = transaction_for($order, 'CAPTURED', 'track-unverified', 'pay-unverified');
    $u2_provider($nt_txs);
    $nt_lookups = $u2_sweep();
    same(array(count($nt_lookups), reset($nt_lookups), $order->get_status(), $order->get_transaction_id()), array(10, 'track-unverified', 'processing', 'pay-unverified'), 'NT-5.11 a failed order with an unverified capture is swept before 12 older declines');
    foreach (array(2640 => 0, 2701 => 1) as $nt_age => $nt_calls) {
        $gateway = $u2_reset();
        $order = $u2_order(1053, 'failed');
        $order->created = time() - 10000;
        $c_trust($order, 'track-1053', 'merchant-order-1053');
        $order->meta[$nt_result_meta] = 'FAILED';
        $order->meta[$nt_since_meta] = time() - $nt_age;
        $u2_provider(array('track-1053' => transaction_for($order, 'FAILED', 'track-1053', null)));
        same(array(count($u2_sweep()), $order->get_meta($nt_checked_meta) !== ''), array($nt_calls, $nt_calls === 1), "NT-5.11 a decline first seen {$nt_age} seconds ago is swept only once its link has settled");
    }

    // 12 (review finding 8): an order set back to pending after a decline leaves the sweep
    // once the decline is final. A capture that is not recorded yet stays in it.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
    $order->status = 'pending';
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED', true));
    $nt_calls = 0;
    for ($i = 0; $i < 8; $i++) {
        unset($order->meta[$nt_checked_meta]);
        $nt_calls += $nt_sweep($nt_tx($order, 'FAILED', true));
    }
    same(array($order->get_status(), $nt_calls, $order->get_meta($nt_parked_meta)), array('pending', 0, 'track-nt'), 'NT-5.12 a pending order with a final decline is not swept');
    foreach (array('pending', 'failed') as $nt_status) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $order->status = $nt_status;
        $c_trust($order, 'track-nt', 'merchant-order-' . $nt_id);
        $order->meta[$nt_result_meta] = 'CAPTURED';
        $order->meta[$nt_final_meta] = 'track-nt';
        same(array($nt_sweep($nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late')), $order->get_status()), array(1, 'processing'), "NT-5.12 a capture that is not recorded yet on a {$nt_status} order stays in the sweep");
    }

    // A capture found after a final decline, but not recorded, goes back into the sweep.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_failing = new class($nt_id, 'merchant-order-' . $nt_id) extends FakeOrder {
        public function payment_complete($transaction_id = '') { throw new \RuntimeException('simulated completion failure'); }
    };
    $nt_state()['orders'][$nt_id] = $nt_failing;
    $nt_webhook($gateway, $nt_failing, $nt_tx($nt_failing, 'FAILED', true));
    $nt_parked = $nt_failing->get_meta($nt_parked_meta);
    $nt_webhook($gateway, $nt_failing, $nt_tx($nt_failing, 'CAPTURED', true, 'track-nt', 'pay-late'));
    same(array($nt_parked, $nt_failing->get_meta($nt_parked_meta), $nt_failing->get_status()), array('track-nt', '', 'failed'), 'NT-5.12 a capture that WooCommerce could not record after a final decline is swept again');

    // 13 (review finding 11): the finality marker counts only for the track it names. After a
    // downgrade and a new upgrade it can describe an older attempt.
    foreach (array(1, '1', 'track-older') as $nt_marker) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $order->status = 'failed';
        $c_trust($order, 'track-nt', 'merchant-order-' . $nt_id);
        $order->meta[$nt_result_meta] = 'FAILED';
        $order->meta[$nt_final_meta] = $nt_marker;
        same(array($nt_sweep($nt_tx($order, 'PENDING', false)), $order->get_meta($nt_result_meta), $order->get_meta($nt_final_meta)), array(1, 'PENDING', ''), 'NT-5.13 a marker that does not name the current track is not final: ' . var_export($nt_marker, true));
    }

    // 14 (review finding 17): a sweep that leaves the order to its scheduled re-check does
    // not use up the order's six-hour slot.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $u2_unverified($order, 'track-nt');
    \Simplixi\SUPCheckout\Payment\wp_schedule_single_event(time() + 60, 'simplixpay_upayments_reconcile_order', array($nt_id));
    same(array($nt_sweep($nt_tx($order, 'PENDING')), $order->get_meta($nt_checked_meta)), array(0, ''), 'NT-5.14 a sweep that finds a scheduled re-check records no sweep time');
    \Simplixi\SUPCheckout\Payment\clear_scheduled_for_order($nt_id);
    same($nt_sweep($nt_tx($order, 'CAPTURED', true, 'track-nt', 'pay-late')), 1, 'NT-5.14 the next sweep checks the order when that re-check was lost');

    // NT-6 (C3): a cancellation that is not final fails the order instead of cancelling it,
    // so it stays payable and inside the sweep. The customer still lands on checkout with
    // the cancellation notice.
    foreach (array('CANCELED', 'CANCELLED') as $nt_result) {
        foreach (array('absent' => 'failed', 'true' => 'cancelled') as $nt_flag => $nt_status) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $out = $nt_webhook($gateway, $order, $nt_tx($order, $nt_result, $nt_flag === 'true' ? true : 'absent'));
            same(array($order->get_status(), $order->get_meta('UPayments_Result'), $order->get_meta('UPayments_WHS'), $nt_scheduled($nt_id)),
                array($nt_status, $nt_result, 'cancelled', $nt_flag !== 'true'), "NT-6 {$nt_result} with the flag {$nt_flag} leaves the order {$nt_status}");
            $r = PaymentLifecycle::browser_redirect(false, $out, $gw_with_return, $order);
            same(array($r['url'], $r['notice']['type'], $r['notice']['message']),
                array('https://shop.test/checkout/', 'notice', 'Your payment was cancelled. You can try again when you are ready.'), "NT-6 {$nt_result} with the flag {$nt_flag} returns the customer to checkout with the cancellation notice");
        }
    }
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED'));
    ok(strpos($order->notes[0], 'cancelled') !== false && strpos($order->notes[0], 'not final') !== false, 'NT-6 the order note says the payment was cancelled and that this is not final');
    $nt_recheck($nt_id, $nt_tx($order, 'CANCELED', true));
    same(array($order->get_status(), $nt_scheduled($nt_id), $order->get_meta($nt_final_meta)), array('cancelled', false, 'track-nt'), 'NT-6 a cancellation that becomes final cancels the order and ends the re-checks');

    // An order that was already cancelled (by the merchant, or by WooCommerce's unpaid-order
    // timeout) is not turned into a failed one by the customer's cancellation.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->status = 'cancelled';
    $out = $nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED', false));
    same(array($out['state'], $order->get_status(), $order->update_status_calls, $nt_scheduled($nt_id)), array('cancelled', 'cancelled', 0, true), 'NT-6 a cancellation that is not final leaves an already cancelled order cancelled');

    // Review finding 9: declined, then cancelled in WooCommerce: a repeated cancel callback
    // still shows the customer the cancelled notice, and changes nothing.
    foreach (array(false, true) as $nt_flag) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED'));
        $order->status = 'cancelled';
        $out = $nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED', $nt_flag));
        same(array($out, $order->get_status(), $order->update_status_calls), array(array('state' => 'cancelled', 'reason' => 'provider_cancelled'), 'cancelled', 1), 'NT-6 a repeated cancel callback on a cancelled order reports the shown state, final ' . var_export($nt_flag, true));
    }
    // On an order that shows another state it still reports no change.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED'));
    $order->status = 'on-hold';
    same($nt_webhook($gateway, $order, $nt_tx($order, 'CANCELED'))['state'], 'unchanged', 'NT-6 a repeated cancel callback on an on-hold order reports no change');

    // NT-7: the sweep's order selection holds on both WooCommerce order storages.
    foreach (array(false, true) as $nt_hpos) {
        $gateway = $u2_reset();
        $nt_state()['hpos'] = $nt_hpos;
        $nt_txs = array();
        foreach (range(1020, 1031) as $id) {
            $order = $u2_order($id);
            $u2_unverified($order, 'track-' . $id);
            $order->meta[$nt_parked_meta] = 'track-' . $id;
            $nt_txs['track-' . $id] = transaction_for($order, 'PENDING', 'track-' . $id, null);
        }
        $order = $u2_order(1032);
        $u2_unverified($order, 'track-1032');
        $nt_txs['track-1032'] = transaction_for($order, 'CAPTURED', 'track-1032', 'pay-1032');
        $u2_provider($nt_txs);
        $nt_storage = $nt_hpos ? 'HPOS' : 'the legacy post storage';
        same($u2_sweep(), array('track-1032'), "NT-7 on {$nt_storage} parked orders are left out and do not hold the batch");
        same(isset($nt_state()['cpt_meta_query_args']) ? $nt_state()['cpt_meta_query_args'] : 0, 0, "NT-7 on {$nt_storage} no unsupported meta_query argument is sent");
        same(\Simplixi\SUPCheckout\Payment\apply_test_filter('woocommerce_order_data_store_cpt_get_orders_query', array('meta_query' => array(array('key' => 'x'))), array('status' => 'pending')), array('meta_query' => array(array('key' => 'x'))), "NT-7 on {$nt_storage} another plugin's order query is left alone");
    }

    // NT-8 (C6): a final refund on an unpaid order is noted once and changes no status,
    // also when it follows a decline.
    foreach (array('pending', 'failed') as $nt_status) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        if ($nt_status === 'failed') { $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED', false)); }
        $nt_notes = count($order->notes);
        $nt_webhook($gateway, $order, $nt_tx($order, 'REFUND', true));
        $nt_recheck($nt_id, $nt_tx($order, 'REFUND', true));
        $nt_recheck($nt_id, $nt_tx($order, 'Partially Refunded', true));
        same(array($order->get_status(), count($order->notes) - $nt_notes, $order->payment_complete_calls, $nt_scheduled($nt_id), $order->get_meta($nt_attempt_meta), $order->get_meta($nt_parked_meta)),
            array($nt_status, 1, 0, false, '', 'track-nt'), "NT-8 a final refund on a {$nt_status} order adds one note and nothing else");
        ok(strpos((string) end($order->notes), 'refunded') !== false && strpos((string) end($order->notes), 'track-nt') !== false, "NT-8 the note on a {$nt_status} order names the refund and the track");
        $nt_recheck($nt_id, $nt_tx($order, 'PENDING', false));
        same(array($order->get_meta($nt_result_meta), $nt_scheduled($nt_id)), array('Partially Refunded', false), "NT-8 a stale answer does not restart the checks of a refunded {$nt_status} order");
    }

    // NT-9 (C6): the exhaustion note asks for a manual review only once nothing checks the
    // order any more.
    foreach (array(600 => false, 3 * 86400 => true) as $nt_age => $nt_manual) {
        foreach (array('PENDING', null) as $nt_result) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $order->created = time() - $nt_age;
            $nt_webhook($gateway, $order, $nt_tx($order, $nt_result));
            for ($i = 0; $i < 5; $i++) { $nt_recheck($nt_id, $nt_tx($order, $nt_result)); }
            same(array(count($order->notes), strpos((string) end($order->notes), 'Manual review is required') !== false, strpos((string) end($order->notes), '48 hours') !== false),
                array(1, $nt_manual, !$nt_manual), "NT-9 the exhaustion note for " . var_export($nt_result, true) . " on an order {$nt_age} seconds old");
        }
    }
    // A capture that could not be recorded already has its own note.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 600;
    $c_trust($order, 'track-nt', 'merchant-order-' . $nt_id);
    $order->meta[$nt_result_meta] = 'CAPTURED';
    $order->meta['_supcheckout_provider_terminal_v1'] = 'track-nt';
    $order->meta[$nt_attempt_meta] = 4;
    $nt_recheck($nt_id, $nt_tx($order, 'PENDING', false));
    same(array($order->get_meta('_simplixpay_upayments_reconcile_exhausted_v1'), $order->notes), array(1, array()), 'NT-9 an unrecorded capture gets no second note while the sweep still checks the order');

    // Review finding 3: WooCommerce can cancel an unpaid order long before 48 hours, and a
    // cancelled order is not swept, so the note must not promise more than that.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 600;
    for ($i = 0; $i < 6; $i++) { $nt_recheck($nt_id, $nt_tx($order, 'PENDING')); if ($i === 0) { $nt_webhook($gateway, $order, $nt_tx($order, 'PENDING')); } }
    $nt_note = (string) end($order->notes);
    ok(strpos($nt_note, 'only while the order is still pending or failed') !== false && strpos($nt_note, 'review it in the UPayments merchant dashboard') !== false, 'NT-9 the still-checked note states its limit and asks for a review: ' . $nt_note);
    // Review finding 15: an ordinary decline never asks for a manual review, however old the
    // order is (a pay link can be used days later). Its failure note is enough.
    list($gateway, $order) = reset_fixture(++$nt_id);
    $order->created = time() - 3 * 86400;
    $nt_webhook($gateway, $order, $nt_tx($order, 'FAILED'));
    for ($i = 0; $i < 5; $i++) { $nt_recheck($nt_id, $nt_tx($order, 'FAILED')); }
    same(array(count($order->notes), $nt_scheduled($nt_id), strpos($order->notes[0], 'not final') !== false), array(1, false, true), 'NT-9 a decline on an order older than 48 hours gets its failure note only');
    // Review finding 13: a final result that SUPCheckout does not apply is named as such.
    foreach (array(600, 3 * 86400) as $nt_age) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $order->created = time() - $nt_age;
        $nt_webhook($gateway, $order, $nt_tx($order, 'Partially Captured', true, 'track-nt', 'pay-part'));
        for ($i = 0; $i < 5; $i++) { $nt_recheck($nt_id, $nt_tx($order, 'Partially Captured', true, 'track-nt', 'pay-part')); }
        $nt_note = (string) end($order->notes);
        same(array(count($order->notes), strpos($nt_note, 'final result') !== false, strpos($nt_note, 'Partially Captured') !== false, strpos($nt_note, 'has not confirmed') !== false, $order->get_status(), $nt_sweep($nt_tx($order, 'Partially Captured', true, 'track-nt', 'pay-part'))),
            array(1, true, true, false, 'pending', 0), "NT-9 a final Partially Captured on an order {$nt_age} seconds old gets an accurate note and leaves the sweep");
    }

    // NT-10 (C7): CAPTURED pays whatever the flag says. UPayments documents a captured
    // payment as terminal; refusing an explicit false would leave real money on an unpaid
    // order.
    foreach (array('absent', false, true, null, 'false', 0) as $nt_flag) {
        list($gateway, $order) = reset_fixture(++$nt_id);
        $nt_webhook($gateway, $order, $nt_tx($order, 'CAPTURED', $nt_flag, 'track-nt', 'pay-nt'));
        same(array($order->get_status(), $order->payment_complete_calls, $order->get_meta($nt_final_meta), $nt_scheduled($nt_id)), array('processing', 1, 'track-nt', false), 'NT-10 CAPTURED pays with the flag ' . var_export($nt_flag, true));
    }
    // The undocumented spellings are negative, and only the flag makes them final. Values
    // that merely look true are not the flag.
    foreach (array('FAILURE', 'CANCELLED') as $nt_result) {
        foreach (array('absent', false, null, 'true', 1) as $nt_flag) {
            list($gateway, $order) = reset_fixture(++$nt_id);
            $nt_webhook($gateway, $order, $nt_tx($order, $nt_result, $nt_flag));
            same(array($order->get_status(), $order->get_meta($nt_final_meta), $nt_scheduled($nt_id)), array('failed', '', true), "NT-10 {$nt_result} is not final with the flag " . var_export($nt_flag, true));
        }
    }

    \Simplixi\SUPCheckout\Payment\reset_state();

    // Static architecture/safety guards.
    $root = dirname(__DIR__, 2);
    $identity_source = @file_get_contents($root . '/src/Release/Identity.php');
    $lifecycle_source = file_get_contents($root . '/src/Payment/PaymentLifecycle.php');
    $verifier_source = file_get_contents($root . '/src/Payment/StatusVerifier.php');
    $rate_source = file_get_contents($root . '/src/Payment/StatusRateGate.php');
    $lock_source = file_get_contents($root . '/src/Payment/OrderLock.php');
    // The gateway source is the main file plus the gateway class it registers
    // (src/Gateway/Gateway.php since Sub-project 0a Task 3).
    $gateway_main = @file_get_contents($root . '/supcheckout.php');
    $gateway_class = @file_get_contents($root . '/src/Gateway/Gateway.php');
    $gateway_source = is_string($gateway_main) && is_string($gateway_class) ? $gateway_main . "\n" . $gateway_class : false;

    // H1: the Charge path records the superseded provider identity before rotating it.
    $orchestrator_source = file_get_contents($root . '/src/Payment/CheckoutOrchestrator.php');
    // Finality is read in one place, from the authenticated lookup, never from a callback body.
    ok(strpos($lifecycle_source, 'isTerminalStatus') === false && substr_count($verifier_source, "['isTerminalStatus']") > 0, 'only StatusVerifier reads the finality flag');
    ok(strpos($lifecycle_source, "PRIOR_REQUESTED_META = '_simplixpay_upayments_prior_requested_v1'") !== false, 'H1 lifecycle reads the prior-attempt history key');
    $prior_write = strpos($orchestrator_source, "'_simplixpay_upayments_prior_requested_v1'");
    // 0b Task 2: the rotation deletes through Keys (the legacy name until cutover).
    $rotation = strpos($orchestrator_source, 'Keys::delete_order_meta($order, "UPayments_order_id");');
    ok($prior_write !== false && $rotation !== false && $prior_write < $rotation, 'H1 orchestrator records prior identity before rotation');
    ok(strpos($orchestrator_source, 'MAX_PRIOR_PROVIDER_ATTEMPTS = 5') !== false, 'H1 prior-attempt history is bounded');

    // In local isolated execution the repository-only files may be absent; CI has them.
    if (is_string($identity_source)) { ok(strpos($identity_source, 'PaymentLifecycle.php') !== false, 'release foothold loads payment lifecycle'); }
    ok(strpos($lifecycle_source, "add_action(self::CALLBACK_HOOK, array(__CLASS__, 'handle_callback'), 5)") !== false, 'new callback runs before inherited priority 10');
    ok(strpos($lifecycle_source, '$_REQUEST') === false, 'new lifecycle never uses $_REQUEST');
    ok(strpos($lifecycle_source, 'payment_complete($payment_id)') !== false, 'captured path uses Woo payment_complete');
    ok(strpos($lifecycle_source, "execute_upayments_request('charge'") === false && strpos($lifecycle_source, "getAPIUrl('charge") === false, 'reconciliation never dispatches Charge');
    ok(strpos($lifecycle_source, 'UNVERIFIED_TRACK_META') !== false, 'separate unverified callback cursor exists');
    ok(strpos($lifecycle_source, 'TRUSTED_REQUESTED_META') !== false && strpos($lifecycle_source, 'UNVERIFIED_REQUESTED_META') !== false, 'cursor state is scoped to provider Charge attempt identity');
    ok(preg_match("/'redirection'\\s*=>\\s*0/", $verifier_source) === 1, 'status lookup disables redirects');
    ok(preg_match("/'sslverify'\\s*=>\\s*true/", $verifier_source) === 1, 'status lookup enforces TLS');
    ok(preg_match("/'timeout'\\s*=>\\s*15/", $verifier_source) === 1, 'status lookup has finite timeout');
    ok(preg_match("/'limit_response_size'\\s*=>\\s*1048576/", $verifier_source) === 1, 'status lookup bounds provider responses to 1 MiB');
    ok(strpos($verifier_source, 'strlen($body) >= 1048576') !== false, 'status lookup rejects a body that reaches the read cap');
    ok(strpos($verifier_source, "result_not_string_or_null") !== false, 'NULL result contract is explicit');
    ok(strpos($rate_source, 'LIMIT_PER_MINUTE = 30') !== false, 'status query ceiling is 30/min');
    ok(strpos($lock_source, 'replace_if_current') !== false && strpos($lock_source, 'delete_if_current') !== false, 'order lock uses conditional stale recovery/release');
    ok(strpos($lock_source, 'delete_option($name)') === false, 'order lock never blindly deletes contested lock');
    if (is_string($gateway_source)) {
        ok(strpos($gateway_source, 'woocommerce_api_') !== false, 'historical wc_upayments route remains');
        ok(strpos($gateway_source, 'function process_refund') === false, 'automatic gateway refund remains unsupported');
        ok(strpos($gateway_source, "'refunds'") === false && strpos($gateway_source, '"refunds"') === false, 'gateway does not advertise refunds');
    }

    echo "\n--- Provider Payment Lifecycle Report ---\n";
    echo "PASS: $pass\n";
    echo "FAIL: $fail\n";
    echo 'HARNESS-COMPLETE: ' . basename(__FILE__) . "\n";
    exit($fail === 0 ? 0 : 1);
}
