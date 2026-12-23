<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\RenewalReviewBox;

/** The held renewal on the order screen, and the form behind it. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalReviewBoxTest extends TestCase {
    private const PARENT = 70;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
        $GLOBALS['supcheckout_test_caps'] = array('manage_woocommerce', 'edit_shop_order');
        $_GET = $_POST = $_REQUEST = array();
    }

    private static function held(string $reason = 'result_unknown', array $change = array()): string {
        \supcheckout_test_renew_gate_open(self::PARENT);
        \supcheckout_test_change_claim($change + array('state' => 'held', 'hold_reason' => $reason, 'noted_gmt' => '2026-02-02 00:00:00'));
        return (string) \supcheckout_test_claim()['cycle_key'];
    }

    private static function screen(): string {
        ob_start();
        RenewalReviewBox::render(wc_get_order(self::PARENT));
        RenewalReviewBox::render_forms();
        return (string) ob_get_clean();
    }

    /** @param array<string, string> $change */
    private static function submit(string $cycle_key, string $decision, array $change = array()): string {
        $_POST = $change + array(
            'order_id' => (string) self::PARENT,
            'cycle_key' => $cycle_key,
            'decision' => $decision,
            'confirm' => 'yes',
            '_supcheckout_nonce' => 'nonce:supcheckout_renewal_review_' . $cycle_key,
        );
        $_REQUEST = $_POST;
        try {
            RenewalReviewBox::handle();
        } catch (\SUPCheckout_Test_Redirect $redirect) {
            return 'redirect:' . $redirect->location;
        } catch (\RuntimeException $stop) {
            return $stop->getMessage() === 'nonce_invalid' ? 'nonce refused' : 'refused';
        }
        return 'no answer';
    }

    public function test_the_box_says_what_happened_and_what_closing_means(): void {
        $key = self::held();

        $screen = self::screen();

        self::assertStringContainsString('The result of an automatic renewal charge is not known', $screen);
        self::assertStringContainsString('track-1', $screen);
        self::assertStringContainsString('value="check"', $screen);
        self::assertStringContainsString('value="close"', $screen);
        self::assertStringContainsString('name="confirm"', $screen);
        self::assertStringContainsString(gmdate('Y-m-01', (int) strtotime(gmdate('Y-m-15') . ' +1 month')), $screen, 'the first date with a charge again');
        // The order form is around the box: a form inside it would be dropped by the browser.
        self::assertSame(1, substr_count($screen, '<form'));
        self::assertGreaterThan(strpos($screen, 'value="close"'), strpos($screen, '<form'));
        self::assertStringContainsString('name="cycle_key" value="' . $key . '"', $screen);
        self::assertStringNotContainsString('card-A', $screen);
    }

    public function test_a_payment_that_was_not_saved_cannot_be_closed(): void {
        self::held('not_saved');

        $screen = self::screen();

        self::assertStringContainsString('value="check"', $screen);
        self::assertStringNotContainsString('value="close"', $screen);
    }

    public function test_a_cycle_that_sent_nothing_has_nothing_to_check(): void {
        $GLOBALS['supcheckout_test_engine_now'] = '2026-05-10 00:00:00';
        \supcheckout_test_renew_gate_open(self::PARENT);

        $screen = self::screen();

        self::assertStringNotContainsString('value="check"', $screen);
        self::assertStringContainsString('value="close"', $screen);
        self::assertStringContainsString('At least one whole billing period passed', $screen);
    }

    public function test_both_copies_are_shown_when_they_differed(): void {
        \WC_Order::$saved[self::PARENT]['meta']['_supcheckout_billing_copies_differed_v1'] = array('{"_upay_subscription_status":[["active"],["cancelled"]],"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 <b>x"]]}');
        \supcheckout_test_renew_gate_open(self::PARENT);

        $screen = self::screen();

        self::assertStringContainsString('cancelled', $screen);
        self::assertStringContainsString('2026-02-05 &lt;b&gt;x', $screen);
        self::assertStringContainsString('did not cancel', $screen, 'the merchant confirms it');
    }

    public function test_a_charge_that_is_being_checked_can_be_asked_about(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null));

        $screen = self::screen();

        self::assertStringContainsString('value="check"', $screen);
        self::assertStringNotContainsString('value="close"', $screen);
    }

    public function test_a_subscription_without_an_open_cycle_shows_nothing(): void {
        self::assertSame('', self::screen());
    }

    public function test_only_a_store_manager_sees_the_box(): void {
        self::held();
        $GLOBALS['supcheckout_test_caps'] = array('edit_shop_order');

        self::assertSame('', self::screen());
    }

    public function test_a_table_that_cannot_be_read_does_not_break_the_screen(): void {
        self::held();
        unset($GLOBALS['wpdb']->tables[CycleClaim::table_name()]);

        self::assertSame('', self::screen());
    }

    /** Anybody can put a result into a link to the order screen. */
    public function test_no_result_is_shown_on_an_order_without_a_renewal(): void {
        $_GET['supcheckout_renewal'] = 'paid';
        self::assertSame('', self::screen());

        self::held();
        self::assertStringContainsString('role="status"', self::screen(), 'the renewal is still on hold');
        \supcheckout_test_change_claim(array('state' => 'resolved'));
        self::assertStringContainsString('The renewal is paid.', self::screen());
        self::assertStringNotContainsString('renewal order is paid', self::screen());
        $_GET['supcheckout_renewal'] = 'not_asked';
        self::assertStringContainsString('could not ask UPayments', self::screen());

        unset($GLOBALS['wpdb']->tables[CycleClaim::table_name()]);
        self::assertSame('', self::screen());
    }

    /** One claim, and it has ended: the screen shows nothing but the result. */
    private static function settled(): void {
        self::held('result_unknown', array('state' => 'resolved'));
    }

    public function test_the_result_is_shown_after_the_click(): void {
        self::settled();
        $_GET['supcheckout_renewal'] = 'closed';
        self::assertStringContainsString('role="status"', self::screen());

        $_GET['supcheckout_renewal'] = '<script>';
        self::assertSame('', self::screen());

        $_GET['supcheckout_renewal'] = array('closed');
        self::assertSame('', self::screen());
    }

    public function test_every_result_has_a_text(): void {
        self::settled();
        foreach ((new \ReflectionClass(\Simplixi\SUPCheckout\Subscription\RenewalReview::class))->getConstants() as $result) {
            $_GET['supcheckout_renewal'] = $result;
            self::assertStringContainsString('role="status"', self::screen(), $result);
        }
        $_GET['supcheckout_renewal'] = 'not_confirmed';
        self::assertStringContainsString('role="status"', self::screen());
    }

    /** The merchant must know that UPayments did not say so. */
    public function test_closing_without_a_clear_answer_says_so(): void {
        self::settled();
        foreach (array('closed' => false, 'partly_closed' => false, 'closed_unconfirmed' => true, 'partly_closed_unconfirmed' => true) as $result => $is_said) {
            $_GET['supcheckout_renewal'] = $result;
            $screen = self::screen();
            self::assertStringContainsString('closed without a payment', $screen);
            self::assertSame($is_said, strpos($screen, 'UPayments did not confirm this') !== false, $result);
            self::assertSame(strpos($result, 'partly') === 0, strpos($screen, 'not everything could be saved') !== false, $result);
        }
    }

    public function test_a_confirmed_click_closes_the_cycle(): void {
        $key = self::held();

        self::assertSame('redirect:https://store.test/edit/70?supcheckout_renewal=closed_unconfirmed', self::submit($key, 'close'));

        self::assertSame('resolved', \supcheckout_test_claim()['state']);
        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), 'only the first charge');
    }

    public function test_a_check_needs_no_confirmation(): void {
        $key = self::held();
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame('redirect:https://store.test/edit/70?supcheckout_renewal=paid', self::submit($key, 'check', array('confirm' => '')));
    }

    public static function refused(): array {
        return array(
            'no confirmation' => array(array('confirm' => ''), null, 'redirect:https://store.test/edit/70?supcheckout_renewal=not_confirmed'),
            'a wrong nonce' => array(array('_supcheckout_nonce' => 'nonce:supcheckout_renewal_review_other'), null, 'nonce refused'),
            'no nonce' => array(array('_supcheckout_nonce' => ''), null, 'nonce refused'),
            'no right to manage the store' => array(array(), array('edit_shop_order'), 'refused'),
            'no right to edit the order' => array(array(), array('manage_woocommerce'), 'refused'),
            'an unknown order' => array(array('order_id' => '999'), null, 'refused'),
            'another decision' => array(array('decision' => 'pay'), null, 'refused'),
        );
    }

    #[DataProvider('refused')]
    public function test_a_refused_request_changes_nothing(array $change, ?array $caps, string $expected): void {
        $key = self::held();
        $before = \supcheckout_test_claim();
        if ($caps !== null) {
            $GLOBALS['supcheckout_test_caps'] = $caps;
        }

        self::assertSame($expected, self::submit($key, 'close', $change));

        self::assertSame($before, \supcheckout_test_claim());
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    public function test_a_malformed_request_is_refused(): void {
        $_POST = $_REQUEST = array('order_id' => array('70'), 'cycle_key' => array('x'), 'decision' => array('close'));
        $this->expectException(\RuntimeException::class);

        RenewalReviewBox::handle();
    }
}
