<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\Cutover;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Tests\Takeover\CutoverTest;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCopyStore;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCrudObject;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCutoverSystem;

/**
 * A held cycle tells the merchant once. It ends by itself only when nothing was ever sent for
 * it and its reason is gone. The gate is forced open here.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OpenCyclesTest extends TestCase {
    private const PARENT = 70;
    private const BILLED = '_upay_last_billed_at';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 200), 'body' => '{"status":true,"data":{"trackId":"track-1"}}');
        CycleClaim::maybe_install();
    }

    public function test_copies_that_differ_give_one_note_and_the_cycle_continues_when_they_agree(): void {
        self::cut_over_parent('2026-01-01 00:00:00', '2026-01-05 00:00:00');
        for ($run = 0; $run < 3; $run++) {
            self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        }
        self::assertCount(1, self::notes());
        self::assertStringContainsString('no charge was sent', self::notes()[0]);
        self::assertStringContainsString('official UPayments plugin', self::notes()[0]);

        self::set_meta(self::BILLED, '2026-01-05 00:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertSame(array('dispatching'), array_column(self::claims(), 'state'));
        self::assertCount(1, self::notes(), 'no second note');
    }

    /** The takeover copied the held row; the released one must not come back with a rollback. */
    public function test_a_released_cycle_leaves_no_row_in_the_other_table(): void {
        self::cut_over_parent('2026-01-01 00:00:00', '2026-01-05 00:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);
        $tables = Keys::tables();
        $db = $GLOBALS['wpdb'];
        $legacy = 'wp_' . array_keys($tables)[0];
        $db->tables[$legacy] = $db->tables[CycleClaim::table_name()];

        self::set_meta(self::BILLED, '2026-02-09 00:00:00');
        self::set_meta(Keys::order_meta()[self::BILLED], '2026-02-09 00:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), $db->rows($legacy));
        self::assertSame(array(), self::claims());
    }

    public function test_a_charge_with_an_unknown_result_gives_one_note_and_is_never_released(): void {
        self::cut_over_parent('2026-01-05 00:00:00', '2026-01-05 00:00:00');
        $GLOBALS['supcheckout_test_http_response'] = new \SUPCheckout_Test_WP_Error();
        \supcheckout_test_renew_gate_open(self::PARENT);
        // The copies differ for a while, and agree again.
        self::set_meta(self::BILLED, '2026-01-06 00:00:00');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::set_meta(self::BILLED, '2026-01-05 00:00:00');
        for ($run = 0; $run < 3; $run++) {
            self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        }

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertSame(array('held'), array_column(self::claims(), 'state'));
        self::assertCount(1, self::notes());
        self::assertStringContainsString('UPayments dashboard', self::notes()[0]);
        self::assertStringContainsString('501', self::notes()[0], 'the reference UPayments shows');
    }

    // --- N2: a copy that is gone does not agree. ---

    /** @param array<string, string|null> $copies Meta key => value; null: the copy is removed. */
    #[DataProvider('no_agreement')]
    public function test_a_copy_that_is_gone_or_unreadable_does_not_release_the_cycle(array $copies): void {
        self::cut_over_parent('2026-01-01 00:00:00', '2026-01-05 00:00:00');
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::set_meta(Keys::order_meta()[self::BILLED], '2026-01-01 00:00:00');
        foreach ($copies as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$key] = $value === null ? array() : array($value);
        }

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertCount(1, self::notes());
    }

    public static function no_agreement(): array {
        return array(
            'no legacy date' => array(array('_upay_last_billed_at' => null)),
            'no SUPCheckout date' => array(array('_supcheckout_last_billed_at' => null)),
            'an empty date' => array(array('_upay_last_billed_at' => '')),
            'no date at all' => array(array('_upay_last_billed_at' => null, '_supcheckout_last_billed_at' => null)),
            'no legacy status' => array(array('_upay_subscription_status' => null)),
            'an attempt in one copy' => array(array('_supcheckout_last_attempt_at' => '2026-02-01 00:00:00')),
        );
    }

    /** @param string $old The date the official plugin's copy has. */
    #[DataProvider('dates_before_a_takeover_change')]
    public function test_a_rollback_never_releases_the_cycle(string $old, string $new): void {
        $store = self::hold_in_a_real_takeover($old, $new);

        $result = self::with_takeover_order(static function () use ($store) {
            return (new Rollback($store, self::official_is_off()))->run();
        });

        // Rollback keeps the date under the old name, says that they differ, and is complete.
        self::assertSame(array(null, 'divergent', 'preflight_ok'), array($result['error'], $result['conflicts'][0]['target'], TakeoverState::get()['status']));
        self::assertSame(array($old), \WC_Order::$saved[self::PARENT]['meta'][self::BILLED], 'the copy that stays');
        self::assertSame(array(), \WC_Order::$saved[self::PARENT]['meta'][Keys::order_meta()[self::BILLED]] ?? array());
        self::assertSame(array('held'), array_column($store->tables['legacy'], 'state'));
        self::use_table($store, 'legacy');
        self::assert_still_held();

        // The next takeover copies the one date that is left: equal copies that prove nothing.
        CutoverTest::state('verified');
        $result = self::with_takeover_order(static function () use ($store) {
            return (new Cutover($store, self::official_is_off()))->run();
        });
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array($old), \WC_Order::$saved[self::PARENT]['meta'][Keys::order_meta()[self::BILLED]]);
        self::use_table($store, 'new');
        self::assert_still_held();
    }

    #[DataProvider('dates_before_a_takeover_change')]
    public function test_finalize_never_releases_the_cycle(string $old, string $new): void {
        $store = self::hold_in_a_real_takeover($old, $new);
        $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
        $state['cut_over_at'] = time() - 31 * 86400;
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
        TakeoverState::flush_cache();

        $result = self::with_takeover_order(static function () use ($store) {
            return (new Finalize($store, self::official_is_off()))->run(false);
        });

        // Finalize keeps the date that differs, reports it, and is complete.
        self::assertSame(array(null, '_upay_last_billed_at', 'finalized'), array($result['error'], $result['kept'][0]['name'], TakeoverState::get()['status']));
        self::use_table($store, 'new');
        self::assert_still_held();
        // Somebody removes the old copy that Finalize kept.
        unset(\WC_Order::$saved[self::PARENT]['meta'][self::BILLED]);
        self::assert_still_held();
    }

    public static function dates_before_a_takeover_change(): array {
        return array(
            'the official plugin billed later' => array('2026-01-05 00:00:00', '2026-01-01 00:00:00'),
            'SUPCheckout has the later date' => array('2026-01-01 00:00:00', '2026-01-05 00:00:00'),
        );
    }

    /** Not certain that nothing was sent: only a person can end it. */
    #[DataProvider('uncertain')]
    public function test_an_uncertain_hold_is_never_released(array $change): void {
        self::cut_over_parent('2026-01-05 00:00:00', '2026-01-05 00:00:00');
        self::renewal_order();
        self::row($change + array('state' => 'held', 'hold_reason' => 'copies_differ', 'provider_order_id' => 'provider-1', 'renewal_order_id' => '501'));

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertCount(1, self::claims());
        self::assertTrue(isset(\WC_Order::$saved[501]), 'the order of a charge that may exist stays');
        self::assertStringContainsString('The result of an automatic renewal charge is not known', self::notes()[0]);
        self::assertStringNotContainsString('no charge was sent', self::notes()[0]);
    }

    /** Both read the held cycle before either has written that the merchant was told. */
    public function test_two_workers_at_the_same_time_give_one_note(): void {
        self::parent();
        self::row(array('state' => 'held', 'hold_reason' => 'result_unknown', 'dispatched_gmt' => '2026-02-05 00:00:00'));
        $second = false;
        $GLOBALS['wpdb']->before_write = static function ($sql) use (&$second) {
            if (!$second && strpos($sql, 'noted_gmt') !== false) {
                $second = true;
                \supcheckout_test_renew_gate_open(self::PARENT);
            }
        };

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertTrue($second);
        self::assertCount(1, self::notes());
    }

    public static function uncertain(): array {
        return array(
            'the request left' => array(array('dispatched_gmt' => '2026-02-05 00:00:00')),
            'a track' => array(array('track_id' => 'track-1')),
            'a payment ID' => array(array('payment_id' => 'p1')),
            'a row of an earlier version' => array(array('hold_reason' => null)),
            'an attempt an earlier version did not finish' => array(array('hold_reason' => 'legacy_attempt')),
        );
    }

    public function test_an_unfinished_attempt_of_an_earlier_version_is_never_released(): void {
        self::parent(array('_upay_last_attempt_at' => '2026-02-05 00:00:00'));
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertStringContainsString('UPayments dashboard', self::notes()[0]);

        unset(\WC_Order::$saved[self::PARENT]['meta']['_upay_last_attempt_at']);
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        self::assertCount(1, self::notes());
    }

    public function test_a_note_that_cannot_be_written_changes_nothing(): void {
        self::cut_over_parent('2026-01-01 00:00:00', '2026-01-05 00:00:00');
        \WC_Order::$refuse_notes = true;

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array('held'), array_column(self::claims(), 'state'));
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
    }

    // --- M4: UPayments needs a name, an email address and a phone number. ---

    #[DataProvider('missing_details')]
    public function test_a_missing_customer_detail_holds_the_cycle_until_it_is_added(array $billing, string $named): void {
        self::parent();
        \WC_Order::$saved[self::PARENT]['address']['billing'] = $billing;
        for ($run = 0; $run < 3; $run++) {
            self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        }

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'not even the card lookup');
        self::assertSame(array(self::PARENT), array_keys(\WC_Order::$saved));
        self::assertCount(1, self::notes());
        self::assertStringContainsString($named, self::notes()[0]);

        \WC_Order::$saved[self::PARENT]['address']['billing'] = array();
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    public static function missing_details(): array {
        return array(
            'name' => array(array('first_name' => '', 'last_name' => ' '), ': name.'),
            'email' => array(array('email' => ''), ': email address.'),
            'not an email' => array(array('email' => 'customer'), ': email address.'),
            'phone' => array(array('phone' => '-'), ': phone number.'),
            'all' => array(array('first_name' => '', 'last_name' => '', 'email' => '', 'phone' => ''), ': name, email address, phone number.'),
        );
    }

    public function test_a_first_name_alone_is_a_name(): void {
        self::parent();
        \WC_Order::$saved[self::PARENT]['address']['billing'] = array('last_name' => '');

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame('Test', json_decode(\supcheckout_test_auto_deduct_posts()[0]['args']['body'], true)['customer']['name']);
    }

    // --- M3: the subscription ended. ---

    #[DataProvider('ended')]
    public function test_a_claim_that_was_never_sent_is_closed_with_its_order(array $row, bool $closed, bool $with_order = true): void {
        self::parent(array('_upay_subscription_status' => 'cancelled'));
        if ($with_order) {
            self::renewal_order();
        }
        self::row($row + array('provider_order_id' => 'provider-1', 'renewal_order_id' => '501'));

        \supcheckout_test_close_ended(self::PARENT);

        self::assertCount($closed ? 0 : 1, self::claims());
        self::assertSame($closed || !$with_order ? array(self::PARENT) : array(self::PARENT, 501), array_keys(\WC_Order::$saved));
    }

    public static function ended(): array {
        $now = gmdate('Y-m-d H:i:s', time() + 60);
        return array(
            'its worker ended' => array(array('state' => 'claimed'), true),
            'its worker may still run' => array(array('state' => 'claimed', 'updated_gmt' => $now), false),
            'held before the request' => array(array('state' => 'held', 'hold_reason' => 'renewal_order'), true),
            'held without an order' => array(array('state' => 'held', 'hold_reason' => 'copies_differ', 'provider_order_id' => null, 'renewal_order_id' => null), true, false),
            'held after the request' => array(array('state' => 'held', 'hold_reason' => 'result_unknown', 'dispatched_gmt' => $now), false),
            'held after the request, for a reason from before it' => array(array('state' => 'held', 'hold_reason' => 'renewal_order', 'dispatched_gmt' => $now), false),
            'held by an earlier version' => array(array('state' => 'held'), false),
            'waiting for its result' => array(array('state' => 'dispatching', 'dispatched_gmt' => $now, 'track_id' => 't'), false),
            'charged' => array(array('state' => 'resolved', 'dispatched_gmt' => $now), false),
        );
    }

    #[DataProvider('not_ended')]
    public function test_a_subscription_that_goes_on_keeps_its_claim(array $meta, string $order_status, int $left): void {
        self::parent($meta);
        \WC_Order::$saved[self::PARENT]['status'] = $order_status;
        self::row(array('state' => 'claimed'));

        \supcheckout_test_close_ended(self::PARENT);

        self::assertCount($left, self::claims());
    }

    public static function not_ended(): array {
        return array(
            'active' => array(array(), 'processing', 1),
            'paused' => array(array('_upay_subscription_status' => 'paused'), 'completed', 1),
            'the first order was refunded' => array(array(), 'refunded', 0),
        );
    }

    public function test_with_the_gate_closed_ending_a_subscription_reads_no_claim(): void {
        self::parent(array('_upay_subscription_status' => 'cancelled'));
        self::row(array('state' => 'claimed'));
        $GLOBALS['wpdb']->log = array();

        \Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler::cancel_after_state_change(wc_get_order(self::PARENT));

        self::assertSame(array(), preg_grep('/%i/', $GLOBALS['wpdb']->log));
        self::assertCount(1, self::claims());
    }

    // -----------------------------------------------------------------

    private static function cut_over_parent(string $old, string $new): void {
        \supcheckout_test_takeover_state(TakeoverState::CUT_OVER);
        self::parent();
        $names = Keys::order_meta();
        foreach (\WC_Order::$saved[self::PARENT]['meta'] as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$names[$key]] = $value;
        }
        self::set_meta(self::BILLED, $old);
        self::set_meta($names[self::BILLED], $new);
        CycleClaim::maybe_install();
    }

    private static function parent(array $meta = array()): void {
        \WC_Order::create(self::PARENT, $meta + array(
            'UPayments_AutoDeduction' => 'no',
            '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
        ));
    }

    private static function renewal_order(): void {
        \WC_Order::create(501, array(
            'UPayments_order_id' => 'provider-1', 'UPayments_ParentOrderID' => (string) self::PARENT, 'UPayments_AutoDeduction' => 'yes',
        ), array('status' => 'on-hold', 'via' => 'supcheckout_renewal'));
    }

    /** The real Cutover, then two dates that differ, then the hold. */
    private static function hold_in_a_real_takeover(string $old, string $new): FakeCopyStore {
        self::parent(array(self::BILLED => $old));
        $GLOBALS['supcheckout_test_options']['woocommerce_upayments_settings'] = array('enabled' => 'yes', 'api_key' => 'test-api-key-123');
        $GLOBALS['supcheckout_test_options']['upayments_token_identity_secret_v2'] = hash('sha256', 'secret');
        CutoverTest::state('verified');
        $store = new FakeCopyStore();
        $store->new_table_exists = true;
        CycleClaim::maybe_install();
        $store->columns = $store->new_columns = array_keys($GLOBALS['wpdb']->tables[CycleClaim::table_name()]['columns']);
        $result = self::with_takeover_order(static function () use ($store) {
            return (new Cutover($store, self::official_is_off()))->run();
        });
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::set_meta(Keys::order_meta()[self::BILLED], $new);
        CycleClaim::maybe_install();
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array('copies_differ'), array_column(self::claims(), 'hold_reason'));
        $store->tables['new'] = $GLOBALS['wpdb']->rows(CycleClaim::table_name());
        return $store;
    }

    private static function official_is_off(): FakeCutoverSystem {
        $system = new FakeCutoverSystem();
        $system->official = null;
        return $system;
    }

    /** Runs a takeover step on the parent, and keeps what it did to the meta. */
    private static function with_takeover_order(callable $step): array {
        $engine_orders = $GLOBALS['supcheckout_test_status_orders'];
        $engine_db = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = $engine_db->store;
        $order = new FakeCrudObject(self::PARENT, 'upayments', \WC_Order::$saved[self::PARENT]['meta']);
        $GLOBALS['supcheckout_test_status_orders'] = array(self::PARENT => $order);
        try {
            return $step();
        } finally {
            $GLOBALS['supcheckout_test_status_orders'] = $engine_orders;
            $GLOBALS['wpdb'] = $engine_db;
            \WC_Order::$saved[self::PARENT]['meta'] = $order->persisted_meta();
        }
    }

    private static function use_table(FakeCopyStore $store, string $which): void {
        CycleClaim::maybe_install();
        $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows'] = $store->tables[$which];
    }

    private static function assert_still_held(): void {
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array('copies_differ'), array_column(self::claims(), 'hold_reason'));
        self::assertCount(1, self::notes());
    }

    private static function set_meta(string $key, string $value): void { \WC_Order::$saved[self::PARENT]['meta'][$key] = array($value); }

    private static function row(array $row): void {
        $table = CycleClaim::table_name();
        $key = str_repeat('a', 64);
        $GLOBALS['wpdb']->tables[$table]['rows'][$key] = $row + array(
            'cycle_key' => $key, 'parent_order_id' => (string) self::PARENT, 'owner_token' => 'other', 'cycle_due_gmt' => '2026-02-05 00:00:00',
            'created_gmt' => '2026-02-05 00:00:00', 'updated_gmt' => '2026-02-05 00:00:00',
        ) + $GLOBALS['wpdb']->tables[$table]['columns'];
    }

    /** @return list<string> */
    private static function notes(): array { return \WC_Order::$saved[self::PARENT]['notes'] ?? array(); }

    /** @return list<array<string, mixed>> */
    private static function claims(): array { return array_values($GLOBALS['wpdb']->rows(CycleClaim::table_name())); }
}
