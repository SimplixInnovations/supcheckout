<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Subscription\RenewalCardBaseline;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;

/**
 * A1-08: the renewal card of a subscription bought with a new card. The card is recorded only
 * when exactly one card is new and nothing leaves a doubt; else the subscription needs a card.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalCardCaptureTest extends TestCase {
    private const ORDER = 501;
    private const REQUESTED = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CHARGE_KEY = '_supcheckout_token_charge_v1_7';
    private const CUSTOMER_TOKEN = '45871236';
    private const SCOPE = '11111111111111111111111111111111';
    private const GENERATION = '22222222222222222222222222222222';
    private const OLD_CARD = 'card-token-old';
    private const NEW_CARD = 'card-token-new';

    private \SUPCheckout_Test_Renewal_Gateway $gateway;

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'action-scheduler-stubs.php';
        require_once $support . 'renewal-card-fixture.php';
        $this->gateway = \supcheckout_test_reset_renewal_card();
        $this->identity(self::SCOPE, self::GENERATION);
        $GLOBALS['supcheckout_test_migration_core']['provenance'][7][self::SCOPE][self::GENERATION] = array('kind' => 'canonical', 'token' => self::CUSTOMER_TOKEN);
    }

    private function identity(string $scope, string $generation): void {
        $GLOBALS['supcheckout_test_migration_core']['context_override'] = array('state' => 'valid', 'scope' => $scope, 'generation_id' => $generation);
    }

    /**
     * The order as checkout leaves it, then paid and verified: the real baseline, stored while
     * UPayments listed $before (null: the read failed), and the real captured-attempt stamp.
     */
    private function captured_subscription(?array $before = array(self::OLD_CARD), array $transaction = array(), array $meta = array(), array $state = array()): void {
        \SUPCheckout_Test_Renewal_Order::create(self::ORDER, $meta + array(
            '_upay_subscription_plan' => 'monthly',
            '_upay_subscription_interval' => 1,
            '_upay_subscription_status' => 'active',
            'UPayments_AutoDeduction' => 'no',
            'UPayments_order_id' => self::REQUESTED,
            '_upay_verified_capture' => '1',
            '_upay_customer_unique_token' => self::CUSTOMER_TOKEN,
            '_upay_customer_token_kind_v1' => 'canonical',
            '_upay_customer_token_scope_v1' => self::SCOPE,
            '_upay_customer_token_generation_v1' => self::GENERATION,
        ), $state);
        $order = wc_get_order(self::ORDER);
        $this->gateway->cards = $before;
        $token = array(
            'token' => self::CUSTOMER_TOKEN,
            'reason' => 'existing',
            'scope' => self::SCOPE,
            'secret_generation_id' => self::GENERATION,
        );
        RenewalCardBaseline::open($order, self::REQUESTED, 7, RenewalCardBaseline::cards_before($this->gateway, $order, self::REQUESTED, 7, $token));
        $GLOBALS['supcheckout_test_renewal_now'] += 60;
        if (RenewalCardCapture::stamp($order, $transaction + array('merchant_requested_order_id' => self::REQUESTED))) {
            RenewalCardCapture::queue_first($order);
        }
        $order->save();
        $this->gateway->reads = 0;
        $this->gateway->cards = array(self::OLD_CARD, self::NEW_CARD);
        \SUPCheckout_Test_Renewal_Order::$saves = 0;
    }

    /** Runs the oldest queued renewal-card job, as Action Scheduler does. */
    private function run_next(): bool {
        foreach ($GLOBALS['supcheckout_as_calls']['scheduled'] as $index => $row) {
            if ($row['hook'] === RenewalCardCapture::JOB) {
                array_splice($GLOBALS['supcheckout_as_calls']['scheduled'], $index, 1);
                $GLOBALS['supcheckout_test_renewal_now'] = max($GLOBALS['supcheckout_test_renewal_now'], $row['timestamp']);
                self::assertSame('supcheckout', $row['group']);
                RenewalCardCapture::run(...array_values($row['args']));
                return true;
            }
        }
        return false;
    }

    private function run_all(): int {
        for ($runs = 0; $this->run_next(); $runs++) {
            self::assertLessThan(20, $runs, 'the job ends');
        }
        return $runs;
    }

    /** Another order with a Charge that carried this customer's token. */
    private function other_charge(int $id, int $seconds_from_this_one, array $state = array(), int $user = 7): void {
        $time = (int) $this->meta(self::CHARGE_KEY) + $seconds_from_this_one;
        \SUPCheckout_Test_Renewal_Order::create($id, array('_supcheckout_token_charge_v1_' . $user => $time . '.000001'), $state);
    }

    private function meta(string $key) {
        return \SUPCheckout_Test_Renewal_Order::saved_meta(self::ORDER, $key);
    }

    private function assert_needs_card(int $reads): void {
        self::assertNull($this->meta('_upay_credit_card_token'), 'no card is stored');
        self::assertSame('paused', $this->meta('_upay_subscription_status'));
        self::assertSame('needs_reauth', $this->meta('_supcheckout_renewal_card_state_v1'));
        self::assertCount(1, \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['notes']);
        self::assertSame($reads, $this->gateway->reads, 'card reads after the payment');
        self::assertFalse($this->run_next(), 'nothing is left to run');
    }

    private function assert_untouched(array $before): void {
        self::assertSame($before, \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]);
        self::assertSame(0, $this->gateway->reads);
    }

    public function test_exactly_one_new_card_is_recorded_once(): void {
        $this->captured_subscription();
        $tuple = array();
        foreach (array('_upay_customer_unique_token', '_upay_customer_token_kind_v1', '_upay_customer_token_scope_v1', '_upay_customer_token_generation_v1') as $key) {
            $tuple[$key] = $this->meta($key);
        }

        self::assertSame(1, $this->run_all());

        self::assertSame(array(self::NEW_CARD), \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_credit_card_token']);
        self::assertSame('recorded', $this->meta('_supcheckout_renewal_card_state_v1'));
        self::assertSame('active', $this->meta('_upay_subscription_status'));
        self::assertNull($this->meta('_supcheckout_card_baseline_v1'), 'the baseline has done its work');
        self::assertSame(array(), \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['notes']);
        foreach ($tuple as $key => $value) {
            self::assertSame($value, $this->meta($key), 'the customer token record is never changed');
        }

        $saves = \SUPCheckout_Test_Renewal_Order::$saves;
        RenewalCardCapture::run(self::ORDER, 1);
        self::assertSame($saves, \SUPCheckout_Test_Renewal_Order::$saves, 'a second run writes nothing');
        self::assertSame(1, $this->gateway->reads);
    }

    public function test_the_first_card_of_a_customer_is_recorded(): void {
        $this->captured_subscription(array());
        $this->gateway->cards = array(self::NEW_CARD);

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    public function test_two_new_cards_require_reauthorisation(): void {
        $this->captured_subscription();
        $this->gateway->cards = array(self::OLD_CARD, self::NEW_CARD, 'card-token-other');

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(1);
    }

    /** @return array<string, array{0: list<string>}> */
    public static function answers_without_a_new_card(): array {
        return array(
            'no new card' => array(array(self::OLD_CARD)),
            'a card from before is missing, so its token may have changed' => array(array(self::NEW_CARD)),
        );
    }

    #[DataProvider('answers_without_a_new_card')]
    public function test_zero_new_cards_retries_three_times_then_reauthorises(?array $cards): void {
        $this->captured_subscription();
        $captured_at = $GLOBALS['supcheckout_test_renewal_now'];
        $this->gateway->cards = $cards;

        $times = array();
        foreach (array(120, 120 + 1800, 120 + 1800 + 21600) as $after) {
            self::assertNull($this->meta('_supcheckout_renewal_card_state_v1'));
            self::assertTrue($this->run_next());
            $times[] = $GLOBALS['supcheckout_test_renewal_now'] - $captured_at;
            self::assertSame($after, end($times));
        }

        $this->assert_needs_card(3);
    }

    /** @return array<string, array{0: list<string>|null}> */
    public static function unusable_answers(): array {
        return array(
            'the read fails' => array(null),
            'an unreadable card' => array(array(self::OLD_CARD, 'two words')),
            'an unreadable card next to a new one' => array(array(self::OLD_CARD, self::NEW_CARD, 'two words')),
        );
    }

    #[DataProvider('unusable_answers')]
    public function test_a_failed_read_is_tried_again_soon_and_then_uses_up_the_run(?array $cards): void {
        $this->captured_subscription();
        $captured_at = $GLOBALS['supcheckout_test_renewal_now'];
        $this->gateway->cards = $cards;

        $times = array();
        while ($this->run_next()) {
            $times[] = $GLOBALS['supcheckout_test_renewal_now'] - $captured_at;
            self::assertLessThan(30, count($times), 'the job ends');
        }

        self::assertSame(array(120, 420, 720, 1020, 1320, 1620, 1920, 1920 + 1800), array_slice($times, 0, 8), 'six more tries, five minutes apart, then the next run');
        self::assertCount(21, $times);
        self::assertLessThan(86400, end($times));
        // The hourly limit runs on the real clock here, so a few tries stay local.
        self::assertLessThanOrEqual(21, $this->gateway->reads);
        $this->assert_needs_card($this->gateway->reads);
    }

    public function test_a_card_is_recorded_after_an_outage_without_using_up_a_run(): void {
        $this->captured_subscription();
        $this->gateway->cards = null;
        $this->run_next();
        $this->run_next();
        $this->gateway->cards = array(self::OLD_CARD, self::NEW_CARD);

        self::assertSame(1, $this->run_all());

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    public function test_tries_stop_a_day_after_the_capture(): void {
        $this->captured_subscription();
        $this->gateway->cards = null;
        $GLOBALS['supcheckout_test_renewal_now'] += 86400;
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        RenewalCardCapture::run(self::ORDER, 3);

        $this->assert_needs_card(1);
    }

    public function test_a_card_that_appears_late_is_recorded(): void {
        $this->captured_subscription();
        $this->gateway->cards = array(self::OLD_CARD);
        $this->run_next();
        $this->run_next();
        $this->gateway->cards = array(self::OLD_CARD, self::NEW_CARD);

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
        self::assertSame(3, $this->gateway->reads);
    }

    public function test_unavailable_baseline_never_records_a_card(): void {
        $this->captured_subscription(null);
        $this->gateway->cards = array(self::NEW_CARD);

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(0);
    }

    /** @return array<string, array{0: int, 1: string, 2?: array}> Seconds from this Charge, order status, customer of that order. */
    public static function overlapping_charges(): array {
        return array(
            'later' => array(30, 'processing'),
            'shortly before' => array(-3600, 'pending'),
            'on a cancelled order' => array(30, 'cancelled'),
            'on an order in the trash' => array(30, 'trash'),
            'on a checkout draft' => array(30, 'checkout-draft'),
            'on an order without a customer' => array(30, 'processing', array('customer' => 0)),
            'on an order given to another customer' => array(30, 'processing', array('customer' => 8)),
        );
    }

    #[DataProvider('overlapping_charges')]
    public function test_overlapping_save_card_charge_reauthorises(int $offset, string $status, array $customer = array()): void {
        $this->captured_subscription();
        $this->other_charge(502, $offset, array('status' => $status) + $customer);

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(1);
    }

    public function test_an_overlapping_charge_that_starts_during_the_card_read_is_seen(): void {
        $this->captured_subscription();
        $this->gateway->during_read = static function () {
            $time = $GLOBALS['supcheckout_test_renewal_now'];
            \SUPCheckout_Test_Renewal_Order::create(502, array(self::CHARGE_KEY => $time . '.000001'));
        };

        $this->run_all();

        $this->assert_needs_card(1);
    }

    public function test_another_customers_or_an_old_charge_does_not_overlap(): void {
        $this->captured_subscription();
        $this->other_charge(502, 0, array('customer' => 8), 8);
        $this->other_charge(503, -86401);

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusable_overlap_answers(): array {
        return array('throws' => array('throws'), 'nothing, not even this order' => array(array()), 'not a list' => array(false), 'another order only' => array(array(502)));
    }

    #[DataProvider('unusable_overlap_answers')]
    public function test_an_overlap_check_without_a_clear_answer_never_records_a_card($answer): void {
        $this->captured_subscription();
        $GLOBALS['supcheckout_test_order_query_answer'] = $answer;

        $this->run_all();

        $this->assert_needs_card(1);
    }

    /** @return array<string, array{0: string, 1: mixed}> What changes, and the new value. */
    public static function changed_identities(): array {
        return array(
            'other generation' => array('context', array('state' => 'valid', 'scope' => self::SCOPE, 'generation_id' => '33333333333333333333333333333333')),
            'other scope' => array('context', array('state' => 'valid', 'scope' => '44444444444444444444444444444444', 'generation_id' => self::GENERATION)),
            'identity unreadable' => array('context', array('state' => 'invalid')),
            'a legacy token, which may be shared' => array('_upay_customer_token_kind_v1', array('legacy_compat')),
            'no customer token' => array('_upay_customer_unique_token', array()),
            'two customer tokens' => array('_upay_customer_unique_token', array(self::CUSTOMER_TOKEN, '45871237')),
            'another customer token' => array('_upay_customer_unique_token', array('45871237')),
            'the customer token record was erased' => array('provenance', array()),
            'the order moved to another customer' => array('customer', 8),
            'the site salt changed' => array('salt', 'another-salt'),
            'another attempt was captured' => array('_supcheckout_captured_attempt_v1', array(array('requested' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'saved' => true, 'at' => 1))),
            'the baseline is gone' => array('_supcheckout_card_baseline_v1', array()),
        );
    }

    #[DataProvider('changed_identities')]
    public function test_changed_generation_or_scope_records_nothing(string $what, $value): void {
        $this->captured_subscription();
        match ($what) {
            'context' => $GLOBALS['supcheckout_test_migration_core']['context_override'] = $value,
            'provenance' => $GLOBALS['supcheckout_test_migration_core']['provenance'] = $value,
            'customer' => \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['customer'] = $value,
            'salt' => $GLOBALS['supcheckout_test_wp_salt'] = $value,
            default => \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'][$what] = $value,
        };

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(0);
    }

    /** @return array<string, array{0: string}> */
    public static function baseline_identity_fields(): array {
        return array('scope' => array('scope'), 'generation' => array('generation'));
    }

    #[DataProvider('baseline_identity_fields')]
    public function test_a_baseline_of_another_token_identity_records_nothing(string $field): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_supcheckout_card_baseline_v1'][0][$field] = str_repeat('5', 32);

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(0);
    }

    public function test_an_identity_that_changes_during_the_card_read_records_nothing(): void {
        $this->captured_subscription();
        $this->gateway->during_read = function () { $this->identity(self::SCOPE, str_repeat('3', 32)); };

        $this->run_all();

        $this->assert_needs_card(1);
    }

    /** @return array<string, array{0: mixed}> */
    public static function not_saved_answers(): array {
        return array('false' => array(false), 'zero' => array(0), 'text' => array('false'), 'unknown value' => array(array('x')));
    }

    #[DataProvider('not_saved_answers')]
    public function test_is_save_card_false_vetoes($answer): void {
        $this->captured_subscription(array(self::OLD_CARD), array('is_save_card' => $answer));

        self::assertSame(1, $this->run_all());

        $this->assert_needs_card(0);
    }

    public function test_is_save_card_true_or_missing_is_no_veto(): void {
        foreach (array(true, 1, '1', 'true', null) as $answer) {
            \supcheckout_test_reset_renewal_card();
            $this->setUp();
            $this->captured_subscription(array(self::OLD_CARD), array('is_save_card' => $answer));
            $this->run_all();
            self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
        }
    }

    /** @return array<string, array{0: array, 1: array}> Meta and state changes. */
    public static function orders_without_an_open_question(): array {
        return array(
            'an order captured before this version' => array(array('_supcheckout_captured_attempt_v1' => array()), array()),
        );
    }

    #[DataProvider('orders_without_an_open_question')]
    public function test_an_order_without_an_open_question_is_left_alone(array $meta, array $state): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER] = $state + \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER];
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'] = $meta + \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'];
        $before = \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER];

        self::assertSame(1, $this->run_all());

        $this->assert_untouched($before);
    }

    public function test_orders_that_need_no_renewal_card_are_not_stamped_or_queued(): void {
        foreach (array(
            'one-time' => array('_upay_subscription_plan' => 'one_time'),
            'renewal order' => array('_upay_subscription_plan' => 'monthly', 'UPayments_AutoDeduction' => 'yes'),
            'saved card chosen at checkout' => array('_upay_subscription_plan' => 'monthly', '_upay_credit_card_token' => 'card-token-chosen'),
        ) as $case => $meta) {
            \SUPCheckout_Test_Renewal_Order::create(self::ORDER, $meta);
            self::assertFalse(RenewalCardCapture::stamp(wc_get_order(self::ORDER), array('merchant_requested_order_id' => self::REQUESTED)), $case);
        }
    }

    public function test_reauthorisation_adds_one_note_and_pauses(): void {
        $this->captured_subscription(null);
        RenewalCardCapture::run(self::ORDER, 1);
        RenewalCardCapture::run(self::ORDER, 1);
        RenewalCardCapture::run(self::ORDER, 4);

        $notes = \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['notes'];
        self::assertCount(1, $notes);
        self::assertStringContainsString('Card needed', $notes[0][0]);
        self::assertSame(0, $notes[0][1], 'the note is private');
        self::assertSame('paused', $this->meta('_upay_subscription_status'));
        self::assertNull($this->meta('_supcheckout_card_baseline_v1'));
        self::assertNotNull($this->meta(self::CHARGE_KEY), 'other orders still see this Charge');
    }

    public function test_a_card_is_recorded_for_a_subscription_the_customer_paused_and_it_stays_paused(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('paused');

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
        self::assertSame('paused', $this->meta('_upay_subscription_status'));
        self::assertFalse(RenewalCardCapture::needs_card(wc_get_order(self::ORDER)), 'the customer can resume');
    }

    public function test_a_paused_subscription_without_a_certain_card_needs_a_card(): void {
        $this->captured_subscription(null);
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('paused');

        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_an_unknown_subscription_status_needs_a_card(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('other');

        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_two_charges_of_the_same_order_need_a_card(): void {
        // Two submits at the same time: neither saw the other, both have a baseline.
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'][self::CHARGE_KEY][] = ((int) $this->meta(self::CHARGE_KEY) + 1) . '.000001';

        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_an_old_charge_of_the_same_order_does_not_matter(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'][self::CHARGE_KEY][] = ((int) $this->meta(self::CHARGE_KEY) - 86401) . '.000001';

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    /** @return array<string, array{0: array, 1: array}> Meta and state changes. */
    public static function orders_closed_before_the_check(): array {
        return array(
            'cancelled by the customer' => array(array('_upay_subscription_status' => array('cancelled')), array()),
            'refunded' => array(array(), array('status' => 'refunded')),
            'marked paid by hand, no verified capture' => array(array('_upay_verified_capture' => array('')), array()),
            'a stored card already' => array(array('_upay_credit_card_token' => array('card-token-chosen')), array()),
            'a renewal order' => array(array('UPayments_AutoDeduction' => array('yes')), array()),
            'no plan' => array(array('_upay_subscription_plan' => array()), array()),
            'another payment method' => array(array(), array('method' => 'cod')),
        );
    }

    #[DataProvider('orders_closed_before_the_check')]
    public function test_a_closed_order_keeps_no_card_digests(array $meta, array $state): void {
        $this->captured_subscription();
        $saved = &\SUPCheckout_Test_Renewal_Order::$saved[self::ORDER];
        $saved = $state + $saved;
        $saved['meta'] = $meta + $saved['meta'];
        $expected = $saved;
        unset($expected['meta']['_supcheckout_card_baseline_v1']);

        self::assertSame(1, $this->run_all());

        self::assertEquals($expected, $saved, 'nothing else changes');
        self::assertSame(0, $this->gateway->reads);
    }

    public function test_a_new_payment_attempt_of_a_closed_order_keeps_its_own_digests(): void {
        $this->captured_subscription();
        $saved = &\SUPCheckout_Test_Renewal_Order::$saved[self::ORDER];
        $saved['status'] = 'failed';
        $saved['meta']['_supcheckout_card_baseline_v1'][0]['requested'] = str_repeat('b', 32);

        $this->run_all();

        self::assertNotNull($this->meta('_supcheckout_card_baseline_v1'));
    }

    /** @return array<string, array{0: int}> */
    public static function saves_of_a_pause(): array {
        return array('at the first save' => array(1), 'at the second save' => array(2));
    }

    #[DataProvider('saves_of_a_pause')]
    public function test_a_crash_while_pausing_never_looks_like_an_ordinary_pause(int $save): void {
        $this->captured_subscription(null);
        \SUPCheckout_Test_Renewal_Order::$crash_at_save = $save;
        $this->run_next();
        // The process died, so it queued nothing either.
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        $order = wc_get_order(self::ORDER);
        self::assertFalse($order->get_meta('_upay_subscription_status') === 'paused' && !RenewalCardCapture::needs_card($order));
        $GLOBALS['supcheckout_test_renewal_now'] += 86401;
        RenewalCardCapture::settle_overdue($order);
        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_a_subscription_set_back_to_active_is_paused_again_without_another_note(): void {
        $this->captured_subscription(null);
        $this->run_all();
        $GLOBALS['supcheckout_test_renewal_now'] += 86401;

        for ($i = 0; $i < 2; $i++) {
            // By hand, or by the official plugin after a rollback.
            \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('active');
            RenewalCardCapture::settle_overdue(wc_get_order(self::ORDER));
            $this->run_all();
        }

        $this->assert_needs_card(0);
    }

    public function test_a_crash_between_the_note_and_the_status_adds_no_second_note(): void {
        $this->captured_subscription(null);
        \SUPCheckout_Test_Renewal_Order::$crash_at_save = 2;
        \SUPCheckout_Test_Renewal_Order::$crash_writes_nothing = true;

        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_an_order_closed_during_the_card_read_keeps_no_digests(): void {
        // Exactly one new card, or several: both ways end under the order lock.
        foreach (array(array(self::OLD_CARD, self::NEW_CARD), array(self::OLD_CARD, self::NEW_CARD, 'card-token-third')) as $cards) {
            $this->captured_subscription();
            $this->gateway->cards = $cards;
            $this->gateway->during_read = static function () {
                \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('cancelled');
            };

            $this->run_all();

            self::assertNull($this->meta('_supcheckout_card_baseline_v1'), count($cards) . ' cards');
            self::assertNull($this->meta('_supcheckout_renewal_card_state_v1'));
            $this->setUp();
        }
    }

    public function test_the_digests_of_a_closed_order_that_is_busy_go_with_the_next_run(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('cancelled');
        $lock = OrderLock::acquire(self::ORDER);
        $this->run_next();
        self::assertNotNull($this->meta('_supcheckout_card_baseline_v1'));
        OrderLock::release(self::ORDER, $lock);

        self::assertSame(1, $this->run_all());

        self::assertNull($this->meta('_supcheckout_card_baseline_v1'));
        self::assertSame(0, $this->gateway->reads);
    }

    public function test_an_order_that_stays_busy_ends_the_cleanup(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('cancelled');
        OrderLock::acquire(self::ORDER);

        $runs = 0;
        while ($this->run_next()) {
            self::assertLessThan(10, ++$runs, 'the job ends');
        }
        self::assertSame(6, $runs);
    }

    public function test_old_payment_times_are_found_by_the_paying_user(): void {
        $now = $GLOBALS['supcheckout_test_renewal_now'];
        \SUPCheckout_Test_Renewal_Order::create(601, array(self::CHARGE_KEY => ($now - 8 * 86400) . '.000001'), array('customer' => 0));
        \SUPCheckout_Test_Renewal_Order::create(602, array(self::CHARGE_KEY => ($now - 6 * 86400) . '.000001'));
        \SUPCheckout_Test_Renewal_Order::create(603, array('_supcheckout_token_charge_v1_8' => ($now - 8 * 86400) . '.000001'));

        self::assertSame(array(601), RenewalCardBaseline::charged_order_ids(7, '<', $now - 7 * 86400, 10));
        self::assertSame(array(602), RenewalCardBaseline::charged_order_ids(7, '>=', $now - 7 * 86400, 10));
    }

    public function test_a_subscription_cancelled_during_the_card_read_stays_cancelled(): void {
        $this->captured_subscription();
        $this->gateway->during_read = static function () {
            \SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta']['_upay_subscription_status'] = array('cancelled');
        };

        $this->run_all();

        self::assertNull($this->meta('_upay_credit_card_token'));
        self::assertSame('cancelled', $this->meta('_upay_subscription_status'));
        self::assertNull($this->meta('_supcheckout_renewal_card_state_v1'));
    }

    public function test_tokens_never_reach_logs_notes_or_baseline(): void {
        $this->captured_subscription();
        $baseline = json_encode($this->meta('_supcheckout_card_baseline_v1'));
        $this->run_all();
        $recorded = $GLOBALS['supcheckout_test_renewal_logs'];
        self::assertNotSame(array(), $recorded, 'the outcome is logged');
        $this->setUp();
        $this->captured_subscription();
        $this->gateway->cards = array(self::NEW_CARD, 'card-token-other');
        $baseline .= json_encode($this->meta('_supcheckout_card_baseline_v1'));
        $this->run_all();

        $text = $baseline . json_encode($recorded) . json_encode($GLOBALS['supcheckout_test_renewal_logs'])
            . json_encode(\SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['notes']) . json_encode($GLOBALS['supcheckout_as_calls']);
        foreach (array('card-token', self::CUSTOMER_TOKEN, '411111', 'test-api-key') as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }

    public function test_a_card_that_was_not_stored_exactly_is_removed_again(): void {
        $this->captured_subscription();
        \SUPCheckout_Test_Renewal_Order::$lost_key = '_upay_credit_card_token';

        $this->run_all();

        $this->assert_needs_card(1);
    }

    public function test_a_used_up_rate_limit_tries_the_same_run_again_without_a_call(): void {
        $this->captured_subscription();
        while (\Simplixi\SUPCheckout\Payment\StatusRateGate::acquire($this->gateway, 'reconcile')) {
            continue;
        }

        self::assertTrue($this->run_next());

        self::assertSame(0, $this->gateway->reads);
        self::assertNull($this->meta('_supcheckout_renewal_card_state_v1'));
        $next = $GLOBALS['supcheckout_as_calls']['scheduled'][0];
        self::assertSame(1, $next['args']['run'], 'no run is used up');
        self::assertSame($GLOBALS['supcheckout_test_renewal_now'] + 300, $next['timestamp']);
    }

    public function test_a_pause_that_stopped_after_the_state_is_finished_later(): void {
        $this->captured_subscription(null);
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();
        $saved = &\SUPCheckout_Test_Renewal_Order::$saved[self::ORDER]['meta'];
        $saved['_supcheckout_renewal_card_state_v1'] = array('needs_reauth');
        unset($saved['_supcheckout_card_baseline_v1']);
        self::assertSame('active', $this->meta('_upay_subscription_status'));

        $GLOBALS['supcheckout_test_renewal_now'] += 86401;
        RenewalCardCapture::settle_overdue(wc_get_order(self::ORDER));
        $this->run_all();

        self::assertSame('paused', $this->meta('_upay_subscription_status'));
    }

    public function test_a_refused_charge_never_replaces_the_card_list_of_a_newer_one(): void {
        $this->captured_subscription();
        $order = wc_get_order(self::ORDER);
        $before = $order->get_meta('_supcheckout_card_baseline_v1');

        RenewalCardBaseline::withdraw($order, array('requested' => 'older', 'user' => 7, 'charge' => '1700000000.000001', 'previous' => ''));

        self::assertSame($before, $order->get_meta('_supcheckout_card_baseline_v1'));
    }

    public function test_a_busy_order_delays_the_same_run(): void {
        $this->captured_subscription();
        $lock = OrderLock::acquire(self::ORDER);
        $this->run_next();
        self::assertSame(array('order_id' => self::ORDER, 'run' => 1, 'wait' => 1), $GLOBALS['supcheckout_as_calls']['scheduled'][0]['args']);
        OrderLock::release(self::ORDER, $lock);

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    public function test_a_busy_order_after_the_last_read_is_settled_without_another_read(): void {
        $this->captured_subscription();
        $this->gateway->cards = array(self::OLD_CARD);
        $this->run_next();
        $this->run_next();
        $lock = OrderLock::acquire(self::ORDER);
        $this->run_next();
        self::assertNull($this->meta('_supcheckout_renewal_card_state_v1'));
        OrderLock::release(self::ORDER, $lock);

        $this->run_all();

        $this->assert_needs_card(3);
    }

    public function test_a_takeover_in_progress_delays_the_same_run(): void {
        $this->captured_subscription();
        $record = \Simplixi\SUPCheckout\Takeover\Quiesce::acquire();
        self::assertTrue($this->run_next());
        self::assertSame(0, $this->gateway->reads);
        self::assertSame(1, $GLOBALS['supcheckout_as_calls']['scheduled'][0]['args']['run']);
        \Simplixi\SUPCheckout\Takeover\Quiesce::release($record);

        $this->run_all();

        self::assertSame(self::NEW_CARD, $this->meta('_upay_credit_card_token'));
    }

    public function test_a_queue_that_fails_never_breaks_the_payment(): void {
        $GLOBALS['supcheckout_test_as_schedule_throws'] = true;

        $this->captured_subscription();

        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
        self::assertNotNull($this->meta('_supcheckout_captured_attempt_v1'), 'settle_overdue() can still find it');
    }

    public function test_a_lost_job_is_settled_a_day_later_without_a_card_read(): void {
        $this->captured_subscription();
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array();

        RenewalCardCapture::settle_overdue(wc_get_order(self::ORDER));
        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled'], 'not overdue yet');

        $GLOBALS['supcheckout_test_renewal_now'] += 86401;
        RenewalCardCapture::settle_overdue(wc_get_order(self::ORDER));
        RenewalCardCapture::settle_overdue(wc_get_order(self::ORDER));
        self::assertCount(1, $GLOBALS['supcheckout_as_calls']['scheduled'], 'queued once');
        $this->run_all();

        $this->assert_needs_card(0);
    }

    public function test_the_payment_lifecycle_registers_the_background_job(): void {
        $GLOBALS['supcheckout_test_action_calls'] = array();
        $booted = new \ReflectionProperty(\Simplixi\SUPCheckout\Payment\PaymentLifecycle::class, 'bootstrapped');
        if (\PHP_VERSION_ID < 80100) {
            $booted->setAccessible(true);
        }
        $booted->setValue(null, false);

        \Simplixi\SUPCheckout\Payment\PaymentLifecycle::bootstrap();

        self::assertContains(array('supcheckout_renewal_card_capture', array(RenewalCardCapture::class, 'run'), 10, 3), $GLOBALS['supcheckout_test_action_calls']);
    }
}
