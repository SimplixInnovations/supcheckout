<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;

/**
 * A payment whose UPayments notification and browser return both never arrived
 * (PaymentLifecycle::recover_lost_callback()).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LostCallbackTest extends TestCase {
    private const SESSION = '202513323503122837348352398992325171488591617987212';
    private const LOOKUP = 'https://sandboxapi.upayments.com/api/v1/get-payment-status?session_id=' . self::SESSION;
    private const CHECK = 'https://sandboxapi.upayments.com/api/v1/get-payment-status/track-new';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/wordpress-payment-runtime.php';
        require_once dirname(__DIR__, 2) . '/support/lost-callback-fixture.php';
        \supcheckout_test_reset_lost_callback();
    }

    private function entry(array $changes = array()): array {
        return array_merge(array(
            'requested' => 'attempt-1',
            'session' => self::SESSION,
            'track' => null,
            'charged_at' => time() - 3000,
            'tries' => 0,
            'runs' => 0,
            'due' => time() - 300,
        ), $changes);
    }

    private function order(array $state = array(), array $meta = array(), ?array $entries = null): void {
        $entries = $entries ?? array($this->entry());
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-1', $state + array('meta' => $meta + array(
            ChargeLookup::ENTRIES_META => $entries,
            ChargeLookup::DUE_META => min(array_column($entries, 'due')),
            ChargeLookup::NOTE_FLAG_META => ChargeLookup::NOTE_PENDING,
        )));
    }

    private function transaction(array $changes = array()): array {
        return array_merge(array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-new',
            'merchant_requested_order_id' => 'attempt-1',
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'reference' => '42',
            'payment_id' => 'payment-new',
            'payment_type' => 'knet',
            'session_id' => self::SESSION,
        ), $changes);
    }

    private function http($transaction, $code = 201): array {
        return array(
            'response' => array('code' => $code),
            'body' => json_encode(array('status' => true, 'data' => array('transaction' => $transaction))),
        );
    }

    /** @param array|object $lookup Answer to the session lookup. @param array|object|null $check Answer to the track check. */
    private function respond($lookup, $check = null): void {
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($lookup, $check) {
            if (strpos($url, '?session_id=') !== false) {
                return $lookup;
            }
            if ($check instanceof \Closure) {
                return $check();
            }
            return $check ?? array('response' => array('code' => 500), 'body' => '');
        };
    }

    /** @return list<string> */
    private function urls(): array {
        return array_column($GLOBALS['supcheckout_test_http_calls'], 'url');
    }

    private function saved(): array {
        return \SUPCheckout_Test_Lost_Callback_Order::$saved[42];
    }

    private function make_due(): void {
        $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[42]['meta'];
        foreach ($meta[ChargeLookup::ENTRIES_META] as $i => $entry) {
            $meta[ChargeLookup::ENTRIES_META][$i]['due'] = time() - 1;
        }
        $meta[ChargeLookup::DUE_META] = time() - 1;
        // A later hour: this minute's slots are free again.
        \supcheckout_test_reset_wp_options();
    }

    private function assert_lookup_ended(): void {
        self::assertArrayNotHasKey(ChargeLookup::ENTRIES_META, $this->saved()['meta']);
        self::assertArrayNotHasKey(ChargeLookup::DUE_META, $this->saved()['meta']);
    }

    /** @return array{0:string} The one missing-callback note. */
    private function assert_only_the_missing_callback_note(): void {
        self::assertCount(1, $this->saved()['notes']);
        self::assertStringContainsString('has not received a UPayments callback', $this->saved()['notes'][0]);
        self::assertSame(ChargeLookup::NOTE_WRITTEN, $this->saved()['meta'][ChargeLookup::NOTE_FLAG_META]);
    }

    public function test_session_result_captured_alone_never_pays_the_order(): void {
        $this->order();
        $this->respond($this->http($this->transaction()), array('response' => array('code' => 503), 'body' => ''));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array(self::LOOKUP, self::CHECK), $this->urls());
        self::assertSame('pending', $this->saved()['status']);
        self::assertSame(array(), $this->saved()['completed_with']);
        self::assertArrayNotHasKey('_upay_verified_capture', $this->saved()['meta']);
        self::assertSame('track-new', $this->saved()['meta']['_simplixpay_upayments_unverified_track_v1'], 'the ordinary re-checks own the track now');
        self::assertNotSame(array(), $GLOBALS['supcheckout_test_cron']);
        $this->assert_lookup_ended();
    }

    public function test_recovered_track_completes_only_after_bound_capture(): void {
        $this->order();
        $this->respond($this->http($this->transaction(array('payment_id' => 'payment-from-lookup'))), $this->http($this->transaction()));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array(self::LOOKUP, self::CHECK), $this->urls(), 'exactly two calls');
        self::assertSame('processing', $this->saved()['status']);
        self::assertSame(array('payment-new'), $this->saved()['completed_with'], 'paid once, with the payment ID of the bound answer');
        self::assertSame('track-new', $this->saved()['meta']['_simplixpay_upayments_status_track_v1']);
        self::assertSame(array(), $this->saved()['notes']);
        $this->assert_lookup_ended();
    }

    public function test_recovered_amount_or_currency_mismatch_does_not_pay(): void {
        foreach (array(array('total_price' => '9.000'), array('currency_type' => 'USD')) as $wrong) {
            \supcheckout_test_reset_lost_callback();
            $this->order();
            $this->respond($this->http($this->transaction()), $this->http($this->transaction($wrong)));

            PaymentLifecycle::recover_lost_callback(42);

            self::assertSame('pending', $this->saved()['status']);
            self::assertSame(array(), $this->saved()['completed_with']);
            self::assertCount(1, $this->saved()['notes'], 'the existing amount or currency note');
            $this->assert_lookup_ended();
        }
    }

    public function test_cancelled_order_recovers_capture_but_ignores_decline(): void {
        $this->order(array('status' => 'cancelled'));
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));
        PaymentLifecycle::recover_lost_callback(42);
        self::assertSame('processing', $this->saved()['status'], 'as an authenticated webhook does');
        self::assertSame(array('payment-new'), $this->saved()['completed_with']);

        \supcheckout_test_reset_lost_callback();
        $this->order(array('status' => 'cancelled'));
        $this->respond($this->http($this->transaction()), $this->http($this->transaction(array('result' => 'NOT CAPTURED', 'payment_id' => null))));
        PaymentLifecycle::recover_lost_callback(42);
        self::assertSame('cancelled', $this->saved()['status']);
        $this->assert_only_the_missing_callback_note();
        self::assertArrayNotHasKey('UPayments_Result', $this->saved()['meta']);
        $this->assert_lookup_ended();
    }

    public function test_prior_attempt_capture_on_paid_order_is_recorded_as_duplicate(): void {
        $this->order(
            array('status' => 'processing', 'transaction_id' => 'payment-paid'),
            array(
                'UPayments_order_id' => 'attempt-2',
                '_simplixpay_upayments_prior_requested_v1' => array('attempt-1'),
                '_upay_verified_capture' => 1,
                '_simplixpay_upayments_status_track_v1' => 'track-paid',
                '_simplixpay_upayments_status_requested_v1' => 'attempt-2',
                ChargeLookup::NOTE_FLAG_META => 1,
            )
        );
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame('processing', $this->saved()['status']);
        self::assertSame('payment-paid', $this->saved()['transaction_id']);
        self::assertSame(array('payment-new'), $this->saved()['meta']['_simplixpay_upayments_unapplied_captures_v1']);
        self::assertCount(1, $this->saved()['notes']);
        self::assertStringContainsString('payment-new', $this->saved()['notes'][0]);
        $this->assert_lookup_ended();
    }

    public function test_a_lost_first_attempt_completes_an_order_whose_retry_was_never_paid(): void {
        $this->order(array(), array(
            'UPayments_order_id' => 'attempt-2',
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-1'),
        ));
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array('payment-new'), $this->saved()['completed_with']);
    }

    public function test_a_prior_attempts_track_is_queued_when_its_check_gets_no_answer(): void {
        $this->order(array('status' => 'cancelled'));
        $this->respond($this->http($this->transaction()), array('response' => array('code' => 503), 'body' => ''));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array('track-new'), array_column($this->saved()['meta']['_simplixpay_upayments_secondary_pending_v1'], 'track'));
        self::assertSame('cancelled', $this->saved()['status']);
        $this->assert_lookup_ended();
    }

    /** One hourly sweep's work on the order: the lookup, then the upkeep. */
    private function hour(): string {
        $result = PaymentLifecycle::recover_lost_callback(42);
        PaymentLifecycle::tidy_lookups(42);
        return $result;
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function unusable_answers(): array {
        return array(
            'captured without a payment ID' => array(array('payment_id' => null)),
            'no amount' => array(array('total_price' => null)),
            'an invalid amount' => array(array('total_price' => 'ten')),
            'no currency' => array(array('currency_type' => '')),
            'a malformed result' => array(array('result' => array('CAPTURED'))),
        );
    }

    #[DataProvider('unusable_answers')]
    public function test_a_found_track_that_cannot_be_used_leaves_one_review_note(array $changes): void {
        foreach (array('pending', 'failed', 'cancelled') as $status) {
            \supcheckout_test_reset_lost_callback();
            $this->order(array('status' => $status));
            $this->respond($this->http($this->transaction()), $this->http($this->transaction($changes)));

            $this->hour();
            $this->hour();

            self::assertSame(array(self::LOOKUP, self::CHECK), $this->urls(), $status);
            self::assertSame($status, $this->saved()['status']);
            self::assertSame(array(), $this->saved()['completed_with']);
            self::assertCount(1, $this->saved()['notes'], $status);
            self::assertStringContainsString('could not be used', $this->saved()['notes'][0]);
            self::assertStringContainsString('attempt-1', $this->saved()['notes'][0]);
            $this->assert_lookup_ended();
        }
    }

    public function test_a_check_that_upayments_refuses_leaves_the_missing_callback_note_once(): void {
        foreach (array(400, 401, 403) as $code) {
            foreach (array('pending', 'failed', 'cancelled') as $status) {
                \supcheckout_test_reset_lost_callback();
                $this->order(array('status' => $status));
                $this->respond($this->http($this->transaction()), array('response' => array('code' => $code), 'body' => '{}'));

                for ($run = 1; $run <= 8; $run++) {
                    $this->hour();
                    $this->assert_only_the_missing_callback_note();
                    if (isset($this->saved()['meta'][ChargeLookup::ENTRIES_META])) {
                        $this->make_due();
                    }
                }

                self::assertSame($status, $this->saved()['status'], $status . ' ' . $code);
                $this->assert_lookup_ended();
            }
        }
    }

    public function test_a_webhook_that_arrives_during_the_check_is_not_reported_as_missing(): void {
        $this->order();
        $this->respond($this->http($this->transaction()), static function () {
            $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[42]['meta'];
            $meta['_simplixpay_upayments_unverified_track_v1'] = 'track-webhook';
            return array('response' => array('code' => 401), 'body' => '{}');
        });

        $this->hour();

        self::assertSame(array(), $this->saved()['notes']);
        self::assertSame('track-webhook', $this->saved()['meta']['_simplixpay_upayments_unverified_track_v1']);
    }

    public function test_a_failed_order_checks_its_recovered_track_on_the_primary_route_only(): void {
        foreach (array('pending', 'failed') as $status) {
            \supcheckout_test_reset_lost_callback();
            $this->order(array('status' => $status));
            $this->respond($this->http($this->transaction()), array('response' => array('code' => 503), 'body' => ''));

            $this->hour();

            self::assertSame('track-new', $this->saved()['meta']['_simplixpay_upayments_unverified_track_v1'], $status);
            self::assertArrayNotHasKey('_simplixpay_upayments_secondary_pending_v1', $this->saved()['meta'], $status . ': one queue owns a track');
            self::assertCount(1, $GLOBALS['supcheckout_test_cron'], $status);
        }
    }

    /** Review LOW 6: the track in a Charge response is a hint; the session can still name the right one. */
    public function test_a_stored_track_that_finds_nothing_falls_back_to_the_session(): void {
        $hint = 'https://sandboxapi.upayments.com/api/v1/get-payment-status/track-hint';
        foreach (array(
            'unknown' => array('response' => array('code' => 404), 'body' => '{}'),
            'another payment' => $this->http($this->transaction(array('track_id' => 'track-hint', 'merchant_requested_order_id' => 'attempt-9'))),
        ) as $label => $wrong) {
            foreach (array('pending', 'cancelled') as $status) {
                foreach (array(true, false) as $paid) {
                    \supcheckout_test_reset_lost_callback();
                    $this->order(array('status' => $status), array(), array($this->entry(array('track' => 'track-hint'))));
                    $lookup = $paid ? $this->http($this->transaction()) : array('response' => array('code' => 404), 'body' => '{}');
                    $check = $this->http($this->transaction());
                    $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($hint, $wrong, $lookup, $check) {
                        return $url === $hint ? $wrong : (strpos($url, '?session_id=') !== false ? $lookup : $check);
                    };

                    PaymentLifecycle::recover_lost_callback(42);
                    self::assertSame(array($hint), $this->urls(), $label);
                    self::assertSame(array(), $this->saved()['notes'], $label);
                    self::assertSame(array(), $GLOBALS['supcheckout_test_cron'], $label . ': the wrong track is not checked again');
                    self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $this->saved()['meta'], $label);
                    self::assertSame(ChargeLookup::NOTE_PENDING, $this->saved()['meta'][ChargeLookup::NOTE_FLAG_META], $label);

                    $this->make_due();
                    PaymentLifecycle::recover_lost_callback(42);
                    self::assertSame($paid ? array($hint, self::LOOKUP, self::CHECK) : array($hint, self::LOOKUP), $this->urls(), $label . ': two tries');
                    self::assertSame($paid ? array('payment-new') : array(), $this->saved()['completed_with'], $label);
                    $this->assert_lookup_ended();
                    if (!$paid) {
                        $this->assert_only_the_missing_callback_note();
                    }
                }
            }
        }
    }

    public function test_a_stored_track_without_an_answer_is_asked_again_before_the_session(): void {
        $this->order(array(), array(), array($this->entry(array('track' => 'track-new'))));
        $before = $this->saved();
        $gateway = \WC()->gateway;
        for ($i = 0; $i < 18; $i++) {
            \Simplixi\SUPCheckout\Payment\StatusRateGate::acquire($gateway, 'reconcile');
        }
        self::assertSame(PaymentLifecycle::LOOKUP_LIMITED, PaymentLifecycle::recover_lost_callback(42));
        self::assertSame($before['meta'][ChargeLookup::ENTRIES_META], $this->saved()['meta'][ChargeLookup::ENTRIES_META], 'nothing was asked');
        self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $this->saved()['meta']);

        \supcheckout_test_reset_wp_options();
        $this->respond($this->http($this->transaction()), array('response' => array('code' => 503), 'body' => ''));
        PaymentLifecycle::recover_lost_callback(42);
        $this->make_due();
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));
        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array(self::CHECK, self::CHECK), $this->urls());
        self::assertSame(array('payment-new'), $this->saved()['completed_with']);
    }

    /** Review H1: the note keeps its time; it waits for neither the second lookup nor a backlog. */
    public function test_the_note_comes_with_the_first_empty_answer_or_when_the_first_lookup_is_late(): void {
        $this->order();
        $this->respond(array('response' => array('code' => 404), 'body' => '{}'));
        $this->hour();
        $this->assert_only_the_missing_callback_note();
        self::assertCount(1, $this->saved()['meta'][ChargeLookup::ENTRIES_META], 'the second question still comes');

        $this->make_due();
        $this->hour();
        $this->assert_only_the_missing_callback_note();
        $this->assert_lookup_ended();

        \supcheckout_test_reset_lost_callback();
        $this->order();
        PaymentLifecycle::tidy_lookups(42);
        self::assertSame(array(), $this->urls(), 'no request');
        $this->assert_only_the_missing_callback_note();
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));
        PaymentLifecycle::recover_lost_callback(42);
        self::assertSame('processing', $this->saved()['status'], 'the lookup still runs after the note');

        \supcheckout_test_reset_lost_callback();
        $this->order(array(), array(), array($this->entry(array('charged_at' => time() - 2600, 'due' => time() + 100))));
        PaymentLifecycle::tidy_lookups(42);
        self::assertSame(array(), $this->saved()['notes'], 'not before the first lookup is due');
    }

    /**
     * The documented answer for a session whose customer chose a method and left.
     *
     * @param bool|null $final isTerminalStatus; null leaves the flag out.
     */
    private function not_processed(?bool $final): array {
        $transaction = $this->transaction(array('result' => 'NOT CAPTURED', 'status' => 'PENDING', 'error_message' => 'Not Processed', 'payment_id' => null));
        unset($transaction['isTerminalStatus']);
        return $transaction + ($final === null ? array() : array('isTerminalStatus' => $final));
    }

    /** @return array<string,array{0:string,1:bool|null}> */
    public static function unpaid_answers(): array {
        $cases = array();
        foreach (array('session', 'track', 'browser', 'webhook', 're-check') as $path) {
            foreach (array('no flag' => null, 'not final' => false, 'final' => true) as $label => $final) {
                $cases[$path . ', ' . $label] = array($path, $final);
            }
        }
        return $cases;
    }

    /** Not paid yet and never failed, unless UPayments flags the result as final. */
    #[DataProvider('unpaid_answers')]
    public function test_an_opened_but_unpaid_session_fails_the_order_only_when_it_is_final(string $path, ?bool $final): void {
        $this->order(array(), array(), array($this->entry($path === 'track' ? array('session' => null, 'track' => 'track-new') : array())));
        $answer = $this->http($this->not_processed($final));
        $this->respond($answer, $path === 're-check' ? $this->http($this->not_processed(null)) : $answer);

        $outcome = null;
        if ($path === 'session' || $path === 'track') {
            PaymentLifecycle::recover_lost_callback(42);
        } else {
            $outcome = PaymentLifecycle::route_callback(\WC()->gateway, \wc_get_order(42), 'track-new', 'attempt-1', $path === 'browser' ? 'browser' : 'webhook');
        }
        if ($path === 're-check') {
            $GLOBALS['supcheckout_test_cron'] = array();
            $this->respond($answer, $answer);
            PaymentLifecycle::reconcile_order(42);
        }

        $meta = $this->saved()['meta'];
        self::assertSame(array(), $this->saved()['completed_with']);
        self::assertArrayNotHasKey('_supcheckout_provider_negative_since_v1', $meta);
        self::assertSame($final === true ? 'failed' : 'pending', $this->saved()['status']);
        self::assertSame($final === true, isset($meta['_supcheckout_provider_terminal_v1']));
        self::assertSame($final === true, isset($meta['_supcheckout_sweep_parked_v1']), 'the sweep goes on only while it is not final');
        self::assertSame($final === true, $GLOBALS['supcheckout_test_cron'] === array(), 'and so do the re-checks');
        if ($final !== true) {
            self::assertSame(array(), $this->saved()['notes']);
        }
        if ($path === 'browser') {
            self::assertSame($final === true ? 'failed' : 'pending', $outcome['state']);
            self::assertTrue(\wc_get_order(42)->needs_payment(), 'the customer can still pay this order');
        }
    }

    /** Review R2: the hourly run and a follow-up can work at the same moment. */
    public function test_an_overlapping_run_never_repeats_the_note(): void {
        foreach (array(
            'no payment' => array(array('response' => array('code' => 404), 'body' => '{}'), null),
            'no answer' => array(array('response' => array('code' => 503), 'body' => ''), null),
            'the check is refused' => array($this->http($this->transaction()), array('response' => array('code' => 401), 'body' => '{}')),
        ) as $label => list($lookup, $check)) {
            foreach (array('pending', 'cancelled') as $status) {
                foreach (array('session_id', 'track-new') as $during) {
                    \supcheckout_test_reset_lost_callback();
                    $this->order(array('status' => $status));
                    $this->overlap($during, $lookup, $check);

                    $this->hour();
                    $this->hour();

                    self::assertCount(1, $this->saved()['notes'], "$label, $status, during $during");
                    self::assertStringContainsString('has not received a UPayments callback', $this->saved()['notes'][0]);
                }
            }
        }
    }

    public function test_an_overlapping_run_never_drops_the_session_fallback(): void {
        foreach (array('tidy_lookups', 'recover_lost_callback') as $other) {
            foreach (array('pending', 'cancelled') as $status) {
                \supcheckout_test_reset_lost_callback();
                $this->order(array('status' => $status), array(), array($this->entry(array('track' => 'track-hint'))));
                $this->overlap('track-hint', $this->http($this->transaction()), $this->http($this->transaction()), $other);

                PaymentLifecycle::recover_lost_callback(42);
                self::assertCount(1, $this->saved()['meta'][ChargeLookup::ENTRIES_META] ?? array(), "$other, $status: the session is still to be asked");
                self::assertNull($this->saved()['meta'][ChargeLookup::ENTRIES_META][0]['track']);

                $this->make_due();
                PaymentLifecycle::recover_lost_callback(42);
                self::assertSame(array('payment-new'), $this->saved()['completed_with'], "$other, $status");
                self::assertLessThanOrEqual(1, count(preg_grep('/has not received/', $this->saved()['notes'])));
                $this->assert_lookup_ended();

                \supcheckout_test_reset_lost_callback();
                $this->order(array('status' => $status), array(), array($this->entry(array('track' => 'track-hint'))));
                $this->overlap('track-hint', array('response' => array('code' => 404), 'body' => '{}'), null, $other);
                $this->hour();
                $this->make_due();
                $this->hour();
                self::assertCount(2, $this->urls(), "$other, $status: the track, then the session");
                $this->assert_only_the_missing_callback_note();
                $this->assert_lookup_ended();
            }
        }
    }

    public function test_a_check_that_died_protects_its_entry_only_for_two_minutes(): void {
        $cursor = array('_simplixpay_upayments_unverified_track_v1' => 'track-x', '_simplixpay_upayments_unverified_requested_v1' => 'attempt-1');
        foreach (array(5 => 1, 125 => 0) as $age => $left) {
            \supcheckout_test_reset_lost_callback();
            list($entries) = ChargeLookup::claim(array($this->entry()), time() - $age);
            $this->order(array(), $cursor, $entries);

            PaymentLifecycle::tidy_lookups(42);

            self::assertCount($left, $this->saved()['meta'][ChargeLookup::ENTRIES_META] ?? array(), $age . ' seconds');
        }
    }

    /** Answers as respond(), and runs $other for the same order while a request to $during is open. */
    private function overlap(string $during, $lookup, $check, string $other = 'tidy_lookups'): void {
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($during, $lookup, $check, $other) {
            if (strpos($url, $during) !== false) {
                PaymentLifecycle::$other(42);
            }
            if (strpos($url, 'track-hint') !== false) {
                return array('response' => array('code' => 404), 'body' => '{}');
            }
            return strpos($url, '?session_id=') !== false ? $lookup : $check;
        };
    }

    public function test_two_empty_lookups_close_with_one_note_and_no_status_change(): void {
        foreach (array(
            'no track yet' => $this->http($this->transaction(array('track_id' => null, 'result' => 'NOT CAPTURED', 'payment_id' => null))),
            'not found' => array('response' => array('code' => 404), 'body' => '{"status":false,"message":"Transaction not found"}'),
        ) as $label => $answer) {
            foreach (array('pending', 'cancelled') as $status) {
                \supcheckout_test_reset_lost_callback();
                $this->order(array('status' => $status));
                $this->respond($answer);

                PaymentLifecycle::recover_lost_callback(42);
                self::assertSame(array(self::LOOKUP), $this->urls(), $label);
                self::assertSame(array(), $this->saved()['notes'], $label);
                self::assertEqualsWithDelta(time() + 21600, $this->saved()['meta'][ChargeLookup::DUE_META], 5, $label . ': asked again after six hours');

                PaymentLifecycle::recover_lost_callback(42);
                self::assertCount(1, $this->urls(), $label . ': not due');

                $this->make_due();
                PaymentLifecycle::recover_lost_callback(42);
                PaymentLifecycle::recover_lost_callback(42);
                self::assertCount(2, $this->urls(), $label);
                self::assertSame($status, $this->saved()['status'], $label);
                $this->assert_lookup_ended();
                $this->assert_only_the_missing_callback_note();
            }
        }
    }

    public function test_transport_failure_is_retried_but_capped_at_six_runs(): void {
        foreach (array(new \SUPCheckout_Test_WP_Error(), array('response' => array('code' => 503), 'body' => ''), array('response' => array('code' => 429), 'body' => '')) as $failure) {
            \supcheckout_test_reset_lost_callback();
            $this->order();
            $this->respond($failure);

            for ($run = 1; $run <= 9; $run++) {
                PaymentLifecycle::recover_lost_callback(42);
                if ($run < 6) {
                    self::assertSame(array(), $this->saved()['notes']);
                    self::assertLessThan(time() + 3600, $this->saved()['meta'][ChargeLookup::DUE_META], 'the next hourly sweep asks again');
                    $this->make_due();
                }
            }

            self::assertCount(6, $this->urls());
            self::assertSame('pending', $this->saved()['status']);
            $this->assert_lookup_ended();
            $this->assert_only_the_missing_callback_note();
        }
    }

    public function test_a_lookup_refused_by_the_local_rate_gate_costs_nothing_and_ends_the_batch(): void {
        $this->order();
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));
        $before = $this->saved()['meta'][ChargeLookup::ENTRIES_META][0];
        $gateway = \WC()->gateway;
        for ($i = 0; $i < 18; $i++) {
            self::assertTrue(\Simplixi\SUPCheckout\Payment\StatusRateGate::acquire($gateway, 'reconcile'));
        }

        self::assertSame(PaymentLifecycle::LOOKUP_LIMITED, PaymentLifecycle::recover_lost_callback(42));

        self::assertSame(array(), $this->urls());
        self::assertSame(array($before), $this->saved()['meta'][ChargeLookup::ENTRIES_META], 'no run and no try is used up');
    }

    public function test_an_answer_about_another_payment_closes_with_a_review_note(): void {
        foreach (array('session_id' => '99999999', 'merchant_requested_order_id' => 'attempt-9', 'reference' => '43') as $field => $value) {
            \supcheckout_test_reset_lost_callback();
            $this->order();
            $this->respond($this->http($this->transaction(array($field => $value))), $this->http($this->transaction()));

            PaymentLifecycle::recover_lost_callback(42);
            PaymentLifecycle::recover_lost_callback(42);

            self::assertSame(array(self::LOOKUP), $this->urls(), $field . ': the track is never used');
            self::assertSame('pending', $this->saved()['status']);
            self::assertArrayNotHasKey('_simplixpay_upayments_unverified_track_v1', $this->saved()['meta']);
            self::assertCount(1, $this->saved()['notes'], $field);
            self::assertStringContainsString('attempt-1', $this->saved()['notes'][0]);
            self::assertStringNotContainsString(self::SESSION, $this->saved()['notes'][0]);
            $this->assert_lookup_ended();
        }
    }

    public function test_a_track_from_the_charge_response_is_checked_without_a_session_lookup(): void {
        $this->order(array(), array(), array($this->entry(array('session' => null, 'track' => 'track-new'))));
        $this->respond($this->http(array()), $this->http($this->transaction()));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame(array(self::CHECK), $this->urls());
        self::assertSame(array('payment-new'), $this->saved()['completed_with']);
    }

    public function test_a_charge_track_that_belongs_to_another_payment_closes_with_a_review_note(): void {
        $this->order(array(), array(), array($this->entry(array('session' => null, 'track' => 'track-new'))));
        $this->respond($this->http(array()), $this->http($this->transaction(array('merchant_requested_order_id' => 'attempt-9'))));

        PaymentLifecycle::recover_lost_callback(42);

        self::assertSame('pending', $this->saved()['status']);
        self::assertCount(1, $this->saved()['notes']);
        self::assertStringContainsString('attempt-1', $this->saved()['notes'][0]);
        $this->assert_lookup_ended();
    }

    /** @return array<string,array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>,3:int}> */
    public static function closed_without_a_call(): array {
        return array(
            'a callback was verified' => array(array(), array('_simplixpay_upayments_status_track_v1' => 'track-x', '_simplixpay_upayments_status_requested_v1' => 'attempt-1'), array(), 0),
            'a callback is being checked' => array(array(), array('_simplixpay_upayments_unverified_track_v1' => 'track-x', '_simplixpay_upayments_unverified_requested_v1' => 'attempt-1'), array(), 0),
            'its track is queued' => array(array(), array('_simplixpay_upayments_secondary_pending_v1' => array(array('track' => 'track-x', 'requested' => 'attempt-1', 'runs' => 0, 'kind' => 'retry'))), array(), 0),
            'refunded' => array(array('status' => 'refunded'), array(), array(), 0),
            'no longer an attempt of the order' => array(array('status' => 'processing'), array('UPayments_order_id' => 'attempt-9'), array(), 0),
            'older than 48 hours' => array(array(), array(), array('charged_at' => -172800), 1),
        );
    }

    #[DataProvider('closed_without_a_call')]
    public function test_an_entry_that_has_nothing_to_find_closes_without_a_call(array $state, array $meta, array $entry, int $notes): void {
        if (isset($entry['charged_at'])) {
            $entry['charged_at'] += time();
        }
        $this->order($state, $meta, array($this->entry($entry)));
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));

        self::assertSame(PaymentLifecycle::LOOKUP_NONE, PaymentLifecycle::recover_lost_callback(42));

        self::assertSame(array(), $this->urls());
        self::assertCount($notes, $this->saved()['notes']);
        self::assertSame(array(), $this->saved()['completed_with']);
        $this->assert_lookup_ended();
    }

    public function test_a_busy_order_or_a_missing_gateway_changes_nothing(): void {
        $this->order();
        $before = $this->saved();
        $this->respond($this->http($this->transaction()), $this->http($this->transaction()));

        $token = OrderLock::acquire(42);
        self::assertSame(PaymentLifecycle::LOOKUP_NONE, PaymentLifecycle::recover_lost_callback(42));
        PaymentLifecycle::tidy_lookups(42);
        OrderLock::release(42, $token);
        self::assertSame($before, $this->saved());

        \WC()->gateway = null;
        self::assertSame(PaymentLifecycle::LOOKUP_DOWN, PaymentLifecycle::recover_lost_callback(42));
        self::assertSame($before, $this->saved());
        self::assertSame(array(), $this->urls());
    }

    public function test_the_note_waits_for_every_attempt_of_the_order(): void {
        $this->order(array(), array(
            'UPayments_order_id' => 'attempt-2',
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-1'),
        ), array(
            $this->entry(array('tries' => 1)),
            $this->entry(array('requested' => 'attempt-2', 'charged_at' => time() - 2100, 'due' => time() + 600)),
        ));
        $this->respond(array('response' => array('code' => 404), 'body' => '{}'));

        $this->hour();

        self::assertSame(array('attempt-2'), array_column($this->saved()['meta'][ChargeLookup::ENTRIES_META], 'requested'));
        self::assertSame(array(), $this->saved()['notes']);
    }

    public function test_a_verified_callback_removes_its_attempts_identifiers(): void {
        $this->order();
        $this->respond($this->http(array()), $this->http($this->transaction()));

        $outcome = PaymentLifecycle::route_callback(\WC()->gateway, \wc_get_order(42), 'track-new', 'attempt-1', 'webhook');

        self::assertSame('captured', $outcome['state']);
        $this->assert_lookup_ended();
    }

    public function test_a_late_capture_of_a_prior_attempt_removes_only_its_identifiers(): void {
        $this->order(array(), array(
            'UPayments_order_id' => 'attempt-2',
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-1'),
        ), array($this->entry(), $this->entry(array('requested' => 'attempt-2'))));
        $this->respond($this->http(array()), $this->http($this->transaction()));

        PaymentLifecycle::route_callback(\WC()->gateway, \wc_get_order(42), 'track-new', 'attempt-1', 'webhook');

        self::assertSame(array('payment-new'), $this->saved()['completed_with']);
        self::assertSame(array('attempt-2'), array_column($this->saved()['meta'][ChargeLookup::ENTRIES_META], 'requested'));
    }

    public function test_neither_the_session_nor_the_track_is_logged(): void {
        // Declared here, before the first log call: the class runs each test in its own process.
        eval('function wc_get_logger() { return new class() {
            public function __call($level, $arguments) { $GLOBALS["supcheckout_test_log"][] = json_encode($arguments); }
            public function info(...$arguments) { $this->__call("info", $arguments); }
            public function warning(...$arguments) { $this->__call("warning", $arguments); }
            public function error(...$arguments) { $this->__call("error", $arguments); }
        }; }');
        $GLOBALS['supcheckout_test_log'] = array();
        $answers = array(
            'paid' => array($this->http($this->transaction()), $this->http($this->transaction())),
            'unusable' => array($this->http($this->transaction()), $this->http($this->transaction(array('payment_id' => null)))),
            'other amount' => array($this->http($this->transaction()), $this->http($this->transaction(array('total_price' => '9.000')))),
            'other payment' => array($this->http($this->transaction(array('reference' => '43'))), null),
            'declined' => array($this->http($this->transaction()), $this->http($this->transaction(array('result' => 'NOT CAPTURED')))),
            'refused' => array($this->http($this->transaction()), array('response' => array('code' => 401), 'body' => '{}')),
            'no answer' => array($this->http($this->transaction()), null),
            'no payment' => array(array('response' => array('code' => 404), 'body' => '{}'), null),
            'unreachable' => array(new \SUPCheckout_Test_WP_Error(), null),
        );
        foreach ($answers as $label => list($lookup, $check)) {
            foreach (array('pending', 'cancelled') as $status) {
                foreach (array(array(), array('track' => 'track-new')) as $hint) {
                    \supcheckout_test_reset_lost_callback();
                    $this->order(array('status' => $status), array(), array($this->entry($hint)));
                    $this->respond($lookup, $check);
                    $before = count($GLOBALS['supcheckout_test_log']);

                    $this->hour();

                    self::assertGreaterThan($before, count($GLOBALS['supcheckout_test_log']), $label . ': the outcome is logged');
                }
            }
        }
        foreach ($GLOBALS['supcheckout_test_log'] as $line) {
            foreach (array(self::SESSION, 'track-new', 'attempt-1', 'payment-new') as $id) {
                self::assertStringNotContainsString($id, $line);
            }
        }
    }
}
