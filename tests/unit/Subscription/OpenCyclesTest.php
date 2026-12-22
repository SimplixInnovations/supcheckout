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

    /** Not certain that nothing was sent: only a person can end it. */
    #[DataProvider('uncertain')]
    public function test_an_uncertain_hold_is_never_released(array $change): void {
        self::cut_over_parent('2026-01-05 00:00:00', '2026-01-05 00:00:00');
        self::row($change + array('state' => 'held', 'hold_reason' => 'copies_differ'));

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertCount(1, self::claims());
        self::assertStringContainsString('UPayments dashboard', self::notes()[0]);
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
            \WC_Order::create(501, array(
                'UPayments_order_id' => 'provider-1', 'UPayments_ParentOrderID' => (string) self::PARENT, 'UPayments_AutoDeduction' => 'yes',
            ), array('status' => 'on-hold', 'via' => 'supcheckout_renewal'));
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
