<?php
/**
 * The server stops while a payment is being saved, on real WooCommerce and the active order
 * storage. From a chosen write on, nothing reaches the database any more, which is what a
 * killed process leaves. Then WP-Cron and the hourly sweep run as they do without any person,
 * and the payment must be recorded, once. No request leaves the store.
 *
 * Another process can also work on the same order, between two writes of this one or while this
 * one waits for UPayments. It has its own memory, and nothing it saved may be lost.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\CheckoutOrchestrator;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

$requested_storage = getenv('SUPCHECKOUT_HPOS_MODE');
$is_hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
if (is_string($requested_storage) && $requested_storage !== '') {
    supcheckout_cert_assert(($requested_storage === 'hpos') === $is_hpos, 'the active order storage is ' . $requested_storage);
}

// Writes that still reach the database; null for all of them. Locks, rate limits, cache versions,
// the date of the last change and the details of a note are not counted: a stop before or after
// one of them leaves the same payment behind. After the stop they are dropped like all others.
$writes_left = null;
// After how many of these writes another process does its work, and the work; null for never.
// The order lock counts here: before it is taken, the other process can record its payment.
$meanwhile = null;
$as_other_process = static function (callable $work) {
    // What this process has read before stays as it was.
    $memory = clone $GLOBALS['wp_object_cache'];
    wp_cache_flush();
    $work();
    $GLOBALS['wp_object_cache'] = $memory;
};
$uncounted = '/commentmeta`|`comment_count`|_transient_|order_lock_v1_|upay_status_v1_|status_gate_v1_|reserved_stock|^\s*INSERT INTO \S+ \( `date_updated_gmt`, `id`, `type` \)/';
add_filter('query', static function ($query) use (&$writes_left, &$meanwhile, $uncounted, $as_other_process) {
    if (($writes_left === null && $meanwhile === null) || !preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query)) {
        return $query;
    }
    if ($writes_left === 0) {
        return 'SELECT 1';
    }
    if (preg_match($uncounted, $query) && ($meanwhile === null || strpos($query, 'order_lock_v1_') === false)) {
        return $query;
    }
    if ($writes_left !== null) {
        $writes_left--;
    } elseif ($meanwhile[0]-- === 0) {
        $work = $meanwhile[1];
        $meanwhile = null;
        $as_other_process($work);
    }
    return $query;
}, PHP_INT_MAX);

// Track or payment session => transaction; one that is not there gets no answer.
$answers = array();
// What another process does while this one waits for its next answer; null for nothing.
$during_request = null;
// The payment attempt of the last payment request.
$charged = null;
add_filter('pre_http_request', static function ($preempt, $args, $url) use (&$answers, &$during_request, &$charged, $as_other_process) {
    if ($during_request !== null) {
        $work = $during_request;
        $during_request = null;
        $as_other_process($work);
    }
    if (substr($url, -7) === '/charge') {
        $charged = json_decode($args['body'], true)['order']['id'];
        $data = array('link' => 'https://sandbox.upayments.com/?session_id=interrupted');
    } else {
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        $asked = $query === '' ? basename((string) wp_parse_url($url, PHP_URL_PATH)) : substr($query, strlen('session_id='));
        if (strpos($url, 'get-payment-status') === false || !isset($answers[$asked])) {
            return new WP_Error('blocked', 'No request leaves this test.');
        }
        $data = array('transaction' => $answers[$asked]);
    }
    return array(
        'headers' => array(),
        'body' => wp_json_encode(array('status' => true, 'data' => $data)),
        'response' => array('code' => 201, 'message' => ''),
        'cookies' => array(),
        'filename' => null,
    );
}, 10, 3);
$completed = array();
add_action('woocommerce_payment_complete', static function ($order_id) use (&$completed, &$writes_left) {
    if ($writes_left !== 0) {
        $completed[] = (int) $order_id;
    }
});

$gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
supcheckout_cert_assert(is_object($gateway), 'the gateway is registered as ' . Keys::gateway_id());
$gateway->hmacSecret = 'test-secret';
$gateway->paymentData = array('whitelabled' => false);

/** A new request: every write arrives again, and no memory or lock of the stopped one is left. */
$new_request = static function () use (&$writes_left) {
    global $wpdb;
    $writes_left = null;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like('order_lock_v1_') . '%'));
    wp_cache_flush();
    TakeoverState::flush_cache();
};
$new_order = static function () use ($gateway) {
    $order = new WC_Order();
    $order->set_created_via('checkout');
    $fee = new WC_Order_Item_Fee();
    $fee->set_name('Interrupted payment');
    $fee->set_total('10');
    $order->add_item($fee);
    $order->set_currency('KWD');
    $order->set_payment_method(Keys::gateway_id());
    $order->calculate_totals(false);
    Keys::update_order_meta($order, 'UPayments_order_id', 'attempt-2-' . $order->get_id());
    Keys::update_order_meta($order, '_simplixpay_upayments_prior_requested_v1', array('attempt-1-' . $order->get_id()));
    $order->save();
    // The status checks of a minute are counted per key.
    $gateway->apiKey = 'interrupted-' . $order->get_id();
    return $order->get_id();
};
$transaction = static function ($order_id, $track, $requested, $result, $is_final) {
    return array(
        'result' => $result,
        'isTerminalStatus' => $is_final,
        'track_id' => $track,
        'merchant_requested_order_id' => $requested,
        'reference' => (string) $order_id,
        'total_price' => wc_format_decimal(wc_get_order($order_id)->get_total(), 3),
        'currency_type' => 'KWD',
        'payment_id' => 'payment-' . $track,
        'payment_type' => 'knet',
    );
};
$notify = static function ($order_id, $track, $requested) use ($gateway) {
    PaymentLifecycle::route_callback($gateway, wc_get_order($order_id), $track, $requested, 'webhook');
};
/** Runs the WP-Cron events of one order. WP-Cron removes an event before it runs it. */
$run_events = static function ($order_id) {
    foreach (_get_cron_array() as $time => $hooks) {
        foreach ($hooks as $hook => $events) {
            foreach ($events as $event) {
                if ($event['args'] === array($order_id)) {
                    wp_unschedule_event($time, $hook, $event['args']);
                    do_action_ref_array($hook, $event['args']);
                }
            }
        }
    }
};
/** Whether anything on the stored order names a track. */
$is_kept = static function ($order_id) {
    $order = wc_get_order($order_id);
    foreach (array('_simplixpay_upayments_unverified_track_v1', '_simplixpay_upayments_status_track_v1', '_simplixpay_upayments_secondary_pending_v1') as $key) {
        if (!in_array(Keys::read_order_meta($order, $key), array('', array()), true)) {
            return true;
        }
    }
    return false;
};

$is_kept_in_queue = static function ($order_id) {
    return !in_array(Keys::read_order_meta(wc_get_order($order_id), '_simplixpay_upayments_secondary_pending_v1'), array('', array()), true);
};

// Each case prepares an order and returns what the server stops in, and the paid track.
$cases = array(
    'the notification of a payment' => static function ($id) use (&$answers, $transaction, $notify) {
        $answers["first-$id"] = $transaction($id, "first-$id", "attempt-2-$id", 'CAPTURED', true);
        return array(static function () use ($id, $notify) { $notify($id, "first-$id", "attempt-2-$id"); }, "first-$id");
    },
    'a decline that is not final' => static function ($id) use (&$answers, $transaction, $notify) {
        $answers["first-$id"] = $transaction($id, "first-$id", "attempt-2-$id", 'NOT CAPTURED', false);
        return array(static function () use ($id, $notify, &$answers, $transaction) {
            $notify($id, "first-$id", "attempt-2-$id");
            $answers["first-$id"] = $transaction($id, "first-$id", "attempt-2-$id", 'CAPTURED', true);
        }, "first-$id");
    },
    'the queued check of an earlier attempt' => static function ($id) use (&$answers, $transaction, $notify, $run_events) {
        $notify($id, "earlier-$id", "attempt-1-$id");
        $answers["earlier-$id"] = $transaction($id, "earlier-$id", "attempt-1-$id", 'CAPTURED', true);
        return array(static function () use ($id, $run_events) { $run_events($id); }, "earlier-$id");
    },
    'the notification of an earlier attempt' => static function ($id) use (&$answers, $transaction, $notify) {
        $answers["earlier-$id"] = $transaction($id, "earlier-$id", "attempt-1-$id", 'CAPTURED', true);
        return array(static function () use ($id, $notify) { $notify($id, "earlier-$id", "attempt-1-$id"); }, "earlier-$id");
    },
);

foreach ($cases as $name => $prepare) {
    $kept_at = null;
    $stops = 0;
    for ($write = 0; $write < 200; $write++) {
        $new_request();
        $order_id = $new_order();
        list($run, $track) = $prepare($order_id);
        $new_request();
        $completed = array();
        $writes_left = $write;
        $run();
        $was_stopped = $writes_left === 0;
        $new_request();
        $is_paid_at_stop = wc_get_order($order_id)->is_paid();
        if ($kept_at === null && $is_kept($order_id)) {
            $kept_at = $write;
        }

        for ($i = 0; $i < 3; $i++) {
            $run_events($order_id);
            $new_request();
        }
        ReconciliationSweep::run();
        $new_request();
        for ($i = 0; $i < 3; $i++) {
            $run_events($order_id);
            $new_request();
        }

        $order = wc_get_order($order_id);
        if ($kept_at !== null
            && (!$order->is_paid() || $order->get_payment_method() !== Keys::gateway_id() || count($completed) > 1
                || (!$is_paid_at_stop && ($order->get_transaction_id() !== 'payment-' . $track || count($completed) !== 1)))
        ) {
            supcheckout_cert_assert(false, $name . ': stopped after write ' . $write . ', the order is ' . $order->get_status() . ', completed ' . count($completed) . ' times');
        }
        foreach (Keys::cron_hook_names('simplixpay_upayments_reconcile_order') as $hook) {
            wp_clear_scheduled_hook($hook, array($order_id));
        }
        $order->delete(true);
        $stops++;
        if ($is_paid_at_stop || !$was_stopped) {
            break;
        }
    }
    supcheckout_cert_assert($kept_at !== null && $stops >= $kept_at + 2, $name . ': recorded once after a stop at any of ' . ($stops - (int) $kept_at) . ' points');
}

// The customer starts another payment, and the server stops while the order stores it. The page
// of the earlier attempt can still be paid, so the order must know that attempt and its plan.
if (!WC()->session) {
    WC()->session = new WC_Session_Handler();
    WC()->session->init();
}
$plan_rows = array('_upay_subscription_plan', '_upay_subscription_interval', '_upay_subscription_status', 'UPayments_AutoDeduction');
/** What the checkout stores once UPayments accepted a payment request. */
$start_payment = static function ($order_id, $attempt, $plan) use ($gateway) {
    if ($plan !== 'one_time') {
        $order = wc_get_order($order_id);
        Keys::update_order_meta($order, '_upay_subscription_plan', $plan);
        Keys::update_order_meta($order, '_upay_subscription_interval', '1');
        $order->save();
    }
    $gateway->autoDeduction = 'yes';
    $none = static function () { return null; };
    $record = new ReflectionMethod(CheckoutOrchestrator::class, 'record_new_attempt');
    $record->setAccessible(true);
    $result = $record->invoke(
        new CheckoutOrchestrator($gateway, $none, $none, $none),
        $order_id, $attempt, $plan, $plan === 'one_time' ? '' : '1', null, 'https://sandbox.upayments.com/pay', '10.000', 'KWD',
        array('session' => 'session-' . $attempt, 'track' => null)
    );
    $gateway->autoDeduction = 'no';
    return $result;
};
foreach (array(array('monthly', 'one_time'), array('one_time', 'monthly'), array('monthly', 'yearly')) as list($earlier_plan, $plan)) {
    $name = "a $earlier_plan payment page, then a $plan checkout";
    $was_stopped = true;
    for ($write = 0; $was_stopped && $write < 200; $write++) {
        $new_request();
        $order_id = $new_order();
        $start_payment($order_id, "earlier-$order_id", $earlier_plan);
        $order = wc_get_order($order_id);
        // More than one row, as another plugin or an import can leave it.
        foreach (Keys::write_keys('UPayments_order_id') as $key) {
            $order->add_meta_data($key, "older-$order_id");
        }
        $order->save();
        if ($plan !== 'one_time') {
            Keys::update_order_meta($order, '_upay_subscription_plan', $plan);
            $order->save();
        }
        $new_request();
        $writes_left = $write;
        $start_payment($order_id, "stopped-$order_id", $plan);
        $was_stopped = $writes_left === 0;
        $new_request();
        $order = wc_get_order($order_id);
        if (!$was_stopped) {
            supcheckout_cert_assert(Keys::read_order_meta($order, 'UPayments_order_id') === "stopped-$order_id", $name . ': the new attempt is the current one');
            foreach (Keys::meta_names('UPayments_order_id') as $key) {
                supcheckout_cert_assert(count($order->get_meta($key, false)) === (in_array($key, Keys::write_keys('UPayments_order_id'), true) ? 1 : 0), $name . ': one row of ' . $key);
            }
        }

        $completed = array();
        $answers["paid-$order_id"] = $transaction($order_id, "paid-$order_id", "earlier-$order_id", 'CAPTURED', true);
        $notify($order_id, "paid-$order_id", "earlier-$order_id");
        $new_request();
        $order = wc_get_order($order_id);
        $has_plan = array_map(static function ($key) use ($order) { return (string) Keys::read_order_meta($order, $key); }, $plan_rows);
        if (!$order->is_paid() || $order->get_transaction_id() !== "payment-paid-$order_id" || count($completed) !== 1
            || $has_plan !== ($earlier_plan === 'one_time' ? array('', '', '', '') : array($earlier_plan, '1', 'active', 'no'))
        ) {
            supcheckout_cert_assert(false, $name . ': stopped after write ' . $write . ', the order is ' . $order->get_status() . ', completed ' . count($completed) . ' times, plan ' . implode('/', $has_plan));
        }
        $order->delete(true);
    }
    supcheckout_cert_assert(!$was_stopped && $write > 7, $name . ': the earlier page can be paid after a stop at any of ' . $write . ' points');
}

/** The payment IDs that are recorded or noted once the checks without any person have run. */
$known_later = static function ($order_id) use ($new_request, $run_events) {
    for ($i = 0; $i < 2; $i++) {
        $new_request();
        $run_events($order_id);
        $new_request();
        ReconciliationSweep::run();
        $new_request();
        $run_events($order_id);
    }
    $new_request();
    $notes = implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order_id)), 'content'));
    preg_match_all('/additional payment \(payment ID (\S+)\)/', $notes, $noted);
    $known = array_filter(array_merge(array(wc_get_order($order_id)->get_transaction_id()), $noted[1]));
    sort($known);
    return $known;
};

// The customer paid two pages. The notification of the current attempt is kept, because UPayments
// could not be asked about it, and then the payment of the earlier attempt is recorded. Wherever
// the server stops in that, both payments must be known in the end: one recorded, one noted.
$was_stopped = true;
$kept_at = null;
for ($write = 0; $was_stopped && $write < 200; $write++) {
    $new_request();
    $order_id = $new_order();
    $notify($order_id, "current-$order_id", "attempt-2-$order_id");
    $answers["earlier-$order_id"] = $transaction($order_id, "earlier-$order_id", "attempt-1-$order_id", 'CAPTURED', true);
    $new_request();
    $completed = array();
    $writes_left = $write;
    $notify($order_id, "earlier-$order_id", "attempt-1-$order_id");
    $was_stopped = $writes_left === 0;
    $new_request();
    $order = wc_get_order($order_id);
    if ($kept_at === null && in_array("earlier-$order_id", array_column((array) Keys::read_order_meta($order, '_simplixpay_upayments_secondary_pending_v1'), 'track'), true)) {
        $kept_at = $write;
    }
    $answers["current-$order_id"] = $transaction($order_id, "current-$order_id", "attempt-2-$order_id", 'CAPTURED', true);
    // A stop before the earlier payment is kept leaves only the one of the current attempt.
    $known = $known_later($order_id);
    $order = wc_get_order($order_id);
    $both = array("payment-current-$order_id", "payment-earlier-$order_id");
    $is_right = $known === $both || ($kept_at === null && $known === array($both[0]));
    if (!$is_right || !$order->is_paid() || count($completed) > 1 || $is_kept_in_queue($order_id)
        || (!$was_stopped && ($order->get_transaction_id() !== $both[1] || count($completed) !== 1))
    ) {
        supcheckout_cert_assert(false, 'two payments: stopped after write ' . $write . ', the order is ' . $order->get_status() . ', completed ' . count($completed) . ' times, known ' . implode('/', $known));
    }
    $order->delete(true);
}
supcheckout_cert_assert(!$was_stopped && $kept_at !== null && $write > $kept_at + 10, 'two payments: one recorded and the other noted once after a stop at any of ' . ($write - (int) $kept_at) . ' points');

// Two payments on one page: another process handles the second notification between any two
// writes of the first payment. UPayments answers it, but the order is locked.
for ($write = 0; $write < 200; $write++) {
    $new_request();
    $order_id = $new_order();
    $answers["first-$order_id"] = $transaction($order_id, "first-$order_id", "attempt-2-$order_id", 'CAPTURED', true);
    $second = $transaction($order_id, "second-$order_id", "attempt-2-$order_id", 'CAPTURED', true);
    $new_request();
    $completed = array();
    $meanwhile = array($write, static function () use ($order_id, $second, &$answers, $notify) {
        $answers["second-$order_id"] = $second;
        $notify($order_id, "second-$order_id", "attempt-2-$order_id");
    });
    $notify($order_id, "first-$order_id", "attempt-2-$order_id");
    $was_too_late = $meanwhile !== null;
    $meanwhile = null;
    $known = $was_too_late ? array() : $known_later($order_id);
    if (!$was_too_late && ($known !== array("payment-first-$order_id", "payment-second-$order_id") || count($completed) !== 1 || $is_kept_in_queue($order_id))) {
        supcheckout_cert_assert(false, 'a second notification before write ' . $write . ': known ' . implode('/', $known) . ', completed ' . count($completed) . ' times');
    }
    wc_get_order($order_id)->delete(true);
    if ($was_too_late) {
        break;
    }
}
supcheckout_cert_assert($write > 10 && $write < 200, 'a second notification before any of ' . $write . ' writes: one recorded and the other noted once');

// The process of the second notification read the order before the payment was recorded and
// writes only now, while WooCommerce still holds the order as this process saved it.
$new_request();
$order_id = $new_order();
$answers["first-$order_id"] = $transaction($order_id, "first-$order_id", "attempt-2-$order_id", 'CAPTURED', true);
$write_late = static function ($order) use ($order_id, $is_hpos) {
    global $wpdb;
    if ($order->get_id() !== $order_id || !Keys::read_order_meta($order, '_upay_verified_capture')) {
        return;
    }
    Keys::read_order_meta(wc_get_order($order_id), 'UPayments_order_id');
    foreach (Keys::write_keys('_simplixpay_upayments_unverified_track_v1') as $key) {
        // phpcs:ignore WordPress.DB -- another process, so no cache of this one is cleared; disposable certification database only
        $wpdb->update($is_hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta, array('meta_value' => "second-$order_id"), array($is_hpos ? 'order_id' : 'post_id' => $order_id, 'meta_key' => $key));
    }
};
$new_request();
add_action('woocommerce_after_order_object_save', $write_late);
$notify($order_id, "first-$order_id", "attempt-2-$order_id");
remove_action('woocommerce_after_order_object_save', $write_late);
$answers["second-$order_id"] = $transaction($order_id, "second-$order_id", "attempt-2-$order_id", 'CAPTURED', true);
supcheckout_cert_assert($known_later($order_id) === array("payment-first-$order_id", "payment-second-$order_id"), 'a notification that WooCommerce does not know yet is read from the database');
wc_get_order($order_id)->delete(true);

// Another process works on the order while this one waits for UPayments, up to 15 seconds.
$own_check = array(
    'the check of the queue' => array('attempt-1', static function ($id) use ($notify, $run_events) {
        $notify($id, "own-$id", "attempt-1-$id");
        return static function () use ($id, $run_events) { $run_events($id); };
    }),
    'the hourly check' => array('attempt-2', static function ($id) use ($notify) {
        $notify($id, "own-$id", "attempt-2-$id");
        foreach (Keys::cron_hook_names('simplixpay_upayments_reconcile_order') as $hook) {
            wp_clear_scheduled_hook($hook, array($id));
        }
        return static function () use ($id) { PaymentLifecycle::sweep_order($id); };
    }),
    'the lookup of a payment session' => array('attempt-2', static function ($id) use (&$answers) {
        $order = wc_get_order($id);
        ChargeLookup::remember($order, "attempt-2-$id", array('session' => "session-$id", 'track' => null), time() - HOUR_IN_SECONDS);
        $order->save();
        $answers["session-$id"] = $answers["own-$id"] + array('session_id' => "session-$id");
        return static function () use ($id) { PaymentLifecycle::recover_lost_callback($id); };
    }),
);
foreach ($own_check as $name => list($own_attempt, $prepare)) {
    foreach (array('records the other payment', 'keeps another notification', 'keeps another notification and UPayments gives no answer', 'refunds the order') as $event) {
        $new_request();
        $order_id = $new_order();
        $own = $transaction($order_id, "own-$order_id", "$own_attempt-$order_id", 'CAPTURED', true);
        $is_only_kept = strpos($event, 'keeps another notification') === 0;
        $other_attempt = $is_only_kept === ($own_attempt === 'attempt-1') ? 'attempt-1' : 'attempt-2';
        $other = $transaction($order_id, "other-$order_id", "$other_attempt-$order_id", 'CAPTURED', true);
        if ($name === 'the lookup of a payment session') {
            $answers["own-$order_id"] = $own;
        }
        $run = $prepare($order_id);
        $answers["own-$order_id"] = $own;
        if ($event === 'keeps another notification and UPayments gives no answer') {
            unset($answers["own-$order_id"]);
        }
        $new_request();
        $completed = array();
        $during_request = static function () use ($event, $order_id, $other, $other_attempt, &$answers, $notify) {
            if ($event === 'refunds the order') {
                wc_get_order($order_id)->update_status('refunded');
                return;
            }
            if ($event === 'records the other payment') {
                $answers["other-$order_id"] = $other;
            }
            $notify($order_id, "other-$order_id", "$other_attempt-$order_id");
        };
        $run();
        supcheckout_cert_assert($during_request === null, $name . ' asks UPayments');
        $new_request();
        foreach (Keys::meta_names('_simplixpay_upayments_unverified_track_v1') as $key) {
            supcheckout_cert_assert(count(wc_get_order($order_id)->get_meta($key, false)) <= 1, "$name waits while another process $event: one kept notification");
        }
        $answers["other-$order_id"] = $other;
        $answers["own-$order_id"] = $own;
        $known = $known_later($order_id);
        $order = wc_get_order($order_id);
        $is_right = $event === 'refunds the order'
            ? $order->get_status() === 'refunded' && $known === array() && $completed === array()
            : $known === array("payment-other-$order_id", "payment-own-$order_id") && count($completed) === 1 && !$is_kept_in_queue($order_id)
                && ($event !== 'records the other payment' || $order->get_transaction_id() === "payment-other-$order_id");
        supcheckout_cert_assert($is_right, "$name waits while another process $event: the order is " . $order->get_status() . ', completed ' . count($completed) . ' times, known ' . implode('/', $known));
        $order->delete(true);
    }
}

// The order does not fit the answer any more when it comes. The hourly check asked and does not
// come back in time, so only the scheduled checks run afterwards (AskedTrackTest has every case).
// The last three answers are final and say that money has moved: the merchant gets one note.
foreach (array('opens another payment page', 'changes the payment method', 'changes the total') as $event) {
    foreach (array('CAPTURED', 'no answer', 'pending', 'Partially Captured', 'VOIDED', 'REFUND') as $answer) {
        $has_moved = in_array($answer, array('Partially Captured', 'VOIDED', 'REFUND'), true);
        $new_request();
        $order_id = $new_order();
        $own = $transaction($order_id, "own-$order_id", "attempt-2-$order_id", $has_moved ? $answer : 'CAPTURED', true);
        $run = $own_check['the hourly check'][1]($order_id);
        if ($answer !== 'no answer') {
            $answers["own-$order_id"] = $answer !== 'pending' ? $own : array('result' => null, 'isTerminalStatus' => false) + $own;
        }
        $new_request();
        $completed = array();
        $during_request = static function () use ($event, $order_id, $start_payment) {
            $order = wc_get_order($order_id);
            if ($event === 'opens another payment page') {
                $start_payment($order_id, "attempt-3-$order_id", 'one_time');
            } elseif ($event === 'changes the payment method') {
                $order->set_payment_method('cod');
                $order->update_status('processing');
            } else {
                foreach ($order->get_fees() as $fee) {
                    $fee->set_total('12');
                    $fee->save();
                }
                $order->calculate_totals(false);
            }
        };
        $run();
        supcheckout_cert_assert($during_request === null, 'the hourly check asks UPayments');
        $answers["own-$order_id"] = $own;
        for ($i = 0; $i < 3; $i++) {
            $new_request();
            $run_events($order_id);
        }
        $new_request();
        $order = wc_get_order($order_id);
        $notes = implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order_id)), 'content'));
        $expected = array(
            'opens another payment page' => $order->get_transaction_id() === "payment-own-$order_id" && count($completed) === 1,
            'changes the payment method' => $order->get_payment_method() === 'cod' && $order->get_status() === 'processing' && $order->get_transaction_id() === ''
                && substr_count($notes, "payment-own-$order_id") === 1,
            'changes the total' => !$order->is_paid() && substr_count($notes, "(track own-$order_id)") === 1,
        );
        if ($has_moved) {
            $is_noted = substr_count($notes, "(track own-$order_id)") === 1 && $completed === array() && $order->get_transaction_id() === ''
                && ($event === 'changes the total' || strpos($notes, $answer === 'REFUND' ? 'as refunded' : "): $answer. ") !== false);
            $is_same = $order->get_status() === ($event === 'changes the payment method' ? 'processing' : 'pending');
            $expected[$event] = $is_noted && $is_same;
        }
        $is_open = false;
        foreach (array('simplixpay_upayments_reconcile_order', 'simplixpay_upayments_reconcile_secondary') as $hook) {
            foreach (Keys::cron_hook_names($hook) as $name) {
                $is_open = $is_open || wp_next_scheduled($name, array($order_id)) !== false;
            }
        }
        supcheckout_cert_assert($expected[$event] && !$is_open && !$is_kept_in_queue($order_id), "the hourly check waits while another process $event, $answer: the order is " . $order->get_status() . ', completed ' . count($completed) . ' times, ' . ($is_open ? 'a check is scheduled' : 'no check is scheduled') . ', notes: ' . $notes);
        $order->delete(true);
    }
}

// UPayments flags a KNET result as final while it can still become CAPTURED: the queue asks again.
foreach (array('stays', 'changes') as $method) {
    foreach (array(null, 'Processing', 'AUTHORIZED') as $result) {
        $new_request();
        $order_id = $new_order();
        $start_payment($order_id, "earlier-$order_id", 'monthly');
        $start_payment($order_id, "attempt-3-$order_id", 'one_time');
        $captured = $transaction($order_id, "own-$order_id", "earlier-$order_id", 'CAPTURED', true);
        $answers["own-$order_id"] = array('result' => $result) + $captured;
        $completed = array();
        $notify($order_id, "own-$order_id", "earlier-$order_id");
        if ($method === 'changes') {
            $new_request();
            $order = wc_get_order($order_id);
            $order->set_payment_method('cod');
            $order->update_status('processing');
        }
        $answers["own-$order_id"] = $captured;
        $new_request();
        $run_events($order_id);
        $new_request();
        $order = wc_get_order($order_id);
        $notes = implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order_id)), 'content'));
        $is_right = $method === 'stays'
            ? $order->is_paid() && $order->get_transaction_id() === "payment-own-$order_id" && count($completed) === 1
            : $order->get_payment_method() === 'cod' && $order->get_transaction_id() === '' && substr_count($notes, "payment-own-$order_id") === 1;
        supcheckout_cert_assert($is_right && strpos($notes, 'final result') === false && !$is_kept_in_queue($order_id), 'a payment of an earlier page that UPayments answers with ' . wp_json_encode($result) . ' and the final flag is found by the next check, and the payment method ' . $method . '; notes: ' . $notes);
        if ($method === 'changes') {
            // The merchant refunds it as the note says, and UPayments answers without the flag.
            $answers["own-$order_id"] = array('result' => $result === null ? 'REFUND' : 'VOIDED', 'isTerminalStatus' => false) + $captured;
            $new_request();
            $notify($order_id, "own-$order_id", "earlier-$order_id");
            for ($i = 0; $i < 5; $i++) {
                $new_request();
                $run_events($order_id);
            }
            $new_request();
            $later = implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order_id)), 'content'));
            supcheckout_cert_assert(strlen($later) === strlen($notes) && !$is_kept_in_queue($order_id), 'the refund of a payment that the merchant was told to refund adds no note; notes: ' . $later);
        }
        $order->delete(true);
    }
}

// The customer pays again: the checkout asks for a new payment page while another process works.
foreach (array('records the earlier payment', 'keeps an earlier notification', 'cancels the order', 'refunds the order') as $event) {
    $new_request();
    $order_id = $new_order();
    $start_payment($order_id, "earlier-$order_id", 'monthly');
    $earlier = $transaction($order_id, "early-$order_id", "earlier-$order_id", 'CAPTURED', true);
    $new_request();
    $completed = array();
    $during_request = static function () use ($event, $order_id, $earlier, &$answers, $notify) {
        if ($event === 'cancels the order' || $event === 'refunds the order') {
            wc_get_order($order_id)->update_status($event === 'cancels the order' ? 'cancelled' : 'refunded');
            return;
        }
        if ($event === 'records the earlier payment') {
            $answers["early-$order_id"] = $earlier;
        }
        $notify($order_id, "early-$order_id", "earlier-$order_id");
    };
    $result = $gateway->process_payment($order_id);
    supcheckout_cert_assert($during_request === null && is_string($charged) && $charged !== "earlier-$order_id", 'the checkout asks UPayments for a payment page');
    $is_sent_to_pay = $result['result'] === 'success' && strpos($result['redirect'], 'https://sandbox.upayments.com/') === 0;
    $new_request();
    $order = wc_get_order($order_id);
    $status = $order->get_status();
    $attempt = Keys::read_order_meta($order, 'UPayments_order_id');
    $plan = Keys::read_order_meta($order, '_upay_subscription_plan');
    $was_paid = $order->is_paid();
    // The new page is paid as well.
    $answers["early-$order_id"] = $earlier;
    $answers["new-$order_id"] = $transaction($order_id, "new-$order_id", $charged, 'CAPTURED', true);
    $notify($order_id, "new-$order_id", $charged);
    $known = $known_later($order_id);
    $order = wc_get_order($order_id);
    $both = array("payment-early-$order_id", "payment-new-$order_id");
    $expected = array(
        'records the earlier payment' => $was_paid && !$is_sent_to_pay && $attempt === "earlier-$order_id" && $plan === 'monthly'
            && $known === $both && $order->get_transaction_id() === $both[0] && count($completed) === 1,
        'keeps an earlier notification' => $status === 'pending' && $is_sent_to_pay && $attempt === $charged && $known === $both && count($completed) === 1,
        'cancels the order' => $status === 'cancelled' && !$is_sent_to_pay && $attempt === "earlier-$order_id" && $known === array($both[1]),
        'refunds the order' => $status === 'refunded' && !$is_sent_to_pay && $attempt === "earlier-$order_id" && $known === array() && $order->get_status() === 'refunded',
    );
    supcheckout_cert_assert($expected[$event], "the checkout waits while another process $event: the order is $status, " . ($is_sent_to_pay ? 'the customer pays again' : 'nobody pays again') . ", plan $plan, later " . $order->get_status() . ', completed ' . count($completed) . ' times, known ' . implode('/', $known));
    $order->delete(true);
}

// The lock itself: whoever has it, or did not get it, reads the order from the database next.
$new_request();
$order_id = $new_order();
foreach (array('taken', 'busy') as $state) {
    $new_request();
    wc_get_order($order_id)->get_meta('_interrupted_test');
    $token = null;
    $as_other_process(static function () use ($order_id, $state, &$token) {
        $order = wc_get_order($order_id);
        $order->update_meta_data('_interrupted_test', $state);
        $order->save();
        $token = $state === 'busy' ? OrderLock::acquire($order_id) : null;
    });
    supcheckout_cert_assert((OrderLock::acquire($order_id) !== null) === ($state === 'taken'), 'the order lock is ' . $state);
    supcheckout_cert_assert(wc_get_order($order_id)->get_meta('_interrupted_test') === $state, 'the order is read from the database when its lock is ' . $state);
}
$new_request();
wc_get_order($order_id)->delete(true);

// Another plugin refuses only the save with the paid status. WooCommerce has sent its emails by
// then, so nothing runs the payment a second time.
$new_request();
$order_id = $new_order();
$answers["refused-$order_id"] = $transaction($order_id, "refused-$order_id", "attempt-1-$order_id", 'CAPTURED', true);
$transitions = 0;
$count_transition = static function () use (&$transitions) { $transitions++; };
$refuse_paid = static function ($order) use ($order_id) {
    if ($order->get_id() === $order_id && array_key_exists('status', $order->get_changes())) {
        throw new RuntimeException('Not saved.');
    }
};
add_action('woocommerce_order_status_changed', $count_transition);
add_action('woocommerce_before_order_object_save', $refuse_paid);
$notify($order_id, "refused-$order_id", "attempt-1-$order_id");
$transitions_before = $transitions;
for ($i = 0; $i < 2; $i++) {
    $new_request();
    ReconciliationSweep::run();
    $new_request();
    $run_events($order_id);
}
remove_action('woocommerce_before_order_object_save', $refuse_paid);
remove_action('woocommerce_order_status_changed', $count_transition);
$new_request();
supcheckout_cert_assert(!wc_get_order($order_id)->is_paid() && !$is_kept_in_queue($order_id), 'a payment whose status was refused leaves the queue');
supcheckout_cert_assert($transitions === $transitions_before, 'a payment whose status was refused is not run again (' . $transitions_before . ' status emails)');
wc_get_order($order_id)->delete(true);

// A queue without its check gets a new one, but not on an order that another plugin stops from
// being saved: its payment could send its emails every hour. Read from the database, because
// WooCommerce may still hold the order as it was changed.
foreach (array(false, true) as $is_refused) {
    $new_request();
    $order_id = $new_order();
    $notify($order_id, "queued-$order_id", "attempt-1-$order_id");
    $hooks = Keys::cron_hook_names('simplixpay_upayments_reconcile_secondary');
    foreach ($hooks as $hook) {
        wp_clear_scheduled_hook($hook, array($order_id));
    }
    supcheckout_cert_assert($is_kept($order_id), 'the track of an earlier attempt is queued');
    $new_request();
    $refuse = static function ($order) use ($order_id) {
        if ($order->get_id() === $order_id) {
            throw new RuntimeException('Not saved.');
        }
    };
    if ($is_refused) {
        add_action('woocommerce_before_order_object_save', $refuse);
    }
    ReconciliationSweep::run();
    remove_action('woocommerce_before_order_object_save', $refuse);
    $checks = array_filter($hooks, static function ($hook) use ($order_id) {
        return wp_next_scheduled($hook, array($order_id)) !== false;
    });
    supcheckout_cert_assert(count($checks) === ($is_refused ? 0 : 1), $is_refused ? 'an order that cannot be saved gets no new check' : 'a lost check of the queue is scheduled again');
    foreach ($hooks as $hook) {
        wp_clear_scheduled_hook($hook, array($order_id));
    }
    wc_get_order($order_id)->delete(true);
}
supcheckout_cert_note('Interrupted Payment Runtime Certification: PASS');
