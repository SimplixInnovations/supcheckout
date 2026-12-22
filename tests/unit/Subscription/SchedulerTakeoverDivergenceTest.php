<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * A5-01: after a takeover the parent has two copies of its billing dates and status. When
 * they differ, something else billed or changed the subscription (the official plugin,
 * reactivated), so the cycle is held and nothing is charged. The gate is forced open here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SchedulerTakeoverDivergenceTest extends TestCase {
    private const PARENT = 70;
    private const T0 = '2026-01-01 00:00:00';
    private const T1 = '2026-01-05 00:00:00';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
    }

    /** @param array<string, array{0:mixed, 1:mixed}> $copies Legacy key => [legacy copy, new copy]; null: absent. */
    #[DataProvider('diverged')]
    public function test_diverged_billing_dates_hold_with_zero_posts(string $state, array $copies): void {
        $this->parent($state, $copies);

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'no request of any kind');
        $rows = array_values($GLOBALS['wpdb']->rows(CycleClaim::table_name()));
        self::assertSame(array('held', null, null), array($rows[0]['state'], $rows[0]['renewal_order_id'], $rows[0]['provider_order_id']));
        self::assertCount(1, $rows);
        self::assertSame(array(self::PARENT), array_keys(\WC_Order::$saved), 'no renewal order');

        for ($i = 0; $i < 3; $i++) {
            \supcheckout_test_renew_gate_open(self::PARENT);
        }
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame('held', array_values($GLOBALS['wpdb']->rows(CycleClaim::table_name()))[0]['state']);
    }

    public static function diverged(): array {
        $billed = '_upay_last_billed_at';
        return array(
            'the official plugin billed after the cutover' => array(TakeoverState::CUT_OVER, array($billed => array(self::T1, self::T0))),
            'the older date is the legacy one' => array(TakeoverState::CUT_OVER, array($billed => array(self::T0, self::T1))),
            'billed only under the legacy name' => array(TakeoverState::CUT_OVER, array($billed => array(self::T1, null))),
            'billed only under the new name' => array(TakeoverState::CUT_OVER, array($billed => array(null, self::T1))),
            'an attempt only under the legacy name' => array(TakeoverState::CUT_OVER, array('_upay_last_attempt_at' => array(self::T1, null))),
            'cancelled in the official plugin' => array(TakeoverState::CUT_OVER, array('_upay_subscription_status' => array('cancelled', 'active'))),
            'two legacy rows, one matching' => array(TakeoverState::CUT_OVER, array($billed => array(array('rows' => array(self::T0, self::T1)), self::T0))),
            'an unreadable copy' => array(TakeoverState::CUT_OVER, array($billed => array(array('rows' => array(array('x'))), self::T0))),
            'an unreadable takeover state' => array('unknown', array($billed => array(self::T0, self::T1))),
            'finalized, billed again by the official plugin' => array(TakeoverState::FINALIZED, array($billed => array(self::T1, self::T0))),
            'finalized, first billed by the official plugin' => array(TakeoverState::FINALIZED, array($billed => array(self::T1, null))),
        );
    }

    /** @param array<string, array{0:mixed, 1:mixed}> $copies */
    #[DataProvider('agreeing')]
    public function test_agreeing_copies_are_charged_as_before(string $state, array $copies): void {
        $this->parent($state, $copies);

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), implode("\n", $GLOBALS['supcheckout_test_engine_logs']));
    }

    public static function agreeing(): array {
        $billed = '_upay_last_billed_at';
        return array(
            'both copies the same' => array(TakeoverState::CUT_OVER, array($billed => array(self::T0, self::T0))),
            'never billed' => array(TakeoverState::CUT_OVER, array()),
            'an empty copy is no copy' => array(TakeoverState::CUT_OVER, array($billed => array('', null))),
            'no status means active' => array(TakeoverState::CUT_OVER, array('_upay_subscription_status' => array(null, 'active'))),
            'finalized: the legacy copies are gone' => array(TakeoverState::FINALIZED, array($billed => array(null, self::T0))),
            'before the cutover only the legacy copy counts' => array(TakeoverState::IDLE, array($billed => array(self::T0, null))),
        );
    }

    /** The official plugin bills between the first check and the charge. */
    public function test_a_copy_that_diverges_during_the_attempt_stops_the_charge(): void {
        $this->parent(TakeoverState::CUT_OVER, array('_upay_last_billed_at' => array(self::T0, self::T0)));
        $GLOBALS['wpdb']->before_write = static function ($sql) {
            if (strpos($sql, 'INSERT') === 0) {
                \WC_Order::$saved[70]['meta']['_upay_last_billed_at'] = array(gmdate('Y-m-d H:i:s'));
            }
        };

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        self::assertSame(array(), $GLOBALS['wpdb']->rows(CycleClaim::table_name()), 'nothing was sent, so the claim is released');
        self::assertSame(array(self::PARENT), array_keys(\WC_Order::$saved));
    }

    /** @param array<string, array{0:mixed, 1:mixed}> $copies */
    private function parent(string $state, array $copies): void {
        \supcheckout_test_takeover_state($state);
        $names = Keys::order_meta();
        $meta = array();
        $both = array(
            'UPayments_AutoDeduction' => 'no', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
        );
        foreach ($both as $legacy => $value) {
            $meta[$legacy] = $value;
            if ($state !== TakeoverState::IDLE) {
                $meta[$names[$legacy]] = $value;
            }
        }
        foreach ($copies as $legacy => list($old, $new)) {
            foreach (array($legacy => $old, $names[$legacy] => $new) as $key => $value) {
                if ($value !== null) {
                    $meta[$key] = $value;
                }
            }
        }
        \WC_Order::create(self::PARENT, $meta);
    }
}
