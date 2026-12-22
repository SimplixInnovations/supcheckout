<?php
/**
 * Real-Woo R5 callback lifecycle certification (no live provider).
 *
 * Exact postcondition assertions — no OR shortcuts. Termination and
 * REQUEST-only adapter shape remain owned by the T3 child-process harness.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Payment\PaymentLifecycle;

if (!class_exists('Simplixi\SUPCheckout\Gateway\Gateway')) {
    require_once dirname(__DIR__, 2) . '/supcheckout.php';
    \Simplixi\SUPCheckout\Bootstrap\Requirements::check_woocommerce();
}

function supcheckout_r5_make_order($user_id, $suffix = '1') {
    $order = wc_create_order(array('customer_id' => $user_id));
    $order->set_payment_method('upayments');
    $order->set_billing_email('r5-' . $suffix . '@example.invalid');
    $order->set_currency('KWD');
    $order->calculate_totals();
    $order->update_meta_data('UPayments_order_id', 'merchant-r5-' . $suffix);
    $order->update_status('pending');
    $order->save();
    $fresh = wc_get_order($order->get_id());
    return $fresh instanceof WC_Order ? $fresh : $order;
}

// $final: the JSON isTerminalStatus of the transaction; null leaves the field out.
function supcheckout_r5_process($order, $result, $final = null) {
    $GLOBALS['supcheckout_r5_result'] = $result;
    $GLOBALS['supcheckout_r5_final'] = $final;
    $GLOBALS['supcheckout_r5_requested'] = (string) $order->get_meta('UPayments_order_id');
    $GLOBALS['supcheckout_r5_order_id'] = (int) $order->get_id();
    $GLOBALS['supcheckout_r5_amount'] = wc_format_decimal($order->get_total(), 3);
    $GLOBALS['supcheckout_r5_currency'] = (string) $order->get_currency();

    add_filter('pre_http_request', function ($preempt, $args, $url) {
        // UPayments request signing: record the status GET's signature headers.
        $GLOBALS['supcheckout_r5_signed'][] = array(
            'timestamp' => isset($args['headers']['X-Timestamp']) ? (string) $args['headers']['X-Timestamp'] : '',
            'signature' => isset($args['headers']['X-Signature']) ? (string) $args['headers']['X-Signature'] : '',
            'path' => (string) preg_replace('#^https://[^/]+/api/v1/#', '', (string) $url),
        );
        $tx = array(
            'result' => $GLOBALS['supcheckout_r5_result'],
            'track_id' => 'track-r5',
            'merchant_requested_order_id' => $GLOBALS['supcheckout_r5_requested'],
            'total_price' => $GLOBALS['supcheckout_r5_amount'],
            'currency_type' => $GLOBALS['supcheckout_r5_currency'],
            'payment_id' => 'pay-r5-1',
            'payment_type' => 'cc',
            'reference' => (string) $GLOBALS['supcheckout_r5_order_id'],
        );
        if ($GLOBALS['supcheckout_r5_final'] !== null) {
            $tx['isTerminalStatus'] = $GLOBALS['supcheckout_r5_final'];
        }
        return array(
            'headers' => array(),
            'body' => json_encode(array('status' => true, 'data' => array('transaction' => $tx))),
            'response' => array('code' => 201, 'message' => 'OK'),
            'cookies' => array(),
            'filename' => null,
        );
    }, 10, 3);

    $gateway = null;
    if (function_exists('WC') && WC() && method_exists(WC(), 'payment_gateways')) {
        $registry = WC()->payment_gateways();
        if (is_object($registry) && method_exists($registry, 'payment_gateways')) {
            $gateways = $registry->payment_gateways();
            if (isset($gateways['upayments'])) {
                $gateway = $gateways['upayments'];
            }
        }
    }
    if (!$gateway instanceof \Simplixi\SUPCheckout\Gateway\Gateway) {
        $gateway = new \Simplixi\SUPCheckout\Gateway\Gateway();
    }
    // Every status GET is signed; a synthetic certification Secret Key (HMAC).
    $gateway->hmacSecret = 'r5-certification-hmac-secret';

    $m = new ReflectionMethod(PaymentLifecycle::class, 'process_order_status');
    return $m->invoke(null, $gateway, $order, 'track-r5', 'webhook');
}

$user_id = wp_insert_user(array(
    'user_login' => 'r5c-' . wp_generate_password(8, false, false),
    'user_pass'  => wp_generate_password(16, true, true),
    'user_email' => 'r5c-' . wp_generate_password(6, false, false) . '@example.invalid',
));
supcheckout_cert_assert(!is_wp_error($user_id), 'R5 user created');
$user_id = (int) $user_id;

$payment_complete_count = 0;
$captured_order_id = 0;
add_action('woocommerce_payment_complete', function ($oid) use (&$payment_complete_count, &$captured_order_id) {
    if ((int) $oid === (int) $captured_order_id) {
        $payment_complete_count++;
    }
}, 10, 1);

// --- CAPTURED exact postconditions ---
$order = supcheckout_r5_make_order($user_id, 'cap');
$order_id = (int) $order->get_id();
$captured_order_id = $order_id;
$outcome = supcheckout_r5_process($order, 'CAPTURED');
supcheckout_cert_note('captured outcome=' . json_encode($outcome));
supcheckout_cert_assert(is_array($outcome) && ($outcome['state'] ?? '') === 'captured', 'CAPTURED outcome.state=captured');
supcheckout_cert_assert(is_array($outcome) && ($outcome['reason'] ?? '') === 'captured', 'CAPTURED outcome.reason=captured');
$signed = isset($GLOBALS['supcheckout_r5_signed'][0]) ? $GLOBALS['supcheckout_r5_signed'][0] : array('timestamp' => '', 'signature' => '', 'path' => '');
supcheckout_cert_assert(
    $signed['timestamp'] !== '' && hash_equals(
        base64_encode(hash_hmac('sha256', $signed['timestamp'] . 'GET' . $signed['path'], 'r5-certification-hmac-secret', true)),
        $signed['signature']
    ),
    'the status GET is HMAC signed over GET, its path and an empty body'
);

$fresh = wc_get_order($order_id);
supcheckout_cert_assert($fresh instanceof WC_Order, 'CAPTURED order reloads');
if ($fresh instanceof WC_Order) {
    supcheckout_cert_assert($fresh->is_paid() || $fresh->has_status(array('processing', 'completed')), 'CAPTURED order is paid');
    supcheckout_cert_assert((string) $fresh->get_transaction_id() === 'pay-r5-1', 'transaction ID = pay-r5-1');
    supcheckout_cert_assert((string) $fresh->get_meta('UPayments_Result') === 'CAPTURED', 'UPayments_Result=CAPTURED');
    supcheckout_cert_assert((string) $fresh->get_meta('UPayments_PaymentID') === 'pay-r5-1', 'UPayments_PaymentID=pay-r5-1');
    supcheckout_cert_assert((string) $fresh->get_meta('UPayments_TrackID') === 'track-r5', 'UPayments_TrackID=track-r5');
    supcheckout_cert_assert((string) $fresh->get_meta('UPayments_Ref') === (string) $order_id, 'UPayments_Ref matches order reference');
    supcheckout_cert_assert((string) $fresh->get_meta('_upay_verified_capture') === '1', '_upay_verified_capture=1');
    supcheckout_cert_assert((string) $fresh->get_meta('UPayments_webhook_triggered') === '1', 'UPayments_webhook_triggered=1');
}
supcheckout_cert_assert($payment_complete_count === 1, 'payment_complete effect count = 1 after first CAPTURED');

// Duplicate CAPTURED
$before_status = $fresh->get_status();
$before_txn = (string) $fresh->get_transaction_id();
supcheckout_r5_process($fresh, 'CAPTURED');
$again = wc_get_order($order_id);
if ($again instanceof WC_Order) {
    supcheckout_cert_assert((string) $again->get_transaction_id() === $before_txn, 'duplicate CAPTURED keeps transaction identity');
    supcheckout_cert_assert($again->get_status() === $before_status, 'duplicate CAPTURED keeps paid status');
    supcheckout_cert_assert((string) $again->get_meta('_upay_verified_capture') === '1', 'duplicate CAPTURED keeps verified capture');
}
supcheckout_cert_assert($payment_complete_count === 1, 'payment_complete effect count remains 1 after duplicate CAPTURED');

// Post-capture FAILED / CANCELED protection
$outcome = supcheckout_r5_process(wc_get_order($order_id), 'FAILED');
$still = wc_get_order($order_id);
if ($still instanceof WC_Order) {
    supcheckout_cert_assert($still->is_paid() || $still->has_status(array('processing', 'completed')), 'post-capture FAILED remains paid');
    supcheckout_cert_assert((string) $still->get_transaction_id() === $before_txn, 'post-capture FAILED keeps transaction ID');
    supcheckout_cert_assert((string) $still->get_meta('_upay_verified_capture') === '1', 'post-capture FAILED remains verified');
    supcheckout_cert_assert(!$still->has_status('failed') && !$still->has_status('cancelled'), 'post-capture FAILED does not demote');
}
$outcome = supcheckout_r5_process(wc_get_order($order_id), 'CANCELED');
$still = wc_get_order($order_id);
if ($still instanceof WC_Order) {
    supcheckout_cert_assert($still->is_paid() || $still->has_status(array('processing', 'completed')), 'post-capture CANCELED remains paid');
    supcheckout_cert_assert((string) $still->get_meta('_upay_verified_capture') === '1', 'post-capture CANCELED remains verified');
}

// --- FAILED on unpaid ---
$failed = supcheckout_r5_make_order($user_id, 'fail');
$outcome = supcheckout_r5_process($failed, 'FAILED');
supcheckout_cert_note('failed outcome=' . json_encode($outcome));
supcheckout_cert_assert(is_array($outcome) && ($outcome['state'] ?? '') === 'failed', 'FAILED outcome.state=failed');
supcheckout_cert_assert(is_array($outcome) && ($outcome['reason'] ?? '') === 'provider_failed', 'FAILED outcome.reason=provider_failed');
$fresh_failed = wc_get_order($failed->get_id());
if ($fresh_failed instanceof WC_Order) {
    supcheckout_cert_assert($fresh_failed->has_status('failed'), 'FAILED persists Woo status failed');
    supcheckout_cert_assert(!$fresh_failed->is_paid(), 'FAILED is not paid');
    supcheckout_cert_assert((string) $fresh_failed->get_meta('_upay_verified_capture') !== '1', 'FAILED has no verified capture');
}

// --- CANCELED on unpaid, final ---
$cancelled = supcheckout_r5_make_order($user_id, 'can');
$outcome = supcheckout_r5_process($cancelled, 'CANCELED', true);
supcheckout_cert_note('canceled outcome=' . json_encode($outcome));
supcheckout_cert_assert(is_array($outcome) && ($outcome['state'] ?? '') === 'cancelled', 'CANCELED outcome.state=cancelled');
supcheckout_cert_assert(is_array($outcome) && ($outcome['reason'] ?? '') === 'provider_cancelled', 'CANCELED outcome.reason=provider_cancelled');
$fresh_can = wc_get_order($cancelled->get_id());
if ($fresh_can instanceof WC_Order) {
    supcheckout_cert_assert($fresh_can->has_status('cancelled'), 'a final CANCELED persists Woo status cancelled');
    supcheckout_cert_assert(!$fresh_can->is_paid(), 'CANCELED is not paid');
    supcheckout_cert_assert((string) $fresh_can->get_meta('_upay_verified_capture') !== '1', 'CANCELED has no verified capture');
}

// --- Negative results UPayments has not flagged as final: failed, re-checked, still payable ---
// The sweep's own query, on whichever order storage this cell runs.
function supcheckout_r5_sweep_query($group, $checked_before = null) {
    $query = new ReflectionMethod(\Simplixi\SUPCheckout\Payment\ReconciliationSweep::class, 'query');
    if (PHP_VERSION_ID < 80100) {
        $query->setAccessible(true);
    }
    return $query->invoke(null, array(PaymentLifecycle::SWEEP_GROUPS[$group]), '>' . (time() - DAY_IN_SECONDS), PaymentLifecycle::sweep_candidate_meta_query($group, $checked_before), 100);
}
function supcheckout_r5_sweep_selects($order_id) {
    return in_array((int) $order_id, supcheckout_r5_sweep_query('failed_declined'), true);
}
$force_stock = static function () { return 'yes'; };
add_filter('pre_option_woocommerce_manage_stock', $force_stock);
$stocked = new WC_Product_Simple();
$stocked->set_name('R5 stocked product');
$stocked->set_regular_price('5');
$stocked->set_manage_stock(true);
$stocked->set_stock_quantity(10);
$stocked->save();
$expected_stock = 10;
$late_orders = array();
foreach (array('CANCELED' => 'cancelled', 'FAILED' => 'failed') as $r5_result => $r5_state) {
    $late = supcheckout_r5_make_order($user_id, 'late-' . $r5_state);
    $late->add_product(wc_get_product($stocked->get_id()), 1);
    $late->calculate_totals();
    $late->save();
    $late_orders[] = $late;
    $late_id = (int) $late->get_id();

    $outcome = supcheckout_r5_process(wc_get_order($late_id), $r5_result, false);
    $fresh_late = wc_get_order($late_id);
    supcheckout_cert_assert(($outcome['state'] ?? '') === $r5_state, "a non-final {$r5_result} still reports {$r5_state} to the customer");
    supcheckout_cert_assert($fresh_late->has_status('failed') && $fresh_late->needs_payment(), "a non-final {$r5_result} leaves the Woo order failed and payable");
    supcheckout_cert_assert(PaymentLifecycle::has_scheduled_reconciliation($late_id), "a non-final {$r5_result} schedules a re-check");
    supcheckout_cert_assert(!supcheckout_r5_sweep_selects($late_id), "the hourly sweep query leaves the non-final {$r5_result} order to its re-checks until its link has settled");
    $fresh_late->update_meta_data('_supcheckout_provider_negative_since_v1', time() - 3600);
    $fresh_late->save();
    supcheckout_cert_assert(supcheckout_r5_sweep_selects($late_id), "the hourly sweep query then selects the non-final {$r5_result} order");
    supcheckout_cert_assert((int) wc_get_product($stocked->get_id())->get_stock_quantity() === $expected_stock, "a non-final {$r5_result} does not change stock");

    $outcome = supcheckout_r5_process($fresh_late, 'CAPTURED', true);
    $expected_stock--;
    $paid_late = wc_get_order($late_id);
    supcheckout_cert_assert(($outcome['state'] ?? '') === 'captured' && $paid_late->is_paid(), "a late CAPTURED after a non-final {$r5_result} pays the order");
    supcheckout_cert_assert((int) wc_get_product($stocked->get_id())->get_stock_quantity() === $expected_stock, "a late CAPTURED after a non-final {$r5_result} reduces stock once");
    supcheckout_cert_assert(!PaymentLifecycle::has_scheduled_reconciliation($late_id), "a late CAPTURED after a non-final {$r5_result} ends the re-checks");
    supcheckout_r5_process($paid_late, 'CAPTURED', true);
    supcheckout_cert_assert((int) wc_get_product($stocked->get_id())->get_stock_quantity() === $expected_stock, "a duplicate CAPTURED after {$r5_result} reduces no more stock");
}
$final_failed = supcheckout_r5_make_order($user_id, 'final');
supcheckout_r5_process($final_failed, 'NOT CAPTURED', true);
$final_failed_id = (int) $final_failed->get_id();
supcheckout_cert_assert(wc_get_order($final_failed_id)->has_status('failed'), 'a final NOT CAPTURED fails the order');
supcheckout_cert_assert(!PaymentLifecycle::has_scheduled_reconciliation($final_failed_id), 'a final NOT CAPTURED schedules no re-check');
supcheckout_cert_assert(!supcheckout_r5_sweep_selects($final_failed_id), 'the hourly sweep query leaves out a final NOT CAPTURED order');
remove_filter('pre_option_woocommerce_manage_stock', $force_stock);

// --- Order meta queries on this cell's storage, with the legacy and with the new names ---
// Each order carries 40 more metas: an extra join on the order ID alone would multiply the
// rows by that number per join and run for minutes.
$r5_query_orders = array();
$r5_query_order = function ($label, $status, array $meta, $method, $customer) use (&$r5_query_orders) {
    $o = wc_create_order(array('customer_id' => $customer));
    $o->set_payment_method($method);
    for ($i = 0; $i < 40; $i++) {
        $o->update_meta_data('_r5_filler_' . $i, 'value-' . $i);
    }
    foreach ($meta as $key => $value) {
        $o->update_meta_data($key, $value);
    }
    $o->set_status($status);
    $o->save();
    $r5_query_orders[$label] = $o;
    return (int) $o->get_id();
};
$other_user_id = wp_insert_user(array(
    'user_login' => 'r5q-' . wp_generate_password(8, false, false),
    'user_pass'  => wp_generate_password(16, true, true),
    'user_email' => 'r5q-' . wp_generate_password(6, false, false) . '@example.invalid',
));
supcheckout_cert_assert(!is_wp_error($other_user_id), 'R5 second user created');
$other_user_id = (int) $other_user_id;
$r5_old = array('track' => '_simplixpay_upayments_status_track_v1', 'unverified' => '_simplixpay_upayments_unverified_track_v1', 'requested' => 'UPayments_order_id', 'token' => '_upay_customer_unique_token', 'subscription' => '_upay_subscription_status');
$r5_new = array('track' => '_supcheckout_status_track_v1', 'unverified' => '_supcheckout_unverified_track_v1', 'requested' => '_supcheckout_provider_order_id', 'token' => \Simplixi\SUPCheckout\Takeover\Keys::meta_names('_upay_customer_unique_token')[0], 'subscription' => \Simplixi\SUPCheckout\Takeover\Keys::meta_names('_upay_subscription_status')[0]);
$r5_cut_over = new ReflectionProperty(\Simplixi\SUPCheckout\Takeover\TakeoverState::class, 'cut_over');
$r5_missing = new ReflectionMethod(\Simplixi\SUPCheckout\Payment\ReconciliationSweep::class, 'query');
$r5_lookups = new ReflectionMethod(\Simplixi\SUPCheckout\Payment\ReconciliationSweep::class, 'lookups_due');
$r5_upkeep = new ReflectionMethod(\Simplixi\SUPCheckout\Payment\ReconciliationSweep::class, 'upkeep_due');
$r5_scan = new ReflectionMethod(\Simplixi\SUPCheckout\Migration\MigrationPreflight::class, 'scanCrossUserOrders');
if (PHP_VERSION_ID < 80100) {
    $r5_cut_over->setAccessible(true);
    $r5_missing->setAccessible(true);
    $r5_lookups->setAccessible(true);
    $r5_upkeep->setAccessible(true);
    $r5_scan->setAccessible(true);
}
$r5_hour = HOUR_IN_SECONDS;
$r5_since = '_supcheckout_provider_negative_since_v1';
$r5_checked = '_supcheckout_sweep_checked_at_v1';
foreach (array('legacy' => $r5_old, 'new' => $r5_new) as $r5_names => $n) {
    $r5_is_new = $r5_names === 'new';
    $method = $r5_is_new ? 'supcheckout' : 'upayments';
    $p = $r5_names . '-';
    $r5_query_order($p . 'pending-trusted', 'pending', array($n['track'] => 't1', $n['requested'] => 'm1'), $method, $user_id);
    // Legacy metas on an order placed before the switch: found under both sets of names.
    $r5_query_order($p . 'pending-unverified', 'pending', array($r5_old['unverified'] => 't2', $r5_old['requested'] => 'm2'), 'upayments', $user_id);
    $r5_query_order($p . 'pending-parked', 'pending', array($n['track'] => 't3', $n['requested'] => 'm3', '_supcheckout_sweep_parked_v1' => 't3'), $method, $user_id);
    $r5_query_order($p . 'pending-again', 'pending', array($n['track'] => 't4', $n['requested'] => 'm4', $r5_checked => time() - 7 * $r5_hour), $method, $user_id);
    $r5_query_order($p . 'pending-recent', 'pending', array($n['track'] => 't5', $n['requested'] => 'm5', $r5_checked => time() - $r5_hour), $method, $user_id);
    $r5_query_order($p . 'failed-unverified', 'failed', array($n['unverified'] => 't6', $n['requested'] => 'm6'), $method, $user_id);
    $r5_query_order($p . 'failed-settled', 'failed', array($n['track'] => 't7', $n['requested'] => 'm7', $r5_since => time() - $r5_hour), $method, $user_id);
    $r5_query_order($p . 'failed-fresh', 'failed', array($n['track'] => 't8', $n['requested'] => 'm8', $r5_since => time() - 60), $method, $user_id);
    $r5_query_order($p . 'failed-unknown', 'failed', array($n['track'] => 't9', $n['requested'] => 'm9'), $method, $user_id);
    $r5_query_order($p . 'quiet', 'pending', array($n['requested'] => 'm10'), $method, $user_id);
    $r5_query_order($p . 'quiet-noted', 'pending', array($n['requested'] => 'm11', '_supcheckout_no_callback_noted_v1' => 1), $method, $user_id);
    $r5_query_order($p . 'token-mine', 'on-hold', array($n['token'] => $p . 'token-a', $n['subscription'] => 'paused'), $method, $user_id);
    $r5_query_order($p . 'token-other', 'on-hold', array($n['token'] => $p . 'token-b', $n['subscription'] => 'paused'), $method, $other_user_id);
    // Lost-callback lookups: any status, the most recently due first, never one that is not due
    // yet. Their upkeep has its own time, longest due first.
    $r5_due = \Simplixi\SUPCheckout\Payment\ChargeLookup::DUE_META;
    $r5_upkeep_at = \Simplixi\SUPCheckout\Payment\ChargeLookup::UPKEEP_META;
    $r5_query_order($p . 'lookup-second', 'cancelled', array($n['requested'] => 'm14', $r5_due => time() - $r5_hour, $r5_upkeep_at => time() - 60), $method, $user_id);
    $r5_query_order($p . 'lookup-first', 'processing', array($n['requested'] => 'm15', $r5_due => time() - 60, $r5_upkeep_at => time() + $r5_hour), $method, $user_id);
    $r5_query_order($p . 'lookup-later', 'cancelled', array($n['requested'] => 'm16', $r5_due => time() + $r5_hour, $r5_upkeep_at => time() - $r5_hour), $method, $user_id);

    // Set for both rounds: a fresh install already uses the new names.
    $r5_cut_over->setValue(null, $r5_is_new);
    $r5_labels = function (array $ids) use (&$r5_query_orders, $p) {
        $labels = array();
        foreach ($r5_query_orders as $label => $o) {
            if (strpos($label, $p) === 0 && in_array((int) $o->get_id(), array_map('intval', $ids), true)) {
                $labels[] = substr($label, strlen($p));
            }
        }
        sort($labels);
        return $labels;
    };
    $r5_before = time() - 6 * $r5_hour;
    $r5_started = microtime(true);
    $r5_found = array(
        'pending, never swept' => $r5_labels(supcheckout_r5_sweep_query('pending')),
        'pending, swept before' => $r5_labels(supcheckout_r5_sweep_query('pending', $r5_before)),
        'failed unverified' => $r5_labels(supcheckout_r5_sweep_query('failed_unverified')),
        'failed unverified, swept before' => $r5_labels(supcheckout_r5_sweep_query('failed_unverified', $r5_before)),
        'failed declined' => $r5_labels(supcheckout_r5_sweep_query('failed_declined')),
        'failed declined, swept before' => $r5_labels(supcheckout_r5_sweep_query('failed_declined', $r5_before)),
        'no callback' => $r5_labels($r5_missing->invoke(null, array('pending'), '>' . (time() - DAY_IN_SECONDS), PaymentLifecycle::missing_callback_meta_query(), 100)),
    );
    $r5_lookup_ids = array_map('intval', $r5_lookups->invoke(null));
    $r5_found['lookups due'] = $r5_labels($r5_lookup_ids);
    $r5_upkeep_ids = array_map('intval', $r5_upkeep->invoke(null));
    $r5_found['lookup upkeep due'] = $r5_labels($r5_upkeep_ids);
    $r5_scan_result = $r5_scan->invoke(null, $user_id, $p . 'token-a');
    $_GET['subscription_filter'] = 'paused';
    $r5_account = wc_get_orders(\Simplixi\SUPCheckout\Subscription\Presentation::filter_account_orders_query(array('customer' => $user_id, 'page' => 1, 'limit' => 1, 'paginate' => true, 'return' => 'ids', 'status' => 'on-hold')));
    unset($_GET['subscription_filter']);
    $r5_elapsed = microtime(true) - $r5_started;
    \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();

    supcheckout_cert_note($r5_names . ' names: order meta queries took ' . round($r5_elapsed, 3) . ' s: ' . wp_json_encode($r5_found));
    $r5_expected = array(
        'pending, never swept' => array('pending-trusted', 'pending-unverified'),
        'pending, swept before' => array('pending-again'),
        'failed unverified' => array('failed-unverified'),
        'failed unverified, swept before' => array(),
        'failed declined' => array('failed-settled', 'failed-unknown'),
        'failed declined, swept before' => array(),
        'no callback' => array('quiet'),
        'lookups due' => array('lookup-first', 'lookup-second'),
        'lookup upkeep due' => array('lookup-later', 'lookup-second'),
    );
    foreach ($r5_expected as $r5_label => $r5_orders) {
        supcheckout_cert_assert($r5_found[$r5_label] === $r5_orders, "{$r5_names} names: the '{$r5_label}' query selects exactly " . wp_json_encode($r5_orders));
    }
    supcheckout_cert_assert(
        array_search((int) $r5_query_orders[$p . 'lookup-first']->get_id(), $r5_lookup_ids, true) < array_search((int) $r5_query_orders[$p . 'lookup-second']->get_id(), $r5_lookup_ids, true),
        "{$r5_names} names: the lost-callback lookups start with the most recently due"
    );
    supcheckout_cert_assert(
        array_search((int) $r5_query_orders[$p . 'lookup-later']->get_id(), $r5_upkeep_ids, true) < array_search((int) $r5_query_orders[$p . 'lookup-second']->get_id(), $r5_upkeep_ids, true),
        "{$r5_names} names: the lookup upkeep starts with the longest due"
    );
    supcheckout_cert_assert($r5_scan_result['reason'] === 'cross_user_orders_clear', "{$r5_names} names: the migration scan sees only orders with the customer's token (" . $r5_scan_result['reason'] . ')');
    // The first round's paused order is still there in the second, under its legacy name.
    $r5_paused = $r5_is_new ? 2 : 1;
    supcheckout_cert_assert((int) $r5_account->total === $r5_paused && count($r5_account->orders) === 1, "{$r5_names} names: the My Account filter lists the customer's paused orders only, page by page");
    supcheckout_cert_assert($r5_elapsed < 15, "{$r5_names} names: the order meta queries finish in time with 40 extra metas per order");
}
foreach ($r5_query_orders as $o) {
    $o->delete(true);
}
wp_delete_user($other_user_id);

// --- PENDING ---
$pending = supcheckout_r5_make_order($user_id, 'pend');
$outcome = supcheckout_r5_process($pending, 'PENDING');
supcheckout_cert_note('pending outcome=' . json_encode($outcome));
supcheckout_cert_assert(is_array($outcome) && ($outcome['state'] ?? '') === 'pending', 'PENDING outcome.state=pending');
supcheckout_cert_assert(is_array($outcome) && ($outcome['reason'] ?? '') === 'pending', 'PENDING outcome.reason=pending');
$fresh_pend = wc_get_order($pending->get_id());
if ($fresh_pend instanceof WC_Order) {
    supcheckout_cert_assert(!$fresh_pend->is_paid(), 'PENDING remains unpaid');
    supcheckout_cert_assert(!$fresh_pend->has_status('failed') && !$fresh_pend->has_status('cancelled'), 'PENDING is not terminal');
    supcheckout_cert_assert((string) $fresh_pend->get_meta('_upay_verified_capture') !== '1', 'PENDING has no verified capture');
}

// --- INDETERMINATE (unknown provider result) ---
$indet = supcheckout_r5_make_order($user_id, 'ind');
$outcome = supcheckout_r5_process($indet, 'FUTURE_UNKNOWN_RESULT');
supcheckout_cert_note('indeterminate outcome=' . json_encode($outcome));
supcheckout_cert_assert(is_array($outcome) && ($outcome['state'] ?? '') === 'pending', 'INDETERMINATE outcome.state=pending');
supcheckout_cert_assert(is_array($outcome) && ($outcome['reason'] ?? '') === 'indeterminate', 'INDETERMINATE outcome.reason=indeterminate');
$fresh_ind = wc_get_order($indet->get_id());
if ($fresh_ind instanceof WC_Order) {
    supcheckout_cert_assert(!$fresh_ind->is_paid(), 'INDETERMINATE remains unpaid');
    supcheckout_cert_assert(!$fresh_ind->has_status('failed') && !$fresh_ind->has_status('cancelled'), 'INDETERMINATE is not terminal');
    supcheckout_cert_assert((string) $fresh_ind->get_meta('_upay_verified_capture') !== '1', 'INDETERMINATE has no verified capture');
}

// --- Refunded protection: no identity/payment mutation ---
$refunded = supcheckout_r5_make_order($user_id, 'ref');
$refunded->update_status('refunded');
$refunded->save();
$ref_before_status = $refunded->get_status();
$ref_before_txn = (string) $refunded->get_transaction_id();
$ref_before_verified = (string) $refunded->get_meta('_upay_verified_capture');
$ref_before_result = (string) $refunded->get_meta('UPayments_Result');
$ref_before_payment = (string) $refunded->get_meta('UPayments_PaymentID');
$outcome = supcheckout_r5_process($refunded, 'CAPTURED');
$fresh_ref = wc_get_order($refunded->get_id());
if ($fresh_ref instanceof WC_Order) {
    supcheckout_cert_assert(
        $fresh_ref->get_status() === $ref_before_status,
        'refunded status unchanged'
    );
    supcheckout_cert_assert(
        (string) $fresh_ref->get_transaction_id() === $ref_before_txn,
        'refunded transaction ID unchanged'
    );
    supcheckout_cert_assert(
        (string) $fresh_ref->get_meta('UPayments_Result') === $ref_before_result,
        'refunded UPayments_Result unchanged'
    );
    supcheckout_cert_assert(
        (string) $fresh_ref->get_meta('UPayments_PaymentID') === $ref_before_payment,
        'refunded UPayments_PaymentID unchanged'
    );
    supcheckout_cert_assert(
        (string) $fresh_ref->get_meta('_upay_verified_capture') === $ref_before_verified,
        'refunded _upay_verified_capture unchanged'
    );
}

wp_set_current_user(0);
foreach (array_merge(array($order, $failed, $cancelled, $final_failed, $pending, $indet, $refunded), $late_orders) as $o) {
    if ($o instanceof WC_Order) {
        $o->delete(true);
    }
}
$stocked->delete(true);
wp_delete_user($user_id);

supcheckout_cert_note('R5 real-Woo callback lifecycle certification complete');
echo "R5 Callback Lifecycle Runtime Certification: PASS\n";
