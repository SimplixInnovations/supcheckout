<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\AttemptPlan;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\CheckoutOrchestrator;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\StatusVerifier;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * The server stops while a customer starts another payment on the same order. WooCommerce
 * writes an order row by row, so the order can be left with some rows only. The payment page
 * of an earlier attempt can still be paid, so wherever that happens the order must know that
 * attempt and its plan. The new payment page is only shown after the last write.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InterruptedCheckoutTest extends TestCase {
    private const ID = 42;
    private const PRIOR = '_simplixpay_upayments_prior_requested_v1';
    private const PLAN_ROWS = array('_upay_subscription_plan', '_upay_subscription_interval', '_upay_subscription_status', 'UPayments_AutoDeduction');

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        require_once $support . 'action-scheduler-stubs.php';
        $GLOBALS['supcheckout_test_as_schedule_throws'] = false;
        $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'has' => array(), 'unscheduled' => array());
    }

    /** An unpaid order without any attempt. $names: which names the order's fields have. */
    private function new_order(string $names, bool $hpos, bool $reverse_rows): void {
        \supcheckout_test_reset_lost_callback();
        \supcheckout_test_load_own_gateway();
        TakeoverState::flush_cache();
        if ($names !== 'old') {
            $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => $names, 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
        }
        \SUPCheckout_Test_Lost_Callback_Order::$hpos = $hpos;
        \SUPCheckout_Test_Lost_Callback_Order::$reverse_rows = $reverse_rows;
        \SUPCheckout_Test_Lost_Callback_Order::create(self::ID, '', array('payment_method' => Keys::gateway_id()));
        unset(\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['UPayments_order_id']);
    }

    /** The checkout stores a chosen plan before the payment starts; then UPayments accepts the Charge. */
    private function start_payment(string $attempt, ?string $plan, ?string $link = 'https://sandbox.upayments.com/pay'): array {
        if ($plan !== null && $plan !== 'one_time') {
            $order = \wc_get_order(self::ID);
            Keys::update_order_meta($order, '_upay_subscription_plan', $plan);
            Keys::update_order_meta($order, '_upay_subscription_interval', '1');
            $left = \SUPCheckout_Test_Lost_Callback_Order::$writes_left;
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
            $order->save();
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $left;
        }
        $gateway = new class {
            public $autoDeduction = 'no';
            public function log($message, $level = 'info') {}
        };
        $gateway->autoDeduction = $plan === null ? 'no' : 'yes';
        $none = static function () { return null; };
        $record = new \ReflectionMethod(CheckoutOrchestrator::class, 'record_new_attempt');
        return $record->invoke(
            new CheckoutOrchestrator($gateway, $none, $none, $none),
            self::ID, $attempt, $plan, $plan === null || $plan === 'one_time' ? '' : '1', null, $link, '10.000', 'KWD',
            array('session' => 'session-' . $attempt, 'track' => null)
        );
    }

    /** The lock of a stopped process ends after 45 seconds. */
    private function a_minute_later(): void {
        \SUPCheckout_Test_Lost_Callback_Order::$writes_left = null;
        foreach (array_keys($GLOBALS['supcheckout_test_options']) as $name) {
            if (strpos($name, 'order_lock_v1_') !== false) {
                unset($GLOBALS['supcheckout_test_options'][$name]);
            }
        }
    }

    /**
     * An order with earlier attempts, and another payment that stops after $write single writes.
     *
     * @param array<string,string|null> $earlier Earlier attempts and their plans.
     * @return bool Whether it was stopped before its last write.
     */
    private function stop_a_checkout(string $names, bool $hpos, bool $reverse_rows, array $earlier, ?string $plan, int $write): bool {
        $this->new_order($names, $hpos, $reverse_rows);
        foreach ($earlier as $attempt => $attempt_plan) {
            $this->start_payment($attempt, $attempt_plan);
        }
        \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
        $this->start_payment('stopped', $plan);
        $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
        $this->a_minute_later();
        return $was_stopped;
    }

    /** The customer pays on the page of an attempt. @return string The order's state and its plan. */
    private function pay(string $attempt): string {
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 201), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-' . $attempt,
            'merchant_requested_order_id' => $attempt,
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'reference' => (string) self::ID,
            'payment_id' => 'payment-' . $attempt,
            'payment_type' => 'cc',
        )))));
        PaymentLifecycle::route_callback(\WC()->gateway, \wc_get_order(self::ID), 'track-' . $attempt, $attempt, 'webhook');
        $order = \wc_get_order(self::ID);
        return implode(' ', array_merge(array($order->get_status(), $order->get_transaction_id()), $this->plan_rows()));
    }

    private function plan_rows(): array {
        $order = \wc_get_order(self::ID);
        return array_map(static function ($key) use ($order) { return (string) Keys::read_order_meta($order, $key); }, self::PLAN_ROWS);
    }

    private static function expected(string $attempt, ?string $plan): string {
        return 'processing payment-' . $attempt . ' ' . ($plan === null || $plan === 'one_time' ? '   ' : $plan . ' 1 active no');
    }

    private const STORAGES = array(
        'posts' => array(false, false),
        'HPOS' => array(true, false),
        'HPOS, rows in another order' => array(true, true),
    );

    /** @return array<string,array{0:string,1:array<string,string|null>,2:string|null}> Names, earlier attempts with their plans, plan chosen now. */
    public static function checkouts(): array {
        $cases = array();
        foreach (array('old', 'cut_over', 'finalized') as $names) {
            foreach (array(
                'no plans' => array(array('first' => null, 'second' => null), null),
                'a plan, then one-time' => array(array('first' => 'monthly'), 'one_time'),
                'one-time, then a plan' => array(array('first' => 'one_time'), 'monthly'),
                'another plan' => array(array('first' => 'one_time', 'second' => 'monthly'), 'yearly'),
            ) as $name => list($earlier, $plan)) {
                $cases["$name, $names names"] = array($names, $earlier, $plan);
            }
        }
        return $cases;
    }

    #[DataProvider('checkouts')]
    public function test_an_earlier_payment_page_can_be_paid_wherever_the_server_stops(string $names, array $earlier, ?string $plan): void {
        $wrong = array();
        foreach (self::STORAGES as $storage => list($hpos, $reverse_rows)) {
            foreach ($earlier as $paid => $paid_plan) {
                $write = 0;
                do {
                    foreach (array('paid at once', 'after another try') as $when) {
                        $was_stopped = $this->stop_a_checkout($names, $hpos, $reverse_rows, $earlier, $plan, $write);
                        if ($when === 'after another try') {
                            $this->start_payment('next', $plan);
                        }
                        $result = $this->pay($paid);
                        if ($result !== self::expected($paid, $paid_plan)) {
                            $wrong["$storage, $when, $paid attempt"][$write] = $result;
                        }
                    }
                    $write++;
                } while ($was_stopped);
                self::assertGreaterThan(5, $write, 'the server was stopped at several writes');
            }
        }

        self::assertSame(array(), $wrong, 'stopped after write => order');
    }

    #[DataProvider('checkouts')]
    public function test_the_next_payment_page_can_be_paid_wherever_the_server_stopped(string $names, array $earlier, ?string $plan): void {
        foreach (self::STORAGES as $storage => list($hpos, $reverse_rows)) {
            foreach (array($earlier, array()) as $attempts) {
                $write = 0;
                do {
                    $was_stopped = $this->stop_a_checkout($names, $hpos, $reverse_rows, $attempts, $plan, $write);
                    self::assertSame('success', $this->start_payment('next', $plan)['result']);
                    self::assertSame(self::expected('next', $plan), $this->pay('next'), $storage . ', stopped after write ' . $write);
                    $write++;
                } while ($was_stopped);
            }
        }
    }

    /** What one checkout leaves on the order, and how often it is saved, without any stop. */
    #[DataProvider('checkouts')]
    public function test_a_checkout_that_nothing_interrupts_leaves_one_row_of_each_field(string $names, array $earlier, ?string $plan): void {
        $this->new_order($names, false, false);
        foreach ($earlier as $attempt => $attempt_plan) {
            $this->start_payment($attempt, $attempt_plan);
        }
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['_supcheckout_sweep_parked_v1'] = 'track-old';
        $saves = \SUPCheckout_Test_Lost_Callback_Order::$saves;

        self::assertSame(array('result' => 'success', 'redirect' => 'https://sandbox.upayments.com/pay'), $this->start_payment('current', $plan));

        $saves_of_the_plan = $plan === null || $plan === 'one_time' ? 0 : 1;
        self::assertSame(2, \SUPCheckout_Test_Lost_Callback_Order::$saves - $saves - $saves_of_the_plan, 'one save for the earlier attempts, one for the new one');
        $order = \wc_get_order(self::ID);
        $meta = \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
        self::assertSame('current', Keys::read_order_meta($order, 'UPayments_order_id'));
        self::assertSame(array_keys($earlier), Keys::read_order_meta($order, self::PRIOR));
        foreach (array_merge(array('UPayments_order_id', self::PRIOR), $plan === null || $plan === 'one_time' ? array() : self::PLAN_ROWS) as $key) {
            list($new_name, $old_name) = Keys::meta_names($key);
            self::assertSame($names !== 'finalized', isset($meta[$old_name]), $old_name);
            self::assertSame($names !== 'old', isset($meta[$new_name]), $new_name);
        }
        self::assertSame($plan === null || $plan === 'one_time' ? array('', '', '', '') : array($plan, '1', 'active', 'no'), $this->plan_rows());
        self::assertSame('current', $meta[StatusVerifier::CHARGE_AMOUNT_META]['requested_order_id']);
        self::assertSame(array_merge(array_keys($earlier), array('current')), array_column(ChargeLookup::entries($order), 'requested'));
        self::assertArrayNotHasKey('_supcheckout_sweep_parked_v1', $meta);
        if ($plan === null) {
            self::assertArrayNotHasKey(AttemptPlan::META, $meta);
            return;
        }
        foreach ($earlier + array('current' => $plan) as $attempt => $attempt_plan) {
            self::assertSame($attempt_plan, AttemptPlan::of($order, $attempt)['plan'], $attempt);
        }
    }

    /** @return array<string,array{0:array<string,string>,1:string}> Earlier attempts with their plans, plan chosen now. */
    public static function plans_of_a_cancelled_order(): array {
        return array(
            'a plan' => array(array(), 'monthly'),
            'a plan, then one-time' => array(array('first' => 'monthly'), 'one_time'),
            'one-time, then a plan' => array(array('first' => 'one_time'), 'monthly'),
        );
    }

    /** The order was cancelled while UPayments accepted the Charge: an error at the checkout, and the plan of a late payment is known. */
    #[DataProvider('plans_of_a_cancelled_order')]
    public function test_a_payment_request_for_an_order_cancelled_meanwhile(array $earlier, string $plan): void {
        $this->new_order('old', false, false);
        foreach ($earlier as $attempt => $attempt_plan) {
            $this->start_payment($attempt, $attempt_plan);
        }
        $GLOBALS['supcheckout_test_subscription_presentation']['notices'] = array();
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['status'] = 'cancelled';

        self::assertSame('failure', $this->start_payment('late', $plan)['result']);
        self::assertSame(array(array('Your order was cancelled.', 'error')), $GLOBALS['supcheckout_test_subscription_presentation']['notices']);
        self::assertSame('cancelled', \wc_get_order(self::ID)->get_status());
        self::assertSame(self::expected('late', $plan), $this->pay('late'));
    }

    /** A paid or refunded order: no error, because the customer has nothing to pay any more. */
    public function test_a_payment_request_for_an_order_paid_or_refunded_meanwhile(): void {
        foreach (array('processing', 'refunded') as $status) {
            $this->new_order('old', false, false);
            $this->start_payment('first', 'monthly');
            $GLOBALS['supcheckout_test_subscription_presentation']['notices'] = array();
            \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['status'] = $status;

            self::assertSame('success', $this->start_payment('late', 'one_time')['result'], $status);
            self::assertSame(array(), $GLOBALS['supcheckout_test_subscription_presentation']['notices'], $status);
            self::assertSame($status, \wc_get_order(self::ID)->get_status());
        }

        // The payment that is recorded has its plan already; a second one is only noted.
        $this->new_order('old', false, false);
        $this->start_payment('first', 'monthly');
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['status'] = 'processing';
        $this->start_payment('late', 'one_time');
        self::assertNull(AttemptPlan::of(\wc_get_order(self::ID), 'late'));
    }

    /** A store without subscriptions never needs the plan of an attempt. */
    public function test_an_order_without_a_plan_that_is_cancelled_meanwhile_stores_none(): void {
        $this->new_order('old', false, false);
        \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['status'] = 'cancelled';

        self::assertSame('failure', $this->start_payment('late', null)['result']);
        self::assertSame('', \wc_get_order(self::ID)->get_meta(AttemptPlan::META));
    }

    /** Before an order had its first attempt there is nothing to protect, so nothing is saved more. */
    public function test_the_first_attempt_of_an_order_is_one_save(): void {
        $this->new_order('old', false, false);
        $this->start_payment('first', null);

        self::assertSame(1, \SUPCheckout_Test_Lost_Callback_Order::$saves);
        self::assertSame('first', \wc_get_order(self::ID)->get_meta('UPayments_order_id'));
        self::assertSame('', \wc_get_order(self::ID)->get_meta(self::PRIOR));
    }

    /** Also when a stopped checkout has already put the current attempt into the list. */
    public function test_the_list_of_earlier_attempts_is_short_and_names_each_once(): void {
        $this->new_order('old', false, false);
        foreach (range(1, 8) as $number) {
            $this->start_payment('attempt-' . $number, null);
        }
        self::assertSame(array('attempt-3', 'attempt-4', 'attempt-5', 'attempt-6', 'attempt-7'), \wc_get_order(self::ID)->get_meta(self::PRIOR));

        \SUPCheckout_Test_Lost_Callback_Order::$writes_left = 1;
        $this->start_payment('stopped', null);
        $this->a_minute_later();
        self::assertContains('attempt-8', \wc_get_order(self::ID)->get_meta(self::PRIOR));
        $this->start_payment('attempt-9', null);
        self::assertSame(array('attempt-4', 'attempt-5', 'attempt-6', 'attempt-7', 'attempt-8'), \wc_get_order(self::ID)->get_meta(self::PRIOR));
    }

    /** After Finalize a value can still be under its old name only. It leaves once the new name has it. */
    public function test_an_order_id_that_only_has_its_old_name_is_never_missing(): void {
        $write = 0;
        do {
            $this->new_order('finalized', false, false);
            \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']['UPayments_order_id'] = 'first';
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $this->start_payment('stopped', null);
            $was_stopped = \SUPCheckout_Test_Lost_Callback_Order::$writes_left === 0;
            $this->a_minute_later();
            if (!$was_stopped) {
                self::assertArrayNotHasKey('UPayments_order_id', \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta']);
            }
            self::assertSame(self::expected('first', null), $this->pay('first'), 'stopped after write ' . $write);
            $write++;
        } while ($was_stopped);
    }

    /** An order that the code before this version left without its order ID. */
    public function test_the_plans_of_earlier_attempts_are_kept_on_an_order_without_an_order_id(): void {
        foreach (array(0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 99) as $write) {
            $this->new_order('old', true, true);
            $this->start_payment('first', 'monthly');
            $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
            unset($meta['UPayments_order_id'], $meta[AttemptPlan::META]);
            $meta[self::PRIOR] = array('first');
            unset($meta);
            \SUPCheckout_Test_Lost_Callback_Order::$writes_left = $write;
            $this->start_payment('stopped', 'one_time');
            $this->a_minute_later();
            $this->start_payment('next', 'one_time');
            self::assertSame(self::expected('first', 'monthly'), $this->pay('first'), 'stopped after write ' . $write);
        }
    }
}
