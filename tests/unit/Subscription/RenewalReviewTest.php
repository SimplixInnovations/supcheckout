<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\CycleHistory;
use Simplixi\SUPCheckout\Subscription\RenewalReview;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * What a merchant can do with an automatic renewal that is on hold: ask UPayments about it
 * again, or close it without a payment. The gate is forced open to make the holds.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalReviewTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;
    private const RECORD = '_supcheckout_billing_copies_differed_v1';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        \supcheckout_test_reset_settlement(self::PARENT);
    }

    /** A charge that was sent and is on hold since. */
    private static function held(string $reason = 'result_unknown', array $change = array()): void {
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        \supcheckout_test_change_claim($change + array('state' => 'held', 'hold_reason' => $reason, 'noted_gmt' => '2026-02-02 00:00:00'));
    }

    /** A due cycle that is held before any request. */
    private static function held_unsent(string $reason): void {
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame($reason, \supcheckout_test_claim()['hold_reason']);
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
    }

    private static function check(): string { return RenewalReview::check(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }
    private static function close(): string { return RenewalReview::close(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']); }
    private static function renewal_status(): string { return \WC_Order::$saved[self::RENEWAL]['status']; }

    /** The first due date of a monthly subscription of 1 January that is still to come. */
    private static function next_month(): string { return gmdate('Y-m-01 00:00:00', (int) strtotime(gmdate('Y-m-15') . ' +1 month')); }

    private static function assert_nothing_charged_before_next_month(): void {
        $posts = count(\supcheckout_test_auto_deduct_posts());
        $GLOBALS['supcheckout_test_engine_now'] = gmdate('Y-m-d H:i:s');
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertCount($posts, \supcheckout_test_auto_deduct_posts(), 'no charge right after it was closed');
        $GLOBALS['supcheckout_test_engine_now'] = self::next_month();
        self::assertSame('dispatching_or_ambiguous', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertCount($posts + 1, \supcheckout_test_auto_deduct_posts());
        self::assertSame(self::next_month(), \supcheckout_test_claim()['cycle_due_gmt']);
    }

    // ---- Check again ------------------------------------------------

    public static function stored_states(): array {
        return array('on hold' => array('held'), 'its job was lost' => array('dispatching'));
    }

    #[DataProvider('stored_states')]
    public function test_a_check_records_a_proven_payment(string $state): void {
        self::held('result_unknown', array('state' => $state));
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame(RenewalReview::PAID, self::check());

        self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertSame('processing', self::renewal_status());
        self::assertSame('2026-02-01 00:00:00', \WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('checked by hand', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertTrue(end(\WC_Order::$notes_by_user), 'the note names who did it');
    }

    public function test_a_check_records_a_final_decline(): void {
        self::held();
        \supcheckout_test_status('FAILED', true);

        self::assertSame(RenewalReview::DECLINED, self::check());

        self::assertSame(array('resolved', null), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
        self::assertSame('failed', self::renewal_status());
    }

    public static function answers_that_settle_nothing(): array {
        return array(
            'not final' => array('CAPTURED', false, array(), RenewalReview::NOT_FINAL),
            'no answer' => array('', false, array(), RenewalReview::NOT_FINAL),
            'no result' => array(null, true, array(), RenewalReview::NO_PAYMENT_NOW),
            'another amount' => array('CAPTURED', true, array('total_price' => '9.000'), RenewalReview::OTHER_PAYMENT),
            'another reference' => array('CAPTURED', true, array('reference' => '999'), RenewalReview::OTHER_PAYMENT),
            'refunded' => array('REFUNDED', true, array(), RenewalReview::NO_PAYMENT_NOW),
        );
    }

    #[DataProvider('answers_that_settle_nothing')]
    public function test_a_check_without_a_final_answer_changes_nothing(?string $result, bool $final, array $change, string $expected): void {
        self::held();
        if ($result !== '') {
            \supcheckout_test_status($result, $final, $change);
        }
        $before = \supcheckout_test_claim();

        self::assertSame($expected, self::check());

        self::assertSame($before, \supcheckout_test_claim());
        self::assertSame('on-hold', self::renewal_status());
        self::assertSame(array(), \supcheckout_test_notes(self::PARENT));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    /** Without its jobs a charge would stay open and block a switch or a rollback. */
    public function test_a_check_ends_a_charge_that_nobody_checks_any_more(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null, 'noted_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)));
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame(RenewalReview::NOT_FINAL, self::check());

        self::assertSame(array('held', 'result_unknown'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason']));
    }

    public function test_a_charge_whose_answer_was_lost_is_held_by_a_check(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null, 'noted_gmt' => null, 'track_id' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 60)));
        self::assertSame(RenewalReview::NOT_FINAL, self::check());
        self::assertSame('dispatching', \supcheckout_test_claim()['state'], 'its worker may still wait for the answer');

        \supcheckout_test_change_claim(array('dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));
        self::assertSame(RenewalReview::NOT_FINAL, self::check());

        self::assertSame('held', \supcheckout_test_claim()['state']);
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    /** UPayments was not asked, so nothing may be decided from it. */
    public function test_a_question_that_our_own_limit_refuses_decides_nothing(): void {
        self::held();
        \supcheckout_test_use_up_status_requests(\WC()->payment_gateways()->payment_gateways()['upayments']);

        self::assertSame(RenewalReview::ASK_LATER, self::check());
        self::assertSame(RenewalReview::ASK_LATER, self::close());
        self::assertSame('held', \supcheckout_test_claim()['state']);

        \supcheckout_test_change_claim(array('state' => 'dispatching', 'hold_reason' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)));
        self::assertSame(RenewalReview::ASK_LATER, self::check());
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    // ---- Close without a payment ------------------------------------

    public function test_a_charge_without_a_result_is_closed(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);

        self::assertSame(RenewalReview::CLOSED, self::close());

        $claim = \supcheckout_test_claim();
        self::assertSame(array('resolved', null, self::next_month()), array($claim['state'], $claim['payment_id'], $claim['period_end_gmt']));
        self::assertSame('failed', self::renewal_status());
        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_billed_at'), 'nothing was billed');
        self::assertCount(1, \supcheckout_test_notes(self::PARENT));
        self::assertStringContainsString('closed', \supcheckout_test_notes(self::PARENT)[0]);
        self::assertTrue(end(\WC_Order::$notes_by_user));
        self::assert_nothing_charged_before_next_month();
    }

    /** The merchant overlooked the payment: UPayments is asked first. */
    public function test_closing_a_paid_renewal_records_the_payment_instead(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', true);

        self::assertSame(RenewalReview::PAID, self::close());

        self::assertSame(array('resolved', 'pay-1', 'processing'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], self::renewal_status()));
    }

    /** The claim has no track, but the notification has already paid the order. */
    public function test_closing_a_renewal_that_a_webhook_paid_records_the_payment(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', true);
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];
        \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, wc_get_order(self::RENEWAL), 'track-1', 'webhook');
        \supcheckout_test_change_claim(array('track_id' => null));

        self::assertSame(RenewalReview::PAID, self::close());

        self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']));
    }

    public static function paid_and_not_saved(): array {
        return array('UPayments says it again' => array(true), 'UPayments does not answer' => array(false));
    }

    #[DataProvider('paid_and_not_saved')]
    public function test_a_payment_that_cannot_be_saved_is_never_closed_as_not_paid(bool $answers): void {
        self::held('not_saved');
        \WC_Order::$refuse_payment = true;
        if ($answers) {
            \supcheckout_test_status('CAPTURED', true);
        }

        self::assertSame(RenewalReview::NOT_SAVED, self::close());

        self::assertSame('held', \supcheckout_test_claim()['state']);
        self::assertSame('on-hold', self::renewal_status());
    }

    /** UPayments was slower than the merchant: the payment is still found and recorded. */
    public function test_a_payment_that_comes_after_closing_is_recorded(): void {
        self::held();
        \supcheckout_test_status('CAPTURED', false);
        self::close();
        \supcheckout_test_status('CAPTURED', true);
        $order = wc_get_order(self::RENEWAL);
        $gateway = \WC()->payment_gateways()->payment_gateways()['upayments'];

        \Simplixi\SUPCheckout\Payment\PaymentLifecycle::process_order_status($gateway, $order, 'track-1', 'webhook');

        self::assertSame('processing', self::renewal_status());
        self::assertStringContainsString('already failed or cancelled', implode(' ', \supcheckout_test_notes(self::RENEWAL)));
    }

    public function test_a_charge_that_is_still_checked_is_not_closed(): void {
        self::held('', array('state' => 'dispatching', 'hold_reason' => null));

        self::assertSame(RenewalReview::GONE, self::close());

        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
    }

    public function test_a_second_click_changes_nothing(): void {
        self::held();
        self::close();
        $claim = \supcheckout_test_claim();
        $notes = \supcheckout_test_notes(self::PARENT);

        self::assertSame(RenewalReview::GONE, self::close());
        self::assertSame(RenewalReview::GONE, self::check());

        self::assertSame(array($claim, $notes), array(\supcheckout_test_claim(), \supcheckout_test_notes(self::PARENT)));
    }

    public function test_missed_periods_are_closed_together(): void {
        $GLOBALS['supcheckout_test_engine_now'] = '2026-05-10 00:00:00';
        self::held_unsent('missed_periods');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assert_nothing_charged_before_next_month();
    }

    public function test_an_old_unfinished_attempt_is_closed_for_good(): void {
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_attempt_at'] = array('2026-01-31 23:00:00');
        self::held_unsent('legacy_attempt');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_attempt_at'));
        self::assert_nothing_charged_before_next_month();
    }

    public function test_an_unclear_history_is_closed_for_good(): void {
        $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows']['old'] = array('cycle_key' => 'old', 'parent_order_id' => (string) self::PARENT, 'state' => 'resolved', 'cycle_due_gmt' => '2025-12-01 00:00:00', 'payment_id' => 'pay-0', 'created_gmt' => '2025-12-01 00:00:00')
            + array_fill_keys(CycleClaim::required_columns(), null);
        self::held_unsent('history_unclear');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertTrue(CycleHistory::of(self::PARENT)->is_clear);
        self::assert_nothing_charged_before_next_month();
    }

    public static function takeover_states(): array {
        return array('cut over' => array(TakeoverState::CUT_OVER), 'finalized' => array(TakeoverState::FINALIZED));
    }

    #[DataProvider('takeover_states')]
    public function test_copies_that_differ_are_closed_for_good(string $state): void {
        self::copies($state, array('_supcheckout_last_billed_at' => '2026-01-05 00:00:00'));
        self::held_unsent('copies_differ');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertFalse(BillingStateDivergence::found(wc_get_order(self::PARENT)));
        self::assertSame('2026-01-05 00:00:00', \WC_Order::meta(self::PARENT, '_supcheckout_last_billed_at'), 'the one in use is kept');
        $GLOBALS['supcheckout_test_engine_now'] = gmdate('Y-m-d H:i:s');
        self::assertSame('not_due', \supcheckout_test_renew_gate_open(self::PARENT));
    }

    /** A rollback removed one copy; its record holds the subscription until now. */
    public function test_a_recorded_difference_is_closed_for_good(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');

        self::assertSame(RenewalReview::CLOSED, self::close());

        self::assertNull(\WC_Order::meta(self::PARENT, self::RECORD));
        self::assert_nothing_charged_before_next_month();
    }

    /** The clean-up of the rollback still needs both copies. */
    public function test_nothing_is_closed_while_the_rollback_is_not_finished(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');
        \supcheckout_test_takeover_state(TakeoverState::ROLLED_BACK);
        TakeoverState::patch(array(TakeoverState::ROLLBACK_PROGRESS => array('mode' => 'rollback', 'removal_pending' => true, TakeoverState::ROLLBACK_DIFFERED => array(self::PARENT))));

        self::assertSame(RenewalReview::ROLLBACK_OPEN, self::close());

        self::assertSame('held', \supcheckout_test_claim()['state']);
        self::assertNotNull(\WC_Order::meta(self::PARENT, self::RECORD));
    }

    /** The claim is closed first, so a subscription that cannot be saved is held again later. */
    public function test_a_subscription_that_cannot_be_saved_is_not_released(): void {
        \WC_Order::$saved[self::PARENT]['meta'][self::RECORD] = array('{"_upay_last_billed_at":[["2026-01-01 00:00:00"],["2026-02-05 00:00:00"]]}');
        self::held_unsent('copies_differ');
        \WC_Order::$before_save = static function () { throw new \TypeError('third party'); };

        self::assertSame(RenewalReview::PARTLY_CLOSED, self::close());

        \WC_Order::$before_save = null;
        $GLOBALS['supcheckout_test_engine_now'] = self::next_month();
        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
    }

    public function test_a_plan_that_cannot_be_read_closes_nothing(): void {
        self::held();
        \WC_Order::$saved[self::PARENT]['meta']['_upay_subscription_plan'] = array('sometimes');

        self::assertSame(RenewalReview::UNREADABLE, self::close());
        self::assertSame('held', \supcheckout_test_claim()['state']);
    }

    /** Claims of the first schema have no period and no reason. */
    public function test_an_old_held_claim_without_a_period_is_closed(): void {
        self::held('', array('hold_reason' => null, 'period_end_gmt' => null, 'track_id' => null, 'provider_order_id' => null, 'renewal_order_id' => null));

        self::assertSame(RenewalReview::CLOSED, self::close());
        self::assertSame(self::next_month(), \supcheckout_test_claim()['period_end_gmt']);
    }

    public function test_a_claim_of_another_subscription_is_refused(): void {
        self::held();
        $key = (string) \supcheckout_test_claim()['cycle_key'];

        self::assertSame(RenewalReview::GONE, RenewalReview::close(71, $key));
        self::assertSame(RenewalReview::GONE, RenewalReview::check(71, $key));
        self::assertSame('held', \supcheckout_test_claim()['state']);
    }

    public function test_nothing_changes_while_a_takeover_copies_the_table(): void {
        self::held();
        $before = \supcheckout_test_claim();
        $lease = Quiesce::acquire();

        self::assertSame(RenewalReview::BUSY, self::close());
        self::assertSame(RenewalReview::BUSY, self::check());

        self::assertSame($before, \supcheckout_test_claim());
        Quiesce::release($lease);
    }

    /** @param array<string, string> $change */
    private static function copies(string $state, array $change): void {
        \supcheckout_test_takeover_state($state);
        CycleClaim::maybe_install();
        \WC_Order::$saved[self::PARENT]['meta']['_upay_last_billed_at'] = array('2026-01-01 00:00:00');
        foreach (\Simplixi\SUPCheckout\Takeover\Keys::order_meta() as $legacy => $name) {
            if (isset(\WC_Order::$saved[self::PARENT]['meta'][$legacy])) {
                \WC_Order::$saved[self::PARENT]['meta'][$name] = \WC_Order::$saved[self::PARENT]['meta'][$legacy];
            }
        }
        foreach ($change as $key => $value) {
            \WC_Order::$saved[self::PARENT]['meta'][$key] = array($value);
        }
        \WC_Order::$saved[self::PARENT]['method'] = 'supcheckout';
        $GLOBALS['supcheckout_test_engine_now'] = '2026-02-10 00:00:00';
    }
}
