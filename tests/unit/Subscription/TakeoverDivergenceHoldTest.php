<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\OrderCopier;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Tests\Takeover\CutoverTest;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCopyStore;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCrudObject;

/**
 * N6: a rollback removes one of the two billing copies. When they differ, the subscription is
 * held from then on, also when no billing pass has seen the difference, because its cycle was
 * not due. The gate is forced open here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TakeoverDivergenceHoldTest extends TestCase {
    use TakeoverOfEngineOrder;

    private const PARENT = 70;
    private const BILLED = '_upay_last_billed_at';
    private const NEW_BILLED = '_supcheckout_last_billed_at';
    private const RECORD = '_supcheckout_billing_copies_differed_v1';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 200), 'body' => '{"status":true,"data":{"trackId":"track-1"}}');
        \WC_Order::create(self::PARENT, array(
            'UPayments_AutoDeduction' => 'no', self::BILLED => '2026-01-01 00:00:00',
            '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
        ));
        CycleClaim::maybe_install();
    }

    /**
     * @param array<string, string|null> $copies Meta key => value; null: no such copy.
     * @param string                     $now    A day on which the copy that is left is due.
     */
    #[DataProvider('differences')]
    public function test_a_difference_that_no_pass_has_seen_is_held_after_a_rollback(array $copies, string $now): void {
        $store = self::cut_over_for_real();
        self::set_copies($copies);

        self::roll_back($store);

        self::use_table($store, 'legacy');
        self::assertSame(array(), self::claims(), 'the subscription had no open claim');
        self::now($now);
        self::assert_held_for_good();

        self::set_copies(array(self::BILLED => '2026-02-01 00:00:00'));
        self::now('2026-03-10 00:00:00');
        self::assert_held_for_good();

        // The next takeover copies the one date that is left.
        $store->tables['legacy'] = $GLOBALS['wpdb']->rows(CycleClaim::table_name());
        self::cut_over_again($store);
        self::use_table($store, 'new');
        self::assert_held_for_good();
    }

    public static function differences(): array {
        return array(
            'SUPCheckout has the later date' => array(array(self::NEW_BILLED => '2026-02-05 00:00:00'), '2026-02-10 00:00:00'),
            'the official plugin has the later date' => array(array(self::BILLED => '2026-02-05 00:00:00'), '2026-03-10 00:00:00'),
            'cancelled in SUPCheckout only' => array(array('_supcheckout_subscription_status' => 'cancelled'), '2026-02-10 00:00:00'),
            'no date under the old name' => array(array(self::BILLED => null, self::NEW_BILLED => '2026-01-05 00:00:00'), '2026-02-10 00:00:00'),
            'no date in SUPCheckout' => array(array(self::NEW_BILLED => null), '2026-02-10 00:00:00'),
        );
    }

    public function test_the_cycle_is_not_due_before_the_rollback(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));
        self::now('2026-02-09 00:00:00');
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
        $store->tables['new'] = $GLOBALS['wpdb']->rows(CycleClaim::table_name());
        self::assertSame(array(), $store->tables['new']);

        self::roll_back($store);

        self::use_table($store, 'legacy');
        self::now('2026-02-10 00:00:00');
        self::assert_held_for_good();
        self::assertSame(
            array(self::BILLED => array(array('2026-01-01 00:00:00'), array('2026-02-05 00:00:00'))),
            json_decode((string) \WC_Order::meta(self::PARENT, self::RECORD), true),
            'the date that is removed stays readable'
        );
    }

    public function test_copies_that_agree_cost_no_write_and_are_charged_as_before(): void {
        $store = self::cut_over_for_real();
        $saves = 0;

        self::roll_back($store, null, $saves);

        self::assertSame(1, $saves, 'the removal of the copies, as before');
        self::assertArrayNotHasKey(self::RECORD, \WC_Order::$saved[self::PARENT]['meta']);
        self::use_table($store, 'legacy');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** The official plugin sold it after the switch: the rollback drops nothing and reports nothing. */
    public function test_a_subscription_that_was_never_copied_is_left_alone(): void {
        $store = self::cut_over_for_real();
        foreach (Keys::order_meta() as $new_name) {
            unset(\WC_Order::$saved[self::PARENT]['meta'][$new_name]);
        }
        unset(\WC_Order::$saved[self::PARENT]['meta'][Keys::TAKEOVER_COPY_MARKER]);
        $saves = 0;

        self::roll_back($store, null, $saves);

        self::assertSame(0, $saves);
        self::assertArrayNotHasKey(self::RECORD, \WC_Order::$saved[self::PARENT]['meta']);
    }

    #[DataProvider('interruptions')]
    public function test_the_hold_survives_an_interrupted_rollback(string $step, array $copies): void {
        $store = self::cut_over_for_real();
        self::set_copies($copies);

        self::roll_back($store, $step);
        self::roll_back($store);

        self::assertCount(1, \WC_Order::$saved[self::PARENT]['meta'][self::RECORD], 'recorded once');
        self::use_table($store, 'legacy');
        self::now('2026-02-10 00:00:00');
        self::assert_held_for_good();
    }

    /** The clean-up alone cannot see a status that differs: the saved list has to be read again. */
    public static function interruptions(): array {
        $cases = array();
        foreach (array('orders_synced', 'rechecked', 'rolled_back', 'copies_removed') as $step) {
            $cases[$step . ', the only date is in SUPCheckout'] = array($step, array(self::BILLED => null, self::NEW_BILLED => '2026-01-05 00:00:00'));
            $cases[$step . ', cancelled in SUPCheckout only'] = array($step, array('_supcheckout_subscription_status' => 'cancelled'));
        }
        return $cases;
    }

    /** A second takeover and rollback, after which other values differ. */
    public function test_a_second_difference_is_recorded_next_to_the_first(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));
        self::roll_back($store);
        self::cut_over_again($store);
        self::set_copies(array('_supcheckout_subscription_status' => 'cancelled'));

        self::roll_back($store, 'rolled_back');
        self::roll_back($store);

        self::assertSame(array(
            '{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}',
            '{"_upay_subscription_status":[["active"],["cancelled"]]}',
        ), \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::use_table($store, 'legacy');
        self::assert_held_for_good();
    }

    /**
     * MG1: the store is rolled back and an order could not be saved, so one of its values is
     * left under the new name only. The engine reads the old names and would not see it.
     */
    #[DataProvider('left_values')]
    public function test_an_order_with_a_value_left_under_its_new_name_is_not_charged(string $legacy, string $value): void {
        $store = self::cut_over_for_real();
        self::set_copies(array($legacy => null, Keys::order_meta()[$legacy] => $value));
        self::with_takeover_order(static function ($order) use ($store) {
            $order->lose_saves = PHP_INT_MAX;
            return (new Rollback($store, self::official_is_off()))->run();
        });
        self::assertSame('rolled_back', TakeoverState::get()['status']);
        self::use_table($store, 'legacy');
        self::now('2026-02-10 00:00:00');

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'not even the card lookup');

        // The clean-up is repeated and moves the value to its old name.
        self::roll_back($store);
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertSame(array($value), \WC_Order::$saved[self::PARENT]['meta'][$legacy]);
        self::assertCount($value === 'yes' || $legacy === '_upay_subscription_status' ? 0 : 1, \supcheckout_test_auto_deduct_posts());
    }

    public static function left_values(): array {
        return array(
            'the customer pays by hand' => array('UPayments_AutoDeduction', 'yes'),
            'the subscription is cancelled' => array('_upay_subscription_status', 'cancelled'),
            'the plan' => array('_upay_subscription_plan', 'monthly'),
        );
    }

    /** The rollback leaves it after the engine has checked the order and before the charge. */
    public function test_a_value_left_after_the_claim_stops_the_charge(): void {
        $store = self::cut_over_for_real();
        self::roll_back($store);
        self::use_table($store, 'legacy');
        CutoverTest::state('rolled_back');
        $eligible = new \ReflectionMethod(\Simplixi\SUPCheckout\Subscription\Cron\Scheduler::class, 'parent_still_eligible_for_dispatch');
        $check = static function () use ($eligible) {
            return $eligible->invoke(null, \wc_get_order(self::PARENT), '10.000', 'KWD', '12345678', 'card-A');
        };
        self::assertTrue($check());

        self::set_copies(array('UPayments_AutoDeduction' => null, '_supcheckout_auto_deduction' => 'yes'));

        self::assertFalse($check());
    }

    /** A hold made after a new switch, whose two copies are equal. */
    public function test_a_recorded_difference_is_never_over(): void {
        self::cut_over_for_real();
        $held_at = gmdate('Y-m-d H:i:s', TakeoverState::get()['cut_over_at'] + 60);
        self::assertTrue(BillingStateDivergence::is_over(\wc_get_order(self::PARENT), $held_at));

        self::set_copies(array(self::RECORD => '{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}'));

        self::assertFalse(BillingStateDivergence::is_over(\wc_get_order(self::PARENT), $held_at));
    }

    /**
     * N7: the store goes back although one order cannot be saved. That order keeps both copies,
     * is named and is held; the clean-up stays open until the order can be saved.
     */
    #[DataProvider('failing_saves')]
    public function test_an_order_that_cannot_be_saved_does_not_block_the_rollback(callable $break, string $error): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));

        $result = self::with_takeover_order(static function ($order) use ($store, $break) {
            $break($order);
            return (new Rollback($store, self::official_is_off()))->run();
        });

        self::assertSame($error, $result['error']);
        self::assertContains('order_meta:70/_upay_last_billed_at', array_column($result['conflicts'], 'path'));
        self::assertSame(array(self::PARENT), $result['report']['blocked']['orders']['ids']);
        self::assertSame('rolled_back', TakeoverState::get()['status']);
        self::assertSame(array('2026-02-05 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::NEW_BILLED]);
        self::assertArrayNotHasKey(self::RECORD, \WC_Order::$saved[self::PARENT]['meta']);
        self::use_table($store, 'legacy');
        self::assert_held_for_good();

        self::roll_back($store);
        self::assertSame('preflight_ok', TakeoverState::get()['status']);
        self::assertArrayNotHasKey(self::NEW_BILLED, \WC_Order::$saved[self::PARENT]['meta']);
        self::assertCount(1, \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::assert_held_for_good();
    }

    public static function failing_saves(): array {
        return array(
            'every save throws' => array('\\' . self::class . '::throws', 'removal_incomplete'),
            'every save reports success and stores nothing' => array('\\' . self::class . '::loses', 'removal_unsettled'),
        );
    }

    public static function throws(FakeCrudObject $order): void {
        $order->on_save = static function () { throw new \TypeError('third party'); };
    }

    public static function loses(FakeCrudObject $order): void { $order->lose_saves = PHP_INT_MAX; }

    public function test_one_save_that_throws_is_repeated_by_the_same_rollback(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));

        $result = self::with_takeover_order(static function ($order) use ($store) {
            $order->fail_next_save = true;
            return (new Rollback($store, self::official_is_off()))->run();
        });

        self::assertNull($result['error']);
        self::assertArrayNotHasKey(self::NEW_BILLED, \WC_Order::$saved[self::PARENT]['meta']);
        self::assertCount(1, \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::use_table($store, 'legacy');
        self::assert_held_for_good();
    }

    /** The only billing date is under the new name: neither it nor the difference may get lost. */
    public function test_a_date_without_an_old_copy_that_cannot_be_saved_is_named_and_held(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::BILLED => null, self::NEW_BILLED => '2026-01-05 00:00:00'));

        $result = self::with_takeover_order(static function ($order) use ($store) {
            $order->lose_saves = PHP_INT_MAX;
            return (new Rollback($store, self::official_is_off()))->run();
        });

        self::assertSame(array('removal_unsettled', 'rolled_back'), array($result['error'], TakeoverState::get()['status']));
        self::assertSame(array(self::PARENT), $result['report']['blocked']['orders']['ids']);
        self::assertSame(array('2026-01-05 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::NEW_BILLED]);

        self::roll_back($store);
        self::assertSame(array('2026-01-05 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::BILLED]);
        self::assertArrayNotHasKey(self::NEW_BILLED, \WC_Order::$saved[self::PARENT]['meta']);
        self::assertSame(array('{"_upay_last_billed_at":[[],["2026-01-05 00:00:00"]]}'), \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::use_table($store, 'legacy');
        self::now('2026-02-10 00:00:00');
        self::assert_held_for_good();
    }

    /** The switch back was refused after the list was saved, and both copies are the same again. */
    public function test_the_list_of_a_rollback_that_did_not_happen_holds_nothing(): void {
        self::cut_over_for_real();
        self::assertTrue(TakeoverState::patch(array(TakeoverState::ROLLBACK_PROGRESS => array(
            'mode' => 'rollback', 'removal_pending' => true, TakeoverState::ROLLBACK_DIFFERED => array(self::PARENT),
        ))));

        self::assertSame('cut_over', TakeoverState::get()['status']);
        self::assertFalse(BillingStateDivergence::found(\wc_get_order(self::PARENT)));
    }

    /** N9: the copy goes only once the record is stored; until then the order is named and held. */
    public function test_the_clean_up_stays_open_while_the_record_is_missing(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));

        $result = self::with_takeover_order(static function ($order) use ($store) {
            $order->lose_key = self::RECORD;
            return (new Rollback($store, self::official_is_off()))->run();
        });

        self::assertSame(array('removal_unsettled', 'rolled_back'), array($result['error'], TakeoverState::get()['status']));
        self::assertSame(array(self::PARENT), $result['report']['blocked']['orders']['ids']);
        self::assertSame(array('2026-02-05 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::NEW_BILLED]);
        self::use_table($store, 'legacy');
        self::assert_held_for_good();

        self::roll_back($store);
        self::assertCount(1, \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::assert_held_for_good();
    }

    /** N9: a takeover writes over a later date only when the record is really stored. */
    #[DataProvider('lost_records')]
    public function test_a_takeover_keeps_a_later_date_that_it_cannot_record(string $property, $value, ?string $exception): void {
        self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));
        CutoverTest::state('copying');

        $copy = self::with_takeover_order(static function ($order) use ($property, $value) {
            $order->$property = $value;
            return OrderCopier::copy($order, false);
        });

        self::assertSame(array(OrderCopier::FAILED, $exception), array($copy['status'], $copy['exception'] ?? null));
        self::assertSame(array('2026-02-05 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::NEW_BILLED]);
    }

    public static function lost_records(): array {
        return array('the save stores nothing' => array('lose_saves', PHP_INT_MAX, null), 'the record is lost' => array('lose_key', self::RECORD, null), 'the save throws' => array('error_saves', 1, 'TypeError'));
    }

    /** N8: a value that cannot be read counts as different. */
    #[DataProvider('unreadable')]
    public function test_a_value_that_cannot_be_read_is_held_after_a_rollback(string $key, $value): void {
        $store = self::cut_over_for_real();
        \WC_Order::$saved[self::PARENT]['meta'][$key] = array($value);

        self::roll_back($store);

        self::assertCount(1, \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::use_table($store, 'legacy');
        self::now('2026-02-10 00:00:00');
        self::assert_held_for_good();
    }

    public function test_an_attempt_that_cannot_be_read_is_recorded_once(): void {
        $store = self::cut_over_for_real();
        \WC_Order::$saved[self::PARENT]['meta']['_supcheckout_last_attempt_at'] = array(array('2026-02-05'));

        self::roll_back($store);

        self::assertSame(array('{"_upay_last_attempt_at":[[],null]}'), \WC_Order::$saved[self::PARENT]['meta'][self::RECORD]);
        self::assertTrue(BillingStateDivergence::found(\wc_get_order(self::PARENT)));
    }

    public static function unreadable(): array {
        return array(
            'status in SUPCheckout' => array('_supcheckout_subscription_status', array('x')),
            'billing date in SUPCheckout' => array(self::NEW_BILLED, array('2026-02-05')),
        );
    }

    /** The date is edited after the rollback has read this order. */
    public function test_a_later_date_written_during_the_rollback_is_held_too(): void {
        $store = self::cut_over_for_real();
        $result = self::with_takeover_order(static function ($order) use ($store) {
            $system = self::official_is_off();
            $system->on_step = static function ($step) use ($order) {
                if ($step === 'options_synced') {
                    $order->external_write(self::NEW_BILLED, array('2026-02-05 00:00:00'));
                }
            };
            return (new Rollback($store, $system))->run();
        });
        self::assertNull($result['error']);

        self::use_table($store, 'legacy');
        self::assert_held_for_good();
    }

    /** SUPCheckout writes the old names only once it is rolled back: a normal change, not a difference. */
    public function test_a_change_after_the_rollback_is_no_difference(): void {
        $store = self::cut_over_for_real();
        self::with_takeover_order(static function ($order) use ($store) {
            $system = self::official_is_off();
            $system->on_step = static function ($step) use ($order) {
                if ($step === 'rolled_back') {
                    $order->external_write(self::BILLED, array('2026-02-05 00:00:00'));
                    $order->external_write('_upay_subscription_status', array('paused'));
                }
            };
            return (new Rollback($store, $system))->run();
        });

        self::assertArrayNotHasKey(self::RECORD, \WC_Order::$saved[self::PARENT]['meta']);
    }

    /** Finalize removes only what is equal, so the difference itself is still there. */
    public function test_finalize_keeps_a_difference_that_no_pass_has_seen(): void {
        $store = self::cut_over_for_real();
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));

        $result = self::with_takeover_order(static function () use ($store) {
            return (new Finalize($store, self::official_is_off()))->run(true);
        });

        self::assertNull($result['error'], (string) json_encode($result));
        self::assertSame('finalized', TakeoverState::get()['status']);
        self::assertSame(array('2026-01-01 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::BILLED]);
        self::use_table($store, 'new');
        self::now('2026-03-10 00:00:00');
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
    }

    /** A takeover writes the date under the old name over the one SUPCheckout has. */
    public function test_a_takeover_that_overwrites_a_later_date_holds_the_subscription(): void {
        self::set_copies(array(self::NEW_BILLED => '2026-02-05 00:00:00'));

        $store = self::cut_over_for_real();

        self::assertSame(array('2026-01-01 00:00:00'), \WC_Order::$saved[self::PARENT]['meta'][self::NEW_BILLED]);
        self::use_table($store, 'new');
        self::assert_held_for_good();
    }

    public function test_a_takeover_that_brings_an_old_copy_up_to_date_holds_nothing(): void {
        self::set_copies(array(self::NEW_BILLED => '2025-12-01 00:00:00', '_supcheckout_subscription_status' => 'paused'));

        self::cut_over_for_real();

        self::assertArrayNotHasKey(self::RECORD, \WC_Order::$saved[self::PARENT]['meta']);
    }

    // -----------------------------------------------------------------

    /** @param string|null $stop_at The process ends when the rollback reaches this step. */
    private static function roll_back(FakeCopyStore $store, ?string $stop_at = null, int &$saves = 0): void {
        $result = self::with_takeover_order(static function ($order) use ($store, $stop_at, &$saves) {
            $system = self::official_is_off();
            $system->on_step = static function ($step) use ($stop_at) {
                if ($step === $stop_at) {
                    throw new \RuntimeException('the process ends here');
                }
            };
            $result = (new Rollback($store, $system))->run();
            $saves = $order->saves;
            return $result;
        });
        self::assertSame($stop_at === null ? null : 'error', $result['error'], (string) json_encode($result));
    }

    /** @param array<string, string|null> $copies */
    private static function set_copies(array $copies): void {
        foreach ($copies as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$key] = $value === null ? array() : array($value);
        }
    }

    private static function now(string $now): void { $GLOBALS['supcheckout_test_engine_now'] = $now; }

    private static function assert_held_for_good(): void {
        for ($run = 0; $run < 3; $run++) {
            self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        }
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'not even the card lookup');
        self::assertSame(array('copies_differ'), array_column(self::claims(), 'hold_reason'));
        $notes = \WC_Order::$saved[self::PARENT]['notes'];
        self::assertCount(1, $notes);
        self::assertStringContainsString('during a switch or a rollback', $notes[0]);
        self::assertStringContainsString('does not continue by itself', $notes[0]);
    }

    /** @return list<array<string, mixed>> */
    private static function claims(): array { return array_values($GLOBALS['wpdb']->rows(CycleClaim::table_name())); }
}
