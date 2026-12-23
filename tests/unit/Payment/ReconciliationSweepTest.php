<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\OrderMetaQuery;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;

/**
 * Scheduling of the hourly safety-net sweep (A3-06, A1-06(c)) and the failed-order
 * selection rule (A1-06(b)). The sweep's order selection, rotation, missing-callback
 * note and per-order isolation run in tests/harness/provider-payment-lifecycle-harness.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReconciliationSweepTest extends TestCase {
    private const MARKER = 'supcheckout_sweep_ensured_at';
    private const FINAL_MARKER = '_supcheckout_provider_terminal_v1';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/reconciliation-sweep-stubs.php';
        \supcheckout_sweep_test_reset();
        \supcheckout_test_reset_wp_options();
        $GLOBALS['supcheckout_test_option_calls'] = array();
        $GLOBALS['supcheckout_test_action_calls'] = array();
    }

    public function test_ajax_and_heartbeat_requests_never_query_action_scheduler(): void {
        $GLOBALS['supcheckout_sweep_test']['ajax'] = true;

        ReconciliationSweep::ensure_scheduled();

        self::assertSame(0, $GLOBALS['supcheckout_sweep_test']['has_calls']);
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['schedule_calls']);
    }

    public function test_an_admin_request_ensures_the_action_once_then_throttles_for_twelve_hours(): void {
        ReconciliationSweep::ensure_scheduled();
        ReconciliationSweep::ensure_scheduled();

        self::assertSame(1, $GLOBALS['supcheckout_sweep_test']['has_calls'], 'the second admin request inside the window makes no Action Scheduler query');
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['schedule_calls']);
        list($timestamp, $interval, $hook, $args, $group) = $GLOBALS['supcheckout_sweep_test']['schedule_calls'][0];
        self::assertSame(array(3600, ReconciliationSweep::HOOK, array(), 'supcheckout'), array($interval, $hook, $args, $group));
        self::assertGreaterThan(time(), $timestamp);
        self::assertEqualsWithDelta(time(), (int) $GLOBALS['supcheckout_test_options'][self::MARKER], 5);
        self::assertContains(array('update', self::MARKER, $GLOBALS['supcheckout_test_options'][self::MARKER], false), $GLOBALS['supcheckout_test_option_calls'], 'the marker is not autoloaded');

        $GLOBALS['supcheckout_test_options'][self::MARKER] = time() - 12 * 3600 - 1;
        ReconciliationSweep::ensure_scheduled();
        self::assertSame(2, $GLOBALS['supcheckout_sweep_test']['has_calls'], 'the action is re-ensured once the window has passed');
    }

    public function test_an_existing_action_is_not_scheduled_twice(): void {
        $GLOBALS['supcheckout_sweep_test']['has_result'] = true;

        ReconciliationSweep::ensure_scheduled();

        self::assertSame(1, $GLOBALS['supcheckout_sweep_test']['has_calls']);
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['schedule_calls']);
        self::assertArrayHasKey(self::MARKER, $GLOBALS['supcheckout_test_options']);
    }

    public function test_a_refused_schedule_is_retried_on_the_next_request(): void {
        $GLOBALS['supcheckout_sweep_test']['schedule_result'] = 0;

        ReconciliationSweep::ensure_scheduled();
        ReconciliationSweep::ensure_scheduled();

        self::assertArrayNotHasKey(self::MARKER, $GLOBALS['supcheckout_test_options']);
        self::assertSame(2, $GLOBALS['supcheckout_sweep_test']['has_calls']);
    }

    public function test_a_marker_from_the_future_does_not_suppress_the_check(): void {
        $GLOBALS['supcheckout_test_options'][self::MARKER] = time() + 86400;

        ReconciliationSweep::ensure_scheduled();

        self::assertSame(1, $GLOBALS['supcheckout_sweep_test']['has_calls']);
    }

    public function test_register_ensures_from_admin_init_and_once_action_scheduler_is_initialised(): void {
        ReconciliationSweep::register();

        $hooks = array_map(static function ($call) {
            return array($call[0], $call[1]);
        }, $GLOBALS['supcheckout_test_action_calls']);
        self::assertContains(array(ReconciliationSweep::HOOK, array(ReconciliationSweep::class, 'run')), $hooks);
        self::assertContains(array('admin_init', array(ReconciliationSweep::class, 'ensure_scheduled')), $hooks);
        // woocommerce_init fires at init:0, before Action Scheduler initialises at init:1.
        self::assertContains(array('action_scheduler_init', array(ReconciliationSweep::class, 'ensure_scheduled_in_background')), $hooks);
        self::assertNotContains('woocommerce_init', array_column($hooks, 0));
    }

    public function test_an_uninitialised_action_scheduler_is_never_queried(): void {
        $GLOBALS['supcheckout_sweep_test']['as_initialized'] = false;

        ReconciliationSweep::ensure_scheduled();

        self::assertSame(0, $GLOBALS['supcheckout_sweep_test']['has_calls']);
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['schedule_calls']);
        self::assertArrayNotHasKey(self::MARKER, $GLOBALS['supcheckout_test_options'], 'no marker, so the next request tries again');
    }

    public function test_background_ensure_runs_only_in_background_requests_so_the_storefront_pays_nothing(): void {
        ReconciliationSweep::ensure_scheduled_in_background();
        self::assertSame(0, $GLOBALS['supcheckout_sweep_test']['has_calls'], 'a storefront request makes no query and reads no marker');
        self::assertSame(array(), $GLOBALS['supcheckout_test_option_calls']);

        $GLOBALS['supcheckout_sweep_test']['cron'] = true;
        ReconciliationSweep::ensure_scheduled_in_background();
        self::assertSame(1, $GLOBALS['supcheckout_sweep_test']['has_calls'], 'a WP-Cron request (auto-update, no admin visit) ensures the action');
    }

    public function test_unschedule_removes_the_action_and_the_marker_so_a_reactivation_schedules_at_once(): void {
        $GLOBALS['supcheckout_sweep_test']['has_result'] = true;
        $GLOBALS['supcheckout_test_options']['supcheckout_credentials_checked_since'] = array('since' => time(), 'blocked' => array());
        ReconciliationSweep::ensure_scheduled();
        self::assertArrayHasKey(self::MARKER, $GLOBALS['supcheckout_test_options']);

        ReconciliationSweep::unschedule();

        self::assertSame(array(
            array(ReconciliationSweep::HOOK, array(), 'supcheckout'),
            array(ReconciliationSweep::HOOK, array('lookups'), 'supcheckout'),
            array(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout'),
            array(ReconciliationSweep::HOOK, array('credentials_rest'), 'supcheckout'),
        ), $GLOBALS['supcheckout_sweep_test']['unschedule_calls'], 'exact hook, arguments and group: the sweep, its follow-up, and both checks after a credential change');
        self::assertArrayNotHasKey('supcheckout_credentials_checked_since', $GLOBALS['supcheckout_test_options']);
        self::assertArrayNotHasKey(self::MARKER, $GLOBALS['supcheckout_test_options']);
        ReconciliationSweep::ensure_scheduled();
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['schedule_calls'], 'the next admin request inside the old throttle window schedules again');
    }

    public function test_unschedule_before_action_scheduler_initialises_still_deletes_the_marker(): void {
        $GLOBALS['supcheckout_sweep_test']['as_initialized'] = false;
        $GLOBALS['supcheckout_test_options'][self::MARKER] = time();

        ReconciliationSweep::unschedule();

        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['unschedule_calls']);
        self::assertArrayNotHasKey(self::MARKER, $GLOBALS['supcheckout_test_options']);
    }

    public function test_settled_orders_leave_the_sweep_by_the_parked_marker_never_by_a_result_list(): void {
        $clauses = self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_declined'));

        self::assertContains(array('_simplixpay_upayments_status_track_v1', 'EXISTS'), $clauses);
        foreach (array_keys(PaymentLifecycle::SWEEP_GROUPS) as $group) {
            $keys = self::flatten(PaymentLifecycle::sweep_candidate_meta_query($group));
            self::assertContains(array('_supcheckout_sweep_parked_v1', 'NOT EXISTS'), $keys);
            self::assertNotContains(self::FINAL_MARKER, array_column($keys, 0), 'a query cannot tell which track the finality marker names');
        }
        self::assertNotContains('_simplixpay_upayments_provider_result_v1', array_column($clauses, 0), 'the result string alone says nothing about finality');
    }

    public function test_failed_orders_with_an_unverified_cursor_have_their_own_query_and_come_before_declines(): void {
        self::assertSame(array('pending' => 'pending', 'failed_unverified' => 'failed', 'failed_declined' => 'failed'), PaymentLifecycle::SWEEP_GROUPS);

        $unverified = self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_unverified'));
        self::assertContains(array('_simplixpay_upayments_unverified_track_v1', 'EXISTS'), $unverified);
        self::assertNotContains('_simplixpay_upayments_status_track_v1', array_column($unverified, 0));

        // A decline waits until its link has settled; an order that failed before that time was stored is due.
        $declined = self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_declined'));
        self::assertContains(array('_supcheckout_provider_negative_since_v1', '<='), $declined);
        self::assertContains(array('_supcheckout_provider_negative_since_v1', 'NOT EXISTS'), $declined);
    }

    /**
     * Review finding 1: every unkeyed join on the order meta table multiplies the rows by
     * the metas of each order. After the switch to the new names an existence check must
     * stay one clause (one join) that lists both names.
     */
    public function test_after_cutover_each_existence_check_is_one_clause_over_both_names(): void {
        self::cut_over();

        $pending = self::flatten(PaymentLifecycle::sweep_candidate_meta_query('pending'));
        self::assertContains(array('_supcheckout_unverified_track_v1|_simplixpay_upayments_unverified_track_v1|_supcheckout_status_track_v1|_simplixpay_upayments_status_track_v1', 'EXISTS'), $pending);
        self::assertSame(1, self::unkeyed_joins($pending), 'never swept: only the cursor');
        self::assertSame(2, self::unkeyed_joins(self::flatten(PaymentLifecycle::sweep_candidate_meta_query('pending', 1000))), 'swept before: the cursor and the sweep time');

        self::assertSame(1, self::unkeyed_joins(self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_unverified'))));
        self::assertSame(2, self::unkeyed_joins(self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_declined'))), 'the cursor and the time of the first decline');

        $quiet = self::flatten(PaymentLifecycle::missing_callback_meta_query());
        self::assertSame(1, self::unkeyed_joins($quiet));
        foreach (array('_supcheckout_unverified_track_v1', '_simplixpay_upayments_unverified_track_v1', '_supcheckout_status_track_v1', '_simplixpay_upayments_status_track_v1') as $name) {
            self::assertContains(array($name, 'NOT EXISTS'), $quiet, 'absent means absent under both names');
        }
    }

    public function test_an_array_of_names_is_compared_with_in(): void {
        self::cut_over();
        $clause = \Simplixi\SUPCheckout\Takeover\Keys::meta_exists_any(array('UPayments_order_id'));

        self::assertSame(array(
            'key' => array('_supcheckout_provider_order_id', 'UPayments_order_id'),
            'compare_key' => 'IN',
            'compare' => 'EXISTS',
        ), $clause);
    }

    public function test_before_cutover_only_the_legacy_names_are_queried(): void {
        self::assertSame(array('key' => 'UPayments_order_id', 'compare' => 'EXISTS'), \Simplixi\SUPCheckout\Takeover\Keys::meta_exists_any(array('UPayments_order_id')));
        foreach (self::flatten(PaymentLifecycle::sweep_candidate_meta_query('failed_declined')) as $clause) {
            self::assertStringNotContainsString('_supcheckout_status_track_v1', $clause[0]);
        }
    }

    private function load_lost_callback_fixture(): void {
        require_once dirname(__DIR__, 2) . '/support/payment-clock.php';
        require_once dirname(__DIR__, 2) . '/support/wordpress-payment-runtime.php';
        require_once dirname(__DIR__, 2) . '/support/lost-callback-fixture.php';
        \supcheckout_test_reset_lost_callback();
    }

    private static function charged_order(int $id, int $due, array $state = array(), array $entry = array()): void {
        \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, $state + array('meta' => array(
            ChargeLookup::NOTE_FLAG_META => ChargeLookup::NOTE_PENDING,
        )));
        $order = new \SUPCheckout_Test_Lost_Callback_Order($id);
        ChargeLookup::store($order, array($entry + array(
            'requested' => 'attempt-' . $id, 'session' => 'session-' . $id, 'track' => null,
            'charged_at' => time() - 3000, 'tries' => 0, 'runs' => 0, 'due' => $due,
        )));
        $order->save();
    }

    /** @return list<string> Sessions asked about, in order. */
    private static function looked_up(): array {
        $sessions = array();
        foreach (array_column($GLOBALS['supcheckout_test_http_calls'], 'url') as $url) {
            if (preg_match('/\?session_id=session-([0-9]+)$/', $url, $match)) {
                $sessions[] = (int) $match[1];
            }
        }
        return $sessions;
    }

    public function test_lookup_batch_is_separate_and_capped_at_ten(): void {
        $this->load_lost_callback_fixture();
        for ($id = 1; $id <= 12; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('status' => 'failed', 'meta' => array(
                '_simplixpay_upayments_status_track_v1' => 'track-' . $id,
                '_simplixpay_upayments_status_requested_v1' => 'attempt-' . $id,
            )));
        }
        // The most recently due comes first, whatever the status.
        for ($id = 101; $id <= 112; $id++) {
            self::charged_order($id, time() - 200 + $id, $id % 3 === 0 ? array('status' => 'cancelled', 'payment_method' => 'cod') : array());
        }
        self::charged_order(200, time() + 600);
        // Asked before and due again: it waits behind every first lookup, however recent.
        self::charged_order(201, time(), array(), array('tries' => 1));
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) {
            // The declines use ten re-check slots; a new minute starts before the lookups.
            if (strpos($url, 'track-') !== false) {
                \supcheckout_test_reset_wp_options();
            }
            return array('response' => array('code' => 404), 'body' => '{}');
        };

        ReconciliationSweep::run();

        self::assertSame(range(112, 103), self::looked_up(), 'twelve declines take none of the ten lookups');
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'the rest does not wait an hour');
        self::assertEqualsWithDelta(time() + 300, $GLOBALS['supcheckout_sweep_test']['follow_ups'][0], 5);

        $GLOBALS['supcheckout_sweep_test']['follow_ups'] = array();
        \supcheckout_test_reset_wp_options();
        $queries = count($GLOBALS['supcheckout_test_order_queries']);
        ReconciliationSweep::run('lookups');

        self::assertSame(array(102, 101, 201), array_slice(self::looked_up(), 10));
        self::assertCount(2, array_slice($GLOBALS['supcheckout_test_order_queries'], $queries), 'a follow-up only does lookup work');
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'nothing is left');
    }

    /** @return array<string,array{0:mixed}> */
    public static function answers_that_end_the_batch(): array {
        return array(
            'UPayments cannot be reached' => array(null),
            'too many requests' => array(429),
            'the API key is refused' => array(401),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('answers_that_end_the_batch')]
    public function test_the_lookup_batch_stops_when_no_lookup_can_work($code): void {
        $this->load_lost_callback_fixture();
        for ($id = 1; $id <= 12; $id++) {
            self::charged_order($id, time() - 100 + $id);
        }
        $GLOBALS['supcheckout_test_http_response'] = $code === null
            ? new \SUPCheckout_Test_WP_Error()
            : array('response' => array('code' => $code), 'body' => '{}');

        ReconciliationSweep::run();

        self::assertSame(array(12), self::looked_up(), 'an outage costs one request, not one per order');
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'the next hourly sweep tries again');
        foreach (\SUPCheckout_Test_Lost_Callback_Order::$saved as $order) {
            self::assertCount(1, $order['notes'], 'the note does not wait for UPayments');
        }
    }

    public function test_a_full_rate_gate_leaves_the_lookups_to_the_follow_up(): void {
        $this->load_lost_callback_fixture();
        self::charged_order(1, time() - 100);
        for ($i = 0; $i < 18; $i++) {
            \Simplixi\SUPCheckout\Payment\StatusRateGate::acquire(\WC()->gateway, 'reconcile');
        }

        ReconciliationSweep::run();

        self::assertSame(array(), self::looked_up());
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups']);
        ReconciliationSweep::run();
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'one follow-up at a time');

        // The follow-up starts: Action Scheduler now has it in progress, and none waits.
        $GLOBALS['supcheckout_sweep_test']['follow_ups'] = array();
        $GLOBALS['supcheckout_sweep_test']['running'] = array('lookups');
        ReconciliationSweep::run('lookups');
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'a follow-up that is still running schedules the next one');

        $GLOBALS['supcheckout_sweep_test']['follow_ups'] = array();
        $GLOBALS['supcheckout_sweep_test']['single_throws'] = true;
        ReconciliationSweep::run('lookups');
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'a refused follow-up never fails the run');
    }

    /** Review H1: only a request counts, so closing old entries never keeps an order from its lookup. */
    public function test_expired_entries_are_closed_beside_the_lookups(): void {
        $this->load_lost_callback_fixture();
        for ($id = 1; $id <= 30; $id++) {
            self::charged_order($id, time() - 60 + $id, array(), array('charged_at' => time() - 172800 - $id));
        }
        for ($id = 101; $id <= 104; $id++) {
            self::charged_order($id, time() - 1000 + $id);
        }
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 404), 'body' => '{}');

        ReconciliationSweep::run();

        self::assertSame(array(104, 103, 102, 101), self::looked_up());
        foreach (\SUPCheckout_Test_Lost_Callback_Order::$saved as $id => $order) {
            self::assertCount(1, $order['notes'], 'order ' . $id);
            self::assertSame($id > 100, isset($order['meta'][ChargeLookup::ENTRIES_META]), 'order ' . $id);
            self::assertSame($id > 100, isset($order['meta'][ChargeLookup::UPKEEP_META]), 'order ' . $id);
        }
    }

    /** Review R4: many entries can expire at once with no lookup left over. */
    public function test_a_full_upkeep_batch_goes_on_in_a_follow_up(): void {
        $this->load_lost_callback_fixture();
        foreach (array(49 => 0, 51 => 1) as $orders => $follow_ups) {
            \supcheckout_test_reset_lost_callback();
            \supcheckout_sweep_test_reset();
            for ($id = 1; $id <= $orders; $id++) {
                self::charged_order($id, time() + 600, array('status' => 'cancelled'), array('charged_at' => time() - 172800 - $id));
            }
            $stored = static function () {
                return count(array_filter(\SUPCheckout_Test_Lost_Callback_Order::$saved, static function ($order) { return isset($order['meta'][ChargeLookup::ENTRIES_META]); }));
            };

            ReconciliationSweep::run();
            self::assertSame(max(0, $orders - 50), $stored());
            self::assertCount($follow_ups, $GLOBALS['supcheckout_sweep_test']['follow_ups'], $orders . ' orders');

            ReconciliationSweep::run('lookups');
            self::assertSame(0, $stored());
            self::assertCount($follow_ups, $GLOBALS['supcheckout_sweep_test']['follow_ups'], 'nothing is left');
        }
    }

    /** Review H1: 192 and 480 abandoned payment pages a day, for ten days. */
    public function test_abandoned_payments_never_stop_the_lookups(): void {
        $this->load_simulation();
        foreach (array(8, 20) as $rate) {
            $stats = \supcheckout_test_simulate_abandoned_charges($rate, 10);

            self::assertSame(24 * $rate, $stats['last_day_first_lookups'], 'every new Charge is looked up');
            self::assertSame(48 * $rate, $stats['last_day_lookups'], 'and asked about once more');
            self::assertLessThanOrEqual(8 * $rate, $stats['most_waiting'], 'the backlog is one lookup cycle');
            self::assertLessThanOrEqual(172800 + 3600, $stats['oldest_id_seconds']);
            self::assertSame(0, $stats['never_noted']);
            self::assertLessThanOrEqual(7200, $stats['latest_note_seconds']);
            self::assertLessThanOrEqual(18, $stats['most_requests_per_minute']);
        }
    }

    /** Twice what hourly batches can do, and no follow-ups: newer orders still get their lookup. */
    public function test_an_overload_never_starves_new_orders_or_keeps_ids_too_long(): void {
        $this->load_simulation();
        $stats = \supcheckout_test_simulate_abandoned_charges(20, 5, false);

        self::assertSame(240, $stats['last_day_lookups']);
        self::assertSame(240, $stats['last_day_first_lookups'], 'no second question before the first ones');
        self::assertLessThanOrEqual(172800 + 3600, $stats['oldest_id_seconds']);
        self::assertSame(0, $stats['never_noted']);
        self::assertLessThanOrEqual(7200, $stats['latest_note_seconds']);
    }

    private function load_simulation(): void {
        $this->load_lost_callback_fixture();
        require_once dirname(__DIR__, 2) . '/support/lost-callback-simulation.php';
    }

    /** Action Scheduler gives an action 300 seconds. */
    public function test_a_slow_provider_never_keeps_a_run_past_its_time_limit(): void {
        $this->load_lost_callback_fixture();
        $start = 1800000000;
        $GLOBALS['supcheckout_test_now'] = $start;
        for ($id = 1; $id <= 10; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('created' => $start - 7200, 'meta' => array(
                '_simplixpay_upayments_unverified_track_v1' => 'track-' . $id,
                '_simplixpay_upayments_unverified_requested_v1' => 'attempt-' . $id,
            )));
        }
        for ($id = 101; $id <= 110; $id++) {
            self::charged_order($id, $start - 300 + $id, array(), array('charged_at' => $start - 3000));
        }
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) {
            $GLOBALS['supcheckout_test_now'] += 15;
            if (!preg_match('/session_id=session-([0-9]+)$/', $url, $match)) {
                return array('response' => array('code' => 503), 'body' => '');
            }
            return array('response' => array('code' => 201), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
                'session_id' => 'session-' . $match[1], 'merchant_requested_order_id' => 'attempt-' . $match[1], 'reference' => $match[1], 'track_id' => 'found-' . $match[1],
            )))));
        };

        ReconciliationSweep::run();

        self::assertLessThanOrEqual(270, $GLOBALS['supcheckout_test_now'] - $start);
        $left = array_filter(\SUPCheckout_Test_Lost_Callback_Order::$saved, static function ($order) { return isset($order['meta'][ChargeLookup::DUE_META]); });
        self::assertNotSame(array(), $left);
        foreach ($left as $order) {
            self::assertLessThanOrEqual($start, $order['meta'][ChargeLookup::DUE_META], 'still due');
        }
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups']);

        // Slow re-checks alone must not use the whole limit either.
        for ($id = 11; $id <= 40; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::$saved[$id] = array('id' => $id) + \SUPCheckout_Test_Lost_Callback_Order::$saved[1];
            unset(\SUPCheckout_Test_Lost_Callback_Order::$saved[$id]['meta']['_supcheckout_sweep_checked_at_v1']);
        }
        $GLOBALS['supcheckout_test_cron'] = array();
        $GLOBALS['supcheckout_test_http_response'] = static function () {
            $GLOBALS['supcheckout_test_now'] += 45;
            return array('response' => array('code' => 503), 'body' => '');
        };
        $start = $GLOBALS['supcheckout_test_now'];
        ReconciliationSweep::run();
        self::assertLessThanOrEqual(270, $GLOBALS['supcheckout_test_now'] - $start);
    }

    public function test_the_upkeep_also_stops_before_the_time_limit_and_goes_on_in_a_follow_up(): void {
        $this->load_lost_callback_fixture();
        $start = 1800000000;
        $GLOBALS['supcheckout_test_now'] = $start;
        \SUPCheckout_Test_Lost_Callback_Order::create(1, 'attempt-1', array('created' => $start - 7200, 'meta' => array(
            '_simplixpay_upayments_unverified_track_v1' => 'track-1',
            '_simplixpay_upayments_unverified_requested_v1' => 'attempt-1',
        )));
        self::charged_order(101, $start + 600, array(), array('charged_at' => $start - 3000));
        $GLOBALS['supcheckout_test_http_response'] = static function () {
            $GLOBALS['supcheckout_test_now'] += 265;
            return array('response' => array('code' => 503), 'body' => '');
        };

        ReconciliationSweep::run();
        self::assertSame(array(), \SUPCheckout_Test_Lost_Callback_Order::$saved[101]['notes']);
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['follow_ups']);

        ReconciliationSweep::run('lookups');
        self::assertCount(1, \SUPCheckout_Test_Lost_Callback_Order::$saved[101]['notes']);
    }

    public function test_the_lookup_queries_read_one_meta_key_and_nothing_else(): void {
        $this->load_lost_callback_fixture();

        foreach (array(false, true) as $cut_over) {
            if ($cut_over) {
                self::cut_over();
                \supcheckout_test_load_own_gateway();
            }
            $GLOBALS['supcheckout_test_order_queries'] = array();
            ReconciliationSweep::run();

            $queries = array_slice($GLOBALS['supcheckout_test_order_queries'], -2);
            foreach (array(array(ChargeLookup::DUE_META, 'DESC'), array(ChargeLookup::UPKEEP_META, 'ASC')) as $i => list($key, $direction)) {
                $query = $queries[$i];
                $clauses = $query[OrderMetaQuery::POSTS_ARG];
                self::assertCount(1, $clauses, 'one join');
                $name = key($clauses);
                self::assertIsString($name);
                self::assertSame(array('key', 'value', 'compare', 'type'), array_keys($clauses[$name]));
                self::assertSame(array($key, '<=', 'NUMERIC'), array($clauses[$name]['key'], $clauses[$name]['compare'], $clauses[$name]['type']));
                self::assertSame(array($name => $direction), $query['orderby']);
                self::assertSame(50, $query['limit']);
                foreach (array('status', 'payment_method', 'date_created') as $filter) {
                    self::assertArrayNotHasKey($filter, $query, 'paid, cancelled and switched orders are looked up too');
                }
            }
        }
    }

    public function test_order_with_identifier_gets_no_early_missing_callback_note(): void {
        $this->load_lost_callback_fixture();
        self::charged_order(1, time() + 600, array(), array('charged_at' => time() - 2100));
        \SUPCheckout_Test_Lost_Callback_Order::create(2, 'attempt-2');

        ReconciliationSweep::run();

        self::assertSame(array(), \SUPCheckout_Test_Lost_Callback_Order::$saved[1]['notes'], 'its note waits for the lookup');
        self::assertCount(1, \SUPCheckout_Test_Lost_Callback_Order::$saved[2]['notes'], 'an order with no identifier keeps the note it has today');
    }

    private static function cut_over(): void {
        $GLOBALS['supcheckout_test_options'][\Simplixi\SUPCheckout\Takeover\TakeoverState::OPTION] = (string) json_encode(array('status' => 'cut_over', 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
        \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
    }

    /**
     * Joins whose ON condition is the order ID alone: every clause but NOT EXISTS.
     *
     * @param list<array{0: string, 1: string}> $clauses
     */
    private static function unkeyed_joins(array $clauses): int {
        return count(array_filter($clauses, static function ($clause) { return $clause[1] !== 'NOT EXISTS'; }));
    }

    /**
     * @param array<mixed> $clause
     * @return list<array{0: string, 1: string}> Every [key, compare] in the meta query.
     */
    private static function flatten(array $clause) {
        if (isset($clause['key'])) {
            return array(array(implode('|', (array) $clause['key']), (string) ($clause['compare'] ?? '=')));
        }
        $found = array();
        foreach ($clause as $child) {
            if (is_array($child)) {
                $found = array_merge($found, self::flatten($child));
            }
        }
        return $found;
    }
}
