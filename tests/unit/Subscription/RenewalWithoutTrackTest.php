<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Subscription\RenewalReview;

/**
 * A renewal whose answer to the charge was lost, and whose notification nobody could check:
 * only the unverified copy of that notification has the track. What the merchant's check,
 * closing by hand and the automatic job make of it when the track cannot be kept.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalWithoutTrackTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
    }

    protected function tearDown(): void {
        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), 'one charge, ever');
    }

    /** @param string $state 'held', or 'dispatching' for a charge that is old enough to be held now. */
    private static function charged(string $state): void {
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700))
            + ($state === 'held' ? array('state' => 'held', 'hold_reason' => 'result_unknown', 'noted_gmt' => '2026-02-02 00:00:00') : array()));
        $outcome = PaymentLifecycle::route_callback(\WC()->payment_gateways()->payment_gateways()['upayments'], wc_get_order(self::RENEWAL), 'track-1', \supcheckout_test_claim()['provider_order_id'], 'webhook');
        self::assertSame('network_error', $outcome['reason']);
        self::assertSame('track-1', self::copy());
    }

    private static function copy() { return \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'); }
    private static function track() { return \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID'); }
    private static function check(): string { return RenewalReview::check(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }
    private static function close(): string { return RenewalReview::close(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }

    /** @return array{0: string, 1: string|null, 2: string} State and hold reason of the claim, and the status of the order. */
    private static function now(): array {
        $claim = \supcheckout_test_claim();
        return array($claim['state'], $claim['hold_reason'], \WC_Order::$saved[self::RENEWAL]['status']);
    }

    /** Another process takes the order while UPayments is asked. */
    private static function answer_while_another_process_has_the_order(string $result, bool $final): void {
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));
        $answer = $GLOBALS['supcheckout_test_status_answer'];
        $GLOBALS['supcheckout_test_status_answer'] = static function () use ($answer) {
            OrderLock::acquire(self::RENEWAL);
            return $answer;
        };
    }

    /** That process has ended, and UPayments says the same. */
    private static function free_the_order(string $result, bool $final): void {
        $GLOBALS['supcheckout_test_options'] = array_filter($GLOBALS['supcheckout_test_options'], static function ($name) {
            return strpos((string) $name, 'lock') === false;
        }, ARRAY_FILTER_USE_KEY);
        $lock = OrderLock::acquire(self::RENEWAL);
        self::assertNotNull($lock, 'the order is free again');
        OrderLock::release(self::RENEWAL, $lock);
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function captures(): array {
        $cases = array();
        foreach (array('held', 'dispatching') as $state) {
            $cases[$state . ', final'] = array($state, true);
            $cases[$state . ', not final'] = array($state, false);
        }
        return $cases;
    }

    /** RR-6: nobody knows yet whether the capture is final, so nothing is saved and nothing is locked. */
    #[DataProvider('captures')]
    public function test_a_check_while_another_process_has_the_order_changes_nothing(string $state, bool $final): void {
        self::charged($state);
        $before = \supcheckout_test_claim();
        self::answer_while_another_process_has_the_order('CAPTURED', $final);

        self::assertSame(RenewalReview::GONE, self::check());

        self::assertSame($before, \supcheckout_test_claim());
        self::assertSame(array('on-hold', array()), array(self::now()[2], \supcheckout_test_notes(self::PARENT)));

        self::free_the_order('CAPTURED', $final);
        self::assertSame($final ? RenewalReview::PAID : RenewalReview::NOT_FINAL, self::check());
        if ($final) {
            self::assertSame('resolved', self::now()[0]);
            return;
        }
        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)));
        self::assertSame(RenewalReview::NOT_FINAL, self::check());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close(), 'the merchant has a way out');
    }

    /** RR-6: closing stops once, and works again a moment later. */
    public function test_closing_while_another_process_has_the_order_stops_only_this_time(): void {
        self::charged('held');
        self::answer_while_another_process_has_the_order('CAPTURED', false);

        self::assertSame(RenewalReview::GONE, self::close());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());

        self::free_the_order('CAPTURED', false);
        self::assertSame(RenewalReview::CLOSED_UNCONFIRMED, self::close());
    }

    /** The answer was not recorded, so closing stops also when the other process has ended by then. */
    public function test_closing_stops_when_the_other_process_ends_right_after_the_check(): void {
        self::charged('held');
        self::answer_while_another_process_has_the_order('CAPTURED', true);
        $GLOBALS['supcheckout_test_get_option_filter'] = static function ($name, $value) {
            if (strpos((string) $name, 'lock') !== false && $value !== false && $value !== null) {
                unset($GLOBALS['supcheckout_test_options'][$name]);
                $GLOBALS['supcheckout_test_get_option_filter'] = null;
            }
            return $value;
        };

        self::assertSame(RenewalReview::GONE, self::close());
        self::assertNull($GLOBALS['supcheckout_test_get_option_filter'], 'the order is free again');
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());

        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::assertSame(RenewalReview::PAID, self::close());
    }

    /** The automatic job holds it as unknown, as it always did. */
    public function test_the_job_never_holds_an_unproven_payment_as_paid(): void {
        self::charged('dispatching');
        self::answer_while_another_process_has_the_order('CAPTURED', false);

        \supcheckout_test_settle();

        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertStringNotContainsString('was paid', implode(' ', \supcheckout_test_notes(self::PARENT)));
    }

    /** Nor when the payment is final and the order cannot be saved: the merchant is told, and can check again. */
    public function test_the_job_holds_a_final_payment_without_a_track_as_unknown(): void {
        self::charged('dispatching');
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        \WC_Order::$refuse_save = self::RENEWAL;

        \supcheckout_test_settle();

        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertSame(RenewalReview::NOT_SAVED, self::close());
        self::save_the_order_again();
        self::assertSame(RenewalReview::PAID, self::close());
    }

    /** @param bool $throws An Error, which WooCommerce does not catch, instead of an Exception, which it does. */
    private static function refuse_to_save_the_order(bool $throws): void {
        if (!$throws) {
            \WC_Order::$refuse_save = self::RENEWAL;
            return;
        }
        \WC_Order::$before_save = static function ($order) {
            if ($order->get_id() === self::RENEWAL) {
                throw new \Error('another plugin');
            }
        };
    }

    private static function save_the_order_again(): void {
        \WC_Order::$refuse_save = 0;
        \WC_Order::$before_save = null;
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function refusals(): array {
        $cases = array();
        foreach (array('held', 'dispatching') as $state) {
            $cases[$state . ', not saved'] = array($state, false);
            $cases[$state . ', a fatal error'] = array($state, true);
        }
        return $cases;
    }

    /** RR-7: UPayments confirmed a final payment, and nothing about it can be saved on the order. */
    #[DataProvider('refusals')]
    public function test_a_final_payment_whose_track_cannot_be_kept_is_never_closed(string $state, bool $throws): void {
        self::charged($state);
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::refuse_to_save_the_order($throws);

        self::assertSame(RenewalReview::NOT_SAVED, self::check());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertNull(self::track());
        self::assertSame(RenewalReview::NOT_SAVED, self::close());
        self::assertSame(RenewalReview::NOT_SAVED, self::close());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertSame(array(), \WC_Order::$transitions, 'no payment is announced that is not saved');

        self::save_the_order_again();
        self::assertSame(RenewalReview::PAID, self::close());
        self::assertSame(array('resolved', 'pay-1', 'processing'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::now()[2]));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    /** With a proven track the reason is still that the renewal was paid. */
    public function test_a_final_payment_with_its_track_is_held_as_not_saved(): void {
        self::charged('dispatching');
        \supcheckout_test_change_claim(array('track_id' => 'track-1', 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)));
        \supcheckout_test_status('CAPTURED', true);
        \WC_Order::$refuse_payment = true;

        self::assertSame(RenewalReview::NOT_SAVED, self::check());
        self::assertSame(array('held', 'not_saved'), array_slice(self::now(), 0, 2));
    }

    /** An answer that is not final is no confirmed payment, whether or not the order can be saved. */
    #[DataProvider('refusals')]
    public function test_a_payment_that_is_not_final_can_be_closed_although_its_track_cannot_be_kept(string $state, bool $throws): void {
        self::charged($state);
        \supcheckout_test_status('CAPTURED', false, array('track_id' => 'track-1'));
        self::refuse_to_save_the_order($throws);

        self::assertSame(RenewalReview::NOT_FINAL, self::check());
        self::assertSame(array('held', 'result_unknown', 'on-hold'), self::now());
        self::assertSame(RenewalReview::PARTLY_CLOSED_UNCONFIRMED, self::close());
    }

    /** @return array<string, array{0: string, 1: bool, 2: string}> Result, final, and the order's status. */
    public static function no_final_payments(): array {
        return array('a final decline' => array('NOT CAPTURED', true, 'on-hold'), 'a capture that is not final, on an order set to Processing by hand' => array('CAPTURED', false, 'processing'));
    }

    /** Only a final capture that cannot be saved is told as a payment. */
    #[DataProvider('no_final_payments')]
    public function test_nothing_else_is_told_as_a_payment_that_could_not_be_saved(string $result, bool $final, string $status): void {
        self::charged('held');
        \WC_Order::$saved[self::RENEWAL]['status'] = $status;
        \supcheckout_test_status($result, $final, array('track_id' => 'track-1'));
        self::refuse_to_save_the_order(false);

        self::assertSame(RenewalReview::NOT_FINAL, self::check());
        self::assertSame(array('held', 'result_unknown', $status), self::now());
    }

    /** A notification of an ordinary order goes on as before when nothing can be saved on it. */
    public function test_an_ordinary_order_that_cannot_be_saved_is_handled_as_before(): void {
        self::charged('held');
        \WC_Order::$saved[self::RENEWAL]['via'] = 'checkout';
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::refuse_to_save_the_order(false);

        self::assertSame(array('state' => 'captured', 'reason' => 'captured'), PaymentLifecycle::reconcile_order(self::RENEWAL));
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: string}> What is wrong, the result, and the hold reason. */
    public static function answers_that_do_not_match(): array {
        return array(
            'the payment of another order' => array('other', array(), RenewalReview::OTHER_PAYMENT, 'other_payment'),
            'another amount' => array('', array('total_price' => '9.000'), RenewalReview::OTHER_PAYMENT, 'other_payment'),
            'another currency' => array('', array('currency_type' => 'USD'), RenewalReview::OTHER_PAYMENT, 'other_payment'),
            'the total is filtered' => array('filtered', array(), RenewalReview::OTHER_PAYMENT, 'other_payment'),
            'the stored total cannot be read' => array('unreadable', array(), RenewalReview::NOT_FINAL, 'result_unknown'),
            'a made-up track' => array('', array('track_id' => 'track-9'), RenewalReview::NOT_ASKED, 'result_unknown'),
            'the order ID of somebody else' => array('', array('merchant_requested_order_id' => 'somebody-else'), RenewalReview::NOT_ASKED, 'result_unknown'),
            'the reference of another order' => array('', array('reference' => '999'), RenewalReview::NOT_ASKED, 'result_unknown'),
        );
    }

    /** RR-8: UPayments did answer, and about this charge. A made-up track stays "could not ask". */
    #[DataProvider('answers_that_do_not_match')]
    public function test_an_answer_that_does_not_match_is_told_as_what_it_is(string $problem, array $change, string $expected, string $reason): void {
        foreach (array('check', 'job') as $by) {
            \supcheckout_test_reset_settlement(self::PARENT);
            self::charged('dispatching');
            \supcheckout_test_status('CAPTURED', true, $change + array('track_id' => 'track-1'));
            if ($problem === 'other') {
                \WC_Order::create(90, array(), array('transaction' => 'pay-1'));
            } elseif ($problem === 'filtered') {
                \WC_Order::$filtered_total = '11.000';
            } elseif ($problem === 'unreadable') {
                $GLOBALS['supcheckout_test_subscription_presentation']['meta'][self::RENEWAL]['_order_total'] = null;
            }

            if ($by === 'check') {
                self::assertSame($expected, self::check());
            } else {
                \supcheckout_test_settle();
            }

            self::assertSame(array('held', $reason, 'on-hold'), self::now(), $by);
            self::assertNull(\supcheckout_test_claim()['track_id'], 'the copy is never the track of the claim');
            self::assertNull(self::track());
        }
    }
}
