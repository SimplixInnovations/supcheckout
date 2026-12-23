<?php
/**
 * An automatic renewal on real WooCommerce, from the charge to its end: the job that asks
 * UPayments, a webhook that comes first, a decline, a payment that belongs to another order,
 * and what the merchant can do on the order screen. The gate is forced open by reflection;
 * production has no way to open it. No request leaves the store.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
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
$status = array();
$answer = static function ($code, array $data) {
    return array('headers' => array(), 'body' => wp_json_encode(array('status' => true, 'data' => $data)), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null);
};
$http = static function ($preempt, $args, $url) use (&$posts, &$charges, &$status, $answer) {
    if (strpos($url, 'retrieve-customer-cards') !== false) {
        return $answer(201, array('customerUniqueToken' => '12345678', 'customerCards' => array(array('token' => 'card-A', 'number' => '4111 11** **** 4242'))));
    }
    if (strpos($url, 'auto-deduct') !== false) {
        $charges++;
        $posts[] = $url;
        return $answer(200, array('trackId' => 'track-' . $charges));
    }
    if (strpos($url, 'get-payment-status') !== false) {
        return $answer(201, array('transaction' => $status));
    }
    return new WP_Error('blocked', 'No request leaves this test.');
};
add_filter('pre_http_request', $http, 10, 3);
$emails = array();
add_filter('woocommerce_email_enabled_new_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_processing_order', '__return_true');
add_filter('woocommerce_email_enabled_customer_completed_order', '__return_true');
add_action('woocommerce_email_sent', static function ($sent, $id) use (&$emails) {
    $emails[] = (string) $id;
}, 10, 2);

$gateway = static function () {
    $gateway = Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
    supcheckout_cert_assert(is_object($gateway), 'the gateway is registered as ' . Keys::gateway_id());
    $gateway->settings['enable_subscriptions'] = 'yes';
    $gateway->apiKey = 'test-key';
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
    $charged = static function () use ($product, $last_billed, $pass, $claim, &$created) {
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

    supcheckout_cert_assert(count($posts) === 9, 'nine subscriptions, nine charges: ' . count($posts));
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
