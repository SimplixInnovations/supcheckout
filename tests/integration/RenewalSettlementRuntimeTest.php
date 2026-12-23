<?php
/**
 * An automatic renewal on real WooCommerce, from the charge to its end: the job that asks
 * UPayments, a webhook that comes first, a decline, a payment that belongs to another order,
 * and what the merchant can do on the order screen. The gate is forced open by reflection;
 * production has no way to open it. No request leaves the store.
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/support/php-input.php';

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Provider\WebhookSignature;
use Simplixi\SUPCheckout\Subscription\BillingDates;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Subscription\RenewalReview;
use Simplixi\SUPCheckout\Subscription\RenewalReviewBox;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;
use Simplixi\SUPCheckout\Takeover\Keys;

if (!class_exists(\Simplixi\SUPCheckout\Subscription\LegacyProductType::class)) {
    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
}

supcheckout_cert_assert(has_action(RenewalSettlement::JOB) !== false, 'the settlement job has its callback');
supcheckout_cert_assert(has_action('admin_post_' . RenewalReviewBox::ACTION) !== false, 'the merchant tool can be reached while charges are blocked');
supcheckout_cert_assert(has_action('admin_post_nopriv_' . RenewalReviewBox::ACTION) === false, 'but not without a login');
supcheckout_cert_assert(has_filter('woocommerce_reports_get_order_report_query') === false, 'the old reports are not changed while charges are blocked');

$posts = array();
$charges = 0;
$asked = 0;
$refusal = '';
// The status checks of a minute are counted per key, so each renewal has its own.
$api_key = 'test-key';
$status = array();
// What UPayments says about one track only, and what else happens at that moment.
$statuses = array();
$meanwhile = null;
$answer = static function ($code, array $data) {
    return array('headers' => array(), 'body' => wp_json_encode(array('status' => true, 'data' => $data)), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null);
};
$http = static function ($preempt, $args, $url) use (&$posts, &$charges, &$asked, &$refusal, &$status, &$statuses, &$meanwhile, $answer) {
    if (strpos($url, 'retrieve-customer-cards') !== false) {
        return $answer(201, array('customerUniqueToken' => '12345678', 'customerCards' => array(array('token' => 'card-A', 'number' => '4111 11** **** 4242'))));
    }
    if (strpos($url, 'auto-deduct') !== false) {
        $charges++;
        $posts[] = $url;
        return $answer(200, array('trackId' => 'track-' . $charges));
    }
    if (strpos($url, 'get-payment-status') !== false) {
        $asked++;
        if ($refusal !== '') {
            return array('body' => wp_json_encode(array('status' => false, 'message' => $refusal)), 'response' => array('code' => 401, 'message' => '')) + $answer(401, array());
        }
        if ($meanwhile !== null) {
            $meanwhile();
        }
        $track = basename((string) wp_parse_url($url, PHP_URL_PATH));
        return $answer(201, array('transaction' => isset($statuses[$track]) ? $statuses[$track] : $status));
    }
    return new WP_Error('blocked', 'No request leaves this test.');
};
add_filter('pre_http_request', $http, 10, 3);
$emails = array();
// WooCommerce remembers a New order email only when it was sent, and a CI runner has no mail program.
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
add_filter('woocommerce_email_enabled_new_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_completed_order', '__return_true');
add_action('woocommerce_email_sent', static function ($sent, $id) use (&$emails) {
    $emails[] = (string) $id;
}, 10, 2);

$gateway = static function () use (&$api_key) {
    $gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
    supcheckout_cert_assert(is_object($gateway), 'the gateway is registered as ' . Keys::gateway_id());
    $gateway->settings['enable_subscriptions'] = 'yes';
    $gateway->apiKey = $api_key;
    $gateway->hmacSecret = 'test-secret';
    return $gateway;
};
$pass = static function ($id) {
    $outcome = new ReflectionProperty(Scheduler::class, 'last_outcome');
    $engine = new ReflectionMethod(Scheduler::class, 'process_one_order');
    if (PHP_VERSION_ID < 80100) {
        $outcome->setAccessible(true);
        $engine->setAccessible(true);
    }
    $outcome->setValue(null, Scheduler::OUTCOME_NOT_ELIGIBLE);
    $engine->invoke(null, wc_get_order($id), new DateTime('now', wp_timezone()), array('source' => 'upayments-cron'));
    return (string) $outcome->getValue();
};
$claim = static function ($parent_id) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE parent_order_id = %d', CycleClaim::table_name(), $parent_id), ARRAY_A);
};
/** What UPayments says about the charge of this claim. */
$says = static function (array $row, $result, $payment_id) use (&$status) {
    $status = array(
        'result' => $result,
        'track_id' => $row['track_id'],
        'merchant_requested_order_id' => $row['provider_order_id'],
        'reference' => $row['renewal_order_id'],
        'total_price' => $row['expected_amount'],
        'currency_type' => $row['expected_currency'],
        'payment_id' => $payment_id,
        'payment_type' => 'cc',
        'isTerminalStatus' => true,
    );
};
/** The next status check, as Action Scheduler runs it, at its time. */
$check = static function (array $row) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    $wpdb->update(CycleClaim::table_name(), array('next_verify_gmt' => gmdate('Y-m-d H:i:s', time() - 1)), array('cycle_key' => $row['cycle_key']));
    do_action(RenewalSettlement::JOB, $row['cycle_key']);
};

$timezone = array('timezone_string' => get_option('timezone_string'), 'gmt_offset' => get_option('gmt_offset'));
update_option('timezone_string', 'Asia/Kuwait');
$user_before = get_current_user_id();
$created = array();
$manager = 0;
try {
    $gateway();
    supcheckout_cert_assert(CycleClaim::maybe_install(), 'the billing table is ready');
    $product = supcheckout_cert_new_subscription_product();
    $product->set_name('Settled Subscription');
    $product->set_regular_price('10.00');
    $product->save();
    $created[] = $product;
    $last_billed = wp_date('Y-m-d 01:30:00', time() - 40 * DAY_IN_SECONDS);
    /** A parent whose period started a few days ago, charged and not settled. */
    $charged = static function () use ($product, $last_billed, $pass, $claim, $gateway, &$api_key, &$created) {
        $api_key = 'test-key-' . wp_generate_password(8, false);
        $gateway();
        $order = wc_create_order();
        $order->add_product($product, 1);
        $order->set_payment_method(Keys::gateway_id());
        $order->set_currency('KWD');
        $order->set_address(array('first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.invalid', 'phone' => '+96550000001'), 'billing');
        $order->calculate_totals();
        foreach (array(
            'UPayments_AutoDeduction' => 'no', '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A', '_upay_last_billed_at' => $last_billed,
        ) as $key => $value) {
            Keys::update_order_meta($order, $key, $value);
        }
        $order->set_date_paid(time() - 40 * DAY_IN_SECONDS);
        $order->set_status('processing');
        $order->save();
        $created[] = $order;
        $id = $order->get_id();
        $outcome = $pass($id);
        $row = $claim($id);
        supcheckout_cert_assert($outcome === 'dispatching_or_ambiguous' && is_array($row) && $row['state'] === 'dispatching' && !empty($row['track_id']), 'the renewal is charged and waits for its result: ' . $outcome . ' ' . wp_json_encode($row));
        $created[] = wc_get_order((int) $row['renewal_order_id']);
        supcheckout_cert_assert(wc_get_order((int) $row['renewal_order_id'])->get_status() === 'on-hold', 'its order is on-hold');
        supcheckout_cert_assert(as_has_scheduled_action(RenewalSettlement::JOB, array('cycle_key' => $row['cycle_key'])), 'a check is queued');
        return array($id, $row);
    };

    // --- The job settles the charge ---
    list($parent, $row) = $charged();
    $says($row, 'CAPTURED', 'pay-runtime-1');
    $emails = array();
    $check($row);
    $check($row);
    $renewal = wc_get_order((int) $row['renewal_order_id']);
    $settled = $claim($parent);
    supcheckout_cert_assert($renewal->is_paid() && $renewal->get_transaction_id() === 'pay-runtime-1' && $renewal->get_date_paid() !== null, 'the renewal order is paid: ' . $renewal->get_status());
    supcheckout_cert_assert($settled['state'] === 'resolved' && $settled['payment_id'] === 'pay-runtime-1', 'the cycle is over: ' . wp_json_encode($settled));
    supcheckout_cert_assert($emails === array_unique($emails) && in_array('new_order', $emails, true) && count(preg_grep('/^customer_(processing|completed)_order$/', $emails)) === 1, 'the store and the customer get one email each: ' . wp_json_encode($emails));
    $fresh = wc_get_order($parent);
    $billed = (new DateTime('@' . strtotime($row['cycle_due_gmt'] . ' UTC')))->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
    supcheckout_cert_assert(Keys::read_order_meta($fresh, '_upay_last_billed_at') === $billed, 'the subscription is billed from the start of the paid period, in the time of the store: ' . $billed);
    supcheckout_cert_assert(gmdate('Y-m-d H:i:s', BillingDates::next_due($fresh, 'monthly', 1)->getTimestamp()) === $row['period_end_gmt'], 'and is due where that period ends: ' . $row['period_end_gmt']);
    supcheckout_cert_assert($pass($parent) === 'not_due' && count($posts) === 1, 'the period is charged once');

    // --- A webhook comes first ---
    list($parent, $row) = $charged();
    $webhook = static function (array $row) use ($gateway) {
        return PaymentLifecycle::process_order_status($gateway(), wc_get_order((int) $row['renewal_order_id']), $row['track_id'], 'webhook');
    };
    // At most three callbacks of one order are looked up in a minute.
    $says($row, 'CAPTURED', 'pay-runtime-2');
    $status['isTerminalStatus'] = 'true';
    $outcome = $webhook($row);
    supcheckout_cert_assert($outcome['reason'] === 'renewal_not_final' && wc_get_order((int) $row['renewal_order_id'])->get_status() === 'on-hold', 'a capture that is not strictly final pays nothing: ' . wp_json_encode($outcome));
    $says($row, 'CAPTURED', 'pay-runtime-1');
    $outcome = $webhook($row);
    supcheckout_cert_assert($outcome['reason'] === 'renewal_other_payment' && wc_get_order((int) $row['renewal_order_id'])->get_status() === 'on-hold', 'and neither does the payment ID of another order: ' . wp_json_encode($outcome));
    $says($row, 'CAPTURED', 'pay-runtime-2');
    $webhook($row);
    supcheckout_cert_assert(wc_get_order((int) $row['renewal_order_id'])->is_paid() && $claim($parent)['state'] === 'dispatching', 'the webhook pays the order');
    $emails = array();
    $check($row);
    supcheckout_cert_assert($claim($parent)['state'] === 'resolved' && $claim($parent)['payment_id'] === 'pay-runtime-2' && $emails === array(), 'the job ends the cycle and pays nothing again: ' . wp_json_encode($emails));

    $noted = array_values(array_filter(wc_get_order_notes(array('order_id' => (int) $row['renewal_order_id'])), static function ($note) {
        return strpos($note->content, 'pay-runtime-1') !== false;
    }));
    supcheckout_cert_assert(count($noted) === 1, 'the renewal order names the payment that belongs to another order');

    // --- The answer to the charge was lost, and the notification is not final ---
    foreach (array('CAPTURED' => array('CAPTURED', 'job'), 'NOT CAPTURED' => array('CAPTURED', 'person'), 'CANCELED' => array('CANCELED', 'person')) as $first => list($last, $by)) {
        list($parent, $row) = $charged();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $GLOBALS['wpdb']->update(CycleClaim::table_name(), array('track_id' => null, 'next_verify_gmt' => null), array('cycle_key' => $row['cycle_key']));
        $says($row, $first, 'pay-lost-' . $row['track_id']);
        $status['isTerminalStatus'] = false;
        $outcome = PaymentLifecycle::route_callback($gateway(), wc_get_order((int) $row['renewal_order_id']), $row['track_id'], $row['provider_order_id'], 'webhook');
        $renewal = wc_get_order((int) $row['renewal_order_id']);
        supcheckout_cert_assert($outcome['reason'] === 'renewal_not_final' && $renewal->get_status() === 'on-hold', 'it changes nothing: ' . $first . ' ' . wp_json_encode($outcome));
        supcheckout_cert_assert(Keys::read_order_meta($renewal, 'UPayments_TrackID') === $row['track_id'], 'but its track is kept');
        $says($row, $last, 'pay-lost-' . $row['track_id']);
        if ($by === 'job') {
            $check($row);
        } else {
            CycleClaim::mark_held($row['cycle_key'], $row['owner_token'], null, null, 'result_unknown');
            $found = RenewalReview::check($parent, $row['cycle_key']);
            supcheckout_cert_assert($found === ($last === 'CAPTURED' ? RenewalReview::PAID : RenewalReview::DECLINED), 'the merchant asks about it: ' . $found);
        }
        $ended = $claim($parent);
        supcheckout_cert_assert($ended['state'] === 'resolved' && $ended['payment_id'] === ($last === 'CAPTURED' ? 'pay-lost-' . $row['track_id'] : null), 'the final answer ends the cycle: ' . wp_json_encode($ended));
        supcheckout_cert_assert(wc_get_order((int) $row['renewal_order_id'])->is_paid() === ($last === 'CAPTURED'), 'and its order');
    }

    // --- The answer to the charge was lost, and the keys did not work when the notification came ---
    // Signed and unsigned, up to the HTTP answer. WooCommerce's job for unpaid orders runs, the
    // checks are used up, and the run after the keys were corrected finds the payment.
    $deliver = static function (array $row, $is_signed) use ($gateway) {
        $url = add_query_arg('wc_order_id', (string) $row['renewal_order_id'], WC()->api_request_url(Keys::CALLBACK_ROUTE_LEGACY));
        $body = 'track_id=' . $row['track_id'] . '&requested_order_id=' . $row['provider_order_id'];
        $before = array($_SERVER, $_GET, $_POST, $_REQUEST);
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $_GET);
        parse_str($body, $_POST);
        $_REQUEST = $_GET + $_POST;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = (string) preg_replace('~^https?://[^/]+~i', '', $url);
        unset($_SERVER['HTTP_X_TIMESTAMP'], $_SERVER['HTTP_X_SIGNATURE']);
        if ($is_signed) {
            $_SERVER['HTTP_X_TIMESTAMP'] = (string) time();
            $_SERVER['HTTP_X_SIGNATURE'] = base64_encode(hash_hmac('sha256', $_SERVER['HTTP_X_TIMESTAMP'] . 'POST' . $url . $body, 'test-secret', true));
        }
        $stop = static function ($header, $code) { throw new RuntimeException('answered ' . $code); };
        SUPCheckout_Test_Php_Input::set($body);
        add_filter('status_header', $stop, 10, 2);
        $answered = '';
        $signature = WebhookSignature::check_request(Keys::find_gateway(WC()->payment_gateways()->payment_gateways()), (int) $row['renewal_order_id']);
        try {
            do_action('woocommerce_api_' . Keys::CALLBACK_ROUTE_LEGACY);
        } catch (RuntimeException $e) {
            $answered = $e->getMessage();
        } finally {
            remove_filter('status_header', $stop, 10);
            SUPCheckout_Test_Php_Input::restore();
            list($_SERVER, $_GET, $_POST, $_REQUEST) = $before;
        }
        supcheckout_cert_assert($answered === 'answered 200', 'the notification is answered: ' . $answered);
        return $signature;
    };
    $settings_name = Keys::settings_option_names()[0];
    $settings = get_option($settings_name);
    $stock_minutes = get_option('woocommerce_hold_stock_minutes');
    update_option('woocommerce_hold_stock_minutes', '1');
    $right = array('hmac_signature_key' => 'test-secret', 'test_mode' => 'no') + (array) $settings;
    foreach (array(
        'no API key' => array('api_key', '', '', 'person'),
        'no Secret Key' => array('hmac_signature_key', '', '', 'run'),
        'INVALID_SIGNATURE' => array('hmac_signature_key', 'wrong', 'INVALID_SIGNATURE', 'run'),
        'a plain 401' => array('api_key', 'wrong', 'Unauthenticated.', 'run'),
    ) as $case => list($field, $value, $message, $by)) {
        list($parent, $row) = $charged();
        $right['api_key'] = $api_key;
        $renewal_id = (int) $row['renewal_order_id'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $GLOBALS['wpdb']->update(CycleClaim::table_name(), array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)), array('cycle_key' => $row['cycle_key']));
        $payment = 'pay-keys-' . $row['track_id'];
        update_option($settings_name, array($field => $value) + $right);
        $property = $field === 'api_key' ? 'apiKey' : 'hmacSecret';
        $gateway()->$property = $value;
        $refusal = $message;
        $signature = $deliver($row, $case !== 'no API key');
        supcheckout_cert_assert($signature === ($case === 'no API key' ? 'unsigned' : ($field === 'api_key' ? 'valid' : ($value === '' ? 'not_checked' : 'mismatch'))), $case . ': the signature is judged with the saved key: ' . $signature);
        $renewal = wc_get_order($renewal_id);
        $renewal->set_date_created(time() - 3600);
        $renewal->save();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET post_modified = %s, post_modified_gmt = %s WHERE ID = %d', $GLOBALS['wpdb']->posts, '2020-01-01 00:00:00', '2020-01-01 00:00:00', $renewal_id));
        wc_cancel_unpaid_orders();
        supcheckout_cert_assert(wc_get_order($renewal_id)->get_status() === 'on-hold', $case . ': the renewal order waits, also after the job for unpaid orders');
        do_action(RenewalSettlement::JOB, $row['cycle_key']);
        $held = $claim($parent);
        supcheckout_cert_assert($held['state'] === 'held' && $held['hold_reason'] === 'result_unknown' && $held['track_id'] === null, $case . ': the claim is held: ' . wp_json_encode($held));
        supcheckout_cert_assert(RenewalReview::check($parent, $row['cycle_key']) === ($message === 'Unauthenticated.' ? RenewalReview::NOT_FINAL : RenewalReview::NOT_ASKED), $case . ': a check says why');
        supcheckout_cert_assert(Keys::read_order_meta(wc_get_order($renewal_id), '_simplixpay_upayments_unverified_track_v1') === $row['track_id'], $case . ': the notification is kept');

        $refusal = '';
        as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
        update_option($settings_name, $right);
        $gateway();
        supcheckout_cert_assert(as_has_scheduled_action(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout'), $case . ': the correction schedules a run');
        $says($row, 'CAPTURED', $payment);
        $status['isTerminalStatus'] = $by === 'run';
        as_unschedule_all_actions(RenewalSettlement::JOB, array('cycle_key' => $row['cycle_key']));
        $before = $asked;
        do_action(ReconciliationSweep::HOOK, 'credentials');
        supcheckout_cert_assert($asked === $before + 1 && wc_get_order($renewal_id)->is_paid() === ($by === 'run'), $case . ': the run asks once, and only a final capture pays: ' . ($asked - $before));
        if ($by === 'run') {
            supcheckout_cert_assert(as_has_scheduled_action(RenewalSettlement::JOB, array('cycle_key' => $row['cycle_key'])), $case . ': the settlement of its cycle is queued');
            do_action(RenewalSettlement::JOB, $row['cycle_key']);
        } else {
            $status['isTerminalStatus'] = true;
            supcheckout_cert_assert(RenewalReview::close($parent, $row['cycle_key']) === RenewalReview::PAID, $case . ': closing finds the payment');
        }
        $ended = $claim($parent);
        supcheckout_cert_assert($ended['state'] === 'resolved' && $ended['payment_id'] === $payment && wc_get_order($renewal_id)->get_transaction_id() === $payment, $case . ': the cycle ends with that payment: ' . wp_json_encode($ended));
        supcheckout_cert_assert($pass($parent) === 'not_due', $case . ': and is not charged again');
    }
    as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
    if ($settings === false) {
        delete_option($settings_name);
    } else {
        update_option($settings_name, $settings);
    }
    update_option('woocommerce_hold_stock_minutes', $stock_minutes);

    // --- A notification with a made-up track, while UPayments did not answer ---
    list($parent, $row) = $charged();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    $GLOBALS['wpdb']->update(CycleClaim::table_name(), array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)), array('cycle_key' => $row['cycle_key']));
    $status = null;
    PaymentLifecycle::route_callback($gateway(), wc_get_order((int) $row['renewal_order_id']), 'made-up', $row['provider_order_id'], 'webhook');
    $says(array('track_id' => 'made-up', 'provider_order_id' => 'somebody-else') + $row, 'CAPTURED', 'pay-made-up');
    do_action(RenewalSettlement::JOB, $row['cycle_key']);
    $renewal = wc_get_order((int) $row['renewal_order_id']);
    supcheckout_cert_assert($claim($parent)['hold_reason'] === 'result_unknown' && $claim($parent)['track_id'] === null && $renewal->get_status() === 'on-hold' && (string) Keys::read_order_meta($renewal, 'UPayments_TrackID') === '' && (string) Keys::read_order_meta($renewal, '_simplixpay_upayments_unverified_track_v1') === '', 'a made-up track decides nothing and is not kept: ' . wp_json_encode($claim($parent)));
    $says($row, 'NOT CAPTURED', 'pay-real');
    PaymentLifecycle::route_callback($gateway(), $renewal, $row['track_id'], $row['provider_order_id'], 'webhook');
    supcheckout_cert_assert(RenewalReview::check($parent, $row['cycle_key']) === RenewalReview::DECLINED && $claim($parent)['state'] === 'resolved', 'the real notification still ends the cycle');

    // --- Only the kept notification has the track, and it cannot be kept now ---
    /** A charge whose answer was lost, and whose notification UPayments could not be asked about. */
    $without_track = static function () use ($charged, $gateway, &$status) {
        list($parent, $row) = $charged();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $GLOBALS['wpdb']->update(CycleClaim::table_name(), array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)), array('cycle_key' => $row['cycle_key']));
        $status = null;
        PaymentLifecycle::route_callback($gateway(), wc_get_order((int) $row['renewal_order_id']), $row['track_id'], $row['provider_order_id'], 'webhook');
        wp_clear_scheduled_hook(Keys::cron_hook('simplixpay_upayments_reconcile_order'), array((int) $row['renewal_order_id']));
        return array($parent, $row);
    };
    // Another process has the order while UPayments answers with a capture that is not final.
    list($parent, $row) = $without_track();
    $renewal_id = (int) $row['renewal_order_id'];
    $says($row, 'CAPTURED', 'pay-busy');
    $status['isTerminalStatus'] = false;
    $lock = null;
    $meanwhile = static function () use (&$lock, $renewal_id) { $lock = OrderLock::acquire($renewal_id); };
    supcheckout_cert_assert(RenewalReview::check($parent, $row['cycle_key']) === RenewalReview::GONE && $lock !== null, 'a check while the order is busy says nothing about a payment');
    supcheckout_cert_assert($claim($parent)['state'] === 'dispatching' && $claim($parent)['hold_reason'] === null, 'and holds nothing');
    $meanwhile = null;
    OrderLock::release($renewal_id, $lock);
    supcheckout_cert_assert(RenewalReview::check($parent, $row['cycle_key']) === RenewalReview::NOT_FINAL, 'then the capture is not final');
    CycleClaim::mark_held($row['cycle_key'], $row['owner_token'], null, null, 'result_unknown');
    supcheckout_cert_assert(RenewalReview::close($parent, $row['cycle_key']) === RenewalReview::CLOSED_UNCONFIRMED, 'and the merchant can close it');
    // Another plugin stops every save of the order, with an error WooCommerce catches or does not.
    foreach (array(Exception::class, Error::class) as $kind) {
        list($parent, $row) = $without_track();
        $renewal_id = (int) $row['renewal_order_id'];
        $says($row, 'CAPTURED', 'pay-unsaved-' . $row['track_id']);
        $stop = static function ($order) use ($renewal_id, $kind) {
            if ((int) $order->get_id() === $renewal_id) {
                throw new $kind('another plugin');
            }
        };
        $completed = did_action('woocommerce_payment_complete');
        add_action('woocommerce_before_order_object_save', $stop);
        foreach (array('check', 'close', 'close') as $do) {
            $found = RenewalReview::$do($parent, $row['cycle_key']);
            supcheckout_cert_assert($found === RenewalReview::NOT_SAVED, $kind . ': a final payment that cannot be saved is told and not closed: ' . $do . ' ' . $found);
        }
        $held = $claim($parent);
        supcheckout_cert_assert($held['state'] === 'held' && $held['hold_reason'] === 'result_unknown' && $held['track_id'] === null, $kind . ': held without a proven track: ' . wp_json_encode($held));
        supcheckout_cert_assert(did_action('woocommerce_payment_complete') === $completed && !wc_get_order($renewal_id)->is_paid(), $kind . ': no payment is announced that is not saved');
        remove_action('woocommerce_before_order_object_save', $stop);
        supcheckout_cert_assert(RenewalReview::close($parent, $row['cycle_key']) === RenewalReview::PAID && wc_get_order($renewal_id)->is_paid() && $claim($parent)['state'] === 'resolved', $kind . ': once it can be saved, closing records it');
    }
    // Another amount is told as what it is.
    list($parent, $row) = $without_track();
    $says($row, 'CAPTURED', 'pay-amount');
    $status['total_price'] = '9.000';
    supcheckout_cert_assert(RenewalReview::check($parent, $row['cycle_key']) === RenewalReview::OTHER_PAYMENT && $claim($parent)['hold_reason'] === 'other_payment', 'another amount does not match this renewal');

    // --- More orders wait than one run after a key correction can ask about ---
    $renewals = array($without_track(), $without_track());
    $waiting = array();
    /** An ordinary order whose notification was kept, and which UPayments confirms as paid. */
    $kept = static function ($number, $order_status) use ($product, &$created, &$statuses) {
        $order = wc_create_order(array('status' => $order_status));
        $order->add_product($product, 1);
        $order->set_payment_method(Keys::gateway_id());
        $order->set_currency('KWD');
        $order->calculate_totals();
        $order->set_date_created(time() - 7200 + $number);
        $track = 'track-kept-' . $order->get_id();
        foreach (array('UPayments_order_id' => 'kept-' . $order->get_id(), '_simplixpay_upayments_unverified_track_v1' => $track, '_simplixpay_upayments_unverified_requested_v1' => 'kept-' . $order->get_id()) as $key => $value) {
            Keys::update_order_meta($order, $key, $value);
        }
        // An hourly run with the wrong API key has counted it already.
        $order->update_meta_data('_supcheckout_sweep_checked_at_v1', time() - 60);
        $order->save();
        $created[] = $order;
        $statuses[$track] = array('result' => 'CAPTURED', 'track_id' => $track, 'merchant_requested_order_id' => 'kept-' . $order->get_id(), 'reference' => (string) $order->get_id(),
            'total_price' => $order->get_total(), 'currency_type' => 'KWD', 'payment_id' => 'pay-' . $track, 'payment_type' => 'knet', 'isTerminalStatus' => true);
        return $order->get_id();
    };
    foreach (range(1, 12) as $number) {
        $waiting[] = $kept($number, $number > 9 ? 'failed' : 'pending');
    }
    foreach ($renewals as list(, $row)) {
        $says($row, 'CAPTURED', 'pay-chain-' . $row['track_id']);
        $statuses[$row['track_id']] = $status;
        $waiting[] = (int) $row['renewal_order_id'];
    }
    $alone = wc_create_order(array('status' => 'on-hold'));
    $alone->set_payment_method(Keys::gateway_id());
    Keys::update_order_meta($alone, 'UPayments_order_id', 'alone');
    Keys::update_order_meta($alone, '_simplixpay_upayments_unverified_track_v1', 'track-alone');
    Keys::update_order_meta($alone, '_simplixpay_upayments_unverified_requested_v1', 'alone');
    $alone->save();
    $created[] = $alone;
    $runs = static function ($kind) {
        return count(as_get_scheduled_actions(array('hook' => ReconciliationSweep::HOOK, 'args' => array($kind), 'group' => 'supcheckout', 'status' => 'pending'), 'ids'));
    };
    $paid = static function () use (&$waiting) {
        return array_values(array_filter($waiting, static function ($id) { return wc_get_order($id)->is_paid(); }));
    };
    $before = $asked;
    ReconciliationSweep::schedule_credential_check();
    supcheckout_cert_assert(array($runs('credentials'), $runs('credentials_rest')) === array(1, 0), 'the correction schedules one run');
    as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
    do_action(ReconciliationSweep::HOOK, 'credentials');
    supcheckout_cert_assert($paid() === array_slice($waiting, 0, 10) && $asked === $before + 10, 'the first run asks about ten: ' . wp_json_encode($paid()));
    supcheckout_cert_assert(array($runs('credentials'), $runs('credentials_rest')) === array(0, 1), 'and one more run waits');
    ReconciliationSweep::schedule_credential_check();
    supcheckout_cert_assert(array($runs('credentials'), $runs('credentials_rest')) === array(1, 0), 'a new change replaces it');
    as_unschedule_all_actions(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout');
    do_action(ReconciliationSweep::HOOK, 'credentials_rest');
    supcheckout_cert_assert($paid() === $waiting && $asked === $before + 14, 'the next one asks about the rest, renewals last, each order once: ' . ($asked - $before));
    supcheckout_cert_assert(array($runs('credentials'), $runs('credentials_rest')) === array(0, 0), 'and none waits any more');
    supcheckout_cert_assert(wc_get_order($alone->get_id())->get_status() === 'on-hold', 'an ordinary order on hold is left alone');
    foreach ($renewals as list($parent, $row)) {
        do_action(RenewalSettlement::JOB, $row['cycle_key']);
        supcheckout_cert_assert($claim($parent)['state'] === 'resolved' && $claim($parent)['payment_id'] === 'pay-chain-' . $row['track_id'], 'the cycle of the renewal ends with its payment');
    }

    // Another plugin stops two of thirteen orders from being saved: each is asked about once.
    $api_key = 'test-key-' . wp_generate_password(8, false);
    $gateway();
    $waiting = array_map(static function ($number) use ($kept) { return $kept($number, 'pending'); }, range(1, 13));
    $blocked = array($waiting[0], $waiting[4]);
    $stop = static function ($order) use ($blocked) {
        if (in_array((int) $order->get_id(), $blocked, true)) {
            throw new Exception('another plugin');
        }
    };
    add_action('woocommerce_before_order_object_save', $stop);
    $before = $asked;
    do_action(ReconciliationSweep::HOOK, 'credentials');
    supcheckout_cert_assert($asked === $before + 10 && $runs('credentials_rest') === 1, 'the first run asks about ten, and the next one waits');
    supcheckout_cert_assert(get_option('supcheckout_credentials_checked_since')['blocked'] === $blocked, 'the two are remembered: ' . wp_json_encode(get_option('supcheckout_credentials_checked_since')));
    do_action(ReconciliationSweep::HOOK, 'credentials_rest');
    supcheckout_cert_assert($asked === $before + 13 && $runs('credentials_rest') === 0, 'the next one asks only about the three others, and is the last: ' . ($asked - $before));
    remove_action('woocommerce_before_order_object_save', $stop);
    supcheckout_cert_assert($paid() === array_values(array_diff($waiting, $blocked)), 'all others are paid');
    do_action(ReconciliationSweep::HOOK, 'credentials');
    supcheckout_cert_assert($asked === $before + 15 && $paid() === $waiting && $runs('credentials_rest') === 0, 'another change asks about the two again');

    // Another process begins a newer chain while this run waits for UPayments.
    $waiting = array($kept(1, 'pending'), $kept(2, 'pending'));
    $before = $asked;
    $meanwhile = static function () {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
        $wpdb->update($wpdb->options, array('option_value' => serialize(array('since' => time() + 90, 'blocked' => array()))), array('option_name' => 'supcheckout_credentials_checked_since'));
    };
    do_action(ReconciliationSweep::HOOK, 'credentials');
    $meanwhile = null;
    supcheckout_cert_assert($asked === $before + 1 && $runs('credentials_rest') === 1, 'the old run asks nothing more, and leaves the next run waiting: ' . ($asked - $before) . ' ' . $runs('credentials_rest'));

    ReconciliationSweep::unschedule();
    supcheckout_cert_assert(get_option('supcheckout_credentials_checked_since', false) === false, 'a deactivation leaves nothing of it');

    // --- A lost check, with automatic charges and subscriptions switched off ---
    list($parent, $row) = $charged();
    $jobs = array('cycle_key' => $row['cycle_key']);
    as_unschedule_all_actions(RenewalSettlement::JOB, $jobs);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
    $GLOBALS['wpdb']->update(CycleClaim::table_name(), array('next_verify_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)), array('cycle_key' => $row['cycle_key']));
    foreach (array('yes', 'no') as $setting) {
        as_unschedule_all_actions(RenewalSettlement::JOB, $jobs);
        $gateway()->settings['enable_subscriptions'] = $setting;
        Scheduler::process();
        supcheckout_cert_assert(as_has_scheduled_action(RenewalSettlement::JOB, $jobs), 'the hourly tick finds the sent charge, subscriptions: ' . $setting);
    }
    $says($row, 'CAPTURED', 'pay-runtime-3');
    $check($row);
    supcheckout_cert_assert($claim($parent)['payment_id'] === 'pay-runtime-3' && !RenewalSettlement::has_open_charge(), 'and it is settled');

    // --- The payment ID of another order ---
    list($parent, $row) = $charged();
    $says($row, 'CAPTURED', 'pay-runtime-1');
    $check($row);
    supcheckout_cert_assert($claim($parent)['state'] === 'held' && $claim($parent)['hold_reason'] === 'other_payment', 'a payment of another order is not used: ' . wp_json_encode($claim($parent)));
    supcheckout_cert_assert(wc_get_order((int) $row['renewal_order_id'])->get_status() === 'on-hold', 'and pays nothing');

    // --- A decline ---
    list($parent, $row) = $charged();
    $says($row, 'NOT CAPTURED', 'pay-runtime-4');
    $check($row);
    $ended = $claim($parent);
    supcheckout_cert_assert($ended['state'] === 'resolved' && $ended['payment_id'] === null && wc_get_order((int) $row['renewal_order_id'])->get_status() === 'failed', 'a final decline ends the cycle: ' . wp_json_encode($ended));
    supcheckout_cert_assert($pass($parent) === 'not_due', 'and the period is not charged again');

    // --- What the merchant sees and does ---
    list($parent, $row) = $charged();
    $status = array();
    CycleClaim::mark_held($row['cycle_key'], $row['owner_token'], null, null, 'result_unknown');
    $screen = static function ($id) {
        ob_start();
        RenewalReviewBox::render(wc_get_order($id));
        RenewalReviewBox::render_forms();
        return (string) ob_get_clean();
    };
    wp_set_current_user(0);
    supcheckout_cert_assert($screen($parent) === '', 'nobody else sees the box');
    $manager = (int) wp_insert_user(array('user_login' => 'manager-' . wp_generate_password(8, false, false), 'user_pass' => wp_generate_password(16), 'user_email' => 'manager-' . strtolower(wp_generate_password(6, false, false)) . '@example.invalid', 'display_name' => 'Store Manager', 'role' => 'shop_manager'));
    wp_set_current_user($manager);
    $html = $screen($parent);
    supcheckout_cert_assert(strpos($html, 'value="check"') !== false && strpos($html, 'value="close"') !== false && strpos($html, $row['track_id']) !== false, 'a shop manager sees the held renewal');
    $location = '';
    $redirect = static function ($to) use (&$location) {
        $location = $to;
        throw new RuntimeException('redirected');
    };
    add_filter('wp_redirect', $redirect, 1);
    $_POST = array('order_id' => (string) $parent, 'cycle_key' => $row['cycle_key'], 'decision' => 'close', 'confirm' => 'yes', '_supcheckout_nonce' => wp_create_nonce(RenewalReviewBox::ACTION . '_' . $row['cycle_key']));
    $_REQUEST = $_POST;
    try {
        RenewalReviewBox::handle();
    } catch (RuntimeException $e) {
        supcheckout_cert_assert($e->getMessage() === 'redirected', 'the click ends with a redirect: ' . $e->getMessage());
    } finally {
        remove_filter('wp_redirect', $redirect, 1);
        $_POST = array();
        $_REQUEST = array();
    }
    supcheckout_cert_assert(strpos($location, 'supcheckout_renewal=closed_unconfirmed') !== false, 'the renewal is closed: ' . $location);
    $ended = $claim($parent);
    supcheckout_cert_assert($ended['state'] === 'resolved' && $ended['payment_id'] === null && strtotime($ended['period_end_gmt'] . ' UTC') > time(), 'its cycle is over: ' . wp_json_encode($ended));
    supcheckout_cert_assert(wc_get_order((int) $row['renewal_order_id'])->get_status() === 'failed', 'its order is not paid');
    $notes = array_values(array_filter(wc_get_order_notes(array('order_id' => $parent)), static function ($note) {
        return $note->added_by === 'Store Manager';
    }));
    supcheckout_cert_assert(count($notes) === 1, 'one note names who closed it');
    supcheckout_cert_assert($pass($parent) === 'not_due', 'nothing is charged after it');
    supcheckout_cert_assert($screen($parent) === '', 'and the box is gone');
    supcheckout_cert_assert(RenewalReview::close($parent, $row['cycle_key']) === RenewalReview::GONE, 'a second click changes nothing');

    supcheckout_cert_assert(count($posts) === 20, 'twenty subscriptions, twenty charges: ' . count($posts));
} finally {
    global $wpdb;
    wp_set_current_user($user_before);
    as_unschedule_all_actions(RenewalSettlement::JOB);
    foreach (array_filter($created) as $object) {
        if ($object instanceof WC_Order) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- disposable certification database only
            $wpdb->delete(CycleClaim::table_name(), array('parent_order_id' => $object->get_id()));
        }
        $object->delete(true);
    }
    if ($manager > 0) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($manager);
    }
    foreach ($timezone as $name => $value) {
        update_option($name, $value);
    }
    remove_filter('pre_http_request', $http, 10);
}
echo "Renewal Settlement Runtime Certification: PASS\n";
