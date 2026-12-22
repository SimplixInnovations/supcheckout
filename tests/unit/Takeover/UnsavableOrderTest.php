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
 * step stops at it, names it, keeps the store working and finishes on a rerun.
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

    #[DataProvider('save_failures')]
    public function test_m1_a_rollback_stopped_by_an_order_names_it_and_a_rerun_completes(string $failure, array $exceptions): void {
        $this->cut_over();
        self::order_after_switch(8);
        $bad = self::order_after_switch(9);
        self::order_after_switch(10);
        $bad->{$failure} = self::ALWAYS;

        $result = $this->rollback();

        self::assertSame('back_sync_mismatch', $result['error']);
        self::assertSame(array('orders' => 1), $result['report']['back_sync']);
        self::assertSame(array('count' => 1, 'ids' => array(9), 'exceptions' => $exceptions), $result['report']['blocked']['orders']);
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

        $bad->{$failure} = 0;
        $again = $this->rollback();

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertSame(TakeoverState::PREFLIGHT_OK, self::takeover_status());
        self::assertSame('upayments', $bad->get_payment_method());
        self::assertSame(array('m-9'), $bad->persisted_values('UPayments_order_id'));
        self::assertArrayNotHasKey('blocked', $again['report']);
        self::assertCount(1, $GLOBALS['supcheckout_test_log'], 'a run without such an order logs nothing');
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

        self::assertSame('removal_incomplete', $result['error']);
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

    public function test_m3_a_value_that_did_not_arrive_under_the_old_name_keeps_its_copy(): void {
        $this->cut_over();
        $order = self::order(8, 'upayments', array('_supcheckout_provider_order_id' => array('m-8')));
        $order->lose_saves = 1;

        $result = $this->rollback();

        self::assertFalse($result['ok']);
        self::assertSame('back_sync_mismatch', $result['error']);
        self::assertSame(array(8), $result['report']['blocked']['orders']['ids']);
        self::assertSame(array('m-8'), $order->persisted_values('_supcheckout_provider_order_id'));
        self::assertSame(TakeoverState::CUT_OVER, self::takeover_status());

        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array('m-8'), $order->persisted_values('UPayments_order_id'));
        self::assertSame(array(), $order->persisted_values('_supcheckout_provider_order_id'));
    }

    public function test_m3_the_same_for_a_product_and_the_product_is_named(): void {
        $this->cut_over();
        $product = new FakeCrudObject(40, '', array('_supcheckout_disable_subscription' => array('yes')));
        $this->store->products[40] = $product;
        $product->lose_saves = 1;

        $result = $this->rollback();

        self::assertSame('back_sync_mismatch', $result['error']);
        self::assertSame(array(40), $result['report']['blocked']['products']['ids']);
        self::assertSame(array('yes'), $product->persisted_values('_supcheckout_disable_subscription'));
        self::assertTrue($this->rollback()['ok']);
        self::assertSame(array('yes'), $product->persisted_values('_upay_disable_subscription'));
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

        self::assertSame('removal_incomplete', $outcome->reason());
        $blocked = $outcome->data()['result']['report']['blocked'];
        self::assertSame(array('count' => 1, 'ids' => array(7), 'exceptions' => $exceptions), $blocked['orders']);
        self::assertContains('next: ' . $blocked['hint'], $outcome->lines());
        self::assertSame(array('pay'), $bad->persisted_values('_supcheckout_payment_id'));
        self::assertCount(1, $GLOBALS['supcheckout_test_log']);

        $bad->{$failure} = 0;
        self::assertTrue((new Finalize($this->store, $this->system))->run(true)['ok']);
        self::assertSame(array(), $bad->persisted_values('UPayments_PaymentID'));
    }
}
