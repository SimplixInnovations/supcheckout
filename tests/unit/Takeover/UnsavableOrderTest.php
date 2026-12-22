<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Takeover\BlockedObjects;
use Simplixi\SUPCheckout\Takeover\CliCommands;
use Simplixi\SUPCheckout\Takeover\CopyRunner;
use Simplixi\SUPCheckout\Takeover\Cutover;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\Journal;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\DriverStep;
use Simplixi\SUPCheckout\Takeover\Onboarding\Onboarding;
use Simplixi\SUPCheckout\Takeover\Onboarding\Operation;
use Simplixi\SUPCheckout\Takeover\Onboarding\Outcome;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * One order that cannot be saved, usually because of another plugin's hook: the takeover
 * step names it, keeps its copies, keeps the store working and finishes on a rerun. A
 * rollback gets exactly as far as it did before orders were named.
 *
 * An \Error leaves WooCommerce's save() (`error_saves`); an \Exception is caught by it, so
 * the save only looks successful (`lose_saves`).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UnsavableOrderTest extends TestCase {
    private const ALWAYS = 1000;

    /** @var FakeCopyStore */
    private $store;
    /** @var FakeCutoverSystem */
    private $system;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        Journal::flush_cache();
        CutoverTest::state('verified');
        $this->store = new FakeCopyStore();
        $this->system = new FakeCutoverSystem();
        $this->system->official = null;
        $this->system->installed = array();
        $GLOBALS['supcheckout_test_options']['woocommerce_upayments_settings'] = array('enabled' => 'yes', 'api_key' => 'test-api-key-123');
        $GLOBALS['supcheckout_test_log'] = array();
        eval('function wc_get_logger() { return new class() {
            public function warning(...$arguments) { $GLOBALS["supcheckout_test_log"][] = $arguments; }
        }; }');
    }

    private static function order(int $id, string $method = 'upayments', array $meta = array('UPayments_PaymentID' => array('pay'))): FakeCrudObject {
        $order = new FakeCrudObject($id, $method, $meta);
        $GLOBALS['supcheckout_test_status_orders'][$id] = $order;
        return $order;
    }

    private function cut_over(): void {
        $result = (new Cutover($this->store, $this->system))->run();
        self::assertTrue($result['ok'], (string) json_encode($result));
    }

    /** An order placed after the switch: the rollback has to save it before it can switch back. */
    private static function order_after_switch(int $id): FakeCrudObject {
        return self::order($id, 'supcheckout', array('UPayments_order_id' => array('m-' . $id), '_supcheckout_provider_order_id' => array('m-' . $id)));
    }

    private function rollback(): array {
        return (new Rollback($this->store, $this->system))->run();
    }

    private static function takeover_status(): string {
        TakeoverState::refresh();
        return TakeoverState::get()['status'];
    }

    private static function assertNoPersonalData(array $result): void {
        self::assertStringNotContainsString('Jane', (string) json_encode(array($result, $GLOBALS['supcheckout_test_log'])));
    }

    // --- M1: the rollback names the order. ---

    public static function save_failures(): array {
        return array('error' => array('error_saves', array('TypeError')), 'caught by WooCommerce' => array('lose_saves', array()));
    }

    public function test_m1_a_rollback_stopped_by_an_error_names_the_order_and_a_rerun_completes(): void {
        $this->cut_over();
        self::order_after_switch(8);
        $bad = self::order_after_switch(9);
        self::order_after_switch(10);
        $bad->error_saves = self::ALWAYS;

        $result = $this->rollback();

        self::assertSame('back_sync_mismatch', $result['error']);
        self::assertSame(array('orders' => 1), $result['report']['back_sync']);
        self::assertSame(array('count' => 1, 'ids' => array(9), 'exceptions' => array('TypeError')), $result['report']['blocked']['orders']);
        self::assertStringContainsString('9', $result['report']['blocked']['hint']);
        self::assertSame(TakeoverState::CUT_OVER, self::takeover_status(), 'never past such an order');
        self::assertFalse(Quiesce::is_active($this->system->now));
        self::assertSame('supcheckout', $bad->get_payment_method());
        self::assertTrue(Keys::is_our_gateway('supcheckout'));
        self::assertTrue(Keys::is_our_gateway('upayments'));
        self::assertNoPersonalData($result);
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);
        self::assertStringContainsString('back_sync_mismatch', $GLOBALS['supcheckout_test_log'][0][0]);
        self::assertStringContainsString('9', $GLOBALS['supcheckout_test_log'][0][0]);
        self::assertSame('supcheckout-takeover', $GLOBALS['supcheckout_test_log'][0][1]['source']);

        $bad->error_saves = 0;
        $again = $this->rollback();

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertSame(TakeoverState::PREFLIGHT_OK, self::takeover_status());
        self::assertSame('upayments', $bad->get_payment_method());
        self::assertSame(array('m-9'), $bad->persisted_values('UPayments_order_id'));
        self::assertArrayNotHasKey('blocked', $again['report']);
        self::assertCount(1, $GLOBALS['supcheckout_test_log'], 'a run without such an order logs nothing');
    }

    public function test_m1_a_save_that_only_looks_successful_never_stops_the_switch_back(): void {
        self::order(7);
        $this->cut_over();
        self::order_after_switch(8);
        $bad = self::order_after_switch(9);
        self::order_after_switch(10);
        $bad->lose_saves = self::ALWAYS;

        for ($run = 1; $run <= 2; $run++) {
            $result = $this->rollback();

            self::assertSame('removal_unsettled', $result['error'], "run $run");
            self::assertSame(TakeoverState::ROLLED_BACK, self::takeover_status());
            self::assertSame(array('count' => 1, 'ids' => array(9), 'exceptions' => array()), $result['report']['blocked']['orders']);
            self::assertCount($run, $GLOBALS['supcheckout_test_log']);
            self::assertTrue(Keys::is_our_gateway($bad->get_payment_method()), 'its payment is recorded meanwhile');
            self::assertSame(array('m-9'), $bad->persisted_values('_supcheckout_provider_order_id'));
            self::assertOrdersAreCleanedUp(array(7, 8, 10));
        }

        $bad->lose_saves = 0;
        self::assertTrue($this->rollback()['ok']);
        self::assertSame(TakeoverState::PREFLIGHT_OK, self::takeover_status());
        self::assertOrdersAreCleanedUp(array(7, 8, 9, 10));
    }

    private static function assertOrdersAreCleanedUp(array $ids): void {
        $new_keys = array_merge(array_values(Keys::order_meta()), Keys::takeover_markers());
        foreach ($ids as $id) {
            $order = $GLOBALS['supcheckout_test_status_orders'][$id];
            self::assertSame('upayments', $order->get_payment_method(), "order $id");
            foreach ($new_keys as $key) {
                self::assertSame(array(), $order->persisted_values($key), "order $id $key");
            }
        }
    }

    public function test_m1_the_clean_up_goes_on_past_every_order_it_cannot_save_and_names_them_together(): void {
        for ($id = 1; $id <= 120; $id++) {
            self::order($id);
        }
        $this->cut_over();
        $bad = array(3 => 'error_saves', 4 => 'lose_saves', 60 => 'error_saves', 119 => 'lose_saves');
        $this->system->on_step = static function ($step) use ($bad) {
            foreach ($step === 'rolled_back' ? $bad : array() as $id => $failure) {
                $GLOBALS['supcheckout_test_status_orders'][$id]->{$failure} = self::ALWAYS;
            }
        };

        $result = $this->rollback();

        self::assertSame('removal_incomplete', $result['error']);
        self::assertSame(array('count' => 4, 'ids' => array_keys($bad), 'exceptions' => array('TypeError')), $result['report']['blocked']['orders']);
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);
        self::assertOrdersAreCleanedUp(array_diff(range(1, 120), array_keys($bad)));
        self::assertFalse(get_option(Keys::SETTINGS_OPTION, false), 'the later phases ran too');

        $this->system->on_step = null;
        foreach ($bad as $id => $failure) {
            $GLOBALS['supcheckout_test_status_orders'][$id]->{$failure} = 0;
        }
        self::assertTrue($this->rollback()['ok']);
        self::assertOrdersAreCleanedUp(range(1, 120));
    }

    public function test_m1_a_clean_up_that_is_cut_into_many_runs_still_names_every_order(): void {
        for ($id = 1; $id <= 120; $id++) {
            self::order($id);
        }
        $this->cut_over();
        $budgeted = new FakeBudgetedSystem();
        $budgeted->official = null;
        $budgeted->installed = array();
        $budgeted->now = $this->system->now;
        $budgeted->spent = static function () use ($budgeted) {
            return $budgeted->budget_checks % 3 === 0;
        };
        $budgeted->on_step = static function ($step) {
            foreach ($step === 'rolled_back' ? array(3, 119) : array() as $id) {
                $GLOBALS['supcheckout_test_status_orders'][$id]->lose_saves = self::ALWAYS;
            }
        };
        $runs = 0;
        do {
            $result = (new Rollback($this->store, $budgeted))->run();
            $budgeted->now += 60;
            if ($result['error'] === 'yielded') {
                self::assertArrayNotHasKey('blocked', $result['report'], 'a pause is not a stop');
            }
        } while ($result['error'] === 'yielded' && ++$runs < 100);

        self::assertGreaterThan(5, $runs);
        self::assertSame('removal_unsettled', $result['error']);
        self::assertSame(array(3, 119), $result['report']['blocked']['orders']['ids']);
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);
    }

    public function test_m1_an_order_that_fails_once_in_the_clean_up_does_not_need_a_rerun(): void {
        $bad = self::order(7);
        $this->cut_over();
        $this->system->on_step = static function ($step) use ($bad) {
            $bad->error_saves = $step === 'rolled_back' ? 1 : $bad->error_saves;
        };
        self::assertTrue($this->rollback()['ok']);
        self::assertOrdersAreCleanedUp(array(7));
        self::assertSame(array(), $GLOBALS['supcheckout_test_log']);
    }

    public function test_m1_the_list_is_bounded_and_the_total_is_kept(): void {
        $this->cut_over();
        for ($id = 101; $id <= 125; $id++) {
            self::order_after_switch($id)->error_saves = self::ALWAYS;
        }

        $blocked = $this->rollback()['report']['blocked'];

        self::assertSame(25, $blocked['orders']['count']);
        self::assertSame(range(101, 100 + BlockedObjects::LIST_LIMIT), $blocked['orders']['ids']);
        self::assertSame(array('TypeError'), $blocked['orders']['exceptions']);
        self::assertStringContainsString('25', $blocked['hint']);
        self::assertLessThan(500, strlen($blocked['hint']), 'a longer text is cut in the stored operation');
    }

    #[DataProvider('save_failures')]
    public function test_m1_a_clean_up_stopped_by_an_order_names_it_and_a_rerun_completes(string $failure, array $exceptions): void {
        $bad = self::order(7);
        $this->cut_over();
        $this->system->on_step = static function ($step) use ($bad, $failure) {
            if ($step === 'rolled_back') {
                $bad->{$failure} = self::ALWAYS;
            }
        };

        $result = $this->rollback();

        self::assertSame($exceptions === array() ? 'removal_unsettled' : 'removal_incomplete', $result['error']);
        self::assertSame(array('count' => 1, 'ids' => array(7), 'exceptions' => $exceptions), $result['report']['blocked']['orders']);
        self::assertSame(TakeoverState::ROLLED_BACK, self::takeover_status());
        self::assertNoPersonalData($result);
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);

        $bad->{$failure} = 0;
        $this->system->on_step = null;
        self::assertTrue($this->rollback()['ok']);
        self::assertSame(TakeoverState::PREFLIGHT_OK, self::takeover_status());
        self::assertSame(array('pay'), $bad->persisted_values('UPayments_PaymentID'));
        self::assertSame(array(), $bad->persisted_values('_supcheckout_payment_id'));
    }

    public function test_m1_an_order_held_by_a_payment_is_named_as_such(): void {
        $this->cut_over();
        self::order_after_switch(8);
        $token = OrderLock::acquire(8);

        $blocked = $this->rollback()['report']['blocked'];

        self::assertSame(array(8), $blocked['locked_orders']['ids']);
        self::assertArrayNotHasKey('orders', $blocked);
        self::assertStringContainsString('payment in progress', $blocked['hint']);
        OrderLock::release(8, $token);
        self::assertTrue($this->rollback()['ok']);
    }

    private function onboarding(): Onboarding {
        return new Onboarding(static function () {
            return array('blocking' => array(), 'warnings' => array(), 'facts' => array());
        }, $this->store, $this->system, new FakeStaleClaimStore());
    }

    public function test_m1_the_command_line_and_the_onboarding_operation_say_it_too(): void {
        $this->cut_over();
        self::order_after_switch(9)->error_saves = self::ALWAYS;
        $out = array();
        $cli = new CliCommands(static function () {
            return array('blocking' => array(), 'warnings' => array(), 'facts' => array());
        }, $this->store, $this->system, new FakeStaleClaimStore(), static function ($line) use (&$out) {
            $out[] = $line;
        }, static function () {
            return true;
        });

        self::assertSame(Outcome::MISMATCH, $cli->rollback(true));
        $next = array_values(preg_grep('/^next: /', $out));
        self::assertCount(1, $next, implode("\n", $out));
        self::assertStringContainsString('9 (1 in total)', $next[0]);
        self::assertStringContainsString('TypeError', $next[0]);

        $result = $this->tick(Operation::KIND_ROLLBACK, 'rewind');
        self::assertSame(array('failed', 'back_sync_mismatch', substr($next[0], 6)), array($result['outcome'], $result['error'], $result['hint']));
        self::assertSame(array(9), $result['report']['result']['report']['blocked']['orders']['ids']);
    }

    public function test_an_open_clean_up_says_first_that_the_store_is_switched_back(): void {
        self::order(7);
        $this->cut_over();
        $bad = self::order_after_switch(8);
        $other = self::order_after_switch(9);
        $bad->lose_saves = $other->lose_saves = self::ALWAYS;
        $said = 'The store is back on the UPayments gateway settings; 2 orders still need cleaning up.';

        $outcome = $this->onboarding()->rewind(Rollback::MODE_ROLLBACK, $this->system);

        self::assertSame(array(Outcome::BUSY, 'removal_unsettled'), array($outcome->code(), $outcome->reason()));
        self::assertSame($said, $outcome->lines()[0], 'WP-CLI prints it first');
        self::assertStringNotContainsString('rollback stopped', $outcome->message());
        self::assertStringContainsString('removal_unsettled', $outcome->message());
        self::assertSame($said, $outcome->data()['result']['report']['switched_back']);

        $result = $this->tick(Operation::KIND_ROLLBACK, 'rewind', DriverStep::MAX_BUSY_RETRIES);
        self::assertStringStartsWith($said . ' Orders that could not be saved: 8, 9', $result['hint']);

        $other->lose_saves = 0;
        $one = $this->rollback();
        self::assertSame('The store is back on the UPayments gateway settings; 1 order still needs cleaning up.', $one['report']['switched_back']);
        $bad->lose_saves = 0;
        self::assertArrayNotHasKey('switched_back', $this->rollback()['report']);
    }

    public function test_only_a_finished_switch_back_is_reported_as_one(): void {
        $this->cut_over();
        $bad = self::order_after_switch(9);
        $bad->error_saves = self::ALWAYS;
        self::assertArrayNotHasKey('switched_back', $this->rollback()['report'], 'an Error stopped it before the switch back');
        $bad->error_saves = 0;

        $this->system->on_step = static function ($step) {
            if ($step === 'rolled_back') {
                OrderLock::acquire(9);
            }
        };
        $busy = $this->rollback();
        self::assertSame('removal_busy', $busy['error']);
        self::assertSame('The store is back on the UPayments gateway settings; only the clean-up is still open.', $busy['report']['switched_back'], 'no number while the clean-up has not seen every order');
    }

    private function tick(string $kind, string $phase, int $busy_retries = 0): array {
        $system = new FakeBudgetedSystem();
        $system->official = null;
        $system->now = $this->system->now;
        $none = static function () {
            return array('ok' => true, 'checks' => array());
        };
        $step = new DriverStep($this->onboarding(), $system, $none, $none, 'time');
        return $step->tick(array('kind' => $kind, 'phase' => $phase, 'busy_retries' => $busy_retries));
    }

    public function test_m1_an_operation_tries_a_hidden_failure_again_and_names_the_order_at_the_end(): void {
        $bad = self::order(7);
        $this->cut_over();
        $this->system->on_step = static function ($step) use ($bad) {
            $bad->lose_saves = $step === 'rolled_back' ? self::ALWAYS : $bad->lose_saves;
        };
        $this->rollback();

        self::assertNotSame('failed', $this->tick(Operation::KIND_ROLLBACK, 'rewind')['outcome'], 'tried again by itself, as before');
        $result = $this->tick(Operation::KIND_ROLLBACK, 'rewind', DriverStep::MAX_BUSY_RETRIES);
        self::assertSame('failed', $result['outcome']);
        self::assertStringContainsString('7 (1 in total)', $result['hint']);
    }

    public function test_m1_an_operation_that_waited_for_a_locked_order_names_it_at_the_end(): void {
        self::order(7);
        $this->cut_over();
        $this->system->on_step = static function ($step) {
            if ($step === 'rolled_back') {
                throw new \RuntimeException('killed');
            }
        };
        $this->rollback();
        self::assertSame(TakeoverState::ROLLED_BACK, self::takeover_status());
        OrderLock::acquire(7);

        $result = $this->tick(Operation::KIND_ROLLBACK, 'rewind', DriverStep::MAX_BUSY_RETRIES);

        self::assertSame(array('failed', 'busy'), array($result['outcome'], $result['error']));
        self::assertStringContainsString('payment in progress', $result['hint']);
        self::assertStringContainsString('7 (1 in total)', $result['hint']);
    }

    // --- M2: the other gateway name while rolled back. ---

    public function test_m2_a_rolled_back_store_owns_both_gateway_names_until_the_clean_up_is_done(): void {
        CutoverTest::state('rolled_back');
        self::assertTrue(Keys::is_our_gateway('supcheckout'));
        self::assertTrue(Keys::is_our_gateway('upayments'));
        self::assertFalse(Keys::is_our_gateway('bacs'));
        self::assertSame(array('upayments', 'supcheckout'), Keys::payment_method_query(), 'the lost-payment lookup and the sweep find it');
        self::assertSame('upayments', Keys::gateway_id(), 'new orders keep the old name');
        foreach (array('idle', 'preflight_ok', 'copying', 'verified') as $status) {
            CutoverTest::state($status);
            self::assertFalse(Keys::is_our_gateway('supcheckout'), $status);
            self::assertSame('upayments', Keys::payment_method_query(), $status);
        }
    }

    // --- M3: a value that never arrived keeps its copy. ---

    public function test_m3_a_value_that_was_not_saved_once_is_moved_by_the_same_run(): void {
        $this->cut_over();
        $order = self::order(8, 'upayments', array('_supcheckout_provider_order_id' => array('m-8')));
        $order->lose_saves = 1;

        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array('m-8'), $order->persisted_values('UPayments_order_id'));
        self::assertSame(array(), $order->persisted_values('_supcheckout_provider_order_id'));
    }

    /**
     * The save that moves the value is lost, and the next one works: the back-sync and one move
     * (2), or the back-sync, both moves of the first pass and one of the rescan (4).
     */
    #[DataProvider('lost_saves_before_one_that_works')]
    public function test_m3_the_copy_stays_until_the_moved_value_is_read_back(int $lost): void {
        $this->cut_over();
        $order = self::order(8, 'upayments', array('_supcheckout_provider_order_id' => array('m-8')));
        $order->lose_saves = $lost;

        self::assertTrue($this->rollback()['ok']);
        self::assertSame(0, $order->lose_saves);
        self::assertSame(array('m-8'), $order->persisted_values('UPayments_order_id'), 'the only copy was removed');
        self::assertSame(array(), $order->persisted_values('_supcheckout_provider_order_id'));
    }

    public static function lost_saves_before_one_that_works(): array {
        return array('2 lost saves' => array(2), '4 lost saves' => array(4));
    }

    public static function save_failures_in_the_clean_up(): array {
        return array('error' => array('error_saves'), 'caught by WooCommerce' => array('lose_saves'));
    }

    #[DataProvider('save_failures_in_the_clean_up')]
    public function test_m3_a_value_that_cannot_be_saved_keeps_its_copy_until_a_rerun_moves_it(string $failure): void {
        $this->cut_over();
        $order = self::order(8, 'upayments', array('_supcheckout_provider_order_id' => array('m-8')));
        $order->lose_saves = 1;
        $this->system->on_step = static function ($step) use ($order, $failure) {
            if ($step === 'rolled_back') {
                $order->lose_saves = 0;
                $order->{$failure} = self::ALWAYS;
            }
        };

        $result = $this->rollback();

        self::assertSame($failure === 'lose_saves' ? 'removal_unsettled' : 'removal_incomplete', $result['error']);
        self::assertSame(array(8), $result['report']['blocked']['orders']['ids']);
        self::assertSame(TakeoverState::ROLLED_BACK, self::takeover_status());
        self::assertSame(array('m-8'), $order->persisted_values('_supcheckout_provider_order_id'));

        $this->system->on_step = null;
        $order->{$failure} = 0;
        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array('m-8'), $order->persisted_values('UPayments_order_id'));
        self::assertSame(array(), $order->persisted_values('_supcheckout_provider_order_id'));
    }

    public function test_m3_the_same_for_a_product_and_the_product_is_named(): void {
        $this->cut_over();
        $product = new FakeCrudObject(40, '', array('_supcheckout_disable_subscription' => array('yes')));
        $this->store->products[40] = $product;
        $product->lose_saves = self::ALWAYS;

        $result = $this->rollback();

        self::assertSame(array('removal_unsettled', TakeoverState::ROLLED_BACK), array($result['error'], self::takeover_status()));
        self::assertSame(array(40), $result['report']['blocked']['products']['ids']);
        self::assertSame(array('yes'), $product->persisted_values('_supcheckout_disable_subscription'));
        $product->lose_saves = 0;
        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array('yes'), $product->persisted_values('_upay_disable_subscription'));
        self::assertSame(array(), $product->persisted_values('_supcheckout_disable_subscription'));
    }

    public function test_m3_a_newer_value_written_at_the_same_time_stops_nothing_and_stays(): void {
        $this->cut_over();
        $order = self::order(8, 'upayments', array('_supcheckout_provider_order_id' => array('m-8')));
        $order->on_saved = static function (FakeCrudObject $order) {
            if ($order->persisted_values('UPayments_order_id') === array('m-8')) {
                $order->external_write('UPayments_order_id', array('m-8-newer'));
            }
        };

        $result = $this->rollback();

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array('m-8-newer'), $order->persisted_values('UPayments_order_id'));
        self::assertSame(array(), $order->persisted_values('_supcheckout_provider_order_id'));
    }

    public function test_m3_a_copy_written_again_during_the_clean_up_check_stops_nothing(): void {
        $order = self::order(7);
        $this->cut_over();
        $late = 0;
        $this->system->on_step = static function ($step) use ($order, &$late) {
            if ($step === 'copies_removed') {
                $order->external_write('_supcheckout_payment_id', array('late'));
                $order->on_saved = static function (FakeCrudObject $order) use (&$late) {
                    if (++$late === 1) {
                        $order->external_write('_supcheckout_payment_id', array('later'));
                    }
                };
            }
        };

        $result = $this->rollback();

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(2, $late);
        self::assertOrdersAreCleanedUp(array(7));
    }

    public function test_m3_a_value_deleted_after_the_switch_back_is_not_brought_back(): void {
        $order = self::order(7, 'upayments', array('UPayments_PaymentID' => array('pay'), '_simplixpay_upayments_secondary_pending_v1' => array('x')));
        $this->cut_over();
        $this->system->on_step = static function ($step) use ($order) {
            if ($step === 'rolled_back') {
                Keys::delete_order_meta($order, '_simplixpay_upayments_secondary_pending_v1');
                $order->save();
            }
        };

        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array(), $order->persisted_values('_simplixpay_upayments_secondary_pending_v1'));
        self::assertOrdersAreCleanedUp(array(7));
    }

    public function test_m3_an_abort_never_fills_an_old_name_from_a_copy(): void {
        $order = self::order(7);
        \Simplixi\SUPCheckout\Takeover\OrderCopier::copy($order, false);
        self::assertSame(array('pay'), $order->persisted_values('_supcheckout_payment_id'));
        $order->external_write('UPayments_PaymentID', array());

        $result = (new Rollback($this->store, $this->system))->abort();

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
        self::assertSame(array(), $order->persisted_values('_supcheckout_payment_id'));
    }

    // --- The forward switch and Finalize. ---

    #[DataProvider('save_failures')]
    public function test_a_switch_stopped_by_an_order_names_it_leaves_the_store_and_completes_later(string $failure, array $exceptions): void {
        self::order(6);
        $bad = self::order(7);
        $bad->{$failure} = self::ALWAYS;

        $outcome = $this->onboarding()->cutover();

        self::assertSame(array('verify_mismatch', TakeoverState::VERIFIED), array($outcome->reason(), self::takeover_status()));
        $blocked = $outcome->data()['result']['report']['blocked'];
        self::assertSame(array('count' => 1, 'ids' => array(7), 'exceptions' => $exceptions), $blocked['orders']);
        self::assertContains('next: ' . $blocked['hint'], $outcome->lines());
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);
        self::assertSame(array('pay'), $bad->persisted_values('UPayments_PaymentID'));
        self::assertSame($blocked['hint'], $this->tick(Operation::KIND_SWITCH, 'cutover')['hint']);

        $bad->{$failure} = 0;
        $this->cut_over();
        self::assertSame(array('pay'), $bad->persisted_values('_supcheckout_payment_id'));
    }

    #[DataProvider('save_failures')]
    public function test_a_copy_stopped_by_an_order_names_it(string $failure, array $exceptions): void {
        CutoverTest::state('preflight_ok');
        self::order(6);
        $bad = self::order(7);
        $bad->{$failure} = self::ALWAYS;
        self::assertTrue(CopyRunner::begin());
        do {
            $status = (new CopyRunner($this->store))->run();
        } while ($status === CopyRunner::CONTINUE_RUN);

        $outcome = $this->onboarding()->copy_result();

        self::assertSame(CopyRunner::MISMATCH, $status);
        self::assertSame(array('count' => 1, 'ids' => array(7), 'exceptions' => $exceptions), $outcome->data()['blocked']['orders']);
        self::assertContains('next: ' . $outcome->data()['blocked']['hint'], $outcome->lines());
        self::assertSame($outcome->data()['blocked']['hint'], $this->tick(Operation::KIND_SWITCH, 'copy')['hint']);
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);

        $bad->{$failure} = 0;
        self::assertTrue(CopyRunner::begin());
        self::assertSame(0, TakeoverState::get()['blocked']['orders']['count'], 'a new copy starts clean');
    }

    #[DataProvider('save_failures')]
    public function test_a_finalize_stopped_by_an_order_names_it_and_a_rerun_completes(string $failure, array $exceptions): void {
        $bad = self::order(7);
        $this->cut_over();
        $bad->{$failure} = self::ALWAYS;

        $outcome = $this->onboarding()->finalize(true);

        self::assertSame($exceptions === array() ? 'removal_unsettled' : 'removal_incomplete', $outcome->reason());
        $blocked = $outcome->data()['result']['report']['blocked'];
        self::assertSame(array('count' => 1, 'ids' => array(7), 'exceptions' => $exceptions), $blocked['orders']);
        self::assertContains('next: ' . $blocked['hint'], $outcome->lines());
        self::assertSame(array('pay'), $bad->persisted_values('_supcheckout_payment_id'));
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);

        $bad->{$failure} = 0;
        self::assertTrue((new Finalize($this->store, $this->system))->run(true)['ok']);
        self::assertSame(array(), $bad->persisted_values('UPayments_PaymentID'));
    }

    public function test_a_finalize_goes_on_past_every_order_it_cannot_save(): void {
        for ($id = 1; $id <= 60; $id++) {
            self::order($id);
        }
        $this->cut_over();
        $bad = array(2 => 'error_saves', 3 => 'lose_saves', 59 => 'error_saves');
        foreach ($bad as $id => $failure) {
            $GLOBALS['supcheckout_test_status_orders'][$id]->{$failure} = self::ALWAYS;
        }

        for ($run = 1; $run <= 2; $run++) {
            $result = (new Finalize($this->store, $this->system))->run(true);

            self::assertSame('removal_incomplete', $result['error']);
            self::assertSame(array('count' => 3, 'ids' => array(2, 3, 59), 'exceptions' => array('TypeError')), $result['report']['blocked']['orders']);
            for ($id = 1; $id <= 60; $id++) {
                $order = $GLOBALS['supcheckout_test_status_orders'][$id];
                self::assertSame(isset($bad[$id]) ? array('pay') : array(), $order->persisted_values('UPayments_PaymentID'), "order $id");
                self::assertSame(array('pay'), $order->persisted_values('_supcheckout_payment_id'), "order $id");
            }
        }
        foreach ($bad as $id => $failure) {
            $GLOBALS['supcheckout_test_status_orders'][$id]->{$failure} = 0;
        }
        self::assertTrue((new Finalize($this->store, $this->system))->run(true)['ok']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_status_orders'][59]->persisted_values('UPayments_PaymentID'));
    }
}
