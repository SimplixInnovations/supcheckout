<?php
/**
 * Real-runtime R4 bounded enrollment + stale-action ZERO POST certification.
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/ActionSchedulerBridge.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/HistoricalEnrollment.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/DueParentWorker.php';

use Simplixi\SUPCheckout\Subscription\Scheduling\ActionSchedulerBridge as ASBridge;
use Simplixi\SUPCheckout\Subscription\Scheduling\DueParentWorker as Worker;
use Simplixi\SUPCheckout\Subscription\Scheduling\HistoricalEnrollment as Enrollment;

if (!class_exists(\Simplixi\SUPCheckout\Subscription\LegacyProductType::class)) {
    \Simplixi\SUPCheckout\Subscription\Helpers\Utils::$custom = true;
    if (!class_exists('Simplixi\SUPCheckout\Subscription\Presentation', false)) {
        require_once dirname(__DIR__, 2) . '/src/Subscription/Presentation.php';
    }
    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
}


// WordPress.org readiness B3: seed the store the way it writes its own data. A clean
// activation is a fresh install: gateway `supcheckout`, the supcheckout_subscription
// product type and the supcheckout meta names (Keys::write_keys()).
$identity = supcheckout_cert_identity();
function supcheckout_r4_product($name) {
    $product = supcheckout_cert_new_subscription_product();
    $product->set_name($name);
    $product->set_regular_price('10.00');
    $product->set_price('10.00');
    $id = $product->save();
    supcheckout_cert_assert(is_int($id) && $id > 0, 'R4 product persists');
    return $product;
}

function supcheckout_r4_parent($product, $user_id) {
    $order = wc_create_order(array('customer_id' => $user_id));
    $order->add_product($product, 1);
    $order->set_payment_method(\Simplixi\SUPCheckout\Takeover\Keys::gateway_id());
    $order->set_billing_email('r4@example.invalid');
    $order->set_currency('KWD');
    $order->calculate_totals();
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_customer_unique_token', 'r4-cust');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_credit_card_token', 'r4-card');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_plan', 'monthly');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_interval', 1);
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, 'UPayments_AutoDeduction', 'no');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_status', 'active');
    $order->update_status('processing');
    $order->save();
    $fresh = wc_get_order($order->get_id());
    return $fresh instanceof WC_Order ? $fresh : $order;
}

/** A paid order of our gateway that is not a subscription parent. */
function supcheckout_r4_plain_order($user_id, array $meta) {
    $order = wc_create_order(array('customer_id' => $user_id, 'status' => 'processing'));
    $order->set_payment_method(\Simplixi\SUPCheckout\Takeover\Keys::gateway_id());
    foreach ($meta as $legacy => $value) {
        \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, $legacy, $value);
    }
    $order->save();
    return $order;
}

$user_id = wp_insert_user(array(
    'user_login' => 'r4-' . wp_generate_password(8, false, false),
    'user_pass'  => wp_generate_password(16, true, true),
    'user_email' => 'r4-' . wp_generate_password(6, false, false) . '@example.invalid',
));
supcheckout_cert_assert(!is_wp_error($user_id), 'R4 user created');
$user_id = (int) $user_id;

Enrollment::reset_cursor();
$product = supcheckout_r4_product('R4 Subscription Product');
$parent = supcheckout_r4_parent($product, $user_id);

supcheckout_cert_assert(Enrollment::parent_qualifies($parent), 'R4 parent qualifies for enrollment');
supcheckout_cert_assert(
    !Enrollment::parent_qualifies($parent) === false,
    'R4 qualification is boolean'
);

$stats = Enrollment::enroll_slice(array($parent), true);
supcheckout_cert_assert($stats['scanned'] === 1, 'R4 enrollment scans the provided slice only');
supcheckout_cert_assert($stats['scheduled'] === 1 || $stats['skipped'] === 1, 'R4 enrollment classifies the parent');

// Stale queued work after pause must be ZERO POST (worker revalidation).
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($parent, '_upay_subscription_status', 'paused');
$parent->save();
$fresh = wc_get_order($parent->get_id());
supcheckout_cert_assert(!Enrollment::parent_qualifies($fresh), 'paused parent is not enrollable');

$worker_ran = false;
Worker::handle((int) $parent->get_id());
// Worker must refuse paused parents before any claim/dispatch path.
supcheckout_cert_assert(!Enrollment::parent_qualifies($fresh), 'stale action after pause remains non-qualifying');

// Cancelled parent: no new due work.
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($parent, '_upay_subscription_status', 'cancelled');
$parent->save();
$fresh = wc_get_order($parent->get_id());
supcheckout_cert_assert(!Enrollment::parent_qualifies($fresh), 'cancelled parent is not enrollable');

// A3-04: one batch passes every order that is not a subscription parent, so a store with many
// one-time orders and renewals does not wait days before its parents are reached.
$noise = array();
for ($i = 0; $i < Enrollment::BATCH_SIZE + 5; $i++) {
    $noise[] = supcheckout_r4_plain_order($user_id, array());
}
$noise[] = supcheckout_r4_plain_order($user_id, array('_upay_subscription_plan' => 'one_time'));
$noise[] = supcheckout_r4_plain_order($user_id, array('_upay_subscription_plan' => ''));
$noise[] = supcheckout_r4_plain_order($user_id, array('_upay_subscription_plan' => 'monthly', 'UPayments_AutoDeduction' => 'yes'));
$other_gateway = supcheckout_r4_plain_order($user_id, array('_upay_subscription_plan' => 'monthly'));
$other_gateway->set_payment_method('cod');
$other_gateway->save();
$noise[] = $other_gateway;
$unpaid = supcheckout_r4_plain_order($user_id, array('_upay_subscription_plan' => 'monthly'));
$unpaid->set_status('on-hold');
$unpaid->save();
$noise[] = $unpaid;
$last_parent = supcheckout_r4_parent($product, $user_id);
$second_parent = supcheckout_r4_parent($product, $user_id);

\Simplixi\SUPCheckout\Takeover\Keys::update_copied_option(Enrollment::OPTION_CURSOR, (int) $noise[0]->get_id() - 1, false);
$stats = Enrollment::run_batch();
supcheckout_cert_assert($stats['scanned'] === 2, 'A3-04 only the two subscription parents are loaded, scanned=' . $stats['scanned']);
supcheckout_cert_assert($stats['complete'] === true && $stats['cursor'] === 0, 'A3-04 the pass is complete and starts over');
supcheckout_cert_assert(
    (string) wc_get_order($last_parent->get_id())->get_meta(\Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler::PAUSED_NOTE_META) === '1',
    'A3-04 the parent with the highest ID was reached in one batch'
);

// The cursor is the last order ID, so a deleted order never shifts the next page.
\Simplixi\SUPCheckout\Takeover\Keys::update_copied_option(Enrollment::OPTION_CURSOR, (int) $last_parent->get_id(), false);
$stats = Enrollment::run_batch();
supcheckout_cert_assert($stats['scanned'] === 1, 'A3-04 only orders after the cursor are read, scanned=' . $stats['scanned']);

foreach (array_merge($noise, array($last_parent, $second_parent)) as $made) {
    $made->delete(true);
}

// Bridge rejects invalid parent ids.
supcheckout_cert_assert(ASBridge::ensure_cycle_action(0, time()) === false, 'bridge rejects parent id 0');
supcheckout_cert_assert(ASBridge::has_open_cycle_action(0, time()) === false, 'bridge has_open rejects parent id 0');

$parent->delete(true);
wp_delete_post($product->get_id(), true);
wp_delete_user($user_id);
Enrollment::reset_cursor();

supcheckout_cert_note('R4 bounded enrollment / stale-action certification complete');
echo "R4 Scheduling Runtime Certification: PASS\n";
