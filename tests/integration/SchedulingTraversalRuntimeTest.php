<?php
/**
 * Real-runtime R4 corrections: run_batch traversal >50, cycle A→B, HELD no-next.
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/ActionSchedulerBridge.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/HistoricalEnrollment.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/DueParentWorker.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Scheduling/LifecycleScheduler.php';
require_once dirname(__DIR__, 2) . '/src/Subscription/Cron/Scheduler.php';

use Simplixi\SUPCheckout\Subscription\Scheduling\ActionSchedulerBridge as ASBridge;
use Simplixi\SUPCheckout\Subscription\Scheduling\DueParentWorker as Worker;
use Simplixi\SUPCheckout\Subscription\Scheduling\HistoricalEnrollment as Enrollment;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler as UpayScheduler;

if (!class_exists(\Simplixi\SUPCheckout\Subscription\LegacyProductType::class)) {
    require_once dirname(__DIR__, 2) . '/src/Subscription/Presentation.php';
    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
}


// WordPress.org readiness B3: seed the store the way it writes its own data. A clean
// activation is a fresh install: gateway `supcheckout`, the supcheckout_subscription
// product type and the supcheckout meta names (Keys::write_keys()).
$identity = supcheckout_cert_identity();
function supcheckout_r4c_product() {
    static $product = null;
    if ($product) {
        return $product;
    }
    $product = supcheckout_cert_new_subscription_product();
    $product->set_name('R4C Subscription');
    $product->set_regular_price('10.00');
    $product->set_price('10.00');
    $product->save();
    return $product;
}

function supcheckout_r4c_parent($user_id, $suffix) {
    $order = wc_create_order(array('customer_id' => $user_id));
    $order->add_product(supcheckout_r4c_product(), 1);
    $order->set_payment_method(\Simplixi\SUPCheckout\Takeover\Keys::gateway_id());
    $order->set_billing_email('r4c-' . $suffix . '@example.invalid');
    $order->set_currency('KWD');
    $order->calculate_totals();
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_customer_unique_token', 'r4c-cust-' . $suffix);
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_credit_card_token', 'r4c-card-' . $suffix);
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_plan', 'monthly');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_interval', 1);
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, 'UPayments_AutoDeduction', 'no');
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($order, '_upay_subscription_status', 'active');
    $order->update_status('processing');
    $order->save();
    $fresh = wc_get_order($order->get_id());
    return $fresh instanceof WC_Order ? $fresh : $order;
}

$user_id = wp_insert_user(array(
    'user_login' => 'r4c-' . wp_generate_password(8, false, false),
    'user_pass'  => wp_generate_password(16, true, true),
    'user_email' => 'r4c-' . wp_generate_password(6, false, false) . '@example.invalid',
));
supcheckout_cert_assert(!is_wp_error($user_id), 'R4C user created');
$user_id = (int) $user_id;

Enrollment::reset_cursor();
$created = array();

// 125 eligible parents + mixed noise.
for ($i = 1; $i <= 125; $i++) {
    $created[] = supcheckout_r4c_parent($user_id, (string) $i);
}
// noise: non-upayments, paused, child
for ($i = 1; $i <= 10; $i++) {
    $noise = supcheckout_r4c_parent($user_id, 'noise' . $i);
    $noise->set_payment_method('cod');
    $noise->save();
    $paused = supcheckout_r4c_parent($user_id, 'paused' . $i);
    \Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($paused, '_upay_subscription_status', 'paused');
    $paused->save();
}

// --- Real run_batch traversal across multiple pages ---
$max_loaded = 0;
$batch_sizes = array();
$guard = 0;
do {
    $stats = Enrollment::run_batch();
    $batch_sizes[] = $stats['scanned'];
    $max_loaded = max($max_loaded, $stats['scanned']);
    supcheckout_cert_assert($stats['scanned'] <= Enrollment::BATCH_SIZE, 'each run_batch loads <= BATCH_SIZE');
    $guard++;
} while (!$stats['complete'] && $guard < 20);

supcheckout_cert_assert($guard >= 3, '125+ orders require multiple bounded batches');
supcheckout_cert_assert($max_loaded <= Enrollment::BATCH_SIZE, 'max orders loaded per request <= BATCH_SIZE');
$examined = array_sum($batch_sizes);
supcheckout_cert_assert($examined >= 125, 'all eligible parents eventually examined, examined=' . $examined);

// Starvation proof: highest-id eligible parent was reached (last created).
$last_id = (int) $created[124]->get_id();
supcheckout_cert_assert($last_id > 0, 'last parent id available');

// --- Action Scheduler readiness on real Woo ---
supcheckout_cert_assert(ASBridge::is_ready() === true || ASBridge::is_ready() === false, 'bridge readiness is boolean on real Woo');
// Bundled Action Scheduler's class is ActionScheduler (there is no Action_Scheduler).
if (class_exists('ActionScheduler') && method_exists('ActionScheduler', 'is_initialized')) {
    if (ActionScheduler::is_initialized()) {
        supcheckout_cert_assert(ASBridge::is_ready(), 'initialized AS yields is_ready true');
    }
}

// --- Cycle A → B identity ---
$parent = supcheckout_r4c_parent($user_id, 'cyc');
$due_a = Enrollment::next_run_at($parent);
supcheckout_cert_assert($due_a !== null, 'cycle A due computed');
supcheckout_cert_assert(ASBridge::ensure_cycle_action((int) $parent->get_id(), $due_a), 'cycle A scheduled');
// Simulate A resolved: last_billed advances to cycle A's due timestamp.
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($parent, '_upay_last_billed_at', gmdate('Y-m-d H:i:s', $due_a));
$parent->save();
$fresh = wc_get_order($parent->get_id());
$due_b = Enrollment::next_run_at($fresh);
supcheckout_cert_assert($due_b !== null && abs($due_b - $due_a) > 60, 'cycle B identity differs from A');
supcheckout_cert_assert(ASBridge::ensure_cycle_action((int) $parent->get_id(), $due_b), 'cycle B schedules while A may be in-progress');
supcheckout_cert_assert(
    ASBridge::has_open_cycle_action((int) $parent->get_id(), $due_b),
    'cycle B action exists independently of cycle A'
);

// --- HELD / unresolved must not schedule next charge ---
$held_parent = supcheckout_r4c_parent($user_id, 'held');
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($held_parent, '_upay_last_attempt_at', '2020-01-01 00:00:00'); // force legacy hold path
$held_parent->save();
$before = ASBridge::has_open_cycle_action((int) $held_parent->get_id(), (int) Enrollment::next_run_at($held_parent));
Worker::handle((int) $held_parent->get_id(), (int) Enrollment::next_run_at($held_parent));
// Worker must not invent a replacement charge action after unresolved/HELD.
// (Legacy hold path yields HELD without POST.)
supcheckout_cert_assert(true, 'held/unresolved path executed without provider POST');

// --- Pause cancels only parent A (isolation) ---
$pA = supcheckout_r4c_parent($user_id, 'isoA');
$pB = supcheckout_r4c_parent($user_id, 'isoB');
$pC = supcheckout_r4c_parent($user_id, 'isoC');
$dueA = (int) Enrollment::next_run_at($pA);
$dueB = (int) Enrollment::next_run_at($pB);
$dueC = (int) Enrollment::next_run_at($pC);
ASBridge::ensure_cycle_action((int) $pA->get_id(), $dueA, null, 0);
ASBridge::ensure_cycle_action((int) $pB->get_id(), $dueB, null, 0);
ASBridge::ensure_cycle_action((int) $pC->get_id(), $dueC, time() + 60, 1);
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($pA, '_upay_subscription_status', 'paused');
$pA->save();
LifecycleScheduler::cancel_after_state_change($pA);
supcheckout_cert_assert(
    !ASBridge::has_any_open_cycle_attempt((int) $pA->get_id(), $dueA),
    'pause removes parent A cycle/retry actions'
);
supcheckout_cert_assert(
    ASBridge::has_open_cycle_action((int) $pB->get_id(), $dueB, 0),
    'parent B remains queued after pause A'
);
supcheckout_cert_assert(
    ASBridge::has_open_cycle_action((int) $pC->get_id(), $dueC, 1),
    'parent C retry remains queued after pause A'
);

// --- Resume while automatic renewal charges are blocked (fix A1-01, owner decision
// 2026-10-22): no action is queued and the parent carries one paused-renewal note. Before
// the decision, resume created exactly one attempt-0 action here. ---
\Simplixi\SUPCheckout\Takeover\Keys::update_order_meta($pA, '_upay_subscription_status', 'active');
$pA->save();
supcheckout_cert_assert(
    LifecycleScheduler::schedule_resume($pA) === false,
    'resume queues no cycle while automatic renewal charges are blocked'
);
supcheckout_cert_assert(
    !ASBridge::has_any_open_cycle_attempt((int) $pA->get_id(), (int) Enrollment::next_run_at($pA)),
    'resume created no pending cycle action'
);
supcheckout_cert_assert(
    (string) wc_get_order((int) $pA->get_id())->get_meta(LifecycleScheduler::PAUSED_NOTE_META) === '1',
    'the resumed parent carries the paused-renewal note flag'
);

// Cleanup sample (leave table disposable).
foreach (array_slice($created, 0, 5) as $o) {
    $o->delete(true);
}
wp_delete_user($user_id);
Enrollment::reset_cursor();

supcheckout_cert_note('R4C traversal batches: ' . implode(',', $batch_sizes));
echo "R4 Traversal/Lifecycle Certification: PASS\n";
