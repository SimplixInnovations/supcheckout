<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\AttemptPlan;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;

require_once dirname(__DIR__, 2) . '/support/one-order-store.php';

/**
 * A track that UPayments was asked about is never dropped silently, whatever happened to the
 * order during the request. Every way to ask, with every event and every answer. Afterwards only
 * the checks that are scheduled run, never the hourly one: WooCommerce cancels an unpaid order
 * before that comes back.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AskedTrackTest extends TestCase {
    use OneOrderStore;

    private const EVENTS = array(
        'nothing', 'new attempt', 'payment method changed', 'total changed', 'total changed, seen under the lock',
        'cancelled', 'refunded', 'marked as paid by hand',
        'another payment recorded', 'the same payment recorded', 'another notification kept',
        'lock busy afterwards', 'exception while saving',
    );

    /** Name => result and whether it is final; null for no answer. */
    private const ANSWERS = array(
        'CAPTURED' => array('CAPTURED', true),
        'no answer' => null,
        'pending' => array(null, false),
        'decline that is not final' => array('NOT CAPTURED', false),
        'final decline' => array('NOT CAPTURED', true),
        'another payment request' => array('CAPTURED', true),
        'another amount' => array('CAPTURED', true),
        'partially captured' => array('Partially Captured', true),
        'voided' => array('VOIDED', true),
        'refunded at UPayments' => array('REFUND', true),
        // UPayments flags every whitelabel KNET result as final, also while it can still become CAPTURED.
        'empty, flagged as final' => array(null, true),
        'processing, flagged as final' => array('Processing', true),
        'authorized, flagged as final' => array('AUTHORIZED', true),
        'unknown, flagged as final' => array('A new result', true),
        'unknown' => array('A new result', false),
    );
    private const OPEN_BUT_FLAGGED = array('empty, flagged as final', 'processing, flagged as final', 'authorized, flagged as final', 'unknown, flagged as final');
    /** Money moved, but the order cannot be paid with it: the merchant gets one note. */
    private const MONEY_MOVED = array('partially captured', 'voided', 'refunded at UPayments');
    private const NO_PAYMENT = array('final decline', 'another payment request', 'another amount');

    private const AFTER_FOUR_CHECKS = 'hourly check after the four scheduled ones';

    /** @var int */
    private $emails = 0;

    /** @var int */
    private $calls_until_answer = 0;

    /** @var array<int,string> */
    private $scheduled_after_answer = array();

    /** @var array<string,mixed> */
    private $meta_after_answer = array();

    public static function paths(): array {
        $names = array(
            'notification', 'return of the customer', '60-second check', '60-second check of an answered track',
            'hourly check', 'hourly check of an answered track', self::AFTER_FOUR_CHECKS,
            'session lookup', 'queue check', 'notification of an earlier attempt',
        );
        return array_combine($names, array_map(static function ($name) { return array($name); }, $names));
    }

    /** Why a combination cannot happen, or null. */
    private static function impossible(string $event, string $answer): ?string {
        if ($event === 'the same payment recorded' && in_array($answer, self::NO_PAYMENT, true)) {
            return 'UPayments has just confirmed this payment to another process, and that is final';
        }
        return null;
    }

    /**
     * The four checks of the current attempt are used up, UPayments still knows nothing final, and
     * the merchant has the note about it. The hourly check goes on, as for every such order.
     */
    private static function is_at_the_limit(string $path, string $event, string $answer): bool {
        if ($path !== self::AFTER_FOUR_CHECKS) {
            return false;
        }
        if ($event === 'another notification kept') {
            // The other one is then the current one, and UPayments does not answer it either.
            return in_array($answer, array('another payment request', 'another amount'), true);
        }
        // UPayments answers with the changed total, so that is a final word about the payment.
        $open = $event === 'total changed' ? array('no answer') : array_merge(array('no answer', 'pending', 'decline that is not final', 'unknown'), self::OPEN_BUT_FLAGGED);
        return in_array($answer, $open, true) && !in_array($event, array(
            'new attempt', 'payment method changed', 'refunded', 'marked as paid by hand', 'another payment recorded', 'the same payment recorded',
        ), true);
    }

    #[DataProvider('paths')]
    public function test_no_track_is_dropped_silently(string $path): void {
        $wrong = array();
        $cells = 0;
        foreach (self::EVENTS as $event) {
            foreach (array_keys(self::ANSWERS) as $answer) {
                if (self::impossible($event, $answer) !== null) {
                    continue;
                }
                $save = 0;
                do {
                    $save++;
                    $was_thrown = $this->run_cell($path, $event, $answer, $save);
                    $problem = $this->problem($path, $event, $answer);
                    if ($problem !== null) {
                        $wrong[] = "$event, $answer" . ($was_thrown ? " (save $save)" : '') . ": $problem";
                    }
                    $cells++;
                } while ($was_thrown && $save < 40);
            }
        }
        self::assertGreaterThan(80, $cells);
        self::assertSame(array(), $wrong, count($wrong) . ' of ' . $cells);
    }

    /** UPayments never says more than it did: every check ends by itself, whatever happened to the order. */
    #[DataProvider('paths')]
    public function test_no_check_goes_on_for_ever(string $path): void {
        $wrong = array();
        foreach (self::EVENTS as $event) {
            foreach (array_merge(array('no answer', 'pending', 'decline that is not final'), self::OPEN_BUT_FLAGGED) as $answer) {
                $this->run_cell($path, $event, $answer, 1, false);
                $requests = count($GLOBALS['supcheckout_test_http_calls']);
                if ($GLOBALS['supcheckout_test_cron'] !== array() || $this->queued_tracks() !== array() || $requests > 18) {
                    $wrong[] = "$event, $answer: $requests requests";
                }
            }
        }
        self::assertSame(array(), $wrong);
    }

    /**
     * The flag does not make an open result the last word. When it never becomes a capture, the
     * merchant is told once on an unpaid order; on a paid one only about a result that nobody knows.
     */
    #[DataProvider('paths')]
    public function test_an_open_result_flagged_as_final_that_never_changes_ends_with_the_usual_note(string $path): void {
        $wrong = array();
        foreach (self::EVENTS as $event) {
            foreach (self::OPEN_BUT_FLAGGED as $answer) {
                $this->run_cell($path, $event, $answer, 1, false);
                $notes = implode(' | ', $this->saved()['notes']);
                $told = preg_match_all('/this order \\(track track-1\\)|final result for this payment \\((?:NULL|Processing|AUTHORIZED|A new result)\\)/', $notes);
                $is_queued = self::is_queue($path) || $path === self::AFTER_FOUR_CHECKS;
                $is_paid = in_array($event, array('payment method changed', 'another payment recorded', 'another notification kept'), true)
                    || ($event === 'marked as paid by hand' && $is_queued);
                $is_silent = in_array($event, array('refunded', 'the same payment recorded'), true)
                    || ($is_paid && $answer !== 'unknown, flagged as final')
                    || self::is_at_the_limit($path, $event, $answer)
                    // The note of the four checks has already sent the merchant to the dashboard.
                    || ($path === self::AFTER_FOUR_CHECKS && $event === 'marked as paid by hand');
                if ($told !== ($is_silent ? 0 : 1) || strpos($notes, 'could not verify a callback') !== false) {
                    $wrong[] = "$event, $answer: $told: $notes";
                }
            }
        }
        self::assertSame(array(), $wrong);
    }

    /** UPayments has given its last word, so it is not asked again, also when the order has changed. */
    #[DataProvider('paths')]
    public function test_a_settled_track_is_not_asked_about_again(string $path): void {
        $wrong = array();
        foreach (array('nothing', 'new attempt', 'payment method changed') as $event) {
            // The current attempt keeps its four checks when money has moved.
            foreach ($event === 'nothing' ? self::NO_PAYMENT : array_merge(self::NO_PAYMENT, self::MONEY_MOVED) as $answer) {
                if ($path === 'session lookup' && !in_array($answer, array('another payment request', 'another amount'), true) && $event !== 'nothing') {
                    // The lookup only learns that the order has changed, so the queue asks once more.
                    continue;
                }
                $this->run_cell($path, $event, $answer, 1);
                $later = array_slice($GLOBALS['supcheckout_test_http_calls'], $this->calls_until_answer);
                if (preg_grep('#/track-1$#', array_column($later, 'url')) !== array()) {
                    $wrong[] = "$event, $answer";
                }
            }
        }
        self::assertSame(array(), $wrong);
    }

    /** A full queue drops a payment that UPayments reported as pending before one it did not answer about. */
    public function test_the_track_moves_to_the_queue_at_once_and_with_its_reason(): void {
        $reasons = array(
            'no answer' => 'retry', 'CAPTURED' => 'retry', 'pending' => 'pending', 'decline that is not final' => 'pending',
            'empty, flagged as final' => 'pending', 'processing, flagged as final' => 'pending', 'authorized, flagged as final' => 'pending',
            'unknown, flagged as final' => 'unknown',
        );
        foreach (array('new attempt', 'payment method changed') as $event) {
            foreach ($reasons as $answer => $kind) {
                $this->run_cell('notification', $event, $answer, 1);
                $meta = $this->meta_after_answer;
                self::assertSame(array(array('track-1', $kind)), array_map(static function ($entry) {
                    return array($entry['track'], $entry['kind']);
                }, $meta[self::QUEUE] ?? array()), "$event, $answer");
                self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $meta, "$event, $answer");
                self::assertCount(1, $this->scheduled_after_answer, "$event, $answer");
            }
        }
    }

    /** UPayments has said that money moved, and the customer pays again before the order got its note about that. */
    public function test_a_final_result_without_its_note_is_not_forgotten_by_a_new_attempt(): void {
        foreach (array('Partially Captured' => 1, 'NOT CAPTURED' => 0) as $result => $notes) {
            $ask = $this->prepare('notification');
            $this->answers['track-1'] = array('attempt-1', $result, true);
            $ask();
            $this->start_attempt('attempt-3', 'one_time');
            $this->notify('track-3', 'attempt-3');
            self::assertSame(array(), $this->queued_tracks(), $result . ' is known, so nothing is asked');
            for ($round = 1; $round <= 20; $round++) {
                $this->at(10 * $round);
                $this->run_due_events();
            }
            self::assertSame($notes, substr_count(implode(' | ', $this->saved()['notes']), "(track track-1): $result."), $result);
            self::assertSame(array(), $this->queued_tracks(), $result);
        }
    }

    /** The note about a known result takes no place in the queue, where tracks wait that nobody has asked about. */
    public function test_a_known_result_pushes_no_waiting_track_out_of_a_full_queue(): void {
        $ask = $this->prepare('notification');
        $this->answers['track-1'] = array('attempt-1', 'Partially Captured', true);
        $ask();
        $waiting = array();
        foreach (array('track-7', 'track-8', 'track-9') as $track) {
            $waiting[] = array('track' => $track, 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry');
        }
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE] = $waiting;
        $this->start_attempt('attempt-3', 'one_time');
        $this->notify('track-3', 'attempt-3');

        self::assertSame(array('track-7', 'track-8', 'track-9'), $this->queued_tracks());
        self::assertSame(1, substr_count(implode(' | ', $this->saved()['notes']), '(track track-1): Partially Captured.'));
    }

    /** An open result that was stored with the flag is asked about again when the customer pays once more. */
    public function test_an_open_result_flagged_as_final_moves_to_the_queue_with_a_new_attempt(): void {
        foreach (self::OPEN_BUT_FLAGGED as $answer) {
            $ask = $this->prepare('notification');
            $this->answers['track-1'] = array('attempt-1', self::ANSWERS[$answer][0], true);
            $ask();
            // The merchant has a note about the amount of this payment, from before the total was corrected.
            \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_simplixpay_upayments_secondary_noted_v1'] = array('track-1');
            $this->start_attempt('attempt-3', 'one_time');
            $this->notify('track-3', 'attempt-3');
            self::assertSame(array('track-1'), $this->queued_tracks(), $answer);
            $kind = $answer === 'unknown, flagged as final' ? 'unknown' : 'pending';
            self::assertSame($kind, $this->saved()['meta'][self::QUEUE][0]['kind'], $answer);
            $queue = (new \ReflectionMethod(PaymentLifecycle::class, 'secondary_pending'))->invoke(null, new \SUPCheckout_Test_Lost_Callback_Order(self::ID));
            self::assertSame($kind, $queue[0]['kind'], $answer);
            $this->captured('track-1', 'attempt-1');
            for ($round = 1; $round <= 10; $round++) {
                $this->at(10 * $round);
                $this->run_due_events();
            }
            self::assertSame(array('payment-track-1'), $this->saved()['completed_with'], $answer);
        }
    }

    /** The checks of an open result are used up. Then the capture is notified while another process works on the order. */
    public function test_a_capture_after_an_open_result_flagged_as_final_survives_a_busy_order(): void {
        $ask = $this->prepare('notification');
        $this->answers['track-1'] = array('attempt-1', null, true);
        $ask();
        for ($round = 1; $round <= 6; $round++) {
            $this->at(10 * $round);
            $this->run_due_events();
        }
        self::assertStringContainsString('final result for this payment (NULL)', implode(' | ', $this->saved()['notes']));
        $this->captured('track-1', 'attempt-1');
        $upayments = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = function ($url) use ($upayments) {
            OrderLock::acquire(self::ID);
            return $upayments($url);
        };
        $this->at(70);
        $this->notify('track-1', 'attempt-1');
        $GLOBALS['supcheckout_test_http_response'] = $upayments;
        self::assertSame(array('track-1'), $this->queued_tracks());
        for ($round = 8; $round <= 12; $round++) {
            $this->at(10 * $round);
            $this->run_due_events();
        }

        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
    }

    /** The merchant has the note about an open result. The money moves later, and that is news. */
    public function test_money_that_moves_after_the_note_about_an_open_result_is_noted(): void {
        $ask = $this->prepare('notification');
        $this->answers['track-1'] = array('attempt-1', null, true);
        $ask();
        for ($round = 1; $round <= 6; $round++) {
            $this->at(10 * $round);
            $this->run_due_events();
        }
        self::assertStringContainsString('final result for this payment (NULL)', implode(' | ', $this->saved()['notes']));
        $this->answers['track-1'] = array('attempt-1', 'Partially Captured', true);
        $this->start_attempt('attempt-3', 'one_time');
        $this->at(70);
        $this->notify('track-1', 'attempt-1');

        self::assertSame(1, substr_count(implode(' | ', $this->saved()['notes']), '(track track-1): Partially Captured.'));
        self::assertSame(array(), $this->queued_tracks());
    }

    /** Without the flag UPayments has not said its last word about a voided or refunded payment either. */
    public function test_money_that_moved_is_no_last_word_without_the_flag(): void {
        foreach (array('Partially Captured', 'VOIDED', 'REFUND') as $result) {
            $ask = $this->prepare('queue check');
            $this->answers['track-1'] = array('attempt-1', $result, false);
            $ask();
            self::assertSame(array('track-1'), $this->queued_tracks(), $result);
            self::assertStringNotContainsString('track-1', implode(' | ', $this->saved()['notes']), $result);

            // The same when it is the stored result of an attempt that is replaced.
            $ask = $this->prepare('notification');
            $this->answers['track-1'] = array('attempt-1', $result, false);
            $ask();
            $this->start_attempt('attempt-3', 'one_time');
            $this->notify('track-3', 'attempt-3');
            self::assertSame(array('track-1'), $this->queued_tracks(), $result);
            self::assertStringNotContainsString('track-1', implode(' | ', $this->saved()['notes']), $result);
        }
    }

    /** The merchant refunds the noted second payment, and UPayments answers without the flag: it is not "not completed". */
    public function test_a_noted_second_payment_is_never_reported_as_not_completed(): void {
        foreach (array('another payment recorded', 'payment method changed') as $event) {
            foreach (array('REFUND', 'VOIDED', 'Partially Captured', 'A new result') as $result) {
                foreach (array('track-1' => 0, 'track-5' => 1) as $track => $new_notes) {
                    $this->run_cell('notification of an earlier attempt', $event, 'CAPTURED', 1);
                    $notes = $this->saved()['notes'];
                    self::assertStringContainsString('payment ID payment-track-1', implode(' | ', $notes));
                    $this->answers[$track] = array('attempt-1', $result, false);
                    $this->at(400);
                    $this->notify($track, 'attempt-1');
                    for ($round = 1; $round <= 10; $round++) {
                        $this->at(400 + 10 * $round);
                        $this->run_due_events();
                    }
                    $added = array_slice($this->saved()['notes'], count($notes));
                    self::assertCount($new_notes, $added, "$event, $result, $track: " . implode(' | ', $added));
                    self::assertSame(array(), $this->queued_tracks());
                }
            }
        }
    }

    /** The payment was noted while the order had another payment method. Now the order can be paid with it again. */
    public function test_a_noted_capture_is_still_recorded_when_the_order_is_back_at_upayments(): void {
        $this->run_cell('notification of an earlier attempt', 'payment method changed', 'CAPTURED', 1);
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        self::assertStringContainsString('payment ID payment-track-1', implode(' | ', $saved['notes']));
        $saved = array('payment_method' => 'upayments', 'status' => 'pending') + $saved;
        $this->at(400);
        $this->notify('track-1', 'attempt-1');

        self::assertSame(array('payment-track-1'), $saved['completed_with']);
    }

    /** Only the note about the current attempt's own track makes another one needless. */
    public function test_an_unknown_result_nobody_told_about_is_noted_on_an_order_paid_by_hand(): void {
        foreach (array('track-1' => '', 'track-5' => '1') as $track => $exhausted) {
            $ask = $this->prepare('notification');
            $this->answers['track-1'] = $this->answers['track-5'] = array('attempt-1', 'A new result', false);
            $ask();
            $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
            $saved['status'] = 'processing';
            $saved['meta']['_simplixpay_upayments_reconcile_exhausted_v1'] = $exhausted;
            $saved['meta'][self::QUEUE] = array(array('track' => $track, 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'unknown'));
            $GLOBALS['supcheckout_test_cron'] = array();
            PaymentLifecycle::resume_secondary_checks(self::ID);
            for ($round = 1; $round <= 10; $round++) {
                $this->at(10 * $round);
                $this->run_due_events();
            }
            self::assertSame(1, substr_count(implode(' | ', $saved['notes']), "(track $track) as not completed"), $track);
            unset($saved);
        }
    }

    /** Without any answer the merchant must look for a capture, also when the checks of the attempt ended with a note. */
    public function test_a_track_nobody_could_check_is_noted_on_an_order_paid_by_hand(): void {
        $this->run_cell('notification', 'marked as paid by hand', 'unknown', 1, false);
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        self::assertSame('1', (string) $saved['meta']['_simplixpay_upayments_reconcile_exhausted_v1']);
        $this->answers = array();
        $saved['meta'][self::QUEUE] = array(array('track' => 'track-1', 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry'));
        PaymentLifecycle::resume_secondary_checks(self::ID);
        for ($round = 1; $round <= 10; $round++) {
            $this->at(400 + 10 * $round);
            $this->run_due_events();
        }

        self::assertStringContainsString('could not verify a callback for another payment attempt on this order (track track-1)', implode(' | ', $saved['notes']));
    }

    /** The order was marked as paid by hand, and nobody knows the result: one note, whoever asked last. */
    #[DataProvider('paths')]
    public function test_an_unknown_result_on_an_order_paid_by_hand_is_noted_once(string $path): void {
        foreach (array('unknown', 'unknown, flagged as final') as $answer) {
            $this->run_cell($path, 'marked as paid by hand', $answer, 1, false);

            self::assertCount(1, $this->saved()['notes'], $answer . ': ' . implode(' | ', $this->saved()['notes']));
            self::assertSame(array(), $this->queued_tracks(), $answer);
        }
    }

    /** An older answer comes after the final one, and then only such answers: the merchant still hears about the money. */
    public function test_an_older_answer_does_not_stop_the_note_about_a_final_result(): void {
        $ask = $this->prepare('notification');
        $this->answers['track-1'] = array('attempt-1', 'Partially Captured', true);
        $ask();
        $this->answers['track-1'] = array('attempt-1', null, false);
        for ($round = 1; $round <= 10; $round++) {
            $this->at(10 * $round);
            $this->run_due_events();
        }

        self::assertSame(1, substr_count(implode(' | ', $this->saved()['notes']), 'final result for this payment (Partially Captured)'));
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** The merchant was told to refund the second payment. UPayments' notification about that refund is no news. */
    public function test_the_refund_of_a_noted_second_payment_gets_no_second_note(): void {
        foreach (array('another payment recorded', 'payment method changed') as $event) {
            $this->run_cell('notification of an earlier attempt', $event, 'CAPTURED', 1);
            $notes = $this->saved()['notes'];
            self::assertStringContainsString('payment ID payment-track-1', implode(' | ', $notes), $event);
            $this->answers['track-1'] = array('attempt-1', 'REFUND', true);
            $this->at(400);
            $this->notify('track-1', 'attempt-1');
            self::assertSame($notes, $this->saved()['notes'], $event);
            self::assertSame(array(), $this->queued_tracks(), $event);
        }

        // The merchant has set the order back to UPayments, so it is the payment of the current attempt.
        $this->run_cell('notification', 'payment method changed', 'CAPTURED', 1);
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        $saved = array('payment_method' => 'upayments', 'status' => 'pending') + $saved;
        $notes = $saved['notes'];
        $this->answers['track-1'] = array('attempt-1', 'REFUND', true);
        $this->at(400);
        $this->notify('track-1', 'attempt-1');
        self::assertSame('REFUND', $saved['meta']['_simplixpay_upayments_provider_result_v1'] ?? '');
        self::assertSame($notes, $saved['notes']);
    }

    /** The final result comes after the note that there was none yet: it is noted, and the hourly check ends. */
    public function test_a_late_final_result_ends_the_hourly_check(): void {
        $this->run_cell(self::AFTER_FOUR_CHECKS, 'nothing', 'partially captured', 1);

        self::assertSame('track-1', $this->meta_after_answer['_supcheckout_sweep_parked_v1'] ?? '');
        self::assertSame(array(), $this->scheduled_after_answer);
    }

    /** A second notification of the same payment brings no second note. */
    public function test_a_final_result_is_noted_once(): void {
        foreach (self::MONEY_MOVED as $answer) {
            foreach (array('nothing', 'new attempt') as $event) {
                $this->run_cell('notification', $event, $answer, 1);
                $this->at(400);
                $this->notify('track-1', 'attempt-1');
                self::assertNull($this->problem('notification', $event, $answer), "$event, $answer");
            }
        }
    }

    /** Another process still works on the order: the track is queued, and the cursors are not touched under its hands. */
    public function test_a_busy_order_only_gets_the_track_into_its_queue(): void {
        $this->run_cell('notification', 'new attempt, and its lock is busy', 'no answer', 1);

        self::assertSame(array('track-1'), array_column($this->meta_after_answer[self::QUEUE], 'track'));
        self::assertSame('track-1', $this->meta_after_answer['_simplixpay_upayments_unverified_track_v1']);
        self::assertSame(array('payment-track-1'), $this->saved()['completed_with']);
    }

    /** Only a final result of this very track that is no payment settles it. */
    public function test_a_stored_result_settles_only_its_own_track_and_never_a_payment(): void {
        foreach (array('another try was declined, finally', 'new attempt, and a payment that was not recorded') as $event) {
            $this->run_cell('notification', $event, 'no answer', 1);
            self::assertContains('track-1', array_column($this->meta_after_answer[self::QUEUE] ?? array(), 'track'), $event);
        }
    }

    /** WooCommerce completes no refunded order, so the queue must not try again or tell the merchant that it failed. */
    public function test_the_queue_leaves_an_order_alone_that_was_refunded_meanwhile(): void {
        $this->run_cell('queue check', 'refunded', 'CAPTURED', 1);

        self::assertSame(array(), $this->scheduled_after_answer);
        self::assertSame(array('refunded', array()), array($this->saved()['status'], $this->saved()['notes']));
    }

    /** The order names five earlier attempts. A track that waits while a sixth one is started ends with the usual note. */
    public function test_a_queued_track_of_a_forgotten_attempt_is_not_dropped_silently(): void {
        $ask = $this->prepare('queue check');
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_simplixpay_upayments_prior_requested_v1'] = array('attempt-3');
        $ask();
        for ($round = 1; $round <= 10; $round++) {
            $this->at(60 + 10 * $round);
            $this->run_due_events();
        }

        self::assertSame(array(), $this->queued_tracks());
        self::assertStringContainsString('track-1', implode(' | ', $this->saved()['notes']));

        // The same when it is forgotten during the request.
        $this->run_cell('queue check', 'its attempt is forgotten', 'CAPTURED', 1);
        self::assertSame(array('track-1'), array_column($this->meta_after_answer[self::QUEUE] ?? array(), 'track'));
        self::assertSame(array(), $this->queued_tracks());
        self::assertStringContainsString('track-1', implode(' | ', $this->saved()['notes']));
    }

    /** HTTP 403 comes without an answer about the payment, so it settles nothing. */
    public function test_a_refused_status_check_settles_nothing(): void {
        foreach (array('nothing' => 'simplixpay_upayments_reconcile_order[42]', 'new attempt' => 'simplixpay_upayments_reconcile_secondary[42]') as $event => $check) {
            $ask = $this->prepare('notification');
            $GLOBALS['supcheckout_test_http_response'] = function () use ($event) {
                $this->meanwhile('notification', $event, 1);
                return array('response' => array('code' => 403), 'body' => '');
            };
            $ask();
            self::assertSame(array($check), array_keys($GLOBALS['supcheckout_test_cron']), $event);
        }
    }

    /** The order was deleted while the queue asked about its first track: the next one is not asked about. */
    public function test_the_queue_stops_when_the_order_is_deleted(): void {
        $ask = $this->prepare('queue check');
        $queue = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'][self::QUEUE];
        $queue[] = array('track' => 'track-2') + $queue[0];
        unset($queue);
        $asked = array();
        $GLOBALS['supcheckout_test_http_response'] = function ($url) use (&$asked) {
            $asked[] = basename($url);
            $this->meanwhile('queue check', 'deleted', 1);
            return array('response' => array('code' => 500), 'body' => '');
        };
        $ask();

        self::assertSame(array('track-1'), $asked);
    }

    /** Another plugin deletes the order while its payment is recorded, and fails. */
    public function test_an_order_that_is_deleted_while_it_is_paid_stays_deleted(): void {
        $ask = $this->prepare('notification');
        $this->captured('track-1', 'attempt-1');
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = function () {
            $this->meanwhile('notification', 'deleted', 1);
            \SUPCheckout_Test_Lost_Callback_Order::$throw_at_save = \SUPCheckout_Test_Lost_Callback_Order::$saves + 1;
            throw new \RuntimeException('a hook failed');
        };
        $ask();

        self::assertArrayNotHasKey(self::ID, \SUPCheckout_Test_Lost_Callback_Order::$saved);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
    }

    /** What keeps a track in the queue: everything that is no word of UPayments about the payment. */
    public function test_a_queued_track_stays_until_upayments_has_settled_it(): void {
        $is_open = new \ReflectionMethod(PaymentLifecycle::class, 'is_secondary_open');
        foreach (array('unexpected_http_403', 'unexpected_http_500', 'unexpected_http_401', 'credentials_missing', 'status_url_invalid', 'local_preflight_failed', 'unknown_attempt', 'secondary_pending', 'binding_changed_under_lock') as $reason) {
            self::assertTrue($is_open->invoke(null, array('state' => 'unchanged', 'reason' => $reason)), $reason);
        }
        foreach (array('captured', 'refunded', 'gateway_changed', 'duplicate_capture', 'secondary_not_captured', 'binding_amount', 'binding_track_id', 'invalid_request') as $reason) {
            self::assertFalse($is_open->invoke(null, array('state' => 'unchanged', 'reason' => $reason)), $reason);
        }

        // And the queue asks that question: HTTP 403 leaves the track and its next check.
        $ask = $this->prepare('queue check');
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 403), 'body' => '');
        $ask();
        self::assertSame(array('track-1'), $this->queued_tracks());
        self::assertCount(1, $GLOBALS['supcheckout_test_cron']);
    }

    /** The customer pays a second page while the lookup of the payment session finds the first payment. */
    public function test_a_notification_that_comes_during_the_lookup_is_not_lost(): void {
        $ask = $this->prepare('session lookup');
        $this->captured('track-1', 'attempt-1');
        $upayments = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = function ($url) use ($upayments) {
            $response = $upayments($url);
            if (strpos($url, '?session_id=') !== false) {
                $before = $this->saved();
                $this->notify('track-2', 'attempt-1');
                self::assertSame('track-2', $this->saved()['meta'][self::UNVERIFIED]);
                \SUPCheckout_Test_Lost_Callback_Order::remember(self::ID, $before);
            }
            return $response;
        };
        $ask();
        \SUPCheckout_Test_Lost_Callback_Order::end_process();
        $this->captured('track-2', 'attempt-1');
        for ($round = 1; $round <= 10; $round++) {
            $this->at(60 + 10 * $round);
            $this->run_due_events();
        }

        $saved = $this->saved();
        self::assertCount(1, $saved['completed_with']);
        self::assertSame(1, substr_count(implode(' | ', $saved['notes']), 'payment ID payment-track-'));
    }

    /** A stored total that cannot be read for a moment says nothing about the payment. */
    public function test_an_unreadable_total_does_not_settle_a_track(): void {
        $this->run_cell('notification', 'new attempt, and the stored total cannot be read', 'CAPTURED', 1);

        self::assertSame(array('track-1'), array_column($this->meta_after_answer[self::QUEUE] ?? array(), 'track'));
    }

    /** The merchant was told that WooCommerce cannot record this payment. More runs would only repeat its emails. */
    public function test_a_payment_that_cannot_be_recorded_gets_no_more_checks_than_before(): void {
        $this->run_cell(self::AFTER_FOUR_CHECKS, 'lock busy, and the payment could not be recorded before', 'CAPTURED', 1);

        self::assertArrayNotHasKey(self::QUEUE, $this->meta_after_answer);
        self::assertSame(array(), $this->scheduled_after_answer);
    }

    /** Another process has settled the track during the request, so nothing is left to check. */
    public function test_a_track_that_was_settled_meanwhile_gets_no_new_check(): void {
        foreach (array('its check ended', 'refunded, and payment method changed') as $event) {
            $this->run_cell('notification', $event, 'no answer', 1, false);
            self::assertSame(array(), $this->scheduled_after_answer, $event);
        }
    }

    /** The server stopped right after it recorded another payment, so this track is still a cursor of the paid order. */
    public function test_a_track_on_an_order_that_another_payment_has_paid_moves_to_the_queue(): void {
        foreach (array('no answer', 'CAPTURED') as $answer) {
            $this->run_cell('notification', 'another payment recorded, not cleaned up', $answer, 1);
            $saved = $this->saved();
            self::assertSame(array('processing', 'payment-track-2'), array($saved['status'], $saved['transaction_id']), $answer);
            self::assertSame(1, substr_count(implode(' | ', $saved['notes']), 'payment ID payment-track-1'), $answer);
            self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $saved['meta'], $answer);
        }
        foreach (self::MONEY_MOVED as $answer) {
            $this->run_cell('notification', 'another payment recorded, not cleaned up', $answer, 1);
            self::assertSame(1, substr_count(implode(' | ', $this->saved()['notes']), '(track track-1)'), $answer);
            self::assertArrayNotHasKey(self::QUEUE, $this->meta_after_answer, $answer);
        }
        $this->run_cell('notification', 'another payment recorded, not cleaned up, and its lock is busy', 'voided', 1);
        self::assertArrayNotHasKey(self::QUEUE, $this->meta_after_answer);
        self::assertSame(1, substr_count(implode(' | ', $this->saved()['notes']), '(track track-1): VOIDED.'));
        // This one is no payment of the order, so nothing is left to check.
        $this->run_cell('notification', 'another payment recorded, not cleaned up', 'another payment request', 1);
        self::assertSame(array(), $this->scheduled_after_answer);
        self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $this->saved()['meta']);
    }

    /** Another process has settled the track, so an amount that does not match is no news for the merchant. */
    public function test_an_order_that_was_settled_meanwhile_gets_no_note_about_the_amount(): void {
        foreach (array('new attempt, and the same payment recorded', 'refunded, and its check ended') as $event) {
            $this->run_cell('notification', $event, 'another amount', 1);
            self::assertStringNotContainsString('track-1)', implode(' | ', $this->saved()['notes']), $event);
        }
    }

    private function queued_tracks(): array {
        return array_column($this->saved()['meta'][self::QUEUE] ?? array(), 'track');
    }

    /** The order was deleted during the request: nothing is saved, noted or scheduled for it. */
    #[DataProvider('paths')]
    public function test_a_deleted_order_stays_deleted(string $path): void {
        $wrong = array();
        foreach (array_keys(self::ANSWERS) as $answer) {
            foreach (array('deleted', 'deleted, and its lock is busy') as $event) {
                $this->run_cell($path, $event, $answer, 1);
                if (isset(\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]) || $GLOBALS['supcheckout_test_cron'] !== array()) {
                    $wrong[] = "$event, $answer: " . json_encode(array_keys($GLOBALS['supcheckout_test_cron']));
                }
            }
        }
        self::assertSame(array(), $wrong);
    }

    private static function is_queue(string $path): bool {
        return $path === 'queue check' || $path === 'notification of an earlier attempt';
    }

    /** Starts with a subscription payment. For the queue the customer has started a one-time one since. */
    private function prepare(string $path): callable {
        $this->fresh_store(false);
        $this->emails = 0;
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = function () { $this->emails++; };
        $this->start_attempt('attempt-1', 'monthly');
        if (self::is_queue($path)) {
            $this->start_attempt('attempt-2', 'one_time');
        }
        if (strpos($path, 'answered track') !== false) {
            $this->answers['track-1'] = array('attempt-1', null, false);
        }
        $hourly = static function () { PaymentLifecycle::sweep_order(self::ID); };
        switch ($path) {
            case 'notification':
            case 'notification of an earlier attempt':
                return function () { $this->notify('track-1', 'attempt-1'); };
            case 'return of the customer':
                return function () { $this->notify('track-1', 'attempt-1', 'browser'); };
            case '60-second check':
            case '60-second check of an answered track':
            case 'queue check':
                $this->notify('track-1', 'attempt-1');
                $this->at(2);
                return function () { $this->run_due_events(); };
            case 'hourly check':
            case 'hourly check of an answered track':
                $this->notify('track-1', 'attempt-1');
                $GLOBALS['supcheckout_test_cron'] = array();
                $this->at(50);
                return $hourly;
            case self::AFTER_FOUR_CHECKS:
                $this->notify('track-1', 'attempt-1');
                foreach (array(10, 20, 30, 40) as $minutes) {
                    $this->at($minutes);
                    $this->run_due_events();
                }
                self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
                $this->at(50);
                return $hourly;
            case 'session lookup':
                $this->know_the_session();
                $this->at(50);
                return static function () { PaymentLifecycle::recover_lost_callback(self::ID); };
        }
        throw new \LogicException($path);
    }

    /** What the checkout stores for a new payment page. */
    private function start_attempt(string $requested, string $plan): void {
        $order = new \SUPCheckout_Test_Lost_Callback_Order(self::ID);
        $current = $order->get_meta('UPayments_order_id');
        AttemptPlan::remember($order, $requested, $plan, '1', null);
        AttemptPlan::clear($order);
        if ($plan !== 'one_time') {
            $order->update_meta_data('_upay_subscription_plan', $plan);
            $order->update_meta_data('_upay_subscription_interval', '1');
            $order->update_meta_data('_upay_subscription_status', 'active');
            $order->update_meta_data('UPayments_AutoDeduction', 'no');
        }
        if ($current !== $requested) {
            $order->update_meta_data('_simplixpay_upayments_prior_requested_v1', array_merge((array) ($order->get_meta('_simplixpay_upayments_prior_requested_v1') ?: array()), array($current)));
            $order->update_meta_data('UPayments_order_id', $requested);
        }
        $order->save();
    }

    /** @return bool Whether the save that had to fail was reached. */
    private function run_cell(string $path, string $event, string $answer, int $save, bool $is_answered_later = true): bool {
        $ask = $this->prepare($path);
        $given = self::ANSWERS[$answer];
        unset($this->answers['track-1']);
        if ($given !== null) {
            $this->answers['track-1'] = array($answer === 'another payment request' ? 'attempt-9' : 'attempt-1', $given[0], $given[1]);
        }
        $upayments = $GLOBALS['supcheckout_test_http_response'];
        $is_asked = false;
        $GLOBALS['supcheckout_test_http_response'] = function ($url) use ($upayments, $path, $event, $answer, $save, &$is_asked) {
            if (strpos($url, '?session_id=') !== false) {
                $given = $this->answers;
                $this->answers['track-1'] = array('attempt-1', null, false);
                $response = $upayments($url);
                $this->answers = $given;
                return $response;
            }
            if ($is_asked || substr($url, -strlen('/track-1')) !== '/track-1') {
                return $upayments($url);
            }
            $is_asked = true;
            $this->calls_until_answer = count($GLOBALS['supcheckout_test_http_calls']);
            $response = $upayments($url);
            if ($answer === 'another amount') {
                $response['body'] = str_replace('10.000', '9.000', $response['body']);
            }
            $before = $this->saved();
            $this->meanwhile($path, $event, $save);
            \SUPCheckout_Test_Lost_Callback_Order::remember(self::ID, $before);
            return $response;
        };
        try {
            $ask();
        } catch (\RuntimeException $e) {
            // WP-Cron: the process ends, and its event is gone.
            self::assertSame('a hook failed', $e->getMessage());
        }
        \SUPCheckout_Test_Lost_Callback_Order::end_process();
        self::assertTrue($is_asked, "$path, $event, $answer: UPayments was asked");
        $this->scheduled_after_answer = array_keys($GLOBALS['supcheckout_test_cron']);
        $this->meta_after_answer = \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'] ?? array();
        $was_thrown = $event === 'exception while saving'
            && \SUPCheckout_Test_Lost_Callback_Order::$saves >= \SUPCheckout_Test_Lost_Callback_Order::$throw_at_save;
        \SUPCheckout_Test_Lost_Callback_Order::$throw_at_save = null;

        if ($is_answered_later && !in_array($answer, array_merge(self::NO_PAYMENT, self::MONEY_MOVED), true)) {
            $this->captured('track-1', 'attempt-1');
        }
        if ($answer === 'another amount') {
            $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($upayments) {
                $response = $upayments($url);
                return substr($url, -strlen('/track-1')) === '/track-1' ? array('body' => str_replace('10.000', '9.000', $response['body'])) + $response : $response;
            };
        }
        if ($event === 'another notification kept') {
            $this->captured('track-2', self::is_queue($path) ? 'attempt-2' : 'attempt-1');
        }
        for ($round = 1; $round <= 20; $round++) {
            $this->at(60 + 10 * $round);
            $this->run_due_events();
        }
        return $was_thrown;
    }

    /** Another process, during the request. */
    private function meanwhile(string $path, string $event, int $save): void {
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
        $current = self::is_queue($path) ? 'attempt-2' : 'attempt-1';
        switch ($event) {
            case 'new attempt':
                $this->start_attempt('attempt-3', 'one_time');
                return;
            case 'its attempt is forgotten':
                $saved['meta']['_simplixpay_upayments_prior_requested_v1'] = array('attempt-3');
                return;
            case 'another try was declined, finally':
                $saved['meta'] = array(
                    '_simplixpay_upayments_status_track_v1' => 'track-2', '_simplixpay_upayments_status_requested_v1' => 'attempt-1',
                    '_simplixpay_upayments_provider_result_v1' => 'NOT CAPTURED', '_supcheckout_provider_terminal_v1' => 'track-2',
                ) + $saved['meta'];
                return;
            case 'new attempt, and a payment that was not recorded':
                $saved['meta'] = array(
                    '_simplixpay_upayments_status_track_v1' => 'track-1', '_simplixpay_upayments_status_requested_v1' => 'attempt-1',
                    '_simplixpay_upayments_provider_result_v1' => 'CAPTURED', '_supcheckout_provider_terminal_v1' => 'track-1',
                ) + $saved['meta'];
                $this->start_attempt('attempt-3', 'one_time');
                return;
            case 'new attempt, and the stored total cannot be read':
                $this->start_attempt('attempt-3', 'one_time');
                $GLOBALS['supcheckout_test_subscription_presentation']['meta'][self::ID]['_order_total'] = '';
                return;
            case 'lock busy, and the payment could not be recorded before':
                $saved['meta']['_simplixpay_upayments_capture_apply_failed_v1'] = '1';
                self::assertNotNull(OrderLock::acquire(self::ID));
                return;
            case 'new attempt, and its lock is busy':
                $this->start_attempt('attempt-3', 'one_time');
                self::assertNotNull(OrderLock::acquire(self::ID));
                return;
            case 'payment method changed':
                $saved['payment_method'] = 'cod';
                $saved['status'] = 'processing';
                return;
            case 'total changed':
                \SUPCheckout_Test_Lost_Callback_Order::change_total(self::ID, '12.000');
                return;
            case 'total changed, seen under the lock':
                // As with the posts storage: the stored total is still in the memory of this process.
                $saved['total'] = '12.000';
                return;
            case 'cancelled':
            case 'refunded':
                $saved['status'] = $event;
                return;
            case 'another payment recorded, not cleaned up, and its lock is busy':
                self::assertNotNull(OrderLock::acquire(self::ID));
                // No break.
            case 'another payment recorded, not cleaned up':
                $saved = array('status' => 'processing', 'transaction_id' => 'payment-track-2') + $saved;
                $saved['meta'] = array(
                    '_upay_verified_capture' => '1', 'UPayments_TrackID' => 'track-2',
                    '_simplixpay_upayments_status_track_v1' => 'track-2', '_simplixpay_upayments_status_requested_v1' => 'attempt-1',
                ) + $saved['meta'];
                return;
            case 'refunded, and payment method changed':
                $saved['status'] = 'refunded';
                $saved['payment_method'] = 'cod';
                return;
            case 'refunded, and its check ended':
                $saved['status'] = 'refunded';
                // No break.
            case 'its check ended':
                unset($saved['meta']['_simplixpay_upayments_unverified_track_v1'], $saved['meta']['_simplixpay_upayments_unverified_requested_v1']);
                return;
            case 'deleted':
            case 'deleted, and its lock is busy':
                unset($GLOBALS['supcheckout_test_status_orders'][self::ID]);
                $GLOBALS['supcheckout_test_cron'] = array();
                if ($event !== 'deleted') {
                    self::assertNotNull(OrderLock::acquire(self::ID));
                }
                return;
            case 'marked as paid by hand':
                $saved['status'] = 'processing';
                return;
            case 'another payment recorded':
                $this->captured('track-2', $current);
                $this->notify('track-2', $current);
                self::assertSame('payment-track-2', $saved['transaction_id']);
                return;
            case 'new attempt, and the same payment recorded':
                $this->start_attempt('attempt-3', 'one_time');
                // No break: the payment on the earlier page is recorded.
            case 'the same payment recorded':
                $answer = $this->answers['track-1'] ?? null;
                $this->captured('track-1', 'attempt-1');
                $this->notify('track-1', 'attempt-1');
                self::assertSame('payment-track-1', $saved['transaction_id']);
                $this->answers['track-1'] = $answer;
                return;
            case 'another notification kept':
                $this->notify('track-2', $current);
                return;
            case 'lock busy afterwards':
                self::assertNotNull(OrderLock::acquire(self::ID));
                return;
            case 'exception while saving':
                \SUPCheckout_Test_Lost_Callback_Order::$throw_at_save = \SUPCheckout_Test_Lost_Callback_Order::$saves + $save;
        }
    }

    /** What is wrong with the order in the end, or null. */
    private function problem(string $path, string $event, string $answer): ?string {
        $saved = $this->saved();
        $notes = implode(' | ', $saved['notes']);
        preg_match_all('/payment ID (payment-track-[12])/', $notes, $found);
        // The amount or currency of the payment does not match: the note names the track.
        $mismatches = preg_match_all('/transaction for (?:this order|another payment attempt on this order) \(track track-1\)/', $notes);
        // What moved the money: the note names the result, and the track unless it is the current one.
        $results = preg_match_all('/\(track track-1\) as refunded|final result for this payment \((?:Partially Captured|VOIDED)\)|attempt on this order \(track track-1\): (?:Partially Captured|VOIDED)\./', $notes);
        $actual = array(
            'recorded' => $saved['completed_with'],
            'noted' => $found[1],
            'mismatch' => $mismatches,
            'result' => $results,
            'emails' => $this->emails,
            'plan' => $saved['meta']['_upay_subscription_plan'] ?? '',
            'scheduled' => array_keys($GLOBALS['supcheckout_test_cron']),
            'queued' => $this->queued_tracks(),
        );
        if ($event === 'another notification kept' && !in_array($answer, array_merge(self::NO_PAYMENT, self::MONEY_MOVED), true)) {
            // Either of the two may be the recorded one; both are attempt-1, or the plan follows.
            $known = array_merge($actual['recorded'], $actual['noted']);
            sort($known);
            $actual['noted'] = array();
            $actual['recorded'] = $known === array('payment-track-1', 'payment-track-2') && count($saved['completed_with']) === 1
                ? $saved['completed_with'] : $known;
        }
        $expected = $this->expected($path, $event, $answer, $actual);
        if ($event === 'payment method changed') {
            $actual['order'] = array($saved['payment_method'], $saved['status'], $saved['transaction_id']);
            $expected['order'] = array('cod', 'processing', '');
        } elseif ($event === 'marked as paid by hand') {
            // WooCommerce completes a paid order no second time; the order gets the payment ID.
            $actual['order'] = array($saved['status'], $saved['transaction_id']);
            $expected['order'] = array('processing', $expected['recorded'][0] ?? '');
            $expected['recorded'] = array();
            $expected['emails'] = 0;
        } elseif ($event === 'refunded') {
            $actual['order'] = $saved['status'];
            $expected['order'] = 'refunded';
        }
        if ($event === 'exception while saving') {
            // WooCommerce sends its emails before the save that failed, or not at all.
            $actual['emails'] = max($actual['emails'], count($actual['recorded']));
            // A note is written before the save that remembers it: better twice than never.
            $actual['mismatch'] = min($actual['mismatch'], $expected['mismatch']);
            $actual['result'] = min($actual['result'], $expected['result']);
        }
        if (self::is_at_the_limit($path, $event, $answer)) {
            $actual['told'] = preg_match_all('/keeps checking it automatically|not final, so SUPCheckout checks it again/', $notes) > 0;
            $expected['told'] = true;
        }
        return $actual === $expected ? null : json_encode(array_diff_assoc(array_map('json_encode', $actual), array_map('json_encode', $expected)));
    }

    private function expected(string $path, string $event, string $answer, array $actual): array {
        $has_moved = in_array($answer, self::MONEY_MOVED, true);
        $is_payment = !$has_moved && !in_array($answer, self::NO_PAYMENT, true);
        $recorded = $is_payment ? array('payment-track-1') : array();
        $noted = array();
        $mismatch = $answer === 'another amount' ? 1 : 0;
        $result = $has_moved ? 1 : 0;
        switch ($event) {
            case 'refunded':
                $recorded = array();
                $result = 0;
                break;
            case 'payment method changed':
                $noted = $recorded;
                $recorded = array();
                break;
            case 'total changed':
            case 'total changed, seen under the lock':
                $recorded = array();
                // The amount is compared before the result, so a declined payment is named as well.
                $mismatch = $is_payment || $has_moved || ($event === 'total changed' && $answer === 'final decline') ? 1 : $mismatch;
                $result = 0;
                if ($has_moved && $event !== 'total changed' && (self::is_queue($path) || $path === self::AFTER_FOUR_CHECKS)) {
                    // Nothing asks again, so the note names the result.
                    $mismatch = 0;
                    $result = 1;
                }
                break;
            case 'the same payment recorded':
                // The order shows this payment, so the answer is no news.
                $recorded = array('payment-track-1');
                $result = 0;
                break;
            case 'another payment recorded':
                $noted = $recorded;
                $recorded = array('payment-track-2');
                break;
            case 'another notification kept':
                $recorded = $is_payment && $actual['recorded'] !== array() ? $actual['recorded'] : array('payment-track-2');
                break;
        }
        if (self::is_at_the_limit($path, $event, $answer)) {
            $recorded = array();
            $mismatch = $answer === 'another amount' ? 1 : 0;
        }
        if ($recorded === array('payment-track-1')) {
            $plan = 'monthly';
        } elseif ($event === 'new attempt' || self::is_queue($path)) {
            $plan = '';
        } else {
            $plan = 'monthly';
        }
        return array(
            'recorded' => $recorded,
            'noted' => $noted,
            'mismatch' => $mismatch,
            'result' => $result,
            'emails' => count($recorded),
            'plan' => $plan,
            'scheduled' => array(),
            'queued' => array(),
        );
    }
}
