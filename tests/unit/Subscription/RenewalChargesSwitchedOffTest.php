<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Subscription\RenewalReviewBox;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;

/**
 * Automatic charges, or subscriptions, are switched off after a renewal was charged. That
 * charge is still followed to its end, and the merchant can still work on it. No new charge is
 * sent. A store on which this engine never charged sees no difference.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalChargesSwitchedOffTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;
    private const TICK = 'upay_process_subscriptions';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        require_once dirname(__DIR__, 2) . '/support/recurring-event-stubs.php';
        \supcheckout_test_reset_settlement(self::PARENT);
        $GLOBALS['supcheckout_test_caps'] = array('manage_woocommerce', 'edit_shop_order');
        $GLOBALS['supcheckout_test_cron'][self::TICK . '[]'] = time() + 60;
    }

    /** A charge that was sent, and whose next check was lost. @param array<string, mixed> $change */
    private static function lost_charge(array $change = array()): void {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \supcheckout_test_change_claim($change + array('next_verify_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)));
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();
    }

    /** What an earlier version left: it recorded neither the order it used nor a reason. */
    private static function charge_of_an_earlier_version(string $state): void {
        self::lost_charge(array('state' => $state, 'provider_order_id' => null, 'track_id' => null, 'next_verify_gmt' => null, 'period_end_gmt' => null, 'hold_reason' => null, 'updated_gmt' => '2026-01-01 00:00:00'));
    }

    private static function subscriptions(string $setting): void {
        \update_option('woocommerce_upayments_settings', array('enabled' => 'yes', 'enable_subscriptions' => $setting));
        $GLOBALS['supcheckout_test_gateway_subscriptions'] = $setting;
    }

    private static function has_tick(): bool { return isset($GLOBALS['supcheckout_test_cron'][self::TICK . '[]']); }

    private static function screen(int $order_id = self::PARENT): string {
        ob_start();
        RenewalReviewBox::render(wc_get_order($order_id));
        RenewalReviewBox::render_forms();
        return (string) ob_get_clean();
    }

    /** @return array<string, array{string}> */
    public static function settings(): array { return array('subscriptions on' => array('yes'), 'subscriptions off' => array('no')); }

    #[DataProvider('settings')]
    public function test_the_hourly_tick_follows_a_charge_that_was_sent(string $setting): void {
        self::lost_charge();
        self::subscriptions($setting);

        Scheduler::process();

        self::assertCount(1, \supcheckout_test_settlement_jobs());
        \supcheckout_test_status('CAPTURED', true);
        \supcheckout_test_settle();
        self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), 'the charge of before, and no other');
        self::assertSame(array(RenewalSettlement::JOB), array_values(array_unique(array_column($GLOBALS['supcheckout_as_calls']['scheduled'], 'hook'))), 'and no next charge is queued');
    }

    /** The rest of the hourly tick goes on. */
    public function test_a_table_that_cannot_be_searched_stops_nothing_else(): void {
        $GLOBALS['wpdb'] = new class() {
            /** @var string */
            public $prefix = 'wp_';
        };

        RenewalSettlement::queue_lost();

        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    #[DataProvider('settings')]
    public function test_a_charge_of_an_earlier_version_is_left_as_it_is(string $setting): void {
        self::charge_of_an_earlier_version('dispatching');
        self::subscriptions($setting);
        $before = \supcheckout_test_claim();

        Scheduler::process();

        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
        self::assertSame($before, \supcheckout_test_claim());
        self::assertSame('', self::screen());
    }

    public function test_a_store_without_the_billing_table_is_not_asked_for_it(): void {
        self::subscriptions('no');
        $GLOBALS['wpdb']->tables = array();
        $GLOBALS['wpdb']->log = array();

        Scheduler::process();
        Scheduler::init();
        self::screen();

        self::assertSame(array(), preg_grep('/information_schema/', $GLOBALS['wpdb']->log, PREG_GREP_INVERT));
        self::assertFalse(self::has_tick());
    }

    public function test_the_tick_stays_until_the_sent_charge_has_ended(): void {
        self::lost_charge();
        self::subscriptions('no');

        Scheduler::init();
        self::assertTrue(self::has_tick());

        \supcheckout_test_change_claim(array('state' => 'held', 'hold_reason' => 'result_unknown'));
        Scheduler::init();
        self::assertFalse(self::has_tick(), 'a held charge waits for the merchant, not for the tick');
    }

    public function test_the_tick_goes_when_subscriptions_are_off_and_nothing_was_sent(): void {
        self::subscriptions('no');
        Scheduler::init();
        self::assertFalse(self::has_tick());

        $GLOBALS['supcheckout_test_cron'][self::TICK . '[]'] = time() + 60;
        self::charge_of_an_earlier_version('dispatching');
        Scheduler::init();
        self::assertFalse(self::has_tick());
    }

    /** No event, no question: this runs on every request of a store without subscriptions. */
    public function test_a_store_without_the_tick_runs_no_query_for_it(): void {
        self::subscriptions('no');
        $GLOBALS['supcheckout_test_cron'] = array();
        $GLOBALS['wpdb']->log = array();

        Scheduler::init();

        self::assertSame(array(), $GLOBALS['wpdb']->log);
    }

    public function test_the_merchant_can_still_work_on_it(): void {
        $before = count($GLOBALS['supcheckout_test_hook_calls']);
        RenewalReviewBox::register();
        $hooks = array_column(array_slice($GLOBALS['supcheckout_test_hook_calls'], $before), 1);
        self::assertSame(array('woocommerce_admin_order_data_after_billing_address', 'admin_footer', 'admin_post_supcheckout_renewal_review'), $hooks);

        self::lost_charge();
        self::assertStringContainsString('value="check"', self::screen());
        self::assertStringNotContainsString('value="close"', self::screen(), 'its result can still come');

        \supcheckout_test_change_claim(array('state' => 'held', 'hold_reason' => 'result_unknown'));
        self::assertStringContainsString('value="close"', self::screen());
    }

    public function test_the_order_screen_shows_nothing_new_and_asks_the_table_only_for_a_subscription(): void {
        self::assertSame('', self::screen());

        self::charge_of_an_earlier_version('held');
        self::assertSame('', self::screen(), 'the summary above it already says that a charge is not confirmed');

        \WC_Order::create(90, array());
        $GLOBALS['wpdb']->log = array();
        self::assertSame('', self::screen(90));
        self::assertSame(array(), $GLOBALS['wpdb']->log);
    }

    public function test_a_payment_reported_later_settles_the_held_cycle(): void {
        RenewalSettlement::register();
        self::assertContains('woocommerce_payment_complete', array_column($GLOBALS['supcheckout_test_hook_calls'], 1));

        self::lost_charge(array('state' => 'held', 'hold_reason' => 'result_unknown'));
        RenewalSettlement::after_payment(self::RENEWAL);
        self::assertCount(1, \supcheckout_test_settlement_jobs());

        self::charge_of_an_earlier_version('held');
        RenewalSettlement::after_payment(self::RENEWAL);
        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    /** Runs for every order that is paid: it asks the table only for a renewal order. */
    public function test_the_payment_of_any_other_order_runs_no_query(): void {
        \WC_Order::create(90, array());
        $GLOBALS['wpdb']->log = array();

        RenewalSettlement::after_payment(90);
        RenewalSettlement::after_payment(self::PARENT);

        self::assertSame(array(), $GLOBALS['wpdb']->log);
    }
}
