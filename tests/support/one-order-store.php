<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * One order, a clock, and UPayments answers by track (HTTP 500 for a track without one), for
 * tests that run in a separate process.
 */
trait OneOrderStore {
    private const START = 1800000000;
    private const SESSION = '11111111';
    private const ID = 42;
    private const QUEUE = '_simplixpay_upayments_secondary_pending_v1';
    private const UNVERIFIED = '_simplixpay_upayments_unverified_track_v1';
    private const UNVERIFIED_REQUESTED = '_simplixpay_upayments_unverified_requested_v1';
    private const TRUSTED = '_simplixpay_upayments_status_track_v1';

    /** @var array<string,array{0:string,1:string,2:bool}> Track => provider order ID, result, final. */
    private $answers = array();

    protected function setUp(): void {
        require_once __DIR__ . '/payment-clock.php';
        require_once __DIR__ . '/reconciliation-sweep-stubs.php';
        require_once __DIR__ . '/wordpress-payment-runtime.php';
        require_once __DIR__ . '/lost-callback-fixture.php';
    }

    protected function tearDown(): void {
        unset($GLOBALS['supcheckout_test_now']);
    }

    private function fresh_store(bool $hpos): void {
        \supcheckout_test_reset_lost_callback();
        \supcheckout_sweep_test_reset();
        \SUPCheckout_Test_Lost_Callback_Order::$hpos = $hpos;
        $this->at(0);
        $this->answers = array();
        $GLOBALS['supcheckout_test_http_response'] = function ($url) {
            $has_session = strpos($url, '?session_id=' . self::SESSION) !== false;
            $track = $has_session ? 'track-1' : (string) preg_replace('#^.*/#', '', $url);
            if (!isset($this->answers[$track])) {
                return array('response' => array('code' => 500), 'body' => '');
            }
            list($requested, $result, $is_final) = $this->answers[$track];
            return array('response' => array('code' => 201), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
                'result' => $result,
                'isTerminalStatus' => $is_final,
                'track_id' => $track,
                'merchant_requested_order_id' => $requested,
                'total_price' => '10.000',
                'currency_type' => 'KWD',
                'reference' => (string) self::ID,
                'payment_id' => 'payment-' . $track,
                'payment_type' => 'knet',
                'session_id' => self::SESSION,
            )))));
        };
        \SUPCheckout_Test_Lost_Callback_Order::create(self::ID, 'attempt-1', array('created' => self::START - 600));
    }

    private function at(int $minutes): void {
        $GLOBALS['supcheckout_test_now'] = self::START + 60 * $minutes;
        // A new minute: the rate gate's slots are free again, and a dead process holds no lock.
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    private function notify(string $track, string $requested, string $source = 'webhook'): void {
        $order = new \SUPCheckout_Test_Lost_Callback_Order(self::ID);
        PaymentLifecycle::route_callback(\WC()->gateway, $order, $track, $requested, $source);
    }

    private function captured(string $track, string $requested): void {
        $this->answers[$track] = array($requested, 'CAPTURED', true);
    }

    /** A new payment attempt, as an accepted Charge stores it. */
    private function charge_again(string $requested): void {
        $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID]['meta'];
        $meta['_simplixpay_upayments_prior_requested_v1'] = array($meta['UPayments_order_id']);
        $meta['UPayments_order_id'] = $requested;
    }

    /** The payment page of the first attempt can be looked up. */
    private function know_the_session(): void {
        $order = new \SUPCheckout_Test_Lost_Callback_Order(self::ID);
        ChargeLookup::remember($order, 'attempt-1', array('session' => self::SESSION, 'track' => null), self::START - 600);
        $order->save();
    }

    private function run_due_events(): void {
        foreach ($GLOBALS['supcheckout_test_cron'] as $event => $time) {
            if ($time > $GLOBALS['supcheckout_test_now']) {
                continue;
            }
            // WP-Cron removes an event before it runs it.
            unset($GLOBALS['supcheckout_test_cron'][$event]);
            $callback = strpos($event, 'reconcile_secondary') !== false ? 'reconcile_secondary' : 'reconcile_order';
            PaymentLifecycle::$callback(self::ID);
        }
    }

    /** What happens without the customer, the merchant or UPayments. */
    private function nine_hours_pass(): void {
        for ($hour = 1; $hour <= 9; $hour++) {
            $this->at(60 * $hour);
            $this->run_due_events();
            ReconciliationSweep::run();
        }
        $this->at(600);
        $this->run_due_events();
    }

    private function saved(): array {
        return \SUPCheckout_Test_Lost_Callback_Order::$saved[self::ID];
    }
}
