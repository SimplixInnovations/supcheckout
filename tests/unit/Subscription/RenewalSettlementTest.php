<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * What a charge that was sent becomes. Only an authenticated, final capture of this one renewal
 * order pays it; a charge is never sent again. The gate is forced open for the charge itself.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalSettlementTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
    }

    protected function tearDown(): void {
        self::assertLessThanOrEqual(1, count(\supcheckout_test_auto_deduct_posts()), 'one charge, ever');
    }

    private static function charge(): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
    }

    private static function state(): string { return (string) \supcheckout_test_claim()['state']; }

    private static function order_status(int $id = self::RENEWAL): string { return \WC_Order::$saved[$id]['status']; }

    private static function gateway() {
        return Keys::find_gateway(WC()->payment_gateways()->payment_gateways());
    }

    /** The UPayments notification of this charge. */
    private static function webhook(): array {
        return PaymentLifecycle::process_order_status(self::gateway(), wc_get_order(self::RENEWAL), 'track-1', 'webhook');
    }

    /** A callback with any track, as the notification URL routes it. */
    private static function notify(string $track_id): array {
        return PaymentLifecycle::route_callback(self::gateway(), wc_get_order(self::RENEWAL), $track_id, \supcheckout_test_claim()['provider_order_id'], 'webhook');
    }

    public function test_post_response_captured_alone_is_not_success(): void {
        $GLOBALS['supcheckout_test_auto_deduct_answer']['body'] = '{"status":true,"data":{"trackId":"track-1","transaction":{"result":"CAPTURED","isTerminalStatus":true,"paymentId":"pay-1","paid_amount":"10.000","paid_currency":"KWD"}}}';

        self::charge();

        self::assertSame('on-hold', self::order_status());
        self::assertNull(\supcheckout_test_claim()['payment_id']);
    }

    public function test_an_accepted_charge_is_looked_up_five_minutes_later(): void {
        self::charge();

        self::assertEqualsWithDelta(array(300), \supcheckout_test_settlement_jobs(), 3);
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    public function test_bound_terminal_capture_completes_the_renewal_once(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();
        \supcheckout_test_settle();

        self::assertCount(1, \supcheckout_test_status_requests());
        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', 'pay-1', '501'), array($claim['state'], $claim['payment_id'], $claim['renewal_order_id']));
        self::assertSame('processing', self::order_status());
        self::assertSame('pay-1', \WC_Order::$saved[self::RENEWAL]['transaction']);
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
        self::assertSame('CAPTURED', \WC_Order::meta(self::RENEWAL, 'UPayments_Result'));
        self::assertSame(array(), \supcheckout_test_notes(self::PARENT));
    }

    public static function not_terminal(): array {
        return array('missing' => array(null), 'false' => array(false), 'text' => array('true'), 'one' => array(1));
    }

    /** What UPayments may send instead of a boolean true. */
    public static function not_strictly_final(): array {
        return array(
            'missing' => array(null, array('isTerminalStatus' => null)),
            'null' => array(null, array()),
            'false' => array(false, array()),
            'text true' => array('true', array()),
            'one' => array(1, array()),
            'text one' => array('1', array()),
            'list' => array(array(true), array()),
        );
    }

    /** The notification comes first; only the settlement asks again, within its own limit. */
    #[DataProvider('not_strictly_final')]
    public function test_a_webhook_with_a_capture_that_is_not_strictly_final_changes_nothing($flag, array $change): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', $flag, $change);

        self::assertSame(array('state' => 'unchanged', 'reason' => 'renewal_not_final'), self::webhook());

        self::assertSame(array('dispatching', 'on-hold', ''), array(self::state(), self::order_status(), \WC_Order::$saved[self::RENEWAL]['transaction']));
        self::assertSame(array(array(), array(), array()), array(\WC_Order::$transitions, \supcheckout_test_notes(self::RENEWAL), $GLOBALS['supcheckout_test_cron']));
        self::assertNull(\WC_Order::meta(self::RENEWAL, 'UPayments_Result'));

        \supcheckout_test_settle();
        self::assertSame(array('dispatching', 'on-hold', '1'), array(self::state(), self::order_status(), \supcheckout_test_claim()['verify_runs']));
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    public static function statuses_that_wait(): array {
        return array('on hold' => array('on-hold'), 'pending' => array('pending'), 'failed by hand' => array('failed'), 'cancelled by hand' => array('cancelled'));
    }

    /** As long as its cycle is open, whatever a merchant did to the order. */
    #[DataProvider('statuses_that_wait')]
    public function test_every_unpaid_renewal_order_with_an_open_cycle_needs_a_final_capture(string $status): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame('renewal_not_final', self::webhook()['reason']);

        self::assertSame($status, self::order_status());
    }

    /** Nobody asks about it any more, so a payment that UPayments reports is not lost. */
    #[DataProvider('statuses_that_wait')]
    public function test_a_capture_after_the_cycle_ended_is_recorded_without_the_flag(string $status): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        \supcheckout_test_change_claim(array('state' => 'resolved'));
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame('captured', self::webhook()['state']);

        self::assertSame('processing', self::order_status());
    }

    /** Paid at the counter, for example. There is nothing left to settle on the order. */
    public function test_a_capture_for_an_order_that_can_no_longer_be_paid_is_recorded_without_the_flag(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['status'] = 'processing';
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame('captured', self::webhook()['state']);

        self::assertSame('pay-1', \WC_Order::$saved[self::RENEWAL]['transaction']);
    }

    /** A second track of the same charge goes the capture-only way. */
    #[DataProvider('not_strictly_final')]
    public function test_the_capture_only_path_needs_a_final_capture_too($flag, array $change): void {
        self::charge();
        \supcheckout_test_status('FAILED', false);
        self::webhook();
        \supcheckout_test_status('CAPTURED', $flag, $change + array('track_id' => 'track-2'));

        $GLOBALS['supcheckout_test_cron'] = array();
        self::assertSame('renewal_not_final', self::notify('track-2')['reason']);
        self::assertSame(array('on-hold', ''), array(self::order_status(), \WC_Order::$saved[self::RENEWAL]['transaction']));
        self::assertCount(1, $GLOBALS['supcheckout_test_cron'], 'the settlement does not know this track, so it is checked again');

        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-2'));
        self::assertSame('captured', self::notify('track-2')['state']);
    }

    /** An order of a customer keeps the older rule: a capture is final by its name. */
    public function test_an_ordinary_order_is_paid_without_the_flag(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['via'] = 'checkout';
        \supcheckout_test_status('CAPTURED', false);
        \WC_Order::create(90, array(), array('transaction' => 'pay-1'));

        self::assertSame('captured', self::webhook()['state']);
    }

    /** The settlement finds the same and tells the merchant. */
    public function test_a_webhook_with_the_payment_of_another_order_changes_nothing(): void {
        self::charge();
        \WC_Order::create(90, array(), array('transaction' => 'pay-1'));
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame(array('state' => 'unchanged', 'reason' => 'renewal_other_payment'), self::webhook());
        self::assertSame(array('dispatching', 'on-hold', ''), array(self::state(), self::order_status(), \WC_Order::$saved[self::RENEWAL]['transaction']));

        \supcheckout_test_settle();

        self::assertSame(array('held', 'other_payment', 'on-hold'), array(self::state(), \supcheckout_test_claim()['hold_reason'], self::order_status()));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('does not match this renewal', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertStringContainsString('track-1', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertNull(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'), 'the claim has the track to ask about');
    }

    /** Whichever track it came with, the renewal order names the payment, once. */
    public function test_the_merchant_can_see_which_other_payment_it_was(): void {
        self::charge();
        \WC_Order::create(90, array(), array('transaction' => 'pay-1'));
        \supcheckout_test_status('CAPTURED', true);
        self::webhook();
        self::webhook();
        self::assertCount(1, \supcheckout_test_notes(self::RENEWAL));
        self::assertStringContainsString('payment ID pay-1', \supcheckout_test_notes(self::RENEWAL)[0]);
        self::assertStringContainsString('another order', \supcheckout_test_notes(self::RENEWAL)[0]);

        \supcheckout_test_reset_settlement(self::PARENT);
        self::charge();
        \supcheckout_test_status('FAILED', false);
        self::webhook();
        \WC_Order::create(90, array(), array('transaction' => 'pay-2'));
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-2', 'payment_id' => 'pay-2'));
        self::notify('track-2');
        self::assertCount(1, \supcheckout_test_notes(self::RENEWAL));
        self::assertStringContainsString('payment ID pay-2', \supcheckout_test_notes(self::RENEWAL)[0]);
        self::assertSame(array('on-hold', 'track-1'), array(self::order_status(), \supcheckout_test_claim()['track_id']));
    }

    public function test_the_capture_only_path_refuses_the_payment_of_another_order_too(): void {
        self::charge();
        \supcheckout_test_status('FAILED', false);
        self::webhook();
        \WC_Order::create(90, array(), array('transaction' => 'pay-1'));
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-2'));

        self::assertSame('renewal_other_payment', self::notify('track-2')['reason']);

        self::assertSame('on-hold', self::order_status());
    }

    public function test_a_search_without_an_answer_pays_nothing(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        $GLOBALS['supcheckout_test_order_search_fails'] = true;

        self::assertSame('renewal_not_final', self::webhook()['reason']);
        \supcheckout_test_settle();
        self::assertSame(array('dispatching', 'on-hold'), array(self::state(), self::order_status()));

        unset($GLOBALS['supcheckout_test_order_search_fails']);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    /** Nothing else would notice then that the payment may be another order's. */
    public function test_a_search_without_an_answer_ends_nothing_when_the_renewal_order_is_gone(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        unset(\WC_Order::$saved[self::RENEWAL]);
        $GLOBALS['supcheckout_test_order_search_fails'] = true;

        \supcheckout_test_settle();

        self::assertSame(array('dispatching', array()), array(self::state(), \supcheckout_test_notes(self::PARENT)));
    }

    #[DataProvider('not_terminal')]
    public function test_missing_or_false_terminal_flag_is_not_success($flag): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', $flag, $flag === null ? array('isTerminalStatus' => null) : array());

        \supcheckout_test_settle();

        self::assertSame(array('dispatching', 'on-hold'), array(self::state(), self::order_status()));
    }

    public static function other_payments(): array {
        return array(
            'another cycle\'s track' => array(array('track_id' => 'track-0')),
            'another provider order' => array(array('merchant_requested_order_id' => 'other')),
            'another order' => array(array('reference' => '70')),
            'another amount' => array(array('total_price' => '1.000')),
            'another currency' => array(array('currency_type' => 'SAR')),
        );
    }

    #[DataProvider('other_payments')]
    public function test_other_cycles_track_is_a_binding_mismatch(array $change): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true, $change);

        \supcheckout_test_settle();
        \supcheckout_test_settle();

        self::assertSame(array('held', 'other_payment'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertSame('on-hold', self::order_status());
        self::assertCount(1, \supcheckout_test_status_requests());
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('track-1', \supcheckout_test_notes(self::PARENT)[0]);
    }

    /** The amount is the one that was charged, not the one the order has now. */
    public function test_an_order_edited_after_the_charge_is_not_paid(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['total'] = '12.000';
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][self::RENEWAL]['_order_total'] = '12.000';
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();

        self::assertSame(array('held', 'other_payment'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertSame('on-hold', self::order_status());
    }

    public function test_a_capture_without_a_payment_id_is_not_success(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true, array('payment_id' => null));

        \supcheckout_test_settle();

        self::assertSame(array('dispatching', 'on-hold'), array(self::state(), self::order_status()));
    }

    public function test_a_payment_that_another_order_has_is_not_used_twice(): void {
        self::charge();
        \WC_Order::create(90, array(), array('transaction' => 'pay-1'));
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();

        self::assertSame(array('held', 'other_payment'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertSame('on-hold', self::order_status());
    }

    public static function declines(): array {
        return array('declined' => array('FAILED', 'failed'), 'not captured' => array('NOT CAPTURED', 'failed'), 'cancelled' => array('CANCELED', 'cancelled'));
    }

    #[DataProvider('declines')]
    public function test_final_decline_fails_the_renewal_without_a_new_charge(string $result, string $status): void {
        self::charge();
        \supcheckout_test_status($result, true);

        \supcheckout_test_settle();
        \supcheckout_test_settle();
        \supcheckout_test_renew_gate_open(self::PARENT);

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', null), array($claim['state'], $claim['payment_id']));
        self::assertSame($status, self::order_status());
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('did not take', \supcheckout_test_notes(self::PARENT)[0]);
    }

    /** 5, 15 and 45 minutes, 6 and 24 hours after the charge. */
    public function test_non_final_stops_after_five_checks_and_holds_with_one_note(): void {
        self::charge();
        \supcheckout_test_status('FAILED', false);
        $gaps = array();
        for ($check = 1; $check <= 5; $check++) {
            self::assertSame('dispatching', self::state(), 'check ' . $check);
            $GLOBALS['supcheckout_as_calls']['scheduled'] = array();
            \supcheckout_test_settle();
            self::assertSame((string) $check, \supcheckout_test_claim()['verify_runs']);
            $gaps[] = \supcheckout_test_settlement_jobs()[0];
        }
        \supcheckout_test_settle();

        self::assertEqualsWithDelta(array(600, 1800, 18900, 64800), array_slice($gaps, 0, 4), 3);
        self::assertCount(5, \supcheckout_test_status_requests());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), array(self::state(), \supcheckout_test_claim()['hold_reason'], self::order_status()));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('track-1', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertStringContainsString('#501', \supcheckout_test_notes(self::PARENT)[0]);
    }

    public static function no_answers(): array {
        return array(
            'network' => array(new \stdClass()),
            'server error' => array(array('response' => array('code' => 500), 'body' => 'x')),
            'not found' => array(array('response' => array('code' => 404), 'body' => '{}')),
            'no transaction' => array(array('response' => array('code' => 201), 'body' => '{"status":true,"data":{}}')),
        );
    }

    #[DataProvider('no_answers')]
    public function test_no_usable_answer_is_asked_again($answer): void {
        self::charge();
        $GLOBALS['supcheckout_test_status_answer'] = is_array($answer) ? $answer : new \SUPCheckout_Test_WP_Error();

        \supcheckout_test_settle();

        self::assertSame(array('dispatching', 'on-hold', '1'), array(self::state(), self::order_status(), \supcheckout_test_claim()['verify_runs']));

        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    /** Many other payments are checked in the same minute: UPayments was never asked. */
    public function test_a_check_that_our_own_limit_refuses_is_postponed_and_not_counted(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_change_claim(array('verify_runs' => '4', 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 86400)));
        \supcheckout_test_use_up_status_requests(self::gateway());
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        for ($minute = 1; $minute <= 3; $minute++) {
            \supcheckout_test_settle();
        }

        self::assertSame(array('dispatching', '4', array()), array(self::state(), \supcheckout_test_claim()['verify_runs'], \supcheckout_test_status_requests()));
        self::assertEqualsWithDelta(array(300), \supcheckout_test_settlement_jobs(), 3, 'one job, not one more each time');
        self::assertEqualsWithDelta(time() + 300, (int) strtotime(\supcheckout_test_claim()['next_verify_gmt'] . ' UTC'), 3);

        \supcheckout_test_free_status_requests();
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    public function test_a_store_that_is_always_at_its_limit_still_reaches_an_end(): void {
        self::charge();
        \supcheckout_test_use_up_status_requests(self::gateway());
        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 90001)));

        for ($check = 1; $check <= 5; $check++) {
            self::assertSame('dispatching', self::state());
            \supcheckout_test_settle();
        }

        self::assertSame(array('held', 'result_unknown'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    /** A final answer that is neither a payment nor a decline, such as a refund, needs a person. */
    public function test_a_final_refund_is_held_at_once(): void {
        self::charge();
        \supcheckout_test_status('REFUND', true);

        \supcheckout_test_settle();

        self::assertSame(array('held', 'on-hold'), array(self::state(), self::order_status()));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
    }

    public function test_webhook_first_then_settlement_is_idempotent(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        self::assertSame('captured', self::webhook()['state']);
        self::assertSame('processing', self::order_status());

        \supcheckout_test_settle();
        self::webhook();
        self::webhook();

        self::assertSame(array('resolved', 'pay-1'), array(self::state(), \supcheckout_test_claim()['payment_id']));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
        self::assertSame(array(), \supcheckout_test_notes(self::RENEWAL));
    }

    /** The webhook gets the lock while the job waits for the answer. */
    public function test_a_webhook_in_between_is_idempotent(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        $body = $GLOBALS['supcheckout_test_status_answer'];
        $GLOBALS['supcheckout_test_status_answer'] = static function () use ($body) {
            $GLOBALS['supcheckout_test_status_answer'] = $body;
            self::webhook();
            return $body;
        };

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    /** UPayments can still capture a decline that is not final, so the customer is told nothing. */
    public function test_a_webhook_with_a_decline_that_is_not_final_leaves_the_order_waiting(): void {
        self::charge();
        \supcheckout_test_status('FAILED', false);

        self::webhook();

        self::assertSame(array('dispatching', 'on-hold'), array(self::state(), self::order_status()));
        self::assertSame(array(), \WC_Order::$transitions);
        self::assertSame(array(), $GLOBALS['supcheckout_test_cron'], 'the settlement asks again, nothing else');

        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    public function test_a_final_decline_by_webhook_ends_the_cycle_at_the_next_check(): void {
        self::charge();
        \supcheckout_test_status('FAILED', true);
        self::webhook();
        self::assertSame('failed', self::order_status());

        \supcheckout_test_settle();

        self::assertSame(array('resolved', null), array(self::state(), \supcheckout_test_claim()['payment_id']));
        self::assertSame(array('501 on-hold>failed'), \WC_Order::$transitions);
    }

    /**
     * The posts storage writes one meta row after the other. A track without its provider order
     * ID is refused for good, so a process that ends in between must never leave one.
     */
    public function test_the_trusted_track_is_saved_after_its_provider_order_id(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);

        self::webhook();

        $keys = array_keys(\WC_Order::$saved[self::RENEWAL]['meta']);
        $track = array_search('_simplixpay_upayments_status_track_v1', $keys, true);
        $requested = array_search('_simplixpay_upayments_status_requested_v1', $keys, true);
        self::assertNotFalse($track);
        self::assertNotFalse($requested);
        self::assertLessThan($track, $requested);
    }

    public function test_an_ordinary_order_saves_both_in_the_same_order(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['via'] = 'checkout';
        \supcheckout_test_status('CAPTURED', true);

        self::webhook();

        $keys = array_values(array_intersect(array_keys(\WC_Order::$saved[self::RENEWAL]['meta']), array('_simplixpay_upayments_status_track_v1', '_simplixpay_upayments_status_requested_v1')));
        self::assertSame(array('_simplixpay_upayments_status_requested_v1', '_simplixpay_upayments_status_track_v1'), $keys);
    }

    public function test_a_save_that_ended_between_the_two_is_finished_by_the_next_check(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['meta']['_simplixpay_upayments_status_requested_v1'] = array(\supcheckout_test_claim()['provider_order_id']);
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    /** The process ended after the order was paid and before the claim said so. */
    public function test_a_crash_after_the_payment_was_recorded_is_finished_by_the_next_check(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        $GLOBALS['wpdb']->before_write = static function ($sql) {
            if (strpos($sql, 'resolved_gmt') !== false) {
                throw new \Error('the process ends here');
            }
        };
        \supcheckout_test_settle();
        self::assertSame(array('dispatching', 'processing'), array(self::state(), self::order_status()));
        self::assertNotSame(array(), \supcheckout_test_settlement_jobs(), 'the next job was queued before the crash');
        $GLOBALS['wpdb']->before_write = null;

        \supcheckout_test_settle();

        self::assertSame('resolved', self::state());
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    public static function endings(): array {
        return array(
            'declined, before' => array('FAILED', false, 'before', 'did not take', 'failed'),
            'declined, after' => array('FAILED', false, 'after', 'did not take', 'failed'),
            'paid without an order, before' => array('CAPTURED', true, 'before', 'pay-1', null),
            'paid without an order, after' => array('CAPTURED', true, 'after', 'pay-1', null),
        );
    }

    /** A claim that is closed is never looked at again, so the note has to be there by then. */
    #[DataProvider('endings')]
    public function test_a_process_that_ends_at_closing_loses_no_note(string $result, bool $is_deleted, string $moment, string $text, ?string $status): void {
        self::charge();
        \supcheckout_test_status($result, true);
        if ($is_deleted) {
            unset(\WC_Order::$saved[self::RENEWAL]);
        }
        \supcheckout_test_end_at_closing($moment);
        \supcheckout_test_settle();
        self::assertSame($moment === 'before' ? 'dispatching' : 'resolved', self::state());

        \supcheckout_test_start_again();
        \supcheckout_test_settle();

        self::assertSame('resolved', self::state());
        self::assertSame($status, isset(\WC_Order::$saved[self::RENEWAL]) ? self::order_status() : null);
        $notes = \supcheckout_test_notes(self::PARENT);
        self::assertCount($moment === 'before' ? 2 : 1, $notes);
        self::assertStringContainsString($text, $notes[0]);
    }

    public static function changed_orders(): array {
        return array('failed' => array('failed', false), 'cancelled' => array('cancelled', false), 'by webhook' => array('failed', true));
    }

    /** Somebody closed the renewal order; the customer may have paid another way since. */
    #[DataProvider('changed_orders')]
    public function test_a_capture_for_an_order_that_was_closed_is_recorded_and_the_merchant_told(string $status, bool $by_webhook): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        \supcheckout_test_status('CAPTURED', true);

        if ($by_webhook) {
            self::webhook();
        }
        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
        self::assertCount(1, \supcheckout_test_notes(self::RENEWAL));
        self::assertStringContainsString('another way', \supcheckout_test_notes(self::RENEWAL)[0]);
    }

    public static function lost_orders(): array {
        return array('deleted' => array(null), 'in the trash' => array('trash'), 'refunded by hand' => array('refunded'));
    }

    #[DataProvider('lost_orders')]
    public function test_a_capture_without_a_usable_order_is_recorded_on_the_claim_and_the_subscription(?string $status): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        if ($status === null) {
            unset(\WC_Order::$saved[self::RENEWAL]);
        } else {
            \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        }

        \supcheckout_test_settle();
        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'pay-1'), array(self::state(), \supcheckout_test_claim()['payment_id']));
        $notes = \supcheckout_test_notes(self::PARENT);
        self::assertCount(1, $notes);
        self::assertStringContainsString('pay-1', $notes[0]);
        self::assertStringContainsString('track-1', $notes[0]);
        self::assertStringContainsString('could not record it completely on renewal order #501', $notes[0]);
        self::assertSame(array(), \WC_Order::$transitions);
    }

    public static function other_payments_without_an_order(): array {
        $cases = array();
        foreach (self::other_payments() as $name => list($change)) {
            foreach (array('deleted' => null, 'refunded by hand' => 'refunded') as $lost => $status) {
                $cases[$name . ', ' . $lost] = array($change, $status);
            }
        }
        return $cases;
    }

    /** Without the order only the claim says which payment it was. */
    #[DataProvider('other_payments_without_an_order')]
    public function test_another_payment_is_not_recorded_without_the_order_either(array $change, ?string $status): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true, $change);
        if ($status === null) {
            unset(\WC_Order::$saved[self::RENEWAL]);
        } else {
            \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        }

        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array('held', 'other_payment', null), array($claim['state'], $claim['hold_reason'], $claim['payment_id']));
        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertStringContainsString('does not match this renewal', \supcheckout_test_notes(self::PARENT)[0]);
    }

    /** Another plugin wrote the payment ID to the order; WooCommerce never took it as paid. */
    public function test_an_order_with_the_payment_id_but_no_paid_date_is_still_paid(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['transaction'] = 'pay-1';
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
        self::assertNotNull(\WC_Order::$saved[self::RENEWAL]['paid']);
    }

    /** Another plugin puts the old date back: the period would be charged a second time. */
    public function test_a_billing_date_that_was_not_saved_keeps_the_cycle_open(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        \WC_Order::$before_save = static function ($order) {
            if ($order->get_id() === self::PARENT) {
                $order->delete_meta_data('_upay_last_billed_at');
            }
        };

        \supcheckout_test_settle();
        self::assertSame(array('dispatching', 'processing'), array(self::state(), self::order_status()));

        \WC_Order::$before_save = null;
        \supcheckout_test_settle();
        self::assertSame('resolved', self::state());
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    /** An order that the merchant refunded after the webhook had paid it did take the payment. */
    public function test_a_refund_after_the_webhook_does_not_undo_the_payment(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        self::webhook();
        \WC_Order::$saved[self::RENEWAL]['status'] = 'refunded';

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'refunded'), array(self::state(), self::order_status()));
        self::assertSame(array(), \supcheckout_test_notes(self::PARENT));
    }

    public function test_a_final_decline_with_the_order_deleted_ends_the_cycle(): void {
        self::charge();
        \supcheckout_test_status('FAILED', true);
        unset(\WC_Order::$saved[self::RENEWAL]);

        \supcheckout_test_settle();

        self::assertSame(array('resolved', null), array(self::state(), \supcheckout_test_claim()['payment_id']));
    }

    /** The merchant collected the renewal another way and set the order to Processing. */
    public function test_an_order_marked_paid_by_hand_is_left_as_it_is(): void {
        foreach (array('FAILED' => null, 'CAPTURED' => 'pay-1') as $result => $payment_id) {
            \supcheckout_test_reset_settlement(self::PARENT);
            self::charge();
            \WC_Order::$saved[self::RENEWAL]['status'] = 'processing';
            \WC_Order::$saved[self::RENEWAL]['paid'] = new \DateTime('now');
            \supcheckout_test_status($result, true);

            \supcheckout_test_settle();

            self::assertSame(array('resolved', $payment_id), array(self::state(), \supcheckout_test_claim()['payment_id']));
            self::assertSame(array('processing', ''), array(self::order_status(), \WC_Order::$saved[self::RENEWAL]['transaction']));
            // A second payment is told; a decline changes nothing for a renewal that is paid.
            self::assertCount($payment_id === null ? 0 : 1, \supcheckout_test_notes(self::PARENT));
        }
    }

    /** WooCommerce cannot save the payment, every time: the merchant learns that it was paid. */
    public function test_a_payment_that_cannot_be_saved_is_held_as_paid(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        \WC_Order::$refuse_payment = true;
        for ($check = 1; $check <= 5; $check++) {
            \supcheckout_test_settle();
        }

        self::assertSame(array('held', 'not_saved'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('was paid', \supcheckout_test_notes(self::PARENT)[0]);
    }

    public function test_a_busy_order_waits_for_the_next_check(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        $lock = OrderLock::acquire(self::RENEWAL);
        \supcheckout_test_settle();
        self::assertSame(array('dispatching', 'on-hold'), array(self::state(), self::order_status()));
        OrderLock::release(self::RENEWAL, $lock);

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));
    }

    public function test_a_job_that_runs_early_waits_and_asks_nothing(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);

        RenewalSettlement::run(\supcheckout_test_claim()['cycle_key']);

        self::assertSame(array(), \supcheckout_test_status_requests());
        self::assertSame('0', \supcheckout_test_claim()['verify_runs']);
        self::assertSame('dispatching', self::state());
    }

    public function test_two_jobs_at_the_same_time_ask_once(): void {
        self::charge();
        \supcheckout_test_status('FAILED', false);
        $GLOBALS['wpdb']->before_write = static function ($sql) {
            if (strpos($sql, 'verify_runs = %d,') !== false) {
                $GLOBALS['wpdb']->before_write = null;
                RenewalSettlement::run(\supcheckout_test_claim()['cycle_key']);
            }
        };

        \supcheckout_test_settle();

        self::assertCount(1, \supcheckout_test_status_requests());
        self::assertSame('1', \supcheckout_test_claim()['verify_runs']);
    }

    public function test_a_running_takeover_postpones_the_check_without_using_it_up(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        $lease = Quiesce::acquire();
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        \supcheckout_test_settle();

        self::assertSame(array(), \supcheckout_test_status_requests());
        self::assertSame(array('dispatching', '0'), array(self::state(), \supcheckout_test_claim()['verify_runs']));
        self::assertEqualsWithDelta(array(300), \supcheckout_test_settlement_jobs(), 3);
        Quiesce::release($lease);
        \supcheckout_test_settle();
        self::assertSame('resolved', self::state());
    }

    /** The takeover copied the claim and switched between the charge and the check. */
    public function test_a_claim_that_changed_tables_is_settled_where_it_is_now(): void {
        self::charge();
        $old = CycleClaim::table_name();
        \supcheckout_test_status('CAPTURED', true);
        $key = \supcheckout_test_claim()['cycle_key'];
        \supcheckout_test_takeover_state(TakeoverState::CUT_OVER);
        $new = CycleClaim::table_name();
        self::assertNotSame($old, $new);
        $GLOBALS['wpdb']->tables[$new] = $GLOBALS['wpdb']->tables[$old];
        // Another process: nothing remembers the table the claim was taken in.
        $pins = new \ReflectionProperty(CycleClaim::class, 'pinned');
        $pins->setValue(null, array());
        foreach (\WC_Order::$saved as $id => $state) {
            foreach (Keys::order_meta() as $legacy => $name) {
                if (isset($state['meta'][$legacy])) {
                    \WC_Order::$saved[$id]['meta'][$name] = $state['meta'][$legacy];
                }
            }
        }

        \supcheckout_test_settle();

        self::assertSame('resolved', $GLOBALS['wpdb']->rows($new)[$key]['state']);
        self::assertSame('processing', self::order_status());
    }

    /** A worker ended between the charge and its answer. */
    public function test_a_charge_without_a_track_is_held_once_it_is_old(): void {
        self::charge();
        \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 60)));
        \supcheckout_test_settle();
        self::assertSame('dispatching', self::state(), 'the worker may still be waiting for its answer');

        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));
        \supcheckout_test_settle();
        \supcheckout_test_settle();

        self::assertSame(array('held', 'result_unknown'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    /** The answer to the charge was lost, and the notification of UPayments has the track. */
    public function test_a_charge_without_a_track_is_settled_by_the_track_of_its_webhook(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        self::webhook();
        \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));

        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', 'pay-1', 'track-1'), array($claim['state'], $claim['payment_id'], $claim['track_id']));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    /** The answer to the charge was lost: only the notification knows the track. */
    private static function lose_the_answer(): void {
        \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 60)));
    }

    public static function answers_that_are_not_final(): array {
        $cases = array();
        foreach (array('CAPTURED', 'NOT CAPTURED', 'CANCELED') as $result) {
            foreach (self::not_strictly_final() as $name => list($flag, $change)) {
                $cases[$result . ', ' . $name] = array($result, $flag, $change);
            }
        }
        return $cases;
    }

    /** Nothing else knows it: neither the claim nor, later, UPayments' webhook. */
    #[DataProvider('answers_that_are_not_final')]
    public function test_the_track_of_an_answer_that_is_not_final_is_kept_and_asked_about_again(string $result, $flag, array $change): void {
        self::charge();
        self::lose_the_answer();
        \supcheckout_test_status($result, $flag, $change + array('track_id' => 'track-1'));

        self::assertSame('renewal_not_final', self::notify('track-1')['reason']);

        self::assertSame(array('dispatching', 'on-hold', 'track-1'), array(self::state(), self::order_status(), \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID')));
        self::assertSame(array(null, array()), array(\WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'), $GLOBALS['supcheckout_test_cron']), 'only the settlement asks again');

        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', 'pay-1', 'track-1', 'processing'), array($claim['state'], $claim['payment_id'], $claim['track_id'], self::order_status()));
    }

    /** No result yet, and a decline that is final: the settlement needs the track for both. */
    public function test_the_track_of_every_other_bound_answer_is_kept_too(): void {
        foreach (array('PENDING' => array(false, 'dispatching'), 'FAILED' => array(true, 'resolved')) as $result => list($is_final, $state)) {
            \supcheckout_test_reset_settlement(self::PARENT);
            self::charge();
            self::lose_the_answer();
            \supcheckout_test_status($result, $is_final, array('track_id' => 'track-1'));
            self::notify('track-1');

            \supcheckout_test_settle();

            self::assertSame(array($state, 'track-1'), array(self::state(), \supcheckout_test_claim()['track_id']), $result);
        }
    }

    /** A process that ends in between must leave one of the two. */
    #[DataProvider('results_that_wait')]
    public function test_the_track_is_saved_before_the_copy_of_the_notification_is_removed(string $result): void {
        self::charge();
        self::lose_the_answer();
        \supcheckout_test_status($result, false, array('track_id' => 'track-1'));
        \WC_Order::$before_save = static function ($order) {
            if ($order->get_id() === self::RENEWAL && (string) $order->get_meta('_simplixpay_upayments_status_requested_v1') . $order->get_meta('_simplixpay_upayments_unverified_track_v1') !== 'track-1') {
                throw new \Error('the process ends here');
            }
        };

        self::notify('track-1');

        self::assertSame(array('track-1', 'track-1'), array(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'), \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1')));
    }

    public static function results_that_wait(): array {
        return array('captured' => array('CAPTURED'), 'declined' => array('FAILED'));
    }

    #[DataProvider('results_that_wait')]
    public function test_a_track_that_is_already_recorded_is_never_replaced(string $result): void {
        self::charge();
        self::lose_the_answer();
        \WC_Order::$saved[self::RENEWAL]['meta']['UPayments_TrackID'] = array('track-0');
        \supcheckout_test_status($result, false, array('track_id' => 'track-1'));

        self::assertSame('renewal_not_final', self::webhook()['reason']);

        self::assertSame('track-0', \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'));
    }

    /** The answer to the charge named the track, so a notification cannot change it. */
    public function test_the_track_of_the_charge_stays_the_one_that_is_asked_about(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', false, array('track_id' => 'track-2'));
        self::assertSame('renewal_not_final', self::notify('track-2')['reason']);

        \supcheckout_test_settle();

        self::assertStringEndsWith('/track-1', \supcheckout_test_status_requests()[1]);
        self::assertSame('track-1', \supcheckout_test_claim()['track_id']);
    }

    /** An answer about something else is no answer about this charge. */
    #[DataProvider('other_payments')]
    public function test_the_track_of_an_answer_that_does_not_match_is_not_kept(array $change): void {
        self::charge();
        self::lose_the_answer();
        \supcheckout_test_status('CAPTURED', false, $change + array('track_id' => 'track-1'));

        self::notify('track-1');

        self::assertNull(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'));
    }

    public function test_an_ordinary_order_keeps_no_track_before_it_is_paid(): void {
        self::charge();
        \WC_Order::$saved[self::RENEWAL]['via'] = 'checkout';
        \supcheckout_test_status('FAILED', false);

        self::webhook();

        self::assertNull(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'));
    }

    /** Nothing but the unverified copy of a notification has the track, and the charge is old. */
    private static function keep_a_notification(string $track_id = 'track-1'): void {
        self::charge();
        self::lose_the_answer();
        self::assertSame('network_error', self::notify($track_id)['reason']);
        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));
        self::assertSame(array(null, $track_id), array(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'), \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1')));
    }

    public static function answers_about_a_kept_notification(): array {
        return array(
            'captured' => array('CAPTURED', true, 'resolved', 'processing', 'pay-1'),
            'declined' => array('NOT CAPTURED', true, 'resolved', 'failed', null),
            'captured, not final' => array('CAPTURED', false, 'dispatching', 'on-hold', null),
            'pending' => array('PENDING', false, 'dispatching', 'on-hold', null),
        );
    }

    #[DataProvider('answers_about_a_kept_notification')]
    public function test_the_settlement_asks_about_a_notification_that_was_never_checked(string $result, bool $final, string $state, string $status, ?string $payment_id): void {
        self::keep_a_notification();
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));

        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array($state, $status, $payment_id, 'track-1'), array($claim['state'], self::order_status(), $claim['payment_id'], $claim['track_id']));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertCount($status === 'on-hold' ? 0 : 1, \WC_Order::$transitions);
    }

    /** A made-up track must not change why the renewal is on hold. */
    public function test_a_made_up_notification_ends_as_if_there_were_none(): void {
        self::keep_a_notification('track-9');
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-9', 'reference' => 999));

        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array('held', 'result_unknown', null, 'on-hold'), array($claim['state'], $claim['hold_reason'], $claim['track_id'], self::order_status()));
        self::assertSame(array(null, null), array(\WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'), \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1')));
    }

    public function test_a_notification_that_still_cannot_be_checked_is_held_and_kept(): void {
        self::keep_a_notification();

        \supcheckout_test_settle();

        $claim = \supcheckout_test_claim();
        self::assertSame(array('held', 'result_unknown', null), array($claim['state'], $claim['hold_reason'], $claim['track_id']));
        self::assertSame('track-1', \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'));
    }

    /** A second payment of a renewal order is no payment of the cycle: it is noted for a refund. */
    public function test_another_kept_payment_of_a_renewal_order_is_noted_once(): void {
        self::charge();
        self::assertSame('network_error', self::notify('track-2')['reason']);
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'processing'), array(self::state(), self::order_status()));

        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-2', 'payment_id' => 'pay-2'));
        for ($run = 0; $run < 2; $run++) {
            \Simplixi\SUPCheckout\Payment\PaymentLifecycle::reconcile_secondary(self::RENEWAL);
        }

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', 'pay-1', 'processing'), array($claim['state'], $claim['payment_id'], self::order_status()));
        self::assertCount(1, \WC_Order::$transitions);
        self::assertCount(1, preg_grep('/additional payment \(payment ID pay-2\)/', \supcheckout_test_notes(self::RENEWAL)));
    }

    /** Our own limit says nothing about the charge, but the claim must reach an end. */
    public function test_a_kept_notification_that_our_own_limit_refuses_waits_but_not_for_ever(): void {
        self::keep_a_notification();
        \supcheckout_test_use_up_status_requests(self::gateway());
        $jobs = count(\supcheckout_test_settlement_jobs());

        \supcheckout_test_settle();

        self::assertSame('dispatching', self::state());
        self::assertCount($jobs + 1, \supcheckout_test_settlement_jobs());

        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 90100)));
        \supcheckout_test_settle();

        self::assertSame(array('held', 'result_unknown'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
    }

    /** The request timed out and the cycle was held at once; the notification comes later. */
    public function test_a_webhook_after_the_hold_settles_the_cycle(): void {
        $GLOBALS['supcheckout_test_auto_deduct_answer'] = new \SUPCheckout_Test_WP_Error();
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertSame(array('held', null), array(self::state(), \supcheckout_test_claim()['track_id']));
        self::assertSame(array(), \supcheckout_test_settlement_jobs());
        \supcheckout_test_change_claim(array('track_id' => 'track-1'));
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_change_claim(array('track_id' => null));
        self::webhook();
        self::assertSame('processing', self::order_status());

        RenewalSettlement::after_payment(self::RENEWAL);
        self::assertCount(1, \supcheckout_test_settlement_jobs());
        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'pay-1'), array(self::state(), \supcheckout_test_claim()['payment_id']));
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    public function test_the_payment_of_any_other_order_queues_nothing(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        self::webhook();
        $jobs = count($GLOBALS['supcheckout_as_calls']['scheduled']);

        RenewalSettlement::after_payment(self::PARENT);
        RenewalSettlement::after_payment(self::RENEWAL);
        RenewalSettlement::after_payment(null);

        self::assertCount($jobs, $GLOBALS['supcheckout_as_calls']['scheduled'], 'a cycle that is not held has its own job');
    }

    public function test_a_held_cycle_without_a_payment_is_not_asked_about(): void {
        self::charge();
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_change_claim(array('state' => 'held', 'hold_reason' => 'result_unknown'));

        \supcheckout_test_settle();

        self::assertSame(array('held', array()), array(self::state(), \supcheckout_test_status_requests()));
    }

    public function test_lost_jobs_are_queued_again(): void {
        self::charge();
        \supcheckout_test_change_claim(array('next_verify_gmt' => gmdate('Y-m-d H:i:s', time() - 3600)));
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        RenewalSettlement::queue_lost();
        RenewalSettlement::queue_lost();

        self::assertCount(1, \supcheckout_test_settlement_jobs());
    }

    public function test_a_charge_without_a_track_is_found_too_and_one_that_waits_is_left_alone(): void {
        self::charge();
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();
        RenewalSettlement::queue_lost();
        self::assertSame(array(), \supcheckout_test_settlement_jobs(), 'its check is still to come');

        \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'updated_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)));
        RenewalSettlement::queue_lost();

        self::assertCount(1, \supcheckout_test_settlement_jobs());
    }

    public function test_a_check_that_was_started_five_times_ends_held(): void {
        self::charge();
        \supcheckout_test_change_claim(array('verify_runs' => '5'));

        \supcheckout_test_settle();

        self::assertSame('held', self::state());
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    public function test_a_store_without_the_gateway_still_reaches_an_end(): void {
        self::charge();
        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class() {
            public function payment_gateways() { return null; }
        };
        for ($check = 1; $check <= 5; $check++) {
            self::assertSame('dispatching', self::state(), 'check ' . $check);
            \supcheckout_test_settle();
        }

        self::assertSame(array('held', 'result_unknown'), array(self::state(), \supcheckout_test_claim()['hold_reason']));
    }

    /** UPayments documents no refusal that proves the charge was not made. */
    public function test_a_refused_request_stays_held(): void {
        $GLOBALS['supcheckout_test_auto_deduct_answer'] = array('response' => array('code' => 422), 'body' => '{"status":false,"message":"The selected card.token is invalid.","errors":[]}');

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array('held', 'result_unknown', 'on-hold'), array(self::state(), \supcheckout_test_claim()['hold_reason'], self::order_status()));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
    }

    public function test_an_unknown_claim_is_ignored(): void {
        RenewalSettlement::run('nothing');
        RenewalSettlement::run(null);

        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
    }
}
