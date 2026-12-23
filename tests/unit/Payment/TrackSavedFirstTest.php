<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;

require_once dirname(__DIR__, 2) . '/support/one-order-store.php';

/**
 * The server stops while a payment is being saved. WooCommerce writes an order row by row, so
 * the order can be left with some rows only. Wherever that happens, the checks that need
 * nobody (WP-Cron and the hourly sweep) must still record the payment, once.
 *
 * Without a payment session to look up nothing but the kept track can help. With one the
 * payment must be found even when the server stops before the first write.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TrackSavedFirstTest extends TestCase {
    use OneOrderStore;

    // Each save runs other plugins' hooks, so an uninterrupted payment must not need more.
    private const SAVES_OF_A_PAYMENT = 5;
    private const SAVES_OF_AN_UNSETTLED_RESULT = 4;

    /**
     * Name => what happened before, what the server stops in, the track that is paid, and the
     * first write after which the payment must be found. Earlier the notification itself was
     * not kept yet: as if it had never arrived.
     */
    private function payment(string $name): array {
        switch ($name) {
            case 'first notification':
                $this->captured('track-1', 'attempt-1');
                return array(function () { $this->notify('track-1', 'attempt-1'); }, 'track-1', 1);
            case 'first notification, known session':
                $this->know_the_session();
                $this->captured('track-1', 'attempt-1');
                return array(function () { $this->notify('track-1', 'attempt-1'); }, 'track-1', 0);
            case 'earlier attempt, known session':
                $this->know_the_session();
                $this->charge_again('attempt-2');
                $this->captured('track-1', 'attempt-1');
                return array(function () { $this->notify('track-1', 'attempt-1'); }, 'track-1', 0);
            case 'not paid yet':
                $this->answers['track-1'] = array('attempt-1', null, false);
                return array(function () {
                    $this->notify('track-1', 'attempt-1');
                    $this->captured('track-1', 'attempt-1');
                }, 'track-1', 1);
            case 'decline that is not final':
                $this->answers['track-1'] = array('attempt-1', 'NOT CAPTURED', false);
                return array(function () {
                    $this->notify('track-1', 'attempt-1');
                    $this->captured('track-1', 'attempt-1');
                }, 'track-1', 1);
            case 're-check':
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $this->at(2);
                return array(function () { $this->run_due_events(); }, 'track-1', 0);
            case 'hourly check':
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $GLOBALS['supcheckout_test_cron'] = array();
                $this->at(30);
                return array(function () { ReconciliationSweep::run(); }, 'track-1', 0);
            case 'new attempt replaces a kept track':
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $GLOBALS['supcheckout_test_cron'] = array();
                $this->charge_again('attempt-2');
                $this->answers['track-2'] = array('attempt-2', 'NOT CAPTURED', true);
                return array(function () { $this->notify('track-2', 'attempt-2'); }, 'track-1', 0);
            case 'new attempt replaces a checked track':
                $this->answers['track-1'] = array('attempt-1', null, false);
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $GLOBALS['supcheckout_test_cron'] = array();
                $this->charge_again('attempt-2');
                $this->answers['track-2'] = array('attempt-2', 'NOT CAPTURED', true);
                return array(function () { $this->notify('track-2', 'attempt-2'); }, 'track-1', 0);
            case 'queued earlier attempt':
                $this->charge_again('attempt-2');
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $this->at(2);
                return array(function () { $this->run_due_events(); }, 'track-1', 0);
            case 'earlier attempt':
                $this->charge_again('attempt-2');
                $this->captured('track-1', 'attempt-1');
                return array(function () { $this->notify('track-1', 'attempt-1'); }, 'track-1', 2);
            case 'second try on the payment page':
                $this->answers['track-1'] = array('attempt-1', 'NOT CAPTURED', false);
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-2', 'attempt-1');
                $this->at(2);
                return array(function () { $this->notify('track-2', 'attempt-1'); }, 'track-2', 2);
        }
        throw new \LogicException($name);
    }

    public static function payments(): array {
        $cases = array();
        foreach (array(
            'first notification', 'first notification, known session', 'earlier attempt, known session', 'not paid yet', 'decline that is not final', 're-check', 'hourly check',
            'new attempt replaces a kept track', 'new attempt replaces a checked track', 'queued earlier attempt',
            'earlier attempt', 'second try on the payment page',
        ) as $name) {
            $cases[$name . ', posts'] = array($name, false);
            $cases[$name . ', HPOS'] = array($name, true);
        }
        return $cases;
    }

    #[DataProvider('payments')]
    public function test_a_payment_is_recorded_once_wherever_the_server_stops(string $name, bool $hpos): void {
        $not_paid_once = array();
        $write = 0;
        do {
            $this->fresh_store($hpos);
            list($run, $paid_track, $found_from) = $this->payment($name);
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $run();
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            $this->nine_hours_pass();
            $result = $this->saved()['status'] . ' ' . implode(' ', $this->saved()['completed_with']);
            if ($write >= $found_from && $result !== 'processing payment-' . $paid_track) {
                $not_paid_once[$write] = $result;
            }
            $write++;
        } while ($was_stopped);

        self::assertGreaterThan(5, $write, 'the server was stopped at several writes');
        self::assertSame(array(), $not_paid_once, 'stopped after write => order');
    }

    public static function storages(): array {
        return array('posts' => array(false), 'HPOS' => array(true));
    }

    /** Orders saved, notes, WP-Cron events and what stays of the cursors, without any stop. */
    #[DataProvider('storages')]
    public function test_a_payment_that_nothing_interrupts_is_saved_as_before(bool $hpos): void {
        $this->fresh_store($hpos);
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');

        self::assertSame(self::SAVES_OF_A_PAYMENT, \SUPCheckout_Test_Lost_Callback_Order::$saves);
        $this->assert_only_the_trusted_cursor_is_left('track-1');
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
        self::assertSame(array(), $this->saved()['notes']);
    }

    public static function unsettled_results(): array {
        return array('not paid yet' => array(null), 'decline that is not final' => array('NOT CAPTURED'));
    }

    #[DataProvider('unsettled_results')]
    public function test_the_unverified_cursor_leaves_the_order_once_the_trusted_one_is_stored(?string $result): void {
        $this->fresh_store(false);
        $this->answers['track-1'] = array('attempt-1', $result, false);
        $this->notify('track-1', 'attempt-1');

        self::assertSame(self::SAVES_OF_AN_UNSETTLED_RESULT, \SUPCheckout_Test_Lost_Callback_Order::$saves, 'as many saves as before');
        $this->assert_only_the_trusted_cursor_is_left('track-1');
        self::assertCount(1, $GLOBALS['supcheckout_test_cron']);
        self::assertCount($result === null ? 0 : 1, $this->saved()['notes']);
    }

    #[DataProvider('unsettled_results')]
    public function test_it_leaves_the_order_also_when_a_re_check_is_already_scheduled(?string $result): void {
        $this->fresh_store(false);
        $this->notify('track-1', 'attempt-1');
        self::assertSame('track-1', $this->saved()['meta'][self::UNVERIFIED], 'UPayments was down');

        $this->answers['track-1'] = array('attempt-1', $result, false);
        $this->at(0);
        $this->notify('track-1', 'attempt-1');

        $this->assert_only_the_trusted_cursor_is_left('track-1');
    }

    public function test_an_order_with_only_a_trusted_cursor_needs_no_save_more(): void {
        $this->fresh_store(false);
        $this->answers['track-1'] = array('attempt-1', null, false);
        $this->notify('track-1', 'attempt-1');
        $GLOBALS['supcheckout_test_cron'] = array();
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_simplixpay_upayments_reconcile_attempt_v1'] = 4;
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_simplixpay_upayments_reconcile_exhausted_v1'] = '1';
        $this->at(60);
        $saves = \SUPCheckout_Test_Lost_Callback_Order::$saves;
        ReconciliationSweep::run();

        self::assertSame(2, \SUPCheckout_Test_Lost_Callback_Order::$saves - $saves, 'the time of the sweep, and the answer');
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    private function assert_only_the_trusted_cursor_is_left(string $track): void {
        $meta = $this->saved()['meta'];
        self::assertSame($track, $meta[self::TRUSTED]);
        foreach (array(self::UNVERIFIED, self::UNVERIFIED_REQUESTED, self::QUEUE) as $key) {
            self::assertArrayNotHasKey($key, $meta);
        }
    }

    public function test_a_queue_without_its_check_gets_a_new_one_only_while_upayments_can_be_asked(): void {
        $queue = array(array('track' => 'track-1', 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry'));
        $event = 'simplixpay_upayments_reconcile_secondary[' . self::ID . ']';
        foreach (array('pending', 'cancelled', 'processing') as $status) {
            foreach (array('upayments', 'cod') as $payment_method) {
                $this->fresh_store(false);
                $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
                $saved = array('status' => $status, 'payment_method' => $payment_method) + $saved;
                $saved['meta'][self::QUEUE] = $queue;
                unset($saved);

                \WC()->gateway->hmacSecret = '';
                ReconciliationSweep::run();
                self::assertArrayNotHasKey($event, $GLOBALS['supcheckout_test_cron'], 'no key: a check would only use up its tries');

                \WC()->gateway->hmacSecret = 'test-hmac-secret';
                ReconciliationSweep::run();
                self::assertSame(self::START + 60, $GLOBALS['supcheckout_test_cron'][$event], $status . ' ' . $payment_method);

                $GLOBALS['supcheckout_test_cron'][$event] = self::START + 7;
                ReconciliationSweep::run();
                self::assertSame(self::START + 7, $GLOBALS['supcheckout_test_cron'][$event], 'a waiting check is left alone');
                self::assertSame(1, $this->saved()['meta']['_simplixpay_upayments_secondary_attempt_v1'], 'and not counted as lost');
                self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'and nothing is asked now');
            }
        }

        $this->fresh_store(false);
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = $queue;
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['created'] = self::START - ReconciliationSweep::LOOKBACK_SECONDS - 1;
        ReconciliationSweep::run();
        self::assertArrayNotHasKey($event, $GLOBALS['supcheckout_test_cron'], 'after 48 hours it ends');
    }

    #[DataProvider('storages')]
    public function test_older_orders_without_a_queue_do_not_hide_one_that_has_it(bool $hpos): void {
        if ($hpos) {
            eval('namespace Automattic\\WooCommerce\\Utilities; final class OrderUtil { public static function custom_orders_table_usage_is_enabled() { return true; } }');
        }
        $this->fresh_store($hpos);
        $order = \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        for ($id = 1; $id < self::ID; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::$saved[$id] = array('id' => $id) + $order;
        }
        for ($id = 100; $id < 150; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::$saved[$id] = array('id' => $id) + $order;
        }
        \SUPCheckout_Test_Lost_Callback_Order::$saved[200] = array('id' => 200) + $order;
        \SUPCheckout_Test_Lost_Callback_Order::$saved[200]['meta'][self::QUEUE] = array(array('track' => 'track-1', 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry'));

        ReconciliationSweep::run();

        self::assertSame(array('simplixpay_upayments_reconcile_secondary[200]'), array_keys($GLOBALS['supcheckout_test_cron']));
    }

    public function test_an_order_with_nothing_to_check_or_that_cannot_be_read_gets_no_check(): void {
        $this->fresh_store(false);
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = array(array('track' => '', 'requested' => 'attempt-1'));
        PaymentLifecycle::resume_secondary_checks(self::ID);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);

        $GLOBALS['supcheckout_test_status_orders'] = new class() extends \ArrayObject {
            public function offsetExists($key): bool { throw new \RuntimeException('database gone'); }
        };
        PaymentLifecycle::resume_secondary_checks(self::ID);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** Its payment may have sent its emails although it was not saved: no new check every hour. */
    public function test_a_queue_of_an_order_that_cannot_be_saved_gets_no_new_check(): void {
        $this->fresh_store(false);
        $this->queue_without_check();
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_save = array(self::ID);

        ReconciliationSweep::run();

        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** WooCommerce sends its emails before it is known that the paid status was not saved. */
    public function test_a_payment_whose_status_cannot_be_saved_is_not_run_again(): void {
        $this->fresh_store(false);
        $emails = 0;
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = static function () use (&$emails) { $emails++; };
        $this->charge_again('attempt-2');
        $this->captured('track-1', 'attempt-1');
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_status = true;
        $this->notify('track-1', 'attempt-1');
        self::assertSame('pending', $this->saved()['status']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);

        $this->nine_hours_pass();

        self::assertSame(1, $emails);
    }

    /** Half a kept notification: the check names the current attempt, which the re-checks need. */
    public function test_a_kept_track_without_its_order_id_is_checked_like_any_other(): void {
        $this->keep_half_a_notification();
        ReconciliationSweep::run();
        self::assertSame('attempt-1', $this->saved()['meta'][self::UNVERIFIED_REQUESTED]);
        self::assertArrayHasKey('simplixpay_upayments_reconcile_order[' . self::ID . ']', $GLOBALS['supcheckout_test_cron'], 'UPayments was down');

        $this->captured('track-1', 'attempt-1');
        $this->at(2);
        $this->run_due_events();
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
    }

    public function test_a_kept_track_without_its_order_id_ends_when_it_is_of_another_attempt(): void {
        $this->keep_half_a_notification();
        $this->captured('track-1', 'attempt-9');
        ReconciliationSweep::run();

        self::assertSame(array(), $this->saved()['completed_with']);
        self::assertArrayNotHasKey(self::UNVERIFIED, $this->saved()['meta']);
        self::assertArrayNotHasKey(self::UNVERIFIED_REQUESTED, $this->saved()['meta']);
    }

    private function keep_half_a_notification(): void {
        $this->fresh_store(false);
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::UNVERIFIED] = 'track-1';
    }

    /** Nothing is recorded on these orders, so there is nothing that a stop could lose. */
    public function test_only_a_payment_that_will_be_recorded_goes_through_the_queue(): void {
        foreach (array('another gateway' => array('payment_method' => 'cod'), 'another payment' => array('transaction_id' => 'other')) as $name => $state) {
            $this->fresh_store(false);
            $this->charge_again('attempt-2');
            \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID] = $state + $this->saved();
            $this->captured('track-1', 'attempt-1');
            $this->notify('track-1', 'attempt-1');

            self::assertCount(1, preg_grep('/payment ID payment-track-1/', $this->saved()['notes']), $name);
            self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta'], $name);
            self::assertSame(array(), $this->saved()['completed_with'], $name);
        }
    }

    public function test_a_queue_that_another_process_works_on_waits_for_the_next_hour(): void {
        $this->fresh_store(false);
        $this->queue_without_check();
        $lock = OrderLock::acquire(self::ID);
        ReconciliationSweep::run();
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);

        OrderLock::release(self::ID, $lock);
        ReconciliationSweep::run();
        self::assertCount(1, $GLOBALS['supcheckout_test_cron']);
        self::assertNotNull(OrderLock::acquire(self::ID), 'and it leaves no lock');
    }

    /** Every check of the queue is cut off: it ends at the cap of the queue, with its note. */
    public function test_checks_that_are_always_cut_off_end_with_a_note(): void {
        $this->fresh_store(false);
        $this->queue_without_check();
        $checks = 0;
        for ($hour = 0; $hour < 48; $hour++) {
            $this->at(60 * $hour);
            ReconciliationSweep::run();
            $checks += count($GLOBALS['supcheckout_test_cron']);
            // WP-Cron removes the event before it runs it, and the process ends there.
            $GLOBALS['supcheckout_test_cron'] = array();
        }

        self::assertSame(8, $checks);
        self::assertCount(1, preg_grep('/track-1/', $this->saved()['notes']));
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
    }

    private function queue_without_check(): void {
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = array(array('track' => 'track-1', 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry'));
    }

    /** The retry of a queued track that lost its check brings the check back. */
    public function test_a_notification_of_a_queued_track_brings_its_check_back(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->notify('track-1', 'attempt-1');
        self::assertCount(1, $GLOBALS['supcheckout_test_cron'], 'UPayments was down');
        $GLOBALS['supcheckout_test_cron'] = array();

        $this->notify('track-1', 'attempt-1');

        self::assertCount(1, $GLOBALS['supcheckout_test_cron']);
        self::assertCount(1, $this->saved()['meta'][self::QUEUE]);
    }

    public function test_a_second_payment_of_a_paid_order_is_not_queued(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->captured('track-2', 'attempt-2');
        $this->notify('track-2', 'attempt-2');
        $saves = \SUPCheckout_Test_Lost_Callback_Order::$saves;
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');

        self::assertSame(2, \SUPCheckout_Test_Lost_Callback_Order::$saves - $saves, 'the counted check, and the note with its mark');
        self::assertStringContainsString('payment ID payment-track-1', implode($this->saved()['notes']));
        self::assertSame(array('payment-track-2'), $this->saved()['completed_with']);
    }

    /** A full queue keeps its tracks: the proven one stands beside them while it is recorded. */
    public function test_a_proven_track_never_drops_a_queued_one(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $queue = array();
        foreach (array('track-7', 'track-8', 'track-9') as $track) {
            $queue[] = array('track' => $track, 'requested' => 'attempt-1', 'runs' => 1, 'kind' => 'pending');
        }
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = $queue;
        $this->captured('track-1', 'attempt-1');
        $saves = \SUPCheckout_Test_Lost_Callback_Order::$saves;
        $this->notify('track-1', 'attempt-1');

        self::assertSame(6, \SUPCheckout_Test_Lost_Callback_Order::$saves - $saves, 'as with an empty queue');
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertSame($queue, $this->saved()['meta'][self::QUEUE]);
        self::assertSame(array(), $this->saved()['notes']);
    }

    public function test_only_the_recorded_track_leaves_the_queue(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->notify('track-7', 'attempt-1');
        $queue = $this->saved()['meta'][self::QUEUE];
        self::assertSame('track-7', $queue[0]['track']);
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertSame($queue, $this->saved()['meta'][self::QUEUE]);
    }

    /** A payment leaves the queue once it is recorded, whoever records it, and the last one takes the count of the runs with it. */
    public function test_a_track_that_was_queued_before_leaves_when_its_notification_records_it(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->notify('track-1', 'attempt-1');
        $this->at(2);
        $this->run_due_events();
        $runs = '_simplixpay_upayments_secondary_attempt_v1';
        self::assertSame(1, $this->saved()['meta'][$runs]);
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
        self::assertArrayNotHasKey($runs, $this->saved()['meta']);

        $this->at(60);
        $this->run_due_events();

        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
    }

    /** Another plugin's code fails while the track is put aside: the payment is still recorded. */
    public function test_a_failing_hook_does_not_stop_the_payment(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->captured('track-1', 'attempt-1');
        \SUPCheckout_Test_Lost_Callback_Order::$throw_at_save = 2;
        $this->notify('track-1', 'attempt-1');

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
    }
}
