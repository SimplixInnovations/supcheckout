<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\OrderMetaQuery;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Payment\UnpaidOrderHold;
use Simplixi\SUPCheckout\Provider\WebhookSignature;
use Simplixi\SUPCheckout\Subscription\RenewalReview;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;

/**
 * The UPayments notification of an automatic renewal, signed or not, while the API key or the
 * Secret Key (HMAC) works, is missing or is wrong, or while the status checks of a minute are
 * used up. Whatever happens, there is one charge, and only a strictly final capture pays the
 * renewal order.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalNotificationTest extends TestCase {
    private const PARENT = 70;
    private const RENEWAL = 501;
    private const SWEPT = '_supcheckout_sweep_checked_at_v1';
    private const FORMS = array('unsigned', 'valid', 'wrong');

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-settlement-fixture.php';
        require_once dirname(__DIR__, 2) . '/support/php-input.php';
        // The real code ends the request after status_header(); the exception takes the place of exit().
        eval('namespace Simplixi\SUPCheckout\Payment;
            function status_header($code) { throw new \RuntimeException("answer", (int) $code); }
            function wc_get_orders($args = array()) { return \Simplixi\SUPCheckout\Tests\Subscription\RenewalNotificationTest::orders($args); }');
        eval('function home_url($path = "", $scheme = null) { return "https://example.test" . $path; }
            function site_url($path = "", $scheme = null) { return home_url($path); }');
    }

    protected function tearDown(): void {
        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), 'one charge, ever');
    }

    /** wc_get_orders() for the sweep: status, created_via and metadata. */
    public static function orders(array $args): array {
        $meta_query = \supcheckout_test_effective_meta_query($args, array(array(OrderMetaQuery::class, 'filter_posts_query')));
        return array_keys(array_filter(\WC_Order::$saved, static function ($state) use ($args, $meta_query) {
            return in_array($state['status'], (array) ($args['status'] ?? $state['status']), true)
                && (!isset($args['created_via']) || $state['via'] === $args['created_via'])
                && ($meta_query === array() || \supcheckout_test_meta_matches(array_filter($state['meta']), $meta_query));
        }));
    }

    /** A renewal that was charged; $has_track is false when the answer to the charge was lost. */
    private static function charged(bool $has_track): void {
        \supcheckout_test_reset_settlement(self::PARENT);
        \supcheckout_test_renew_gate_open(self::PARENT);
        self::assertSame('dispatching', \supcheckout_test_claim()['state']);
        if (!$has_track) {
            \supcheckout_test_change_claim(array('track_id' => null, 'next_verify_gmt' => null, 'dispatched_gmt' => gmdate('Y-m-d H:i:s', time() - 700)));
        }
    }

    private static function gateway() { return \WC()->payment_gateways()->payment_gateways()['upayments']; }

    /** The notification, through the notification route up to the HTTP answer. */
    private static function notify(string $form): void {
        $body = 'track_id=track-1&requested_order_id=' . \supcheckout_test_claim()['provider_order_id'];
        $uri = '/wc-api/wc_upayments/?wc_order_id=' . self::RENEWAL;
        $time = (string) time();
        $_GET = array('wc_order_id' => (string) self::RENEWAL);
        parse_str($body, $_POST);
        $_SERVER = array('REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri);
        if ($form !== 'unsigned') {
            $signed = hash_hmac('sha256', $time . 'POSThttps://example.test' . $uri . $body, 'merchant-secret', true);
            $_SERVER += array('HTTP_X_TIMESTAMP' => $time, 'HTTP_X_SIGNATURE' => base64_encode($form === 'valid' ? $signed : str_repeat('x', 32)));
        }
        \SUPCheckout_Test_Php_Input::set($body);
        $expected = array('unsigned' => WebhookSignature::UNSIGNED, 'valid' => WebhookSignature::VALID, 'wrong' => WebhookSignature::MISMATCH);
        if (self::gateway()->hmacSecret === 'merchant-secret' && self::gateway()->apiKey !== '') {
            self::assertSame($expected[$form], WebhookSignature::check_request(self::gateway(), self::RENEWAL));
        }
        try {
            PaymentLifecycle::handle_callback();
            self::fail('the request must be answered');
        } catch (\RuntimeException $answer) {
            self::assertSame(array('answer', 200), array($answer->getMessage(), $answer->getCode()));
        } finally {
            \SUPCheckout_Test_Php_Input::restore();
        }
    }

    /** @return array<string, mixed> What the notification left on the renewal order, without times. */
    private static function order(): array {
        $state = \WC_Order::$saved[self::RENEWAL];
        unset($state['paid'], $state['items'], $state['meta']['UPayments_order_id'], $state['meta']['_simplixpay_upayments_status_requested_v1'], $state['meta']['_simplixpay_upayments_unverified_requested_v1'], $state['meta'][\Simplixi\SUPCheckout\Payment\StatusVerifier::CHARGE_AMOUNT_META], $state['meta']['_supcheckout_notice_unanswered_v1']);
        return $state;
    }

    /**
     * RenewalSettlement asks about a renewal by itself. So the rule that no track of an ordinary
     * order is dropped adds no check to a renewal order: only a pending answer has one, as ever.
     */
    public function test_a_notification_adds_no_check_to_the_order_of_a_renewal(): void {
        $answers = array('captured, not final' => array('CAPTURED', 0), 'pending' => array(null, 1), 'declined, not final' => array('NOT CAPTURED', 0));
        foreach ($answers as $name => list($result, $checks)) {
            self::charged(true);
            $GLOBALS['supcheckout_test_cron'] = array();
            \supcheckout_test_status($result, false);

            self::notify('valid');

            self::assertCount(1, \supcheckout_test_status_requests(), $name);
            self::assertCount($checks, $GLOBALS['supcheckout_test_cron'], $name);
        }
    }

    /** The capture-only path writes its note about a final result that is no capture for ordinary orders only. */
    public function test_a_final_result_that_is_no_capture_is_checked_again_for_a_renewal(): void {
        self::charged(true);
        \supcheckout_test_status('Partially Captured', true);
        // Also when the payment is already noted.
        \WC_Order::$saved[self::RENEWAL]['meta']['_simplixpay_upayments_unapplied_captures_v1'] = array(array('pay-1'));

        $outcome = PaymentLifecycle::process_secondary_capture(self::gateway(), \wc_get_order(self::RENEWAL), 'track-1', \supcheckout_test_claim()['provider_order_id']);

        self::assertSame('secondary_pending', $outcome['reason']);
    }

    /** RenewalSettlement decides about a renewal, so for the checks of ordinary orders its final result is always settled. */
    public function test_any_final_result_of_a_renewal_is_settled_for_the_checks_of_ordinary_orders(): void {
        self::charged(true);
        $state = &\WC_Order::$saved[self::RENEWAL];
        foreach (array('NULL', 'Partially Captured') as $result) {
            $state['meta'] = array(
                '_simplixpay_upayments_status_track_v1' => 'track-1', '_supcheckout_provider_terminal_v1' => 'track-1',
                '_simplixpay_upayments_provider_result_v1' => $result,
            ) + $state['meta'];
            $order = \wc_get_order(self::RENEWAL);
            self::assertTrue((new \ReflectionMethod(PaymentLifecycle::class, 'stored_result_is_settled'))->invoke(null, $order), $result);

            $answer = array('bound' => true, 'terminal' => true, 'classification' => 'INDETERMINATE', 'transaction' => array('result' => $result === 'NULL' ? null : $result));
            self::assertTrue((new \ReflectionMethod(PaymentLifecycle::class, 'is_no_payment'))->invoke(null, $order, 'track-2', $answer), $result);
        }
    }

    /** @return array<string, array{0: bool, 1: string}> */
    public static function answers(): array {
        return array('final' => array(true, 'processing'), 'not final' => array(false, 'on-hold'));
    }

    /** The signature decides nothing: the same order, and a capture that is not final pays nothing. */
    #[DataProvider('answers')]
    public function test_a_signature_never_changes_what_a_notification_does_to_a_renewal(bool $final, string $status): void {
        $orders = array();
        foreach (self::FORMS as $form) {
            self::charged(true);
            \supcheckout_test_status('CAPTURED', $final);

            self::notify($form);

            self::assertSame($status, \WC_Order::$saved[self::RENEWAL]['status'], $form);
            self::assertCount(1, \supcheckout_test_status_requests(), $form);
            $orders[$form] = self::order();
        }
        self::assertEquals($orders['unsigned'], $orders['valid']);
        self::assertEquals($orders['unsigned'], $orders['wrong']);
    }

    /** A signed notification has slots that made-up ones cannot take; it still needs a final capture. */
    public function test_after_a_flood_only_a_signed_notification_of_a_renewal_is_checked_at_once(): void {
        foreach (array('unsigned' => 'on-hold', 'wrong' => 'on-hold', 'valid' => 'processing') as $form => $status) {
            self::charged(true);
            \supcheckout_test_status('CAPTURED', true);
            for ($i = 0; $i < 60; $i++) {
                StatusRateGate::acquire(self::gateway(), 'webhook');
            }

            self::notify($form);

            self::assertSame($status, \WC_Order::$saved[self::RENEWAL]['status'], $form);
            // The settlement has slots of its own: neither kind of notification can stop it.
            for ($i = 0; $i < 60; $i++) {
                StatusRateGate::acquire(self::gateway(), StatusRateGate::SIGNED_WEBHOOK);
            }
            \supcheckout_test_settle();
            self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']), $form);
            self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions, $form);
            \WC_Order::$transitions = array();
        }
    }

    /** @return array<string, array{0: array<string, string>, 1: string, 2: bool}> The wrong keys, UPayments' answer, and whether the charge has its track. */
    public static function credentials(): array {
        $cases = array();
        foreach (array(true, false) as $has_track) {
            $suffix = $has_track ? '' : ', and the answer to the charge was lost';
            $cases['no API key' . $suffix] = array(array('apiKey' => ''), '', $has_track);
            $cases['no Secret Key' . $suffix] = array(array('hmacSecret' => ''), '', $has_track);
            $cases['INVALID_SIGNATURE' . $suffix] = array(array('hmacSecret' => 'wrong'), 'INVALID_SIGNATURE', $has_track);
            $cases['a plain 401' . $suffix] = array(array('apiKey' => 'wrong'), 'Unauthenticated.', $has_track);
        }
        return $cases;
    }

    private static function break_the_keys(array $wrong, string $message): void {
        foreach ($wrong as $name => $value) {
            self::gateway()->$name = $value;
        }
        $GLOBALS['supcheckout_test_status_answer'] = array('response' => array('code' => 401), 'body' => json_encode(array('status' => false, 'message' => $message)));
    }

    private static function correct_the_keys(): void {
        list(self::gateway()->apiKey, self::gateway()->hmacSecret) = array('merchant-key', 'merchant-secret');
    }

    /**
     * The keys stay broken until every check is used up, so the claim is held. The run after
     * the correction pays the order, and the settlement ends the cycle.
     *
     * @param array<string, string> $wrong
     */
    #[DataProvider('credentials')]
    public function test_a_renewal_the_keys_made_impossible_to_check_is_held_and_paid_after_the_correction(array $wrong, string $message, bool $has_track): void {
        foreach (self::FORMS as $form) {
            \WC_Order::$transitions = array();
            self::charged($has_track);
            self::break_the_keys($wrong, $message);

            self::notify($form);

            self::assertSame('on-hold', \WC_Order::$saved[self::RENEWAL]['status'], $form);
            self::assertSame('track-1', \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'), $form);
            for ($i = 0; $i < 6; $i++) {
                \supcheckout_test_settle();
            }
            self::assertSame(array('held', 'result_unknown', 'on-hold'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['hold_reason'], \WC_Order::$saved[self::RENEWAL]['status']), $form);
            self::assertSame('track-1', \WC_Order::meta(self::RENEWAL, '_simplixpay_upayments_unverified_track_v1'), $form . ': still kept');

            // The merchant saves other keys that do not work either; the next correction is not too soon.
            ReconciliationSweep::run('credentials');
            self::assertSame('on-hold', \WC_Order::$saved[self::RENEWAL]['status'], $form);
            if (\WC_Order::meta(self::RENEWAL, self::SWEPT) !== null) {
                \WC_Order::$saved[self::RENEWAL]['meta'][self::SWEPT] = array(time() - 60);
            }
            self::correct_the_keys();
            \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
            // The hourly run leaves a renewal to its own settlement.
            ReconciliationSweep::run();
            self::assertSame('on-hold', \WC_Order::$saved[self::RENEWAL]['status'], $form);
            ReconciliationSweep::run('credentials');
            ReconciliationSweep::run('credentials');

            self::assertSame(array('501 on-hold>processing'), \WC_Order::$transitions, $form . ': paid once');
            // WooCommerce runs woocommerce_payment_complete for the payment.
            RenewalSettlement::after_payment(self::RENEWAL);
            \supcheckout_test_settle();
            self::assertSame(array('resolved', 'pay-1'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id']), $form);
            self::assertCount(1, \supcheckout_test_auto_deduct_posts(), $form);
        }
    }

    /** The check after the correction follows the strict rule too. */
    public function test_the_run_after_the_correction_pays_nothing_that_is_not_final(): void {
        self::charged(false);
        self::break_the_keys(array('hmacSecret' => ''), '');
        self::notify('valid');
        self::correct_the_keys();
        \supcheckout_test_status('CAPTURED', false, array('track_id' => 'track-1'));

        ReconciliationSweep::run('credentials');

        self::assertSame(array('on-hold', 'track-1'), array(\WC_Order::$saved[self::RENEWAL]['status'], \WC_Order::meta(self::RENEWAL, 'UPayments_TrackID')));
        \supcheckout_test_status('NOT CAPTURED', true, array('track_id' => 'track-1'));
        \supcheckout_test_settle();
        self::assertSame(array('resolved', null, 'failed'), array(\supcheckout_test_claim()['state'], \supcheckout_test_claim()['payment_id'], \WC_Order::$saved[self::RENEWAL]['status']));
    }

    /** An on-hold order that is no renewal is not looked at: the merchant put it there. */
    public function test_the_run_after_the_correction_leaves_other_orders_on_hold_alone(): void {
        self::charged(false);
        self::break_the_keys(array('hmacSecret' => ''), '');
        self::notify('unsigned');
        self::correct_the_keys();
        \WC_Order::$saved[self::RENEWAL]['via'] = 'checkout';
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));

        ReconciliationSweep::run('credentials');

        self::assertSame(array(), \supcheckout_test_status_requests());
    }

    /**
     * WooCommerce's unpaid-order job looks at pending orders of the checkout only. A renewal
     * order that somebody set to pending is held like any other when another plugin lets the
     * job take it, and the merchant's check still ends it.
     */
    public function test_a_renewal_that_was_set_to_pending_is_not_cancelled_while_it_cannot_be_checked(): void {
        self::charged(false);
        self::break_the_keys(array('apiKey' => ''), '');
        self::notify('unsigned');
        self::assertTrue(UnpaidOrderHold::filter(true, new \WC_Order(self::RENEWAL)), 'WooCommerce decides about an on-hold order');
        \WC_Order::$saved[self::RENEWAL]['status'] = 'pending';
        \WC_Order::$saved[self::RENEWAL]['created'] = time() - 3600;

        self::assertFalse(UnpaidOrderHold::filter(true, new \WC_Order(self::RENEWAL)));

        self::correct_the_keys();
        \supcheckout_test_status('CAPTURED', true, array('track_id' => 'track-1'));
        self::assertSame(RenewalReview::PAID, RenewalReview::check(self::PARENT, (string) \supcheckout_test_claim()['cycle_key']));
        self::assertTrue(UnpaidOrderHold::filter(true, new \WC_Order(self::RENEWAL)), 'the hold ends with the answer');
    }
}
