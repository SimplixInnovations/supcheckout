<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;

require_once dirname(__DIR__, 2) . '/support/one-order-store.php';

/**
 * A customer paid twice. The notification of one payment is kept because UPayments could not be
 * asked about it, and then the other payment is recorded. The kept one must still be checked:
 * the order stays paid once and the merchant is told once about the second payment.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SecondPaymentTest extends TestCase {
    use OneOrderStore;

    private const SECONDARY_EVENT = 'simplixpay_upayments_reconcile_secondary[' . self::ID . ']';

    /** @var bool|null Whether the second notification was stored; null when it came before the test. */
    private $was_kept = null;

    /** Name => what happened before, and how the payment that is recorded first is recorded. */
    private function first_payment(string $name): callable {
        $notify = function (string $source, string $track = 'track-1', string $requested = 'attempt-1') {
            return function () use ($source, $track, $requested) { $this->notify($track, $requested, $source); };
        };
        switch ($name) {
            case 'notification of an earlier attempt':
                $this->charge_again('attempt-2');
                $this->notify('track-2', 'attempt-2');
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'return of the customer to an earlier attempt':
                $this->charge_again('attempt-2');
                $this->notify('track-2', 'attempt-2');
                $this->captured('track-1', 'attempt-1');
                return $notify('browser');
            case 'queued check of an earlier attempt':
                $this->charge_again('attempt-2');
                $this->notify('track-1', 'attempt-1');
                $this->notify('track-2', 'attempt-2');
                $this->captured('track-1', 'attempt-1');
                $this->at(2);
                return static function () { PaymentLifecycle::reconcile_secondary(self::ID); };
            case 'session lookup of an earlier attempt':
                $this->know_the_session();
                $this->charge_again('attempt-2');
                $this->notify('track-2', 'attempt-2');
                $this->captured('track-1', 'attempt-1');
                $this->at(60);
                return static function () { PaymentLifecycle::recover_lost_callback(self::ID); };
            case 'second try on the same payment page':
                $this->notify('track-2', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'the kept notification has no order ID':
                $this->charge_again('attempt-2');
                $this->notify('track-2', 'attempt-2');
                unset(\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::UNVERIFIED_REQUESTED]);
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'kept without a Secret Key':
                $this->charge_again('attempt-2');
                \WC()->gateway->hmacSecret = '';
                $this->notify('track-2', 'attempt-2');
                self::assertSame('attempt-2', $this->saved()['meta']['_supcheckout_notice_unanswered_v1'], 'the order is held');
                \WC()->gateway->hmacSecret = 'test-hmac-secret';
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'the current attempt was not paid yet':
                $this->charge_again('attempt-2');
                $this->answers['track-2'] = array('attempt-2', null, false);
                $this->notify('track-2', 'attempt-2');
                self::assertSame('track-2', $this->saved()['meta'][self::TRUSTED]);
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'the current attempt had a decline that is not final':
                $this->charge_again('attempt-2');
                $this->answers['track-2'] = array('attempt-2', 'NOT CAPTURED', false);
                $this->notify('track-2', 'attempt-2');
                $this->captured('track-1', 'attempt-1');
                return $notify('webhook');
            case 'a notification while an earlier attempt is recorded':
                $this->charge_again('attempt-2');
                $this->captured('track-1', 'attempt-1');
                $this->while_it_is_recorded($notify('webhook', 'track-2', 'attempt-2'));
                return $notify('webhook');
            case 'a notification while the queued check records':
                $this->charge_again('attempt-2');
                $this->notify('track-1', 'attempt-1');
                $this->captured('track-1', 'attempt-1');
                $this->at(2);
                $this->while_it_is_recorded($notify('webhook', 'track-2', 'attempt-2'));
                return static function () { PaymentLifecycle::reconcile_secondary(self::ID); };
            case 'a notification while the same page is recorded':
                $this->captured('track-1', 'attempt-1');
                $this->while_it_is_recorded($notify('webhook', 'track-2'));
                return $notify('webhook');
            case 'another notification is kept during the check':
                $this->captured('track-1', 'attempt-1');
                $this->during_the_check_of('track-1', $notify('webhook', 'track-2'));
                return $notify('webhook');
        }
        throw new \LogicException($name);
    }

    public static function first_payments(): array {
        $cases = array();
        foreach (array(
            'notification of an earlier attempt', 'return of the customer to an earlier attempt',
            'queued check of an earlier attempt', 'session lookup of an earlier attempt',
            'second try on the same payment page', 'the kept notification has no order ID', 'kept without a Secret Key',
            'the current attempt was not paid yet', 'the current attempt had a decline that is not final',
            'another notification is kept during the check',
            'a notification while an earlier attempt is recorded', 'a notification while the same page is recorded',
            'a notification while the queued check records',
        ) as $name) {
            $cases[$name . ', posts'] = array($name, false);
            $cases[$name . ', HPOS'] = array($name, true);
        }
        return $cases;
    }

    /** Runs $then once, while UPayments is being asked about $track. */
    private function during_the_check_of(string $track, callable $then): void {
        $then = $this->and_see_whether_it_is_kept($then);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer, $track, &$then) {
            if ($then !== null && substr($url, -strlen('/' . $track)) === '/' . $track) {
                list($run, $then) = array($then, null);
                $run();
            }
            return $answer($url);
        };
    }

    /** Another process works while WooCommerce sends the emails of the first payment. */
    private function while_it_is_recorded(callable $then): void {
        $then = $this->and_see_whether_it_is_kept($then);
        $count = \SUPCheckout_Test_Lost_Callback_Order::$on_complete;
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = static function ($order) use ($count, $then) {
            if ($count !== null) {
                $count($order);
            }
            $then();
        };
    }

    private function and_see_whether_it_is_kept(callable $notify): callable {
        $this->was_kept = false;
        return function () use ($notify) {
            $notify();
            $this->was_kept = strpos(json_encode($this->saved()['meta']), 'track-2') !== false;
        };
    }

    private function requested_of(string $name): string {
        return strpos($name, 'same') !== false || strpos($name, 'during the check') !== false ? 'attempt-1' : 'attempt-2';
    }

    private function second_payment_notes(): array {
        return array_values(preg_grep('/additional payment/', $this->saved()['notes']));
    }

    #[DataProvider('first_payments')]
    public function test_the_second_payment_is_noted_once(string $name, bool $hpos): void {
        $this->fresh_store($hpos);
        $emails = 0;
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = static function () use (&$emails) { $emails++; };
        $record = $this->first_payment($name);
        $record();
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with'], implode(' | ', $this->saved()['notes']));

        $this->captured('track-2', $this->requested_of($name));
        $this->nine_hours_pass();

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with'], 'one payment is recorded');
        self::assertSame('payment-track-1', $this->saved()['transaction_id']);
        self::assertSame('track-1', $this->saved()['meta'][self::TRUSTED]);
        self::assertSame(1, $emails);
        $notes = $this->second_payment_notes();
        self::assertCount(1, $notes);
        self::assertStringContainsString('payment ID payment-track-2', $notes[0]);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** The ordinary case: the other payment page was never paid. */
    #[DataProvider('first_payments')]
    public function test_a_second_page_that_was_not_paid_leaves_no_word(string $name, bool $hpos): void {
        $this->fresh_store($hpos);
        $record = $this->first_payment($name);
        $record();
        $notes = $this->saved()['notes'];

        $this->answers['track-2'] = array($this->requested_of($name), 'NOT CAPTURED', true);
        $this->nine_hours_pass();

        self::assertSame($notes, $this->saved()['notes']);
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
    }

    /**
     * UPayments sends a notification once. A server that stops before it has kept it leaves only
     * the other payment, as if the notification had never arrived.
     */
    private static function both_known_from(string $name): int {
        switch ($name) {
            case 'queued check of an earlier attempt':
            case 'session lookup of an earlier attempt':
                return 0;
            case 'second try on the same payment page':
                return 3;
            default:
                return 2;
        }
    }

    /** Whatever the server had written when it stopped, both payments are found by themselves. */
    #[DataProvider('first_payments')]
    public function test_both_payments_are_found_wherever_the_server_stops(string $name, bool $hpos): void {
        $wrong = array();
        $write = 0;
        do {
            $this->fresh_store($hpos);
            $record = $this->first_payment($name);
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $record();
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            $this->captured('track-2', $this->requested_of($name));
            $this->nine_hours_pass();
            // A stop between the paid status and the payment ID leaves the ID to the second payment.
            preg_match_all('/payment ID (payment-track-[12])/', implode(' ', $this->second_payment_notes()), $found);
            $known = array_filter(array_merge(array($this->saved()['transaction_id']), $found[1]));
            sort($known);
            $is_known = $this->was_kept === null ? $write >= self::both_known_from($name) : $this->was_kept;
            $expected = $is_known ? array('payment-track-1', 'payment-track-2') : array_unique($known);
            if ($known !== $expected || count($this->saved()['completed_with']) > 1) {
                $wrong[$write] = array($this->saved()['completed_with'], $known);
            }
            $write++;
        } while ($was_stopped);

        self::assertGreaterThan(5, $write);
        self::assertSame(array(), $wrong, 'stopped after write => recorded, noted');
    }

    /** The answer about the first notification ends only that one: the second is the real payment. */
    #[DataProvider('storages')]
    public function test_an_answer_about_one_notification_never_drops_the_next(bool $hpos): void {
        $this->fresh_store($hpos);
        $this->captured('track-9', 'attempt-9');
        $this->during_the_check_of('track-9', function () {
            $this->notify('track-2', 'attempt-1');
            // UPayments could not be asked about it, so WooCommerce must not cancel the order.
            \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_supcheckout_notice_unanswered_v1'] = 'attempt-1';
        });
        $this->notify('track-9', 'attempt-1');
        self::assertSame('attempt-1', $this->saved()['meta']['_supcheckout_notice_unanswered_v1'] ?? null);

        $this->captured('track-2', 'attempt-1');
        $this->nine_hours_pass();

        self::assertSame(array('payment-track-2'), $this->saved()['completed_with']);
        self::assertSame(array(), $this->saved()['notes']);
    }

    public static function storages(): array {
        return array('posts' => array(false), 'HPOS' => array(true));
    }

    /** The queue holds three tracks: the merchant is told about the one that leaves it. */
    public function test_a_full_queue_tells_the_merchant_about_the_dropped_check(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        foreach (array('track-7', 'track-8', 'track-9') as $track) {
            $this->notify($track, 'attempt-1');
        }
        $this->at(1);
        $this->notify('track-2', 'attempt-2');
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertSame(array('track-8', 'track-9', 'track-2'), array_column($this->saved()['meta'][self::QUEUE], 'track'));
        self::assertCount(1, preg_grep('/dropped some queued/', $this->saved()['notes']));
    }

    /** The queue is full and already holds the payment that is recorded. Name => who records it. */
    public static function recorded_from_a_full_queue(): array {
        return array(
            'by its check, posts' => array(false, false), 'by its check, HPOS' => array(false, true),
            'by its notification, posts' => array(true, false), 'by its notification, HPOS' => array(true, true),
        );
    }

    private function full_queue(bool $by_notification): callable {
        $this->charge_again('attempt-2');
        foreach (array('track-1', 'track-8', 'track-9') as $track) {
            $this->notify($track, 'attempt-1');
        }
        $this->at(1);
        $this->notify('track-2', 'attempt-2');
        $this->captured('track-1', 'attempt-1');
        $this->at(2);
        return function () use ($by_notification) {
            if ($by_notification) {
                $this->notify('track-1', 'attempt-1');
            } else {
                PaymentLifecycle::reconcile_secondary(self::ID);
            }
        };
    }

    private function queued(): array {
        return array_column($this->saved()['meta'][self::QUEUE] ?? array(), 'track');
    }

    /** The recorded payment leaves the queue in the same run, so there is room and nothing is dropped. */
    #[DataProvider('recorded_from_a_full_queue')]
    public function test_a_full_queue_drops_nothing_when_its_own_payment_is_recorded(bool $by_notification, bool $hpos): void {
        $this->fresh_store($hpos);
        $record = $this->full_queue($by_notification);
        $record();

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertSame(array('track-8', 'track-9', 'track-2'), $this->queued());
        self::assertSame(array(), preg_grep('/dropped some queued/', $this->saved()['notes']));
    }

    #[DataProvider('recorded_from_a_full_queue')]
    public function test_a_full_queue_never_drops_the_payment_that_is_recorded(bool $by_notification, bool $hpos): void {
        $wrong = array();
        $write = 0;
        do {
            $this->fresh_store($hpos);
            $record = $this->full_queue($by_notification);
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $record();
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            $queued = $this->queued();
            $is_safe = in_array('track-1', $queued, true) || $this->saved()['status'] === 'processing';
            $this->captured('track-2', 'attempt-2');
            $this->nine_hours_pass();
            preg_match_all('/payment ID (payment-track-[12])/', implode(' ', $this->second_payment_notes()), $found);
            $known = array_filter(array_merge(array($this->saved()['transaction_id']), $found[1]));
            sort($known);
            if (!$is_safe || count($queued) > 4 || $known !== array('payment-track-1', 'payment-track-2')
                || preg_grep('/dropped some queued/', $this->saved()['notes']) !== array()
            ) {
                $wrong[$write] = array($queued, $known);
            }
            $write++;
        } while ($was_stopped);

        self::assertGreaterThan(5, $write);
        self::assertSame(array(), $wrong, 'stopped after write => queued, known');
    }

    /** UPayments had answered a track of the current attempt, not finally: it needs a place as well. */
    #[DataProvider('recorded_from_a_full_queue')]
    public function test_a_full_queue_makes_room_for_an_answered_track_without_the_recorded_one(bool $has_notification, bool $hpos): void {
        $write = 0;
        do {
            $this->fresh_store($hpos);
            $record = $this->full_queue(false);
            $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
            // As if the payment had been answered so too before the customer started again.
            $meta[self::QUEUE][0]['kind'] = 'pending';
            $meta['_simplixpay_upayments_status_track_v1'] = 'track-3';
            $meta['_simplixpay_upayments_status_requested_v1'] = 'attempt-2';
            $meta['_simplixpay_upayments_provider_result_v1'] = 'NOT CAPTURED';
            if (!$has_notification) {
                unset($meta['_simplixpay_upayments_unverified_track_v1'], $meta['_simplixpay_upayments_unverified_requested_v1']);
            }
            unset($meta);
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $record();
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            self::assertTrue(in_array('track-1', $this->queued(), true) || $this->saved()['status'] === 'processing', 'stopped after write ' . $write);
            $write++;
        } while ($was_stopped);

        self::assertSame(array('track-8', 'track-9', $has_notification ? 'track-2' : 'track-3'), $this->queued());
        self::assertCount($has_notification ? 1 : 0, preg_grep('/dropped some queued/', $this->saved()['notes']));
    }

    /** The first save of the payment is under way, and the notification is kept on the order. */
    #[DataProvider('storages')]
    public function test_a_full_queue_drops_nothing_for_a_notification_that_arrives_meanwhile(bool $hpos): void {
        $kept = 0;
        for ($write = 1; $write < 30; $write++) {
            $this->fresh_store($hpos);
            $record = $this->full_queue(false);
            $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
            unset($meta['_simplixpay_upayments_unverified_track_v1'], $meta['_simplixpay_upayments_unverified_requested_v1'], $meta);
            $is_kept = false;
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = array($write, function () use (&$is_kept) {
                $this->notify('track-2', 'attempt-2');
                $is_kept = ($this->saved()['meta']['_simplixpay_upayments_unverified_track_v1'] ?? '') === 'track-2';
            });
            $record();
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = null;
            if ($is_kept) {
                $kept++;
                self::assertSame(array('track-8', 'track-9', 'track-2'), $this->queued(), 'before write ' . $write);
                self::assertSame(array(), preg_grep('/dropped some queued/', $this->saved()['notes']), 'before write ' . $write);
            }
        }
        self::assertGreaterThan(2, $kept);
    }

    /** The queue is full of other tracks: the oldest of them leaves, with the note, and never the payment. */
    #[DataProvider('storages')]
    public function test_a_payment_is_kept_beside_a_full_queue_while_it_is_recorded(bool $hpos): void {
        $write = 0;
        $kept_at = null;
        do {
            $this->fresh_store($hpos);
            $this->charge_again('attempt-2');
            foreach (array('track-7', 'track-8', 'track-9') as $track) {
                $this->notify($track, 'attempt-1');
            }
            $this->at(1);
            $this->captured('track-1', 'attempt-1');
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $this->notify('track-1', 'attempt-1');
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            if ($kept_at === null && in_array('track-1', $this->queued(), true)) {
                $kept_at = $write;
            }
            $this->nine_hours_pass();
            if ($kept_at !== null) {
                self::assertSame(array('payment-track-1'), $this->saved()['completed_with'], 'stopped after write ' . $write);
            }
            $write++;
        } while ($was_stopped);
        self::assertSame(2, $kept_at, 'the first write counts the check, the second keeps the track');
        self::assertGreaterThan(5, $write);
    }

    /** Which attempt the second notification belongs to, whether UPayments answers it, and the storage. */
    public static function second_notifications(): array {
        $cases = array();
        foreach (array('same attempt' => 'attempt-1', 'newer attempt' => 'attempt-2') as $name => $requested) {
            foreach (array('posts' => false, 'HPOS' => true) as $storage => $hpos) {
                $cases["$name, paid, $storage"] = array($requested, true, $hpos);
                $cases["$name, UPayments does not answer, $storage"] = array($requested, false, $hpos);
            }
        }
        return $cases;
    }

    /**
     * Another process handles the second notification between any two writes of the first payment.
     * One gap is left, and the changelog names it: an earlier attempt's payment leaves the queue
     * with its last write, and a track queued between the read before it and this write is lost.
     */
    #[DataProvider('second_notifications')]
    public function test_a_second_notification_is_never_lost_while_the_first_payment_is_saved(string $requested, bool $is_answered, bool $hpos): void {
        $wrong = array();
        // This store has one row per key, so the very first write is left to InterruptedPaymentRuntimeTest.
        $write = 1;
        do {
            $this->fresh_store($hpos);
            if ($requested !== 'attempt-1') {
                $this->charge_again($requested);
            }
            $this->captured('track-1', 'attempt-1');
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = array($write, function () use ($requested, $is_answered) {
                if ($is_answered) {
                    $this->captured('track-2', $requested);
                }
                $this->notify('track-2', $requested);
            });
            $this->notify('track-1', 'attempt-1');
            $was_early_enough = \SUPCheckout_Test_Lost_Callback_Order::$meanwhile === null;
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = null;
            if (!$was_early_enough) {
                break;
            }
            $this->captured('track-2', $requested);
            $this->nine_hours_pass();
            preg_match_all('/payment ID (payment-track-[12])/', implode(' ', $this->second_payment_notes()), $found);
            $known = array_merge($this->saved()['completed_with'], $found[1]);
            sort($known);
            if ($known !== array('payment-track-1', 'payment-track-2') || count($this->saved()['completed_with']) !== 1 || $this->queued() !== array()) {
                $wrong[$write] = $known;
            }
            $write++;
        } while (true);

        self::assertGreaterThan(5, $write);
        self::assertSame($requested === 'attempt-1' ? array() : array($write - 1 => array('payment-track-1')), $wrong, 'before write => known');
    }

    public function test_the_track_that_is_recorded_is_not_queued(): void {
        $this->fresh_store(false);
        $this->notify('track-1', 'attempt-1');
        $this->captured('track-1', 'attempt-1');
        $this->at(2);
        $this->run_due_events();
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** A server that stopped after the payment left the kept notification of the same payment. */
    public function test_a_paid_track_is_not_asked_about_again(): void {
        $this->fresh_store(false);
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');
        $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
        $meta[self::UNVERIFIED] = 'track-1';
        $meta[self::UNVERIFIED_REQUESTED] = 'attempt-1';
        unset($meta);
        PaymentLifecycle::reconcile_order(self::ID);

        self::assertArrayNotHasKey(self::UNVERIFIED, $this->saved()['meta']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
    }

    /** The other payment was recorded while UPayments was asked about this one. */
    public function test_an_answer_that_comes_after_another_payment_is_settled_or_checked_again(): void {
        foreach (array('paid' => array('CAPTURED', true, 0), 'declined' => array('NOT CAPTURED', true, 0), 'not paid yet' => array(null, false, 1)) as $name => list($result, $is_final, $queued)) {
            $this->fresh_store(false);
            $this->answers['track-2'] = array('attempt-1', $result, $is_final);
            // As a server leaves the order that stops right after it recorded the other payment.
            $this->during_the_check_of('track-2', array($this, 'record_the_other_payment'));
            $this->notify('track-2', 'attempt-1');

            self::assertCount($name === 'paid' ? 1 : 0, $this->second_payment_notes(), $name);
            self::assertCount($queued, $this->saved()['meta'][self::QUEUE] ?? array(), $name);
        }
    }

    /** @param array<int,string> $settled The meta rows that go with it. */
    public function record_the_other_payment(array $settled = array()): void {
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        $saved = array('status' => 'processing', 'transaction_id' => 'payment-track-1') + $saved;
        $saved['meta'] = array('_upay_verified_capture' => '1', 'UPayments_TrackID' => 'track-1') + array_diff_key($saved['meta'], array_flip($settled));
    }

    public static function checks_that_end_without_an_answer(): array {
        return array('the order is locked' => array(true), 'UPayments does not answer' => array(false));
    }

    /** The other payment was recorded during the check, so nothing is left to check again. */
    #[DataProvider('checks_that_end_without_an_answer')]
    public function test_a_check_that_ends_without_an_answer_writes_nothing_on_an_order_paid_meanwhile(bool $is_locked): void {
        $this->fresh_store(false);
        if ($is_locked) {
            $this->captured('track-2', 'attempt-1');
        }
        $this->during_the_check_of('track-2', function () use ($is_locked) {
            $this->record_the_other_payment(array(self::UNVERIFIED, self::UNVERIFIED_REQUESTED));
            if ($is_locked) {
                self::assertNotNull(OrderLock::acquire(self::ID));
            }
        });
        $this->notify('track-2', 'attempt-1');

        self::assertSame(array(), preg_grep('/reconcile/', array_keys($this->saved()['meta'])));
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
        self::assertSame(array(), $this->saved()['notes']);
    }

    /** @return array<string,array{0:int}> How often the queued track was asked about before. */
    public static function runs_of_a_queued_track(): array {
        return array('first check' => array(0), 'last check' => array(3));
    }

    /** Another process settled the queued track while UPayments did not answer this one. */
    #[DataProvider('runs_of_a_queued_track')]
    public function test_a_track_that_was_settled_during_its_check_does_not_come_back(int $runs): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->notify('track-1', 'attempt-1');
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE][0]['runs'] = $runs;
        $this->at(2);
        $GLOBALS['supcheckout_test_cron'] = array();
        $this->during_the_check_of('track-1', function () { $this->record_the_other_payment(array(self::QUEUE)); });
        PaymentLifecycle::reconcile_secondary(self::ID);

        self::assertSame(array(), $this->queued());
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
        self::assertSame(array(), $this->saved()['notes']);
    }

    /** @return array<string,array{0:bool,1:bool}> Whether the notification of the last try comes during the check; HPOS. */
    public static function current_attempt_in_a_full_queue(): array {
        return array(
            'before it, posts' => array(false, false), 'before it, HPOS' => array(false, true),
            'during its check, posts' => array(true, false), 'during its check, HPOS' => array(true, true),
        );
    }

    /**
     * Four tries on the current payment page. The first one is queued, was paid, and its
     * notification comes again. The one of the last try is kept before, or arrives during the check.
     */
    #[DataProvider('current_attempt_in_a_full_queue')]
    public function test_a_full_queue_never_drops_the_current_payment_that_is_recorded(bool $is_during_check, bool $hpos): void {
        $write = 0;
        do {
            $this->fresh_store($hpos);
            foreach (array('track-1', 'track-8', 'track-9', 'track-2') as $track) {
                if ($track !== 'track-2' || !$is_during_check) {
                    $this->notify($track, 'attempt-1');
                }
            }
            if ($is_during_check) {
                $this->queue_again('track-1', 'track-8', 'track-9');
            }
            self::assertSame(array('track-1', 'track-8', 'track-9'), $this->queued());
            $this->at(1);
            $this->captured('track-1', 'attempt-1');
            $has_arrived = !$is_during_check;
            if ($is_during_check) {
                // Another process, so its writes are not among those of this one.
                $this->during_the_check_of('track-1', function () use (&$has_arrived) {
                    if (\SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0) {
                        return; // This one stopped before.
                    }
                    $left = \SUPCheckout_Test_Lost_Callback_Order::$writes_left;
                    \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
                    $this->notify('track-2', 'attempt-1');
                    \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $left;
                    $has_arrived = true;
                });
            }
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $this->notify('track-1', 'attempt-1');
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            self::assertSame(array(), preg_grep('/dropped some queued/', $this->saved()['notes']), 'stopped after write ' . $write);

            $this->captured('track-2', 'attempt-1');
            $this->nine_hours_pass();
            preg_match_all('/payment ID (payment-track-[12])/', implode(' ', $this->second_payment_notes()), $found);
            $known = array_merge(array($this->saved()['transaction_id']), $found[1]);
            sort($known);
            self::assertSame($has_arrived ? array('payment-track-1', 'payment-track-2') : array('payment-track-1'), $known, 'stopped after write ' . $write);
            $write++;
        } while ($was_stopped);
        self::assertTrue($has_arrived);
        self::assertGreaterThan(5, $write);
    }

    /** The same, and the notification of the last try takes the place of the first one while that is saved. */
    #[DataProvider('storages')]
    public function test_a_full_queue_drops_nothing_for_a_try_on_the_same_page_that_arrives_meanwhile(bool $hpos): void {
        $kept = 0;
        for ($write = 1; $write < 30; $write++) {
            $this->fresh_store($hpos);
            foreach (array('track-1', 'track-8', 'track-9') as $track) {
                $this->notify($track, 'attempt-1');
            }
            $this->queue_again('track-1', 'track-8', 'track-9');
            $this->at(1);
            $this->captured('track-1', 'attempt-1');
            $is_kept = false;
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = array($write, function () use (&$is_kept) {
                $this->notify('track-2', 'attempt-1');
                $is_kept = ($this->saved()['meta'][self::UNVERIFIED] ?? '') === 'track-2';
            });
            $this->notify('track-1', 'attempt-1');
            \SUPCheckout_Test_Lost_Callback_Order::$meanwhile = null;
            if ($is_kept) {
                $kept++;
                self::assertContains('track-2', $this->queued(), 'before write ' . $write);
                self::assertSame(array(), preg_grep('/dropped some queued/', $this->saved()['notes']), 'before write ' . $write);
            }
        }
        self::assertGreaterThan(2, $kept);
    }

    private function queue_again(string ...$tracks): void {
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = array_map(static function ($track) {
            return array('track' => $track, 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry');
        }, $tracks);
    }

    /** UPayments has already said that the current attempt was not paid. */
    public function test_a_final_decline_is_not_checked_again(): void {
        $this->fresh_store(false);
        $this->charge_again('attempt-2');
        $this->answers['track-2'] = array('attempt-2', 'NOT CAPTURED', true);
        $this->notify('track-2', 'attempt-2');
        $this->captured('track-1', 'attempt-1');
        $this->notify('track-1', 'attempt-1');

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** SUPCheckout records nothing on a refunded order, so there is nothing to ask for it. */
    public function test_a_refunded_order_queues_nothing(): void {
        $this->fresh_store(false);
        $this->notify('track-2', 'attempt-1');
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['status'] = 'refunded';
        $this->at(2);
        $this->run_due_events();

        self::assertArrayNotHasKey(self::UNVERIFIED, $this->saved()['meta']);
        self::assertArrayNotHasKey(self::QUEUE, $this->saved()['meta']);
    }

    /** The order went to another gateway while it had a confirmed and an unconfirmed track. */
    public function test_an_order_that_changed_its_gateway_keeps_both_tracks(): void {
        $this->fresh_store(false);
        $this->answers['track-1'] = array('attempt-1', null, false);
        $this->notify('track-1', 'attempt-1');
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        $saved['meta'][self::UNVERIFIED] = 'track-2';
        $saved['meta'][self::UNVERIFIED_REQUESTED] = 'attempt-1';
        $saved['payment_method'] = 'cod';
        unset($saved);
        $this->at(2);
        $this->run_due_events();

        self::assertSame(array('track-1', 'track-2'), array_column($this->saved()['meta'][self::QUEUE], 'track'));
        self::assertArrayHasKey(self::SECONDARY_EVENT, $GLOBALS['supcheckout_test_cron']);
    }

    /** Another plugin's hook fails while the kept track is put aside: the payment is recorded all the same. */
    public function test_a_failing_hook_does_not_stop_the_payment(): void {
        foreach (array('notification of an earlier attempt', 'the current attempt was not paid yet', 'another notification is kept during the check') as $name) {
            $this->fresh_store(false);
            $record = $this->first_payment($name);
            \SUPCheckout_Test_Lost_Callback_Order::$throw_when_queued = 'track-2';
            $record();
            self::assertSame(array('payment-track-1'), $this->saved()['completed_with'], $name);
        }
    }
}
