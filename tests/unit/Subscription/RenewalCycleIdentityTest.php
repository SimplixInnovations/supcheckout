<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;

/**
 * One billing period is charged once, whatever happens to the dates it is calculated from:
 * a parent has at most one open claim, and after a charge the next one waits for the end of
 * the period that charge recorded. The gate is forced open here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalCycleIdentityTest extends TestCase {
    private const PARENT = 70;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
        $GLOBALS['supcheckout_test_http_response'] = static function () {
            return array('response' => array('code' => 200), 'body' => '{"status":true,"data":{"trackId":"track-1"}}');
        };
        CycleClaim::maybe_install();
    }

    /** Every way the due date of a period already claimed can move. */
    public static function moved(): array {
        // The last day of the month in UTC is the next month in Kuwait.
        return array(
            'UTC+3 to Asia/Kuwait' => array('2026-08-31 22:00:00', 'Asia/Kuwait'),
            'UTC to a zone with summer time' => array('2026-03-15 11:00:00', 'Europe/Berlin'),
            'an edited paid date' => array('2026-08-31 22:00:00', '-1 hour'),
            'a changed interval' => array('2026-08-31 22:00:00', 'interval'),
            'a changed plan' => array('2026-08-31 22:00:00', 'plan'),
        );
    }

    private static function move(string $paid, string $how): void {
        if ($how === 'interval') {
            \WC_Order::$saved[self::PARENT]['meta']['_upay_subscription_interval'] = array('2');
        } elseif ($how === 'plan') {
            \WC_Order::$saved[self::PARENT]['meta']['_upay_subscription_plan'] = array('daily');
        } elseif ($how[0] === '-') {
            self::paid(self::utc($paid)->modify($how));
        } else {
            self::paid(self::utc($paid)->setTimezone(new \DateTimeZone($how)));
        }
    }

    private static function utc(string $date): \DateTime { return new \DateTime($date, new \DateTimeZone('UTC')); }

    #[DataProvider('moved')]
    public function test_a_period_that_may_have_been_charged_is_not_sent_again(string $paid, string $how): void {
        foreach (array('timeout' => 'held', 'track' => 'dispatching') as $answer => $state) {
            \supcheckout_test_reset_renewal_engine();
            CycleClaim::maybe_install();
            $GLOBALS['supcheckout_test_http_response'] = $answer === 'timeout' ? new \SUPCheckout_Test_WP_Error()
                : array('response' => array('code' => 200), 'body' => '{"status":true,"data":{"trackId":"track-1"}}');
            self::parent();
            self::paid(self::utc($paid));
            self::now(self::utc($paid)->modify('+40 days')->format('Y-m-d H:i:s'));
            \supcheckout_test_renew_gate_open(self::PARENT);
            self::move($paid, $how);

            \supcheckout_test_renew_gate_open(self::PARENT);

            self::assertCount(1, \supcheckout_test_auto_deduct_posts(), $answer);
            self::assertSame(array($state), array_column(self::claims(), 'state'));
        }
    }

    /** The charge is confirmed, and the period it paid for has not ended. */
    #[DataProvider('moved')]
    public function test_a_charged_period_is_not_sent_again(string $paid, string $how): void {
        self::parent();
        self::paid(self::utc('2026-08-10 10:00:00'));
        self::now('2026-09-11 10:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::resolve();
        self::move($paid, $how);

        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    public function test_the_next_period_is_charged_once_the_recorded_one_has_ended(): void {
        self::parent();
        self::paid(self::utc('2026-08-10 10:00:00'));
        self::now('2026-09-10 10:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);
        $claim = array_values(self::claims())[0];
        self::assertSame(array('2026-09-10 10:00:00', '2026-10-10 10:00:00'), array($claim['cycle_due_gmt'], $claim['period_end_gmt']));
        self::resolve();
        self::now('2026-10-10 09:59:59');
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
        self::now('2026-10-10 10:00:00');

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(2, \supcheckout_test_auto_deduct_posts());
        self::assertSame(array('resolved', 'dispatching'), array_column(self::claims(), 'state'));
    }

    /** Both read the parent before either wrote; the second still sees an old due date. */
    public function test_two_workers_open_one_claim(): void {
        self::parent();
        self::paid(self::utc('2026-08-31 22:00:00'));
        self::now('2026-10-10 00:00:00');
        $second = false;
        $GLOBALS['wpdb']->before_write = static function ($sql) use (&$second) {
            if (!$second && strpos($sql, 'INSERT') === 0) {
                $second = true;
                self::paid(self::utc('2026-08-31 21:00:00'));
                \supcheckout_test_renew_gate_open(self::PARENT);
            }
        };

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(1, self::claims());
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** The insert itself refuses, not only the read before it. */
    public function test_the_database_refuses_a_second_open_claim_under_another_key(): void {
        self::assertTrue(CycleClaim::acquire_with_snapshot(str_repeat('a', 64), self::PARENT, 'one', '2026-01-01 00:00:00', '10', 'KWD'));

        self::assertFalse(CycleClaim::acquire_with_snapshot(str_repeat('b', 64), self::PARENT, 'two', '2026-02-01 00:00:00', '10', 'KWD'));
        self::assertFalse(CycleClaim::acquire(str_repeat('c', 64), self::PARENT, 'three', '2026-02-01 00:00:00'));
        self::assertTrue(CycleClaim::acquire(str_repeat('d', 64), 71, 'four', '2026-02-01 00:00:00'), 'another parent');
    }

    // --- The dates of the parent move after a charge: a paid period is never paid again. ---

    /** The three passes that charged 15 to 31 December twice. */
    public function test_a_date_moved_back_does_not_shorten_the_next_period(): void {
        self::parent();
        self::paid(self::utc('2026-11-01 00:00:00'));

        self::assertSame(array('2026-12-01'), self::run_days('2026-12-01', '2026-12-02'));
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array('2026-11-15 00:00:00');

        self::assertSame(array('2027-01-01', '2027-02-01', '2027-03-01'), self::run_days('2026-12-03', '2027-03-20'));
        self::assertSame(array('2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01'), self::charged_periods());
    }

    #[DataProvider('dates_moved_back')]
    public function test_whatever_the_date_becomes_the_periods_do_not_overlap(string $date): void {
        self::parent();
        self::paid(self::utc('2026-11-01 00:00:00'));
        self::run_days('2026-12-01', '2027-01-02');
        // The date is wrong after every charge, for example because something else resets it.
        for ($month = 2; $month <= 4; $month++) {
            \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array($date);
            self::run_days("2027-0$month-01", "2027-0$month-27");
        }

        self::assertSame(array('2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'), self::charged_periods());
    }

    public static function dates_moved_back(): array {
        return array(
            'some days' => array('2026-11-27 00:00:00'), 'months' => array('2026-03-01 00:00:00'), 'years' => array('2020-03-01 00:00:00'),
            'empty' => array(''),
        );
    }

    #[DataProvider('subscriptions')]
    public function test_thirteen_periods_are_thirteen_charges(string $paid, string $second, string $last): void {
        self::parent();
        self::paid(self::utc($paid));

        $days = self::run_days(substr($paid, 0, 10), (new \DateTime($last))->modify('+20 days')->format('Y-m-d'));

        self::assertCount(13, $days);
        self::assertSame(array($second, $last), array($days[1], $days[12]));
        self::assertSame($days, self::charged_periods(), 'each on the first day of its period');
        self::assertSame(array('resolved'), array_unique(array_column(self::claims(), 'state')));
    }

    /** A day that a month does not have falls in the next month, as the plugin has always calculated it. */
    public static function subscriptions(): array {
        return array(
            'the first of the month' => array('2026-01-01 00:00:00', '2026-03-01', '2027-02-01'),
            'the middle of the month' => array('2026-05-15 00:00:00', '2026-07-15', '2027-06-15'),
            '31 January' => array('2026-01-31 00:00:00', '2026-04-03', '2027-03-03'),
            '29 February' => array('2028-02-29 00:00:00', '2028-04-29', '2029-04-01'),
        );
    }

    // --- N3: periods missed while nothing was charged are not collected. ---

    public function test_missed_periods_are_held_and_never_collected(): void {
        self::parent(array('_upay_last_billed_at' => '2026-05-01 00:00:00'));

        self::assertSame(array(), self::run_days('2026-12-22', '2026-12-25'));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'not even the card lookup');
        self::assertSame(array('held'), array_column(self::claims(), 'state'));
        self::assertSame('missed_periods', array_values(self::claims())[0]['hold_reason']);
        $notes = \WC_Order::$saved[self::PARENT]['notes'];
        self::assertCount(1, $notes);
        self::assertStringContainsString('does not collect missed renewals', $notes[0]);
        // Only a person decides, also when the date is corrected.
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array('2026-12-01 00:00:00');
        self::now('2027-01-02 00:00:00');
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
    }

    public function test_a_period_is_missed_when_it_has_ended(): void {
        foreach (array('2026-02-28 23:59:59' => 1, '2026-03-01 00:00:00' => 0) as $now => $charges) {
            \supcheckout_test_reset_renewal_engine();
            CycleClaim::maybe_install();
            self::parent();
            self::now($now);
            \supcheckout_test_renew_gate_open(self::PARENT);
            self::assertCount($charges, \supcheckout_test_auto_deduct_posts(), $now);
        }
    }

    // --- Rows written before this version: a key made from the due date, and no period. ---

    #[DataProvider('open_states')]
    public function test_an_old_open_row_blocks_the_parent(string $state): void {
        self::parent();
        self::paid(self::utc('2026-08-31 22:00:00'));
        self::old_row($state, '2026-07-31 22:00:00', 'monthly', 1);

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'not even the card lookup');
        self::assertSame(array($state), array_column(self::claims(), 'state'));
    }

    public static function open_states(): array {
        return array('dispatching' => array('dispatching'), 'held' => array('held'));
    }

    /** A claimed row never sent anything: it is replaced, so the claim carries the current period. */
    public function test_an_old_claimed_row_is_replaced(): void {
        self::parent();
        self::old_row('claimed', '2026-07-31 22:00:00', 'monthly', 1);

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertSame(array('dispatching'), array_column(self::claims(), 'state'));
        self::assertNotNull(array_values(self::claims())[0]['period_end_gmt']);
    }

    public function test_the_period_of_an_old_charge_is_read_from_its_key(): void {
        self::parent(array('_upay_subscription_interval' => '1'));
        // Six months were charged one month ago; the plan is monthly now.
        self::old_row('resolved', '2026-01-05 00:00:00', 'quarterly', 2);

        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
    }

    public function test_an_old_charge_whose_period_has_ended_allows_the_next(): void {
        self::parent();
        self::old_row('resolved', '2026-01-05 00:00:00', 'monthly', 1);

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    public function test_an_old_charge_with_an_unreadable_period_holds_the_cycle(): void {
        self::parent();
        self::old_row('resolved', '2026-07-31 22:00:00', 'fortnightly', 1);

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array('resolved', 'held'), array_column(self::claims(), 'state'));
    }

    public function test_an_unreadable_history_sends_nothing(): void {
        self::parent();
        $GLOBALS['wpdb']->fail_reads = true;

        self::assertSame('pre_dispatch_no_attempt', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), self::claims());
    }

    #[DataProvider('unreadable_dates')]
    public function test_an_unreadable_billing_date_sends_nothing(string $billed): void {
        self::parent(array('_upay_last_billed_at' => $billed));

        self::assertSame('not_eligible', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), self::claims());
    }

    public static function unreadable_dates(): array {
        return array(
            'text' => array('not-a-date'), 'zero date' => array('0000-00-00 00:00:00'), 'relative' => array('yesterday'),
            'no such day' => array('2026-02-31 00:00:00'), 'a number' => array('1767225600'),
        );
    }

    public function test_an_unknown_plan_sends_nothing(): void {
        self::parent(array('_upay_subscription_plan' => 'fortnightly'));

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), self::claims());
    }

    // -----------------------------------------------------------------

    private static function parent(array $meta = array()): void {
        \WC_Order::create(self::PARENT, $meta + array(
            'UPayments_AutoDeduction' => 'no',
            '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
        ));
    }

    private static function now(string $now): void { $GLOBALS['supcheckout_test_engine_now'] = $now; }

    /**
     * Two passes a day. Each charge is settled as condition 2 of can_verify_success() says.
     *
     * @return list<string> The days on which a charge was sent.
     */
    private static function run_days(string $from, string $to): array {
        $days = array();
        for ($day = new \DateTime($from); $day->format('Y-m-d') <= $to; $day->modify('+1 day')) {
            foreach (array('00:00:00', '12:00:00') as $time) {
                $before = count(\supcheckout_test_auto_deduct_posts());
                self::now($day->format('Y-m-d ') . $time);
                \supcheckout_test_renew_gate_open(self::PARENT);
                if (count(\supcheckout_test_auto_deduct_posts()) > $before) {
                    $days[] = $day->format('Y-m-d');
                    self::resolve();
                    $periods = self::charged_periods();
                    \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array(end($periods) . ' 00:00:00');
                }
            }
        }
        return $days;
    }

    /** @return list<string> The first day of each charged period; fails when two overlap. */
    private static function charged_periods(): array {
        $periods = array();
        foreach (self::claims() as $claim) {
            if ($claim['state'] === 'resolved') {
                $periods[$claim['cycle_due_gmt']] = $claim['period_end_gmt'];
            }
        }
        ksort($periods);
        $end = '';
        foreach ($periods as $start => $period_end) {
            self::assertGreaterThanOrEqual($end, $start, 'a paid period is not paid again');
            $end = $period_end;
        }
        return array_map(static function ($start) { return substr($start, 0, 10); }, array_keys($periods));
    }

    private static function paid(\DateTime $at): void { \WC_Order::$saved[self::PARENT]['paid'] = $at; }

    /** The status check confirmed the open claim. */
    private static function resolve(): void {
        $table = CycleClaim::table_name();
        foreach ($GLOBALS['wpdb']->tables[$table]['rows'] as $key => $row) {
            $GLOBALS['wpdb']->tables[$table]['rows'][$key] = array('state' => 'resolved', 'resolved_gmt' => gmdate('Y-m-d H:i:s')) + $row;
        }
    }

    private static function old_row(string $state, string $due, string $plan, int $interval): void {
        $key = hash('sha256', implode('|', array('upay-cycle-v1', self::PARENT, strtotime($due . ' UTC'), $plan, $interval)));
        $table = CycleClaim::table_name();
        $GLOBALS['wpdb']->tables[$table]['rows'][$key] = array(
            'cycle_key' => $key, 'parent_order_id' => (string) self::PARENT, 'owner_token' => 'old', 'state' => $state,
            'cycle_due_gmt' => $due, 'created_gmt' => $due, 'updated_gmt' => $due,
            'dispatched_gmt' => $state === 'claimed' ? null : $due, 'expected_amount' => '10', 'expected_currency' => 'KWD',
        ) + $GLOBALS['wpdb']->tables[$table]['columns'];
    }

    /** @return array<string, array<string, mixed>> */
    private static function claims(): array { return $GLOBALS['wpdb']->rows(CycleClaim::table_name()); }
}
