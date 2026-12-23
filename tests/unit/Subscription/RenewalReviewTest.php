<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\CycleHistory;
use Simplixi\SUPCheckout\Subscription\RenewalReview;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * What a merchant can do with an automatic renewal that is on hold: ask UPayments about it
 * again, or close it without a payment. The gate is forced open to make the holds.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalReviewTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;
    private const RECORD = '_supcheckout_billing_copies_differed_v1';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
    }

    /** A charge that was sent and is on hold since. */
    private static function held(string $reason = 'result_unknown', array $change = array()): void {
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        \supcheckout_test_change_claim($change + array('state' => 'held', 'hold_reason' => $reason, 'noted_gmt' => '2026-02-02 00:00:00'));
    }

    /** A due cycle that is held before any request. */
    private static function held_unsent(string $reason): void {
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame($reason, \supcheckout_test_claim()['hold_reason']);
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
    }

    private static function check(): string { return RenewalReview::check(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }
    private static function close(): string { return RenewalReview::close(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }
    /** The UPayments notification of this charge. */
    private static function webhook(): array {
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];
        return \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, wc_get_order(self::RENEWAL), 'track-1', 'webhook');
    }

    /** The answer to the charge was lost, and UPayments could not be asked about its notification. */
    private static function held_with_a_kept_notification(string $track_id = 'track-1'): void {
        self::held('result_unknown', array('track_id' => null));
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];
        $outcome = \Simplixi\SUPCheckout\Payment\PaymentLifecycle::route_callback($gateway, wc_get_order(self::RENEWAL), $track_id, \supcheckout_test_claim()['provider_order_id'], 'webhook');
        self::assertSame('network_error', $outcome['reason']);
        self::assertSame(array(null, $track_id), array(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'), self::kept_track()));
    }

    private static function kept_track() { return \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'); }

    private static function renewal_status(): string { return \WC_Order::$saved[self::RENEWAL]['status']; }

    /** The first due date of a monthly subscription of 1 January that is still to come. */
    private static function next_month(): string { return gmdate('Y-m-01 00:00:00', (int) strtotime(gmdate('Y-m-15') . ' +1 month')); }

    private static function assert_nothing_charged_before_next_month(): void {
        $posts = count(\supcheckout_test_auto_deduct_posts());
        $GLOBALS['supcheckout_test_engine_now'] = gmdate('Y-m-d H:i:s');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertCount($posts, \supcheckout_test_auto_deduct_posts(), 'no charge right after it was closed');
        $GLOBALS['supcheckout_test_engine_now'] = self::next_month();
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertCount($posts + 1, \supcheckout_test_auto_deduct_posts());
        self::assertSame(self::next_month(), \supcheckout_test_claim()['cycle_due_gmt']);
    }

    // ---- Check again ------------------------------------------------

    public static function stored_states(): array {
        return array('on hold' => array('held'), 'its job was lost' => array('dispatching'));
    }

    #[DataProvider('stored_states')]
    public function test_a_check_records_a_proven_payment(string $state): void {
        self::held('result_unknown', array('state' => $state));
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame(RenewalReview::PAID, self::check());

        self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertSame('processing', self::renewal_status());
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('checked by hand', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertTrue(end(\WC_Order::$notes_by_user), 'the note names who did it');
    }

    public function test_a_check_records_a_final_decline(): void {
        self::held();
        \supcheckout_test_status('FAILED', true);

        self::assertSame(RenewalReview::DECLINED, self::check());

        self::assertSame(array('resolved', null), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertSame('failed', self::renewal_status());
    }

    public static function answers_that_settle_nothing(): array {
        return array(
            'not final' => array('CAPTURED', false, array(), RenewalReview::NOT_FINAL),
            'no answer' => array('', false, array(), RenewalReview::NOT_FINAL),
            'no result' => array(null, true, array(), RenewalReview::NO_PAYMENT_NOW),
            'another amount' => array('CAPTURED', true, array('total_price' => '9.000'), RenewalReview::OTHER_PAYMENT),
            'another reference' => array('CAPTURED', true, array('reference' => '999'), RenewalReview::OTHER_PAYMENT),
            'refunded' => array('REFUNDED', true, array(), RenewalReview::NO_PAYMENT_NOW),
        );
    }

    #[DataProvider('answers_that_settle_nothing')]
    public function test_a_check_without_a_final_answer_changes_nothing(?string $result, bool $final, array $change, string $expected): void {
        self::held();
        if ($result !== '') {
            \supcheckout_test_status($result, $final, $change);
        }
        $before = \supcheckout_test_claim();

        self::assertSame($expected, self::check());

        self::assertSame($before, \supcheckout_test_claim());
        self::assertSame('on-hold', self::renewal_status());
        self::assertSame(array(), \supcheckout_test_notes(self::PARENT));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** Without its jobs a charge would stay open and block a switch or a rollback. */
    public function test_a_check_ends_a_charge_that_nobody_checks_any_more(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null, 'noted_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)));
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame(RenewalReview::NOT_FINAL, self::check());

        self::assertSame(array('held', 'result_unknown'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason']));
    }

    public function test_a_charge_whose_answer_was_lost_is_held_by_a_check(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null, 'noted_gmt' => null, 'track_id' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 60)));
        self::assertSame(RenewalReview::NOT_ASKED, self::check());
        self::assertSame('dispatching', \supcheckout_test_claim()['state'], 'its worker may still wait for the answer');

        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));
        self::assertSame(RenewalReview::NOT_ASKED, self::check());

        self::assertSame(array('held', 'result_unknown'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason']));
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    public static function answers_that_are_not_final(): array {
        $cases = array();
        foreach (array('CAPTURED', 'FAILED') as $result) {
            foreach (array('missing' => null, 'false' => false, 'text true' => 'true', 'one' => 1, 'text one' => '1', 'list' => array(true)) as $name => $flag) {
                $cases[$result . ', ' . $name] = array($result, $flag, $flag === null ? array('isTerminalStatus' => null) : array());
            }
            $cases[$result . ', null'] = array($result, null, array());
        }
        return $cases;
    }

    /** The answer to the charge was lost and its notification was not final: the check still has the track. */
    #[DataProvider('answers_that_are_not_final')]
    public function test_a_check_asks_about_the_track_of_a_notification_that_was_not_final(string $result, $flag, array $change): void {
        self::held('result_unknown', array('track_id' => null));
        \supcheckout_test_status($result, $flag, $change + array('track_id' => 'track-1'));
        self::assertSame('renewal_not_final', self::webhook()['reason']);
        self::assertSame(RenewalReview::NOT_FINAL, self::check());
        self::assertCount(2, \supcheckout_test_status_requests(), 'one for the notification, one for the check');
        self::assertSame(array('held', 'on-hold'), array(\supcheckout_test_claim()['state'], self::renewal_status()));

        \supcheckout_test_status($result, true, array('track_id' => 'track-1'));

        self::assertSame($result === 'CAPTURED' ? RenewalReview::PAID : RenewalReview::DECLINED, self::check());
        self::assertSame(array('resolved', $result === 'CAPTURED' ? 'processing' : 'failed'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** The notification was final, and another plugin stopped the payment from being saved. */
    public function test_a_check_records_a_payment_that_the_notification_could_not_save(): void {
        self::held('result_unknown', array('track_id' => null));
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        \WC_Order::$refuse_payment = true;
        self::assertSame('payment_complete_failed', self::webhook()['reason']);
        \WC_Order::$refuse_payment = false;

        self::assertSame(RenewalReview::PAID, self::check());

        self::assertSame(array('resolved', 'processing'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
    }

    public static function answers_about_a_kept_notification(): array {
        return array(
            'captured' => array('CAPTURED', true, RenewalReview::PAID, RenewalReview::PAID, 'processing'),
            'declined' => array('NOT CAPTURED', true, RenewalReview::DECLINED, RenewalReview::DECLINED, 'failed'),
            'captured, not final' => array('CAPTURED', false, RenewalReview::NOT_FINAL, RenewalReview::CLOSED_UNCONFIRMED, 'on-hold'),
            'pending' => array('PENDING', false, RenewalReview::NOT_FINAL, RenewalReview::CLOSED_UNCONFIRMED, 'on-hold'),
        );
    }

    /** Only the unverified copy of the notification has the track. The merchant must not close a payment. */
    #[DataProvider('answers_about_a_kept_notification')]
    public function test_a_check_and_closing_ask_about_a_notification_that_was_never_checked(string $result, bool $final, string $checked, string $closed, string $status): void {
        self::held_with_a_kept_notification();
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));

        self::assertSame($checked, self::check());

        self::assertSame(array($status, null, 'track-1'), array(self::renewal_status(), self::kept_track(), \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID')));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());

        \supcheckout_test_reset_settlement(self::PARENT);
        self::held_with_a_kept_notification();
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));

        self::assertSame($closed, self::close());

        self::assertSame(array('resolved', $result === 'CAPTURED' && $final ? 'pay-1' : null), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertSame($status === 'on-hold' ? 'failed' : $status, self::renewal_status());
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** Anybody can send a notification with a made-up track: it must decide nothing. */
    public function test_a_made_up_track_is_asked_about_once_and_never_kept(): void {
        self::held_with_a_kept_notification('track-9');
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-9', 'merchant_requested_order_id' => 'somebody-else'));

        self::assertSame(RenewalReview::NOT_ASKED, self::check());
        $asked = count(\supcheckout_test_status_requests());
        self::assertSame(RenewalReview::NOT_ASKED, self::check());

        self::assertCount($asked, \supcheckout_test_status_requests(), 'nothing is left to ask about');
        self::assertSame(array('held', 'result_unknown', null), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason'], \supcheckout_test_claim()['track_id']));
        self::assertSame(array('on-hold', null, null), array(self::renewal_status(), self::kept_track(), \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID')));

        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::assertSame('captured', self::webhook()['state']);
        self::assertSame(RenewalReview::PAID, self::check());
    }

    /** @return array<string, array{0: string, 1: string}> What stops the question, and what the merchant is told. */
    public static function failures_to_ask(): array {
        return array(
            'no answer' => array('network', RenewalReview::NOT_FINAL),
            'no API key' => array('apiKey', RenewalReview::NOT_ASKED),
            'no secret key' => array('hmacSecret', RenewalReview::NOT_ASKED),
            'the signature is refused' => array('INVALID_SIGNATURE', RenewalReview::NOT_ASKED),
            'the API key is refused' => array('Unauthenticated.', RenewalReview::NOT_FINAL),
        );
    }

    private static function stop_the_question(string $problem): void {
        if ($problem === 'apiKey' || $problem === 'hmacSecret') {
            \WC()->payment_gateways()->payment_gateways()['upayments']->$problem = '';
        } elseif ($problem !== 'network') {
            $GLOBALS['supcheckout_test_status_answer'] = array('response' => array('code' => 401), 'body' => json_encode(array('status' => false, 'message' => $problem)));
        }
    }

    /** The copy stays for the next check, whatever stopped this one. */
    #[DataProvider('failures_to_ask')]
    public function test_a_kept_notification_that_still_cannot_be_checked_stays(string $problem, string $expected): void {
        self::held_with_a_kept_notification();
        self::stop_the_question($problem);

        self::assertSame($expected, self::check());

        self::assertSame(array('held', 'result_unknown', 'on-hold', 'track-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason'], self::renewal_status(), self::kept_track()));

        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];
        list($gateway->apiKey, $gateway->hmacSecret) = array('merchant-key', 'merchant-secret');
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::assertSame(RenewalReview::PAID, self::check());
        self::assertSame(array('resolved', 'pay-1', 'processing'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::renewal_status()));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** A renewal whose track is known: the merchant is told that the settings are the reason. */
    #[DataProvider('failures_to_ask')]
    public function test_a_check_that_the_credentials_stopped_says_so(string $problem, string $expected): void {
        self::held();
        self::stop_the_question($problem);

        self::assertSame($expected, self::check());
        self::assertSame(array('held', 'on-hold'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
    }

    public function test_a_kept_notification_that_our_own_limit_refuses_closes_nothing(): void {
        self::held_with_a_kept_notification();
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        $asked = count(\supcheckout_test_status_requests());
        \supcheckout_test_use_up_status_requests(\WC()->payment_gateways()->payment_gateways()['upayments']);

        self::assertSame(RenewalReview::ASK_LATER, self::check());
        self::assertSame(RenewalReview::ASK_LATER, self::close());

        self::assertCount($asked, \supcheckout_test_status_requests());
        self::assertSame(array('held', 'on-hold', 'track-1'), array(\supcheckout_test_claim()['state'], self::renewal_status(), self::kept_track()));

        \supcheckout_test_free_status_requests();
        self::assertSame(RenewalReview::PAID, self::close());
    }

    /** Another process works on the order: the track is still unproven, so nothing is said about a payment. */
    public function test_a_payment_that_another_process_is_recording_is_not_closed(): void {
        self::held_with_a_kept_notification();
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        $body = $GLOBALS['supcheckout_test_status_answer'];
        $lock = null;
        $GLOBALS['supcheckout_test_status_answer'] = static function () use ($body, &$lock) {
            $lock = \Simplixi\SUPCheckout\Payment\OrderLock::acquire(self::RENEWAL);
            return $body;
        };

        self::assertSame(RenewalReview::GONE, self::close());

        self::assertNotNull($lock);
        self::assertSame(array('held', 'result_unknown', 'on-hold'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason'], self::renewal_status()));
    }

    public static function reasons_not_to_ask(): array {
        return array('no track' => array('track'), 'no gateway' => array('gateway'), 'no API key' => array('apiKey'), 'no secret key' => array('hmacSecret'), 'another host' => array('host'));
    }

    /** Nothing was sent, so nothing may be said about an answer. */
    #[DataProvider('reasons_not_to_ask')]
    public function test_a_check_that_sends_no_request_says_so(string $missing): void {
        self::held('result_unknown', $missing === 'track' ? array('track_id' => null) : array());
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        if ($missing === 'gateway') {
            $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class() {
                public function payment_gateways() { return null; }
            };
        } elseif ($missing === 'host') {
            $GLOBALS['supcheckout_test_api_base'] = 'https://example.test/api/v1/';
        } elseif ($missing !== 'track') {
            \WC()->payment_gateways()->payment_gateways()['upayments']->$missing = '';
        }

        self::assertSame(RenewalReview::NOT_ASKED, self::check());

        self::assertSame(array('held', 'on-hold', array()), array(\supcheckout_test_claim()['state'], self::renewal_status(), \supcheckout_test_status_requests()));
        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());
    }

    /** UPayments was not asked, so nothing may be decided from it. */
    public function test_a_question_that_our_own_limit_refuses_decides_nothing(): void {
        self::held();
        \supcheckout_test_use_up_status_requests(\WC()->payment_gateways()->payment_gateways()['upayments']);

        self::assertSame(RenewalReview::ASK_LATER, self::check());
        self::assertSame(RenewalReview::ASK_LATER, self::close());
        self::assertSame('held', \supcheckout_test_claim()['state']);

        \supcheckout_test_change_claim(array('state' => 'dispatching', 'hold_reason' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)));
        self::assertSame(RenewalReview::ASK_LATER, self::check());
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    // ---- Close without a payment ------------------------------------

    public function test_a_charge_without_a_result_is_closed(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', null, self::next_month()), array($claim['state'], $claim['payment_id'], $claim['period_end_gmt']));
        self::assertSame('failed', self::renewal_status());
        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_billed_at'), 'nothing was billed');
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('closed', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertTrue(end(\WC_Order::$notes_by_user));
        self::assert_nothing_charged_before_next_month();
    }

    /** The merchant overlooked the payment: UPayments is asked first. */
    public function test_closing_a_paid_renewal_records_the_payment_instead(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame(RenewalReview::PAID, self::close());

        self::assertSame(array('resolved', 'pay-1', 'processing'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::renewal_status()));
    }

    public function test_closing_a_declined_renewal_records_the_decline(): void {
        self::held();
        \supcheckout_test_status('FAILED', true);
        $period = \supcheckout_test_claim()['period_end_gmt'];

        self::assertSame(RenewalReview::DECLINED, self::close());

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', null, $period), array($claim['state'], $claim['payment_id'], $claim['period_end_gmt']));
        self::assertSame('failed', self::renewal_status());
        self::assertStringNotContainsString('closed by hand', implode(' ', \supcheckout_test_notes(self::PARENT)));
    }

    /** The hold did not know about the payment yet; the click finds it and cannot save it. */
    public function test_a_payment_found_while_closing_that_cannot_be_saved_closes_nothing(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', true);
        \WC_Order::$refuse_payment = true;
        $before = \supcheckout_test_claim();

        self::assertSame(RenewalReview::NOT_SAVED, self::close());

        self::assertSame(array($before, 'on-hold', array()), array(\supcheckout_test_claim(), self::renewal_status(), \supcheckout_test_notes(self::PARENT)));
    }

    /** The rollback could not save this order: a value is still there under its new name only. */
    public function test_nothing_is_closed_while_a_rollback_left_a_value_behind(): void {
        self::held();
        \supcheckout_test_takeover_state(TakeoverState::ROLLED_BACK);
        \WC_Order::$saved[self::PARENT]['meta']['_supcheckout_last_billed_at'] = array('2026-02-01 00:00:00');
        self::assertTrue(BillingStateDivergence::has_value_left_behind(wc_get_order(self::PARENT)));

        self::assertSame(RenewalReview::ROLLBACK_OPEN, self::close());

        self::assertSame(array('held', 'on-hold'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
    }

    /** The claim has no track, but the notification has already paid the order. */
    public function test_closing_a_renewal_that_a_webhook_paid_records_the_payment(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', true);
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];
        \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, wc_get_order(self::RENEWAL), 'track-1', 'webhook');
        \supcheckout_test_change_claim(array('track_id' => null));

        self::assertSame(RenewalReview::PAID, self::close());

        self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
    }

    public static function paid_and_not_saved(): array {
        return array('UPayments says it again' => array(true), 'UPayments does not answer' => array(false));
    }

    #[DataProvider('paid_and_not_saved')]
    public function test_a_payment_that_cannot_be_saved_is_never_closed_as_not_paid(bool $answers): void {
        self::held('not_saved');
        \WC_Order::$refuse_payment = true;
        if ($answers) {
            \supcheckout_test_status('CAPTURED', true);
        }

        self::assertSame(RenewalReview::NOT_SAVED, self::close());

        self::assertSame('held', \supcheckout_test_claim()['state']);
        self::assertSame('on-hold', self::renewal_status());
    }

    /** UPayments was slower than the merchant: the payment is still found and recorded. */
    public function test_a_payment_that_comes_after_closing_is_recorded(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);
        self::close();
        \supcheckout_test_status('CAPTURED', true);
        $order = wc_get_order(self::RENEWAL);
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];

        \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, $order, 'track-1', 'webhook');

        self::assertSame('processing', self::renewal_status());
        self::assertStringContainsString('already failed or cancelled', implode(' ', \supcheckout_test_notes(self::RENEWAL)));
    }

    /** The payment arrives while the merchant's click is being worked on. */
    #[DataProvider('second_answers')]
    public function test_a_payment_that_arrives_during_closing_is_recorded_instead(bool $answers_again): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);
        $early = $GLOBALS['supcheckout_test_status_answer'];
        \supcheckout_test_status('CAPTURED', true);
        $final = $GLOBALS['supcheckout_test_status_answer'];
        $GLOBALS['supcheckout_test_status_answer'] = static function () use ($early, $final, $answers_again) {
            $GLOBALS['supcheckout_test_status_answer'] = $final;
            self::webhook();
            $GLOBALS['supcheckout_test_status_answer'] = $answers_again ? $final : new \SUPCheckout_Test_WP_Error();
            return $early;
        };
        $period = \supcheckout_test_claim()['period_end_gmt'];

        self::assertSame(RenewalReview::PAID, self::close());

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', 'pay-1', '501', $period), array($claim['state'], $claim['payment_id'], $claim['renewal_order_id'], $claim['period_end_gmt']));
        self::assertSame('processing', self::renewal_status());
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertStringContainsString('checked by hand', implode(' ', \supcheckout_test_notes(self::PARENT)));
        self::assertStringNotContainsString('was closed', implode(' ', \supcheckout_test_notes(self::PARENT)));
    }

    /** Paid at the counter, for example: only a payment that UPayments confirmed is one of this charge. */
    public function test_an_order_that_a_person_marked_as_paid_is_no_payment_of_this_charge(): void {
        self::held();
        \WC_Order::$saved[self::RENEWAL] = array('status' => 'completed', 'transaction' => 'receipt-7', 'paid' => new \DateTime('2026-02-03')) + \WC_Order::$saved[self::RENEWAL];

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());

        self::assertSame(array('resolved', null, 'completed'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::renewal_status()));
        self::assertSame('', (string) \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
    }

    public static function second_answers(): array {
        return array('UPayments says it again' => array(true), 'UPayments does not answer' => array(false));
    }

    /** From the last look at the order until the claim is closed, no payment gets in between. */
    public function test_a_notification_waits_until_the_renewal_is_closed(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);
        $outcome = null;
        $GLOBALS['wpdb']->before_write = static function ($sql) use (&$outcome) {
            if (strpos($sql, 'resolved_gmt = ') !== false) {
                \supcheckout_test_status('CAPTURED', true);
                $outcome = self::webhook();
            }
        };

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());

        self::assertSame('order_lock_contention', $outcome['reason']);
        self::assertSame('failed', self::renewal_status());
        $GLOBALS['wpdb']->before_write = null;
        self::webhook();
        self::assertSame('processing', self::renewal_status());
        self::assertStringContainsString('already failed or cancelled', implode(' ', \supcheckout_test_notes(self::RENEWAL)));
    }

    public function test_nothing_is_closed_while_a_notification_is_working_on_the_order(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);
        $before = \supcheckout_test_claim();
        $lock = \Simplixi\SUPCheckout\Payment\OrderLock::acquire(self::RENEWAL);

        self::assertSame(RenewalReview::GONE, self::close());

        self::assertSame(array($before, array()), array(\supcheckout_test_claim(), \supcheckout_test_notes(self::PARENT)));
        \Simplixi\SUPCheckout\Payment\OrderLock::release(self::RENEWAL, $lock);
        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());
        self::assertNotNull(\Simplixi\SUPCheckout\Payment\OrderLock::acquire(self::RENEWAL), 'the lock is given back');
    }

    public static function orders_that_stay_open(): array {
        return array('the save fails' => array(true), 'the status is put back' => array(false));
    }

    /** Another plugin stops the renewal order from being closed. */
    #[DataProvider('orders_that_stay_open')]
    public function test_a_renewal_order_that_cannot_be_closed_is_reported(bool $fails): void {
        self::held();
        \WC_Order::$before_save = static function ($order) use ($fails) {
            if ($order->get_id() !== self::RENEWAL) {
                return;
            }
            if ($fails) {
                throw new \TypeError('third party');
            }
            $order->set_status('on-hold');
        };

        self::assertSame(RenewalReview::PARTLY_CLOSED_UNCONFIRMED, self::close());

        self::assertSame(array('resolved', 'on-hold'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
    }

    /** The merchant collected it another way: that is no payment of UPayments. */
    public function test_an_order_marked_paid_by_hand_does_not_stop_closing(): void {
        self::held();
        \WC_Order::$saved[self::RENEWAL]['status'] = 'processing';
        \WC_Order::$saved[self::RENEWAL]['paid'] = new \DateTime('now');

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());

        self::assertSame(array('resolved', null, 'processing'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::renewal_status()));
    }

    public static function moments(): array {
        return array('before' => array('before'), 'after' => array('after'));
    }

    /** The renewal order would stay on hold for good, and nobody would know who closed it. */
    #[DataProvider('moments')]
    public function test_a_process_that_ends_while_closing_leaves_nothing_undone(string $moment): void {
        self::held();
        \supcheckout_test_end_at_closing($moment);
        try {
            self::close();
            self::fail('the process should have ended');
        } catch (\Error $e) {
            self::assertSame('the process ends here', $e->getMessage());
        }
        \supcheckout_test_start_again();
        if ($moment === 'before') {
            self::assertSame(array('held', 'failed'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
            self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());
        }

        self::assertSame(array('resolved', 'failed'), array(\supcheckout_test_claim()['state'], self::renewal_status()));
        self::assertCount($moment === 'before' ? 2 : 1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('closed by hand', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertTrue(\WC_Order::$notes_by_user[0], 'it names who did it');
    }

    /** @param string $result What UPayments says. */
    #[DataProvider('final_answers')]
    public function test_a_check_by_hand_is_noted_before_the_claim_is_closed(string $result, string $text): void {
        self::held();
        \supcheckout_test_status($result, true);
        \supcheckout_test_end_at_closing('after');
        try {
            self::check();
        } catch (\Error $e) {
            unset($e);
        }

        self::assertSame('resolved', \supcheckout_test_claim()['state']);
        self::assertStringContainsString($text, implode(' ', \supcheckout_test_notes(self::PARENT)));
    }

    public static function final_answers(): array {
        return array('paid' => array('CAPTURED', 'confirms that it was paid'), 'declined' => array('FAILED', 'confirms that it was not paid'));
    }

    public function test_a_charge_that_is_still_checked_is_not_closed(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null));

        self::assertSame(RenewalReview::GONE, self::close());

        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
    }

    public function test_a_second_click_changes_nothing(): void {
        self::held();
        self::close();
        $claim = \supcheckout_test_claim();
        $notes = \supcheckout_test_notes(self::PARENT);

        self::assertSame(RenewalReview::GONE, self::close());
        self::assertSame(RenewalReview::GONE, self::check());

        self::assertSame(array($claim, $notes), array(\supcheckout_test_claim(), \supcheckout_test_notes(self::PARENT)));
    }

    public function test_missed_periods_are_closed_together(): void {
        $GLOBALS['supcheckout_test_engine_now'] = '2026-05-10 00:00:00';
        self::held_unsent('missed_periods');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assert_nothing_charged_before_next_month();
    }

    public function test_an_old_unfinished_attempt_is_closed_for_good(): void {
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_attempt_at'] = array('2026-01-31 23:00:00');
        self::held_unsent('legacy_attempt');

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());

        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_attempt_at'));
        self::assert_nothing_charged_before_next_month();
    }

    public function test_an_unclear_history_is_closed_for_good(): void {
        $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows']['old'] = array('cycle_key' => 'old', 'parent_order_id' => (string) self::PARENT, 'state' => 'resolved', 'cycle_due_gmt' => '2025-12-01 00:00:00', 'payment_id' => 'pay-0', 'created_gmt' => '2025-12-01 00:00:00')
            + array_fill_keys(CycleClaim::required_columns(), null);
        self::held_unsent('history_unclear');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertTrue(CycleHistory::of(self::PARENT)->is_clear);
        self::assert_nothing_charged_before_next_month();
    }

    public static function takeover_states(): array {
        return array('cut over' => array(TakeoverState::CUT_OVER), 'finalized' => array(TakeoverState::FINALIZED));
    }

    #[DataProvider('takeover_states')]
    public function test_copies_that_differ_are_closed_for_good(string $state): void {
        self::copies($state, array('_supcheckout_last_billed_at' => '2026-01-05 00:00:00'));
        self::held_unsent('copies_differ');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertFalse(BillingStateDivergence::found(wc_get_order(self::PARENT)));
        self::assertSame('2026-01-05 00:00:00', \WC_Order::meta(self::PARENT, '_supcheckout_last_billed_at'), 'the one in use is kept');
        $GLOBALS['supcheckout_test_engine_now'] = gmdate('Y-m-d H:i:s');
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
    }

    /** A rollback removed one copy; its record holds the subscription until now. */
    public function test_a_recorded_difference_is_closed_for_good(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertNull(\WC_Order::meta(self::PARENT, self::RECORD));
        self::assert_nothing_charged_before_next_month();
    }

    /** The clean-up of the rollback still needs both copies. */
    public function test_nothing_is_closed_while_the_rollback_is_not_finished(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');
        \supcheckout_test_takeover_state(TakeoverState::ROLLED_BACK);
        TakeoverState::patch(array(TakeoverState::ROLLBACK_PROGRESS => array('mode' => 'rollback', 'removal_pending' => true, TakeoverState::ROLLBACK_DIFFERED => array(self::PARENT))));

        self::assertSame(RenewalReview::ROLLBACK_OPEN, self::close());

        self::assertSame('held', \supcheckout_test_claim()['state']);
        self::assertNotNull(\WC_Order::meta(self::PARENT, self::RECORD));
    }

    /** The claim is closed first, so a subscription that cannot be saved is held again later. */
    public function test_a_subscription_that_cannot_be_saved_is_not_released(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');
        \WC_Order::$before_save = static function () { throw new \TypeError('third party'); };

        self::assertSame(RenewalReview::PARTLY_CLOSED, self::close());

        \WC_Order::$before_save = null;
        $GLOBALS['supcheckout_test_engine_now'] = self::next_month();
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
    }

    public function test_a_plan_that_cannot_be_read_closes_nothing(): void {
        self::held();
        \WC_Order::$saved[self::PARENT]['meta']['_upay_subscription_plan'] = array('sometimes');

        self::assertSame(RenewalReview::UNREADABLE, self::close());
        self::assertSame('held', \supcheckout_test_claim()['state']);
    }

    /** Claims of the first schema have no period and no reason. */
    public function test_an_old_held_claim_without_a_period_is_closed(): void {
        self::held('', array('hold_reason' => null, 'period_end_gmt' => null, 'track_id' => null, 'provider_order_id' => null, 'renewal_order_id' => null));

        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());
        self::assertSame(self::next_month(), \supcheckout_test_claim()['period_end_gmt']);
    }

    public function test_a_claim_of_another_subscription_is_refused(): void {
        self::held();
        $key = (string) \supcheckout_test_claim()['cycle_key'];

        self::assertSame(RenewalReview::GONE, RenewalReview::close(71, $key));
        self::assertSame(RenewalReview::GONE, RenewalReview::check(71, $key));
        self::assertSame('held', \supcheckout_test_claim()['state']);
    }

    public function test_nothing_changes_while_a_takeover_copies_the_table(): void {
        self::held();
        $before = \supcheckout_test_claim();
        $lease = Quiesce::acquire();

        self::assertSame(RenewalReview::BUSY, self::close());
        self::assertSame(RenewalReview::BUSY, self::check());

        self::assertSame($before, \supcheckout_test_claim());
        Quiesce::release($lease);
    }

    /** @param array<string, string> $change */
    private static function copies(string $state, array $change): void {
        \supcheckout_test_takeover_state($state);
        CycleClaim::maybe_install();
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array('2026-01-01 00:00:00');
        foreach (\Simplixi\SUPCheckout\Takeover\Keys::order_meta() as $legacy => $name) {
            if (isset(\WC_Order::$saved[self::PARENT]['meta'][$legacy])) {
                \WC_Order::$saved[self::PARENT]['meta'][$name] = \WC_Order::$saved[self::PARENT]['meta'][$legacy];
            }
        }
        foreach ($change as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$key] = array($value);
        }
        \WC_Order::$saved[self::PARENT]['method'] = 'supcheckout';
        $GLOBALS['supcheckout_test_engine_now'] = '2026-02-10 00:00:00';
    }
}
