<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\AttemptPlan;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;

/**
 * What a verified capture leaves for subscriptions: the plan of the attempt that was paid
 * (link review L4) and the renewal-card question (A1-08).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CapturedAttemptPlanTest extends TestCase {
    private const PLAN = array(
        '_upay_subscription_plan' => 'monthly',
        '_upay_subscription_interval' => '3',
        '_upay_subscription_status' => 'active',
        'UPayments_AutoDeduction' => 'no',
    );

    /** @var string Plan the order had when WooCommerce ran its payment hooks. */
    private $plan_at_completion = '';

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        require_once $support . 'action-scheduler-stubs.php';
        \supcheckout_test_reset_lost_callback();
        $GLOBALS['supcheckout_test_as_schedule_throws'] = false;
        $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'has' => array(), 'unscheduled' => array());
        \SUPCheckout_Test_Lost_Callback_Order::$on_complete = function ($order) {
            $this->plan_at_completion = $order->get_meta('_upay_subscription_plan');
        };
    }

    /** The order's current attempt is attempt-2; attempt-1 may still be captured. */
    private function order(array $meta, array $attempts): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-2', array('meta' => $meta + array(
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-1'),
        )));
        $order = \wc_get_order(42);
        foreach ($attempts as $requested => list($plan, $interval, $card)) {
            AttemptPlan::remember($order, $requested, $plan, $interval, $card);
        }
        $order->save();
    }

    private function capture(string $requested, array $transaction = array()): void {
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 201), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => $transaction + array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-1',
            'merchant_requested_order_id' => $requested,
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'reference' => '42',
            'payment_id' => 'payment-1',
            'payment_type' => 'cc',
        )))));
        $outcome = PaymentLifecycle::route_callback(\WC()->gateway, \wc_get_order(42), 'track-1', $requested, 'webhook');
        self::assertSame('captured', $outcome['state']);
    }

    private function meta(): array {
        return \SUPCheckout_Test_Lost_Callback_Order::$saved[42]['meta'];
    }

    private function assert_plan(array $expected): void {
        self::assertEquals($expected, array_intersect_key($this->meta(), self::PLAN));
        self::assertSame($expected['_upay_subscription_plan'] ?? '', $this->plan_at_completion, 'set before WooCommerce runs its payment hooks');
        self::assertArrayNotHasKey(AttemptPlan::META, $this->meta(), 'not needed after the capture');
    }

    public function test_a_captured_one_time_retry_leaves_no_plan(): void {
        $this->order(self::PLAN, array('attempt-1' => array('monthly', '3', ''), 'attempt-2' => array('one_time', '0', '')));

        $this->capture('attempt-2');

        $this->assert_plan(array());
        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
        self::assertArrayNotHasKey(RenewalCardCapture::CAPTURED_META, $this->meta());
    }

    public function test_a_capture_that_needs_no_renewal_card_removes_the_card_digests(): void {
        $baseline = array('_supcheckout_card_baseline_v1' => array('requested' => 'attempt-1', 'digests' => array(str_repeat('d', 64))));
        $this->order(self::PLAN + $baseline, array('attempt-1' => array('monthly', '3', ''), 'attempt-2' => array('one_time', '0', '')));

        $this->capture('attempt-2');

        self::assertArrayNotHasKey('_supcheckout_card_baseline_v1', $this->meta());
    }

    public function test_a_late_capture_of_the_earlier_plan_attempt_gets_its_plan_back(): void {
        $this->order(array(), array('attempt-1' => array('monthly', '3', ''), 'attempt-2' => array('one_time', '0', '')));

        $this->capture('attempt-1');

        $this->assert_plan(self::PLAN);
    }

    /** A stop left the plan without its status. */
    public function test_a_plan_without_its_status_is_completed(): void {
        $this->order(array_diff_key(self::PLAN, array('_upay_subscription_status' => 1)), array('attempt-1' => array('monthly', '3', ''), 'attempt-2' => array('one_time', '0', '')));

        $this->capture('attempt-1');

        $this->assert_plan(self::PLAN);
    }

    public function test_a_late_capture_of_an_earlier_one_time_attempt_leaves_no_plan(): void {
        $this->order(self::PLAN, array('attempt-1' => array('one_time', '0', ''), 'attempt-2' => array('monthly', '3', '')));

        $this->capture('attempt-1');

        $this->assert_plan(array());
    }

    public function test_an_attempt_recorded_before_this_version_changes_nothing(): void {
        $this->order(self::PLAN, array());

        $this->capture('attempt-1');

        $this->assert_plan(self::PLAN);
    }

    /** @return array<string, array{0: string, 1: string|null}> Card of the captured attempt, card left on the order. */
    public static function chosen_cards(): array {
        return array(
            'the same card' => array('card-token-two', 'card-token-two'),
            'another card' => array('card-token-one', null),
            'a new card' => array('', null),
        );
    }

    #[DataProvider('chosen_cards')]
    public function test_a_card_chosen_for_another_attempt_never_becomes_the_renewal_card(string $captured_card, ?string $left): void {
        $this->order(self::PLAN + array('_upay_credit_card_token' => 'card-token-two'), array(
            'attempt-1' => array('monthly', '3', $captured_card),
            'attempt-2' => array('one_time', '0', 'card-token-two'),
        ));
        self::assertStringNotContainsString('card-token', json_encode($this->meta()[AttemptPlan::META]));

        $this->capture('attempt-1');

        $this->assert_plan(self::PLAN);
        self::assertSame($left, $this->meta()['_upay_credit_card_token'] ?? null);
        self::assertCount($left === null ? 1 : 0, $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    public function test_a_captured_subscription_without_a_card_queues_the_card_check_after_it_is_saved(): void {
        $this->order(self::PLAN, array('attempt-2' => array('monthly', '3', '')));

        $this->capture('attempt-2', array('is_save_card' => false));

        self::assertSame('1', (string) $this->meta()['_upay_verified_capture']);
        $stamp = $this->meta()[RenewalCardCapture::CAPTURED_META];
        self::assertSame('attempt-2', $stamp['requested']);
        self::assertFalse($stamp['saved']);
        self::assertCount(1, $GLOBALS['supcheckout_as_calls']['scheduled']);
        self::assertSame(array('order_id' => 42, 'run' => 1, 'wait' => 0), $GLOBALS['supcheckout_as_calls']['scheduled'][0]['args']);
        self::assertSame(RenewalCardCapture::JOB, $GLOBALS['supcheckout_as_calls']['scheduled'][0]['hook']);
    }

    public function test_an_order_that_was_already_paid_gets_the_card_check_too(): void {
        // woocommerce_payment_complete never fires here.
        $this->order(self::PLAN, array('attempt-2' => array('monthly', '3', '')));
        \SUPCheckout_Test_Lost_Callback_Order::$saved[42]['status'] = 'processing';

        $this->capture('attempt-2');

        self::assertCount(1, $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    public function test_a_queue_failure_never_changes_the_payment_result(): void {
        $GLOBALS['supcheckout_test_as_schedule_throws'] = true;
        $this->order(self::PLAN, array('attempt-2' => array('monthly', '3', '')));

        $this->capture('attempt-2');

        self::assertSame('processing', \SUPCheckout_Test_Lost_Callback_Order::$saved[42]['status']);
    }
}
