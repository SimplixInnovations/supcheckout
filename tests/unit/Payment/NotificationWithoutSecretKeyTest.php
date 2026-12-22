<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;

/**
 * A payment whose notification came while no Secret Key (HMAC) was saved: SUPCheckout could
 * not ask UPayments and kept the track ID. Once the key is saved, the next hourly check must
 * ask, whether or not an hourly check already ran without the key.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NotificationWithoutSecretKeyTest extends TestCase {
    private const START = 1800000000;

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'payment-clock.php';
        require_once $support . 'reconciliation-sweep-stubs.php';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        \supcheckout_test_reset_lost_callback();
        \supcheckout_sweep_test_reset();
        $GLOBALS['supcheckout_test_now'] = self::START;
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-1', array('created' => self::START - 600, 'meta' => array(
            '_simplixpay_upayments_unverified_track_v1' => 'track-1',
            '_simplixpay_upayments_unverified_requested_v1' => 'attempt-1',
        )));
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 201),
            'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
                'result' => 'CAPTURED',
                'isTerminalStatus' => true,
                'track_id' => 'track-1',
                'merchant_requested_order_id' => 'attempt-1',
                'total_price' => '10.000',
                'currency_type' => 'KWD',
                'reference' => '42',
                'payment_id' => 'payment-1',
                'payment_type' => 'knet',
            )))),
        );
    }

    protected function tearDown(): void {
        unset($GLOBALS['supcheckout_test_now']);
    }

    private function sweep(int $minutes, string $secret): void {
        $GLOBALS['supcheckout_test_now'] = self::START + 60 * $minutes;
        \supcheckout_test_reset_wp_options();
        \WC()->gateway->hmacSecret = $secret;
        ReconciliationSweep::run();
    }

    public static function first_check(): array {
        return array(
            'the key is saved before the first hourly check' => array('test-hmac-secret'),
            'an hourly check ran while no key was saved' => array(''),
        );
    }

    #[DataProvider('first_check')]
    public function test_the_payment_is_found_within_the_hour_after_the_key_is_saved(string $secret_at_first_check): void {
        $this->sweep(5, $secret_at_first_check);
        $this->sweep(65, 'test-hmac-secret');

        $order = \SUPCheckout_Test_Lost_Callback_Order::$saved[42];
        self::assertSame('processing', $order['status']);
        self::assertSame(array('payment-1'), $order['completed_with']);
    }
}
