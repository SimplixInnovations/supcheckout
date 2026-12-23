<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Subscription\BillingDates;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\Presentation;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * After a renewal is paid, the subscription is billed from the start of the period that was
 * paid, so the next one is due exactly where that period ends. The gate is forced open here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalNextPeriodTest extends TestCase {
    private const PARENT = 70;
    private const BILLED = '_upay_last_billed_at';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
    }

    private static function at(string $gmt): void { $GLOBALS['supcheckout_test_engine_now'] = '@' . strtotime($gmt . ' UTC'); }

    /** @return array<string, mixed> The claim after its charge was sent and settled. */
    private static function renew(string $result = 'CAPTURED'): array {
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        $track = 'track-' . count(\supcheckout_test_auto_deduct_posts());
        \supcheckout_test_change_claim(array('track_id' => $track));
        \supcheckout_test_status($result, true, array('payment_id' => 'pay-' . $track));
        \supcheckout_test_settle();
        return \supcheckout_test_claim();
    }

    private static function next_due(): string {
        return gmdate('Y-m-d H:i:s', BillingDates::next_due(wc_get_order(self::PARENT), 'monthly', 1)->getTimestamp());
    }

    public function test_the_billing_date_becomes_the_start_of_the_paid_period(): void {
        $claim = self::renew();

        self::assertSame('resolved', $claim['state']);
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, self::BILLED));
        self::assertSame($claim['period_end_gmt'], self::next_due());
        self::assertSame('active', \WC_Order::meta(self::PARENT, '_upay_subscription_status'));
    }

    public static function starts(): array {
        return array(
            'UTC, 31 January' => array('UTC', '2026-01-31 09:00:00'),
            'Kuwait, 31 January there and in UTC' => array('Asia/Kuwait', '2026-01-31 09:00:00'),
            'Kuwait, 1 February there and 31 January in UTC' => array('Asia/Kuwait', '2026-01-31 22:00:00'),
            'Kuwait, 1 March there and 28 February in UTC' => array('Asia/Kuwait', '2026-02-28 21:30:00'),
            'Kuwait, 29 February' => array('Asia/Kuwait', '2028-02-29 05:00:00'),
            'Kuwait, 30 April' => array('Asia/Kuwait', '2026-04-30 12:00:00'),
            'an offset without a name' => array('+03:00', '2026-08-31 22:00:00'),
            'Berlin, over both clock changes' => array('Europe/Berlin', '2026-02-28 23:30:00'),
            'Berlin, 31 October' => array('Europe/Berlin', '2026-10-31 10:00:00'),
            'Berlin, the hour that comes twice' => array('Europe/Berlin', '2026-09-25 00:30:00'),
            'Berlin, the hour that is left out' => array('Europe/Berlin', '2027-02-28 01:30:00'),
            'New York, 31 December there and 1 January in UTC' => array('America/New_York', '2026-01-01 03:00:00'),
        );
    }

    /** Thirteen periods: thirteen charges, each due at the end of the one before, at the same local time. */
    #[DataProvider('starts')]
    public function test_every_interval_is_charged_exactly_once(string $timezone, string $paid): void {
        $GLOBALS['supcheckout_test_timezone'] = $timezone;
        $zone = new \DateTimeZone($timezone);
        \WC_Order::$saved[self::PARENT]['paid'] = (new \DateTime('@' . strtotime($paid . ' UTC')))->setTimezone($zone);
        $due = new \DateTime('@' . strtotime($paid . ' UTC'));
        $due->setTimezone($zone)->modify('+1 month');
        for ($period = 1; $period <= 13; $period++) {
            $due_gmt = gmdate('Y-m-d H:i:s', $due->getTimestamp());
            self::at(gmdate('Y-m-d H:i:s', $due->getTimestamp() - 1));
            self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT), 'before ' . $due_gmt);
            self::at($due_gmt);

            $claim = self::renew();

            $due->modify('+1 month');
            $end = gmdate('Y-m-d H:i:s', $due->getTimestamp());
            self::assertSame(array('resolved', $due_gmt, $end), array($claim['state'], $claim['cycle_due_gmt'], $claim['period_end_gmt']), 'period ' . $period);
            self::assertSame($end, self::next_due(), 'the parent agrees with the claim');
            self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT), 'no second charge');
        }
        self::assertCount(13, \supcheckout_test_auto_deduct_posts());
    }

    /** UPayments' own plugin saves the date in the store's time. */
    public function test_a_saved_billing_date_is_in_the_time_of_the_store(): void {
        $GLOBALS['supcheckout_test_timezone'] = 'Asia/Kuwait';
        \WC_Order::$saved[self::PARENT]['meta'][self::BILLED] = array('2026-02-01 01:00:00');

        self::assertSame('2026-02-28 22:00:00', self::next_due());
    }

    public function test_a_declined_period_is_over_and_the_next_one_is_charged(): void {
        $first = self::renew('FAILED');
        self::assertSame(array('resolved', null), array($first['state'], $first['payment_id']));
        self::assertNull(\WC_Order::meta(self::PARENT, self::BILLED), 'nothing was billed');
        self::at('2026-02-28 23:59:59');
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
        self::at('2026-03-01 00:00:00');

        $second = self::renew();

        self::assertSame(array('2026-03-01 00:00:00', '2026-04-01 00:00:00'), array($second['cycle_due_gmt'], $second['period_end_gmt']));
        self::assertSame('2026-03-01 00:00:00', \WC_Order::meta(self::PARENT, self::BILLED));
        self::assertCount(2, \supcheckout_test_auto_deduct_posts());
    }

    /** Nobody asks about the ended one any more; the open claim belongs to another order. */
    public function test_a_late_capture_on_an_ended_renewal_is_recorded_while_the_next_cycle_is_open(): void {
        self::renew('FAILED');
        $first = \supcheckout_test_claim();
        \supcheckout_test_status('CAPTURED', false);
        self::at('2026-03-01 00:00:00');
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array('501', '502'), array($first['renewal_order_id'], \supcheckout_test_claim()['renewal_order_id']));
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];

        $outcome = \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, wc_get_order(501), $first['track_id'], 'webhook');

        self::assertSame(array('captured', 'processing'), array($outcome['state'], \WC_Order::$saved[501]['status']));
        self::assertSame(array('dispatching', 'on-hold'), array(\supcheckout_test_claim()['state'], \WC_Order::$saved[502]['status']));
    }

    /** The merchant collected a period another way: the last claim ends before the date due now. */
    public function test_a_later_billing_date_of_the_order_is_never_charged_early(): void {
        self::assertSame('2026-03-01 00:00:00', self::renew()['period_end_gmt']);
        \WC_Order::$saved[self::PARENT]['meta'][self::BILLED] = array('2026-03-10 00:00:00');
        self::at('2026-03-15 00:00:00');

        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertSame('2026-04-10 00:00:00', self::shown('2026-03-15 00:00:00'));
        self::at('2026-04-10 00:00:00');
        self::assertSame('2026-04-10 00:00:00', self::renew()['cycle_due_gmt']);
    }

    public function test_a_later_billing_date_is_not_moved_back(): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \WC_Order::$saved[self::PARENT]['meta'][self::BILLED] = array('2026-02-09 00:00:00');
        \supcheckout_test_status('CAPTURED', true);

        \supcheckout_test_settle();

        self::assertSame('resolved', \supcheckout_test_claim()['state']);
        self::assertSame('2026-02-09 00:00:00', \WC_Order::meta(self::PARENT, self::BILLED));
    }

    /** The order is paid, the parent is busy: the next check finishes without a second payment. */
    public function test_a_busy_subscription_is_finished_by_the_next_check(): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \supcheckout_test_status('CAPTURED', true);
        $lock = OrderLock::acquire(self::PARENT);
        \supcheckout_test_settle();
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
        OrderLock::release(self::PARENT, $lock);

        \supcheckout_test_settle();

        self::assertSame('resolved', \supcheckout_test_claim()['state']);
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, self::BILLED));
        self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions);
    }

    public static function failing_saves(): array {
        return array('an exception' => array(false), 'an error' => array(true));
    }

    /** Another plugin stops the subscription from being saved, every time. */
    #[DataProvider('failing_saves')]
    public function test_a_subscription_that_cannot_be_saved_is_held_as_paid(bool $error): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \supcheckout_test_status('CAPTURED', true);
        \WC_Order::$before_save = static function ($order) use ($error) {
            if ($order->get_id() === self::PARENT) {
                throw $error ? new \Error('x') : new \RuntimeException('x');
            }
        };
        for ($check = 1; $check <= 5; $check++) {
            \supcheckout_test_settle();
        }

        self::assertSame(array('held', 'not_saved'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason']));
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertSame('processing', \WC_Order::$saved[501]['status']);
    }

    public function test_a_deleted_subscription_does_not_keep_the_payment_open(): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \supcheckout_test_status('CAPTURED', true);
        unset(\WC_Order::$saved[self::PARENT]);

        \supcheckout_test_settle();

        self::assertSame(array('resolved', 'processing'), array(\supcheckout_test_claim()['state'], \WC_Order::$saved[501]['status']));
    }

    /** Both names keep the same date, or the next renewal would be held as "copies differ". */
    public function test_after_a_takeover_both_copies_get_the_date(): void {
        \supcheckout_test_takeover_state(TakeoverState::CUT_OVER);
        \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::maybe_install();
        foreach (\Simplixi\SUPCheckout\Takeover\Keys::order_meta() as $legacy => $name) {
            if (isset(\WC_Order::$saved[self::PARENT]['meta'][$legacy])) {
                \WC_Order::$saved[self::PARENT]['meta'][$name] = \WC_Order::$saved[self::PARENT]['meta'][$legacy];
            }
        }
        \WC_Order::$saved[self::PARENT]['method'] = 'supcheckout';

        self::assertSame('resolved', self::renew()['state']);

        self::assertSame(array('2026-02-01 00:00:00', '2026-02-01 00:00:00'), array(\WC_Order::meta(self::PARENT, self::BILLED), \WC_Order::meta(self::PARENT, '_supcheckout_last_billed_at')));
        self::assertFalse(BillingStateDivergence::found(wc_get_order(self::PARENT)));
    }

    /** While charges are blocked nothing may start the next one. */
    public function test_no_next_charge_is_queued_while_charges_are_blocked(): void {
        self::renew();

        self::assertNotContains('supcheckout_process_due_parent', array_column($GLOBALS['supcheckout_as_calls']['scheduled'], 'hook'));
        self::assertSame(array(), \supcheckout_test_notes(self::PARENT));
    }

    /** The date in the order screen and in My Account, once charges are on. */
    private static function shown(string $now = '2026-02-05 00:00:00', string $plan = 'monthly', int $interval = 1): ?string {
        $date = (new \ReflectionMethod(Presentation::class, 'next_charge_date'))->invoke(null, wc_get_order(self::PARENT), $plan, $interval, new \DateTime('@' . strtotime($now . ' UTC')));
        return $date === null ? null : gmdate('Y-m-d H:i:s', $date->getTimestamp());
    }

    /** The date shown is the real next one, not one interval after the first payment. */
    public function test_the_next_billing_date_shown_follows_the_last_renewal(): void {
        self::assertSame('2026-02-01 00:00:00', self::shown());
        self::renew();

        self::assertSame('2026-03-01 00:00:00', self::shown());
    }

    /** A decline or a cycle closed by hand moves the next charge, and not the last billed date. */
    public function test_the_date_shown_is_the_one_the_engine_charges(): void {
        self::renew('FAILED');
        self::assertSame('2026-02-01 00:00:00', self::next_due());

        $shown = self::shown();

        self::assertSame('2026-03-01 00:00:00', $shown);
        self::at(gmdate('Y-m-d H:i:s', strtotime($shown . ' UTC') - 1));
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
        self::at($shown);
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame($shown, \supcheckout_test_claim()['cycle_due_gmt']);
    }

    public static function no_next_charge(): array {
        return array(
            'paused' => array(array('_upay_subscription_status' => 'paused'), array()),
            'cancelled' => array(array('_upay_subscription_status' => 'cancelled'), array()),
            'order refunded' => array(array(), array('status' => 'refunded')),
            'order cancelled' => array(array(), array('status' => 'cancelled')),
            'paid with another gateway' => array(array(), array('method' => 'cod')),
            'a renewal order' => array(array('UPayments_AutoDeduction' => 'yes'), array()),
            'a date that cannot be read' => array(array('_upay_last_billed_at' => 'soon'), array()),
        );
    }

    /**
     * @param array<string, string> $meta
     * @param array<string, string> $state
     */
    #[DataProvider('no_next_charge')]
    public function test_no_date_is_shown_when_nothing_is_charged(array $meta, array $state): void {
        self::assertNotNull(self::shown());
        foreach ($meta as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$key] = array($value);
        }
        \WC_Order::$saved[self::PARENT] = $state + \WC_Order::$saved[self::PARENT];

        self::assertNull(self::shown());
    }

    public function test_no_date_is_shown_while_a_cycle_is_open_or_a_period_was_missed(): void {
        self::assertNull(self::shown('2026-03-01 00:00:00'), 'the whole period is over: it is held, not charged');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
        self::assertNull(self::shown());
        \supcheckout_test_change_claim(array('state' => 'held'));
        self::assertNull(self::shown());
        $GLOBALS['wpdb']->fail_reads = true;
        self::assertNull(self::shown());
    }

    public static function unclear_histories(): array {
        return array('an old charge without its period' => array(null), 'a period that cannot be read' => array('soon'));
    }

    /** The engine holds such a subscription, so no date would be true. */
    #[DataProvider('unclear_histories')]
    public function test_no_date_is_shown_while_an_earlier_period_cannot_be_read(?string $period_end): void {
        self::assertNotNull(self::shown());
        $GLOBALS['wpdb']->tables[\Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::table_name()]['rows']['old'] = array('cycle_key' => 'old', 'parent_order_id' => (string) self::PARENT, 'state' => 'resolved', 'cycle_due_gmt' => '2025-12-01 00:00:00', 'period_end_gmt' => $period_end, 'payment_id' => 'pay-0', 'created_gmt' => '2025-12-01 00:00:00')
            + array_fill_keys(\Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::required_columns(), null);

        self::assertNull(self::shown());
    }

    /** The engine charges a daily plan every day, whatever interval was saved. */
    public function test_a_daily_plan_shows_the_next_day(): void {
        self::assertSame('2026-01-02 00:00:00', self::shown('2026-01-01 12:00:00', 'daily', 3));
    }
}
