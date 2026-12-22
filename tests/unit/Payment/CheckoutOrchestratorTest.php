<?php

namespace Simplixi\SUPCheckout\Payment;

function time() {
    return isset($GLOBALS['supcheckout_test_payment_runtime_time'])
        ? (int) $GLOBALS['supcheckout_test_payment_runtime_time']
        : \time();
}

function wp_generate_uuid4() {
    $next = isset($GLOBALS['supcheckout_test_payment_runtime_uuid_sequence'])
        ? (int) $GLOBALS['supcheckout_test_payment_runtime_uuid_sequence'] + 1
        : 1;
    $GLOBALS['supcheckout_test_payment_runtime_uuid_sequence'] = $next;

    return sprintf('00000000-0000-4000-8000-%012x', $next);
}

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\AttemptPlan;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\CheckoutOrchestrator;
use Simplixi\SUPCheckout\Payment\StatusVerifier;

final class CheckoutOrchestratorGateway {
    public $domain = 'upayments';
    public $paymentData = array('whitelabled' => false);
    public $paymentIconCalls = 0;
    public $autoDeduction = 'no';
    public $saveCardEnabled = 'no';
    public $multiMerchant = 'no';
    public $ibanNumber = '';
    public $knetCharge = '1.000';
    public $ccCharge = '1.000';
    public $knetChargeType = 'fixed';
    public $ccChargeType = 'fixed';
    public $apiKey = 'test-api-key';
    public $testMode = 'no';
    public $logs = array();

    public function getMode() {
        return $this->testMode === 'yes';
    }

    public function getPaymentIcons() {
        $this->paymentIconCalls++;
        return $this->paymentData;
    }

    public function getCurrencyCode($currency) {
        return $currency;
    }

    public function log($message, $level = 'info') {
        $this->logs[] = array($level, $message);
    }

    /** @var string[] Customer tokens passed to the saved-card Retrieve seam. */
    public $savedCardRequests = array();
    /** Answer of the saved-card Retrieve seam; 'throws' throws. */
    public $savedCards = array('result' => 'failure');

    public function getSavedCards($customer_token) {
        $this->savedCardRequests[] = (string) $customer_token;
        if ($this->savedCards === 'throws') {
            throw new \RuntimeException('down');
        }
        return $this->savedCards;
    }

    /** @var int Display reads: the caller asked for the short time limit. */
    public $displayReads = 0;

    public function read_for_display(callable $read) {
        $this->displayReads++;
        return $read();
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CheckoutOrchestratorTest extends TestCase {
    /**
     * Order double with real meta storage, so a "fresh" database read can differ
     * from the stale object a request loaded at its start. Declared at runtime because
     * the WC_Order test double loads in setUp().
     */
    private function stateful_order(array $meta, $paid = false): \WC_Order {
        $order = new class(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple')))) extends \WC_Order {
            public $meta = array();
            /** What the last save_meta_data() wrote. */
            public $saved_meta = array();
            public $paid = false;
            public $notes = array();
            public function add_order_note($note, $is_customer_note = 0, $added_by_user = false) { $this->notes[] = array($note, $is_customer_note); return 1; }
            public function get_meta($key, $single = true) {
                if (!$single) {
                    return array_map(static function ($value) { return (object) array('value' => $value); }, $this->meta_rows($key));
                }
                return array_key_exists($key, $this->meta) ? $this->meta[$key] : '';
            }
            /** One row per key, except the save-card times, of which an order can have several. */
            public function add_meta_data($key, $value, $unique = false) {
                if (strpos($key, '_supcheckout_token_charge_v1_') === 0) {
                    $this->meta[$key][] = $value;
                    return;
                }
                $this->meta[$key] = $value;
            }
            public function delete_meta_data_value($key, $value) {
                $this->meta[$key] = array_values(array_diff($this->meta_rows($key), array($value)));
                if ($this->meta[$key] === array()) {
                    unset($this->meta[$key]);
                }
            }
            public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
            public function delete_meta_data($key) { unset($this->meta[$key]); }
            public function save_meta_data() { $this->saved_meta = $this->meta; }
            public function is_paid() { return $this->paid; }
            public function needs_payment() { return !$this->paid; }
            public function get_customer_id() { return $GLOBALS['supcheckout_test_checkout_customer'] ?? 7; }
            /** Rows of one meta key, for the CustomerTokenIdentity double. */
            public function meta_rows($key) {
                if (!array_key_exists($key, $this->meta)) {
                    return array();
                }
                return strpos($key, '_supcheckout_token_charge_v1_') === 0 ? $this->meta[$key] : array($this->meta[$key]);
            }
        };
        $order->meta = $meta;
        $order->paid = $paid;
        return $order;
    }

    private function charge_success_executor(callable $during_charge, $link = 'https://sandbox.upayments.com/pay/attempt-a'): callable {
        return static function ($route, $method, $body) use ($during_charge, $link) {
            if ($route !== 'charge') {
                return array();
            }
            $during_charge();
            return array(
                'transport_ok' => true,
                'http_status' => 201,
                'curl_errno' => 0,
                'body' => json_encode(array('status' => true, 'data' => array('link' => $link))),
            );
        };
    }

    public function test_concurrent_attempt_rotation_never_drops_an_attempt(): void {
        // The real OrderLock runs against the option-store database fake.
        \supcheckout_test_reset_wp_options();
        $stale = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $stale;
        // While this request waits for UPayments, a second submit of the same order
        // finished its own Charge and rotated the stored attempt to B.
        $fresh = $this->stateful_order(array(
            'UPayments_order_id' => 'attempt-b',
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-p0'),
        ));
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            $this->charge_success_executor(static function () use ($fresh) {
                $GLOBALS['supcheckout_test_status_orders'][42] = $fresh;
            }),
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('success', $result['result']);
        $current = $fresh->get_meta('UPayments_order_id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $current);
        // Both earlier attempts stay payable: neither P0 nor B is forgotten.
        self::assertSame(array('attempt-p0', 'attempt-b'), $fresh->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    public function test_a_new_charge_attempt_unparks_the_order_for_the_hourly_sweep(): void {
        // U2 review M-2: an order parked out of the sweep (its trusted transaction did
        // not bind) is unparked by the next Charge, under the attempt lock.
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order(array(
            'UPayments_order_id' => 'attempt-p0',
            '_supcheckout_sweep_parked_v1' => 'track-t',
        ));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            $this->charge_success_executor(static function () {}),
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('success', $result['result']);
        self::assertSame('', $order->get_meta('_supcheckout_sweep_parked_v1'));
        self::assertSame(array('attempt-p0'), $order->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    public function test_a_busy_order_lock_fails_closed_without_touching_the_order(): void {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $held = \Simplixi\SUPCheckout\Payment\OrderLock::acquire(42);
        self::assertIsString($held);
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            $this->charge_success_executor(static function () {}),
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array('UPayments_order_id' => 'attempt-p0'), $order->meta);
        // UPayments accepted the Charge, but nothing on the order can match its payment.
        self::assertCount(1, $order->notes);
        self::assertMatchesRegularExpression('/order ID [0-9a-f]{32}\)/', $order->notes[0][0]);
        self::assertStringContainsString('another process was updating the order', $order->notes[0][0]);
        self::assertSame(0, $order->notes[0][1], 'the note is private');
    }

    public function test_an_order_paid_during_charge_is_never_rotated(): void {
        \supcheckout_test_reset_wp_options();
        $stale = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $stale;
        $fresh = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'), true);
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            $this->charge_success_executor(static function () use ($fresh) {
                // A late capture for attempt P0 completed the order meanwhile.
                $GLOBALS['supcheckout_test_status_orders'][42] = $fresh;
            }, 'https://sandbox.upayments.com?session_id=session-1234567890'),
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('attempt-p0', $fresh->get_meta('UPayments_order_id'));
        self::assertSame($fresh->meta, $fresh->saved_meta, 'the extra Charge and its session reach the database');
        self::assertSame(array('session-1234567890'), array_column($fresh->saved_meta[ChargeLookup::ENTRIES_META], 'session'));
        // The new Charge joins the known attempts, so its own capture is noted as a duplicate.
        $prior = $fresh->get_meta('_simplixpay_upayments_prior_requested_v1');
        self::assertIsArray($prior);
        self::assertCount(1, $prior);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $prior[0]);
        self::assertSame('success', $result['result']);
        self::assertStringNotContainsString('sandbox.upayments.com', $result['redirect']);
        self::assertSame('', $fresh->get_meta(StatusVerifier::CHARGE_AMOUNT_META));
    }

    public function test_a1_07_a_successful_charge_records_the_exact_charged_amount_for_its_attempt(): void {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $sent = array();
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function ($route, $method, $body) use (&$sent) {
                if ($route !== 'charge') {
                    return array();
                }
                $sent[] = $body;
                return array(
                    'transport_ok' => true,
                    'http_status' => 201,
                    'curl_errno' => 0,
                    'body' => json_encode(array('status' => true, 'data' => array('link' => 'https://sandbox.upayments.com/pay/attempt-a'))),
                );
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('success', $result['result']);
        self::assertCount(1, $sent);
        self::assertStringContainsString('"amount":10.000', $sent[0]);
        self::assertSame(
            array(
                'requested_order_id' => $order->get_meta('UPayments_order_id'),
                'amount'             => '10.000',
                'currency'           => 'KWD',
            ),
            $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META)
        );
    }

    /**
     * @param array<string,mixed> $meta Order meta.
     * @return array<string,mixed> The decoded Charge payload.
     */
    private function captured_charge_payload(array $meta): array {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order($meta);
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $sent = array();
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function ($route, $method, $body) use (&$sent) {
                if ($route === 'charge') {
                    $sent[] = $body;
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $orchestrator->process(42);

        self::assertCount(1, $sent);
        $payload = json_decode($sent[0], true);
        self::assertIsArray($payload);
        return $payload;
    }

    public function test_a4_02_an_arabic_order_requests_the_arabic_hosted_page(): void {
        $payload = $this->captured_charge_payload(array('wpml_language' => 'ar'));

        self::assertSame('ar', $payload['language']);
        // The static device fingerprint is left as it is.
        self::assertSame('en', $payload['device']['browserDetails']['language']);
    }

    public function test_a4_02_the_wpml_current_language_is_used_when_the_order_has_none(): void {
        if (!function_exists('apply_filters')) {
            eval('function apply_filters($hook, $value = null) {
                return $hook === "wpml_current_language" && isset($GLOBALS["supcheckout_test_wpml_language"])
                    ? $GLOBALS["supcheckout_test_wpml_language"]
                    : $value;
            }');
        }
        $GLOBALS['supcheckout_test_wpml_language'] = 'ar';

        self::assertSame('ar', $this->captured_charge_payload(array())['language']);

        $GLOBALS['supcheckout_test_wpml_language'] = 'en';
        self::assertSame('en', $this->captured_charge_payload(array())['language']);
        // The order's own language wins over the request's.
        self::assertSame('en', $this->captured_charge_payload(array('wpml_language' => 'en'))['language']);
    }

    public function test_a4_02_other_languages_keep_the_english_hosted_page(): void {
        self::assertSame('en', $this->captured_charge_payload(array())['language']);
        self::assertSame('en', $this->captured_charge_payload(array('wpml_language' => 'fr'))['language']);
    }

    /**
     * @param string $test_mode Gateway test-mode setting ('yes' is sandbox).
     * @param array<string,mixed> $data Charge response data.
     * @param array<string,mixed>|null $meta Order meta before the Charge.
     * @return array{0:array, 1:\WC_Order, 2:CheckoutOrchestratorGateway}
     */
    private function process_with_charge_response($test_mode, $data, $meta = null): array {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order($meta ?? array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->testMode = $test_mode;
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route) use ($data) {
                if ($route !== 'charge') {
                    return array();
                }
                return array(
                    'transport_ok' => true,
                    'http_status' => 201,
                    'curl_errno' => 0,
                    'body' => json_encode(array('status' => true, 'data' => $data)),
                );
            },
            supcheckout_test_callback_url_resolver()
        );
        return array($orchestrator->process(42), $order, $gateway);
    }

    public function test_a2_02_live_mode_rejects_a_foreign_http_payment_link_but_records_the_attempt(): void {
        $links = array(
            'link'         => array('link' => 'http://evil.example/pay/attempt-a'),
            'redirect_url' => array('transactionData' => array('redirect_url' => 'http://upayments.com.evil.example/pay/attempt-a')),
        );
        foreach ($links as $label => $data) {
            list($result, $order, $gateway) = $this->process_with_charge_response('no', $data);

            self::assertSame('failure', $result['result'], $label);
            self::assertStringNotContainsString('evil.example', $result['redirect'], $label);
            self::assertContains(array('warning', 'Charge response: no valid redirect URL found.'), $gateway->logs, $label);
            $this->assert_accepted_charge_recorded($order, $label);
        }
    }

    /**
     * UPayments accepted the Charge (status true), so it may capture money. Without the
     * attempt on the order, a later authenticated webhook could never be matched to it.
     */
    public function test_an_accepted_charge_without_a_usable_link_is_recorded_so_its_webhook_still_matches(): void {
        foreach (array(
            'no link'       => array('trackId' => 'track-1'),
            'link too long' => array('link' => str_pad('https://pay.example/hosted?data=', 2049, 'a')),
            'captured'      => array('transactionData' => array('result' => 'CAPTURED')),
            'no data'       => null,
            'text data'     => 'unexpected',
        ) as $label => $data) {
            $GLOBALS['supcheckout_test_subscription_presentation']['notices'] = array();
            list($result, $order) = $this->process_with_charge_response('no', $data);

            self::assertSame('failure', $result['result'], $label);
            self::assertFalse($order->is_paid(), $label);
            $this->assert_accepted_charge_recorded($order, $label);
            self::assertCount(1, $GLOBALS['supcheckout_test_subscription_presentation']['notices'], $label . ': the customer sees one notice');
        }
    }

    public function test_a_first_accepted_charge_without_a_usable_link_becomes_the_current_attempt(): void {
        list(, $order) = $this->process_with_charge_response('no', array(), array());

        self::assertNotSame('', $order->get_meta('UPayments_order_id'));
        self::assertNotSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META));
        self::assertSame('', $order->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    /** An earlier attempt has a payment page and may still capture; one without a link never pushes it out. */
    public function test_an_accepted_charge_without_a_usable_link_never_displaces_an_earlier_attempt(): void {
        $prior = array('p1', 'p2', 'p3', 'p4', 'p5');
        list(, $order) = $this->process_with_charge_response('no', array(), array(
            'UPayments_order_id' => 'attempt-p0',
            StatusVerifier::CHARGE_AMOUNT_META => 'snapshot-p0',
            '_simplixpay_upayments_prior_requested_v1' => $prior,
        ));

        self::assertSame('attempt-p0', $order->get_meta('UPayments_order_id'));
        self::assertSame('snapshot-p0', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META));
        self::assertSame($prior, $order->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    public function test_an_accepted_charge_without_a_usable_link_on_an_order_paid_meanwhile_goes_to_the_order(): void {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function ($route) use ($order) {
                if ($route !== 'charge') {
                    return array();
                }
                $order->paid = true;
                return array('transport_ok' => true, 'http_status' => 201, 'curl_errno' => 0, 'body' => '{"status":true,"data":{}}');
            },
            supcheckout_test_callback_url_resolver()
        );

        self::assertSame('success', $orchestrator->process(42)['result']);
        self::assertSame('attempt-p0', $order->get_meta('UPayments_order_id'), 'a paid order is never rotated');
        self::assertCount(1, $order->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    /** @return \WC_Order The order after a Charge that finished while the order was being paid. */
    private function order_paid_during_charge(array $meta, array $data): \WC_Order {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order($meta);
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function ($route) use ($order, $data) {
                if ($route !== 'charge') {
                    return array();
                }
                $order->paid = true;
                return array('transport_ok' => true, 'http_status' => 201, 'curl_errno' => 0, 'body' => json_encode(array('status' => true, 'data' => $data)));
            },
            supcheckout_test_callback_url_resolver()
        );
        self::assertSame('success', $orchestrator->process(42)['result']);
        return $order;
    }

    public function test_a_charge_on_an_order_paid_meanwhile_is_known_but_changes_nothing_else(): void {
        $before = array(
            'UPayments_order_id' => 'attempt-p0',
            StatusVerifier::CHARGE_AMOUNT_META => 'snapshot-p0',
            '_supcheckout_sweep_parked_v1' => 'track-t',
            '_simplixpay_upayments_prior_requested_v1' => array('p1', 'p2', 'p3', 'p4', 'p5'),
        );

        $order = $this->order_paid_during_charge($before, array('link' => 'https://sandbox.upayments.com?session_id=1234567890'));

        $prior = $order->get_meta('_simplixpay_upayments_prior_requested_v1');
        self::assertSame(array('p2', 'p3', 'p4', 'p5'), array_slice($prior, 0, 4));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $prior[4], 'the newest attempt is never the one dropped');
        self::assertSame($prior[4], ChargeLookup::entries($order)[0]['requested'], 'its lost callback is looked up too');
        self::assertSame(
            array_diff_key($before, array('_simplixpay_upayments_prior_requested_v1' => 1)),
            array_intersect_key($order->meta, array_diff_key($before, array('_simplixpay_upayments_prior_requested_v1' => 1)))
        );
        self::assertSame(array(), $order->notes);
    }

    public function test_a_first_charge_on_an_order_paid_another_way_meanwhile_is_still_known(): void {
        $order = $this->order_paid_during_charge(array(), array('link' => 'https://sandbox.upayments.com?session_id=1234567890'));

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $order->get_meta('UPayments_order_id'), 'a callback can match nothing without it');
        self::assertSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META));
        self::assertSame('', $order->get_meta('_simplixpay_upayments_prior_requested_v1'));
    }

    public function test_an_accepted_charge_stores_its_lookup_identifiers_for_its_own_attempt(): void {
        foreach (array(
            'hosted link' => array(array('link' => 'https://sandbox.upayments.com?session_id=1234567890'), 'success', '1234567890', null),
            'track only, no link' => array(array('trackId' => 'track-1'), 'failure', null, 'track-1'),
        ) as $label => list($data, $result_state, $session, $track)) {
            list($result, $order) = $this->process_with_charge_response('no', $data, array('UPayments_order_id' => 'attempt-p0'));

            self::assertSame($result_state, $result['result'], $label);
            $entries = ChargeLookup::entries($order);
            self::assertCount(1, $entries, $label);
            $attempt = $result_state === 'success' ? $order->get_meta('UPayments_order_id') : $order->get_meta('_simplixpay_upayments_prior_requested_v1')[0];
            self::assertSame(array($attempt, $session, $track), array($entries[0]['requested'], $entries[0]['session'], $entries[0]['track']), $label);
            self::assertEqualsWithDelta(time() + 2700, $order->get_meta(ChargeLookup::DUE_META), 5, $label);
            self::assertSame('lookup', $order->get_meta(ChargeLookup::NOTE_FLAG_META), $label . ': the missing-callback note waits');
        }
    }

    public function test_a_charge_without_identifiers_keeps_the_early_missing_callback_note(): void {
        list($result, $order) = $this->process_with_charge_response('no', array('link' => 'https://pay.example/pay/attempt-a'));

        self::assertSame('success', $result['result']);
        self::assertSame(array(), ChargeLookup::entries($order));
        self::assertSame('', $order->get_meta(ChargeLookup::NOTE_FLAG_META));
    }

    public function test_the_session_of_a_charge_is_never_logged(): void {
        list(, $order, $gateway) = $this->process_with_charge_response('no', array('link' => 'https://sandbox.upayments.com?session_id=1234567890'));

        self::assertStringNotContainsString('1234567890', json_encode(array($gateway->logs, $order->notes)));
    }

    /** The attempt joins the bound identities ahead of older ones, and the merchant gets one private note. */
    private function assert_accepted_charge_recorded(\WC_Order $order, string $label): void {
        self::assertSame('attempt-p0', $order->get_meta('UPayments_order_id'), $label);
        $prior = $order->get_meta('_simplixpay_upayments_prior_requested_v1');
        self::assertIsArray($prior, $label);
        self::assertCount(1, $prior, $label);
        self::assertNotSame('attempt-p0', $prior[0], $label);
        self::assertCount(1, $order->notes, $label);
        self::assertStringContainsString($prior[0], $order->notes[0][0], $label);
        self::assertSame(0, $order->notes[0][1], $label . ': the note is private');
    }

    public function test_a2_02_live_mode_upgrades_an_http_upayments_wallet_link(): void {
        list($result, $order) = $this->process_with_charge_response('no', array(
            'link' => 'http://sandboxapi.upayments.com/get-pay-by-apple?session_id=abc',
        ));

        self::assertSame('success', $result['result']);
        self::assertSame('https://sandboxapi.upayments.com/get-pay-by-apple?session_id=abc', $result['redirect']);
        self::assertNotSame('attempt-p0', $order->get_meta('UPayments_order_id'));
    }

    public function test_a2_02_live_mode_falls_back_to_an_https_redirect_url(): void {
        list($result) = $this->process_with_charge_response('no', array(
            'link' => 'http://evil.example/pay/attempt-a',
            'transactionData' => array('redirect_url' => 'https://pay.example/pay/attempt-a'),
        ));

        self::assertSame('success', $result['result']);
        self::assertSame('https://pay.example/pay/attempt-a', $result['redirect']);
    }

    public function test_a2_02_sandbox_mode_keeps_http_payment_links(): void {
        list($result, $order) = $this->process_with_charge_response('yes', array(
            'link' => 'http://evil.example/get-pay-by-apple',
        ));

        self::assertSame('success', $result['result']);
        self::assertSame('http://evil.example/get-pay-by-apple', $result['redirect']);
        self::assertNotSame('attempt-p0', $order->get_meta('UPayments_order_id'));
    }

    public function test_a1_07_a_rejected_charge_records_no_amount_snapshot(): void {
        \supcheckout_test_reset_wp_options();
        $order = $this->stateful_order(array('UPayments_order_id' => 'attempt-p0'));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function () { return array(); },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META));
    }
    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/wordpress-payment-runtime.php';
        \supcheckout_test_reset_payment_runtime();
    }

    public function test_process_rejects_noncanonical_order_ids_before_woo_lookup(): void {
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function () { return array(); },
            supcheckout_test_callback_url_resolver()
        );

        foreach (array("42\n", '42 ', '+42', '42.0', '4e1', '042') as $invalid) {
            \supcheckout_test_reset_payment_runtime();

            $result = $orchestrator->process($invalid);

            self::assertSame('failure', $result['result'], var_export($invalid, true));
            self::assertSame(array(), $GLOBALS['supcheckout_test_wc_get_order_calls'], var_export($invalid, true));
        }
    }

    public function test_currency_with_terminal_newline_is_rejected_before_provider_request(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            "KWD\n",
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$requests) {
                $requests[] = array($route, $method, $body);
                return null;
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $requests);
    }

    public function test_iban_with_terminal_newline_is_rejected_before_provider_request(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->multiMerchant = 'yes';
        $gateway->ibanNumber = "KW81CBKU0000000000001234560101\n";
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$requests) {
                $requests[] = array($route, $method, $body);
                return null;
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $requests);
    }

    public function test_multimerchant_charge_newline_already_fails_closed_before_provider_request(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->multiMerchant = 'yes';
        $gateway->ibanNumber = 'KW81CBKU0000000000001234560101';
        $gateway->knetCharge = "1.000\n";
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$requests) {
                $requests[] = array($route, $method, $body);
                return null;
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $requests);
    }

    public function test_process_keeps_positive_integer_order_ids_compatible(): void {
        $orchestrator = new CheckoutOrchestrator(
            new CheckoutOrchestratorGateway(),
            static function () { return ''; },
            static function () { return array(); },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(42), $GLOBALS['supcheckout_test_wc_get_order_calls']);
    }

    public function test_classic_one_time_purchase_accepts_the_unfilled_interval_select(): void {
        // The interval select posts '' until subscription-checkout.js fills it in;
        // a delayed or blocked script must not block a one-time purchase.
        $_POST = array('upay_subscription_plan' => 'one_time', 'upay_subscription_interval' => '');
        $gateway = new CheckoutOrchestratorGateway();
        $GLOBALS['supcheckout_test_status_orders'][42] = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $charges = 0;
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route) use (&$charges) {
                if ($route === 'charge') {
                    $charges++;
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $orchestrator->process(42);

        self::assertSame(1, $charges, 'a one-time purchase reaches the Charge request');
        self::assertNotContains(array('Please select a valid Billing Interval.', 'error'), $GLOBALS['supcheckout_test_subscription_presentation']['notices']);
    }

    public function test_classic_subscription_plan_still_rejects_an_empty_interval(): void {
        $_POST = array('upay_subscription_plan' => 'monthly', 'upay_subscription_interval' => '');
        $gateway = new CheckoutOrchestratorGateway();
        $GLOBALS['supcheckout_test_status_orders'][42] = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('custom_type', 7))));
        $charges = 0;
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route) use (&$charges) {
                if ($route === 'charge') {
                    $charges++;
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        self::assertSame('failure', $orchestrator->process(42)['result']);
        self::assertSame(0, $charges);
    }

    public function test_classic_rejects_explicitly_opted_out_subscription_product_before_provider_request(): void {
        $this->assert_classic_opt_out_rejected('custom_type');
    }

    public function test_a_new_type_subscription_product_is_a_subscription_line_too(): void {
        // WordPress.org readiness B3: fresh installs type subscription products supcheckout_subscription.
        $this->assert_classic_opt_out_rejected('supcheckout_subscription');
    }

    private function assert_classic_opt_out_rejected(string $type): void {
        $_POST = array(
            'upay_subscription_plan' => 'monthly',
            'upay_subscription_interval' => '1',
        );

        $gateway = new CheckoutOrchestratorGateway();
        $gateway->paymentData = null;
        $product = new \WC_Product($type, 789);
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product($product))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][789]['_upay_disable_subscription'] = 'yes';

        $request_body_calls = 0;
        $provider_requests = array();
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () use (&$request_body_calls) {
                $request_body_calls++;
                return '';
            },
            static function ($route, $method, $body) use (&$provider_requests) {
                $provider_requests[] = array($route, $method, $body);
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(0, $request_body_calls);
        self::assertSame(0, $gateway->paymentIconCalls);
        self::assertSame(array(), $provider_requests);
        self::assertContains(
            array('warning', 'Subscription plan rejected: product-level opt-out.'),
            $gateway->logs
        );
    }

    public function test_store_api_rejects_explicitly_opted_out_subscription_product_before_provider_request(): void {
        if (!defined('REST_REQUEST')) {
            define('REST_REQUEST', true);
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout';

        $gateway = new CheckoutOrchestratorGateway();
        $gateway->paymentData = null;
        $product = new \WC_Product('custom_type', 789);
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product($product))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][789]['_upay_disable_subscription'] = 'yes';

        $request_body_calls = 0;
        $provider_requests = array();
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () use (&$request_body_calls) {
                $request_body_calls++;
                return json_encode(array(
                    'extensions' => array(
                        'upayments' => array(
                            'upay_subscription_plan' => 'monthly',
                            'upay_subscription_interval' => '1',
                        ),
                    ),
                ));
            },
            static function ($route, $method, $body) use (&$provider_requests) {
                $provider_requests[] = array($route, $method, $body);
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(1, $request_body_calls);
        self::assertSame(0, $gateway->paymentIconCalls);
        self::assertSame(array(), $provider_requests);
        self::assertContains(
            array('warning', 'Subscription plan rejected: product-level opt-out.'),
            $gateway->logs
        );
    }

    public function test_same_second_retries_use_distinct_provider_order_ids(): void {
        $GLOBALS['supcheckout_test_payment_runtime_time'] = 1700000000;
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $provider_order_ids = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$provider_order_ids) {
                if ($route === 'charge' && $method === 'POST' && is_string($body)) {
                    $payload = json_decode($body, true);
                    if (is_array($payload) && isset($payload['order']['id'])) {
                        $provider_order_ids[] = $payload['order']['id'];
                    }
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $first = $orchestrator->process(42);
        $second = $orchestrator->process(42);

        self::assertSame('failure', $first['result']);
        self::assertSame('failure', $second['result']);
        self::assertCount(2, $provider_order_ids);
        self::assertIsString($provider_order_ids[0]);
        self::assertIsString($provider_order_ids[1]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $provider_order_ids[0]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $provider_order_ids[1]);
        self::assertNotSame($provider_order_ids[0], $provider_order_ids[1]);
    }

    /**
     * Hardening T5 (A6-01): the availability getter no longer queues a notice, so place
     * order is the one place an outage is reported, exactly once, before any Charge.
     */
    public function test_place_order_during_an_availability_outage_reports_the_failure_exactly_once(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->paymentData = null;
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $provider_requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$provider_requests) {
                $provider_requests[] = $route;
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $provider_requests, 'no Charge is sent');
        self::assertSame(
            array(array('Payment methods could not be loaded. Please try again.', 'error')),
            $GLOBALS['supcheckout_test_subscription_presentation']['notices']
        );
    }

    public function test_rejected_charge_leaves_a_private_order_note_with_the_sanitized_provider_reason(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) {
                if ($route === 'charge') {
                    // The real transport (supcheckout.php) sets transport_ok only for 2xx,
                    // while keeping the status and body of a 4xx/5xx response.
                    return array(
                        'transport_ok' => false,
                        'http_status' => 400,
                        'curl_errno' => 0,
                        'body' => json_encode(array(
                            'status' => false,
                            'message' => 'The given data was invalid.',
                            'errors' => array('paymentGateway.src' => array('The payment gateway src field is required.')),
                        )),
                    );
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertCount(1, $order->notes);
        self::assertStringContainsString('HTTP 400', $order->notes[0]);
        self::assertStringContainsString('paymentGateway.src: The payment gateway src field is required.', $order->notes[0]);
        $notices = $GLOBALS['supcheckout_test_subscription_presentation']['notices'];
        self::assertSame(array(array('Payment request could not be completed. Please try again.', 'error')), $notices);
    }

    public function test_declared_charge_failure_on_201_leaves_a_private_order_note(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) {
                return $route === 'charge'
                    ? array('transport_ok' => true, 'http_status' => 201, 'curl_errno' => 0, 'body' => json_encode(array('status' => false, 'message' => 'Merchant account is not active.')))
                    : array();
            },
            supcheckout_test_callback_url_resolver()
        );

        self::assertSame('failure', $orchestrator->process(42)['result']);
        self::assertCount(1, $order->notes);
        self::assertStringContainsString('HTTP 201', $order->notes[0]);
        self::assertStringContainsString('Merchant account is not active.', $order->notes[0]);
    }

    public function test_unreachable_provider_leaves_a_network_order_note(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) {
                return $route === 'charge'
                    ? array('transport_ok' => false, 'http_status' => 0, 'curl_errno' => 28, 'body' => '')
                    : array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $orchestrator->process(42);

        self::assertCount(1, $order->notes);
        self::assertStringContainsString('could not be reached', $order->notes[0]);
    }

    /**
     * UPayments request signing: a Charge that cannot be signed (live mode, no Secret Key
     * (HMAC)) is never sent by the transport. The shopper gets the generic notice; the
     * merchant's note names the missing secret instead of a network failure.
     */
    public function test_an_unsigned_charge_is_never_sent_and_the_note_names_the_missing_secret(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) {
                return $route === 'charge'
                    ? array('transport_ok' => false, 'body' => null, 'http_status' => 0, 'curl_errno' => 0, 'signing_error' => 'secret_missing')
                    : array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(
            array(array('Payment request could not be completed. Please try again.', 'error')),
            $GLOBALS['supcheckout_test_subscription_presentation']['notices']
        );
        self::assertCount(1, $order->notes);
        self::assertStringContainsString('was not sent', $order->notes[0]);
        self::assertStringContainsString('Secret Key (HMAC)', $order->notes[0]);
        self::assertStringContainsString('reason code: secret_missing', $order->notes[0]);
        self::assertStringNotContainsString('could not be reached', $order->notes[0]);
        self::assertSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META), 'no attempt is recorded');
    }

    /** Round 1 L-4: a Charge URL that cannot be signed is not blamed on a missing secret. */
    public function test_an_unsignable_charge_note_names_its_own_cause(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) {
                return $route === 'charge'
                    ? array('transport_ok' => false, 'body' => null, 'http_status' => 0, 'curl_errno' => 0, 'signing_error' => 'unsignable_request')
                    : array();
            },
            supcheckout_test_callback_url_resolver()
        );

        self::assertSame('failure', $orchestrator->process(42)['result']);
        self::assertCount(1, $order->notes);
        self::assertStringContainsString('was not sent', $order->notes[0]);
        self::assertStringContainsString('reason code: unsignable_request', $order->notes[0]);
        self::assertStringNotContainsString('no Secret Key (HMAC) is saved', $order->notes[0]);
        self::assertSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META), 'no attempt is recorded');
    }

    /** A 401 INVALID_SIGNATURE Charge is not retried and changes no order state. */
    public function test_a_signature_rejected_charge_is_not_retried(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(42, 'KWD', '10.000', array(new \WC_Order_Item_Product(new \WC_Product('simple'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $charges = 0;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$charges) {
                if ($route !== 'charge') {
                    return array();
                }
                $charges++;
                return array(
                    'transport_ok' => false,
                    'http_status' => 401,
                    'curl_errno' => 0,
                    'body' => '{"status":false,"message":"INVALID_SIGNATURE"}',
                    'signature_rejected' => true,
                );
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(1, $charges, 'exactly one Charge request');
        self::assertCount(1, $order->notes);
        self::assertStringContainsString('HTTP 401', $order->notes[0]);
        self::assertStringContainsString('check the Secret Key (HMAC) and the server clock', $order->notes[0]);
        self::assertStringContainsString('reason code: signature_rejected', $order->notes[0]);
        self::assertSame('', $order->get_meta(StatusVerifier::CHARGE_AMOUNT_META), 'no attempt is recorded');
        self::assertSame(
            array(array('Payment request could not be completed. Please try again.', 'error')),
            $GLOBALS['supcheckout_test_subscription_presentation']['notices']
        );
    }

    public function test_callback_urls_use_woocommerce_api_request_url_authority(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $wc = $GLOBALS['supcheckout_test_subscription_presentation']['wc'];
        $wc->api_request_url_value = 'https://shop.example.test/store/wc-api/wc_upayments/';
        $charge_body = null;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$charge_body) {
                if ($route === 'charge' && $method === 'POST' && is_string($body)) {
                    $charge_body = json_decode($body, true);
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(array('wc_upayments', null)), $wc->api_request_url_calls);
        self::assertIsArray($charge_body);
        self::assertSame(
            'https://shop.example.test/store/wc-api/wc_upayments/?page=success&wc_order_id=42',
            $charge_body['returnUrl']
        );
        self::assertSame(
            'https://shop.example.test/store/wc-api/wc_upayments/?page=error&wc_order_id=42',
            $charge_body['cancelUrl']
        );
        self::assertSame(
            'https://shop.example.test/store/wc-api/wc_upayments/?wc_order_id=42',
            $charge_body['notificationUrl']
        );
        self::assertStringStartsWith('https://shop.example.test/', $charge_body['returnUrl']);
        self::assertStringNotContainsString('https://example.test/', $charge_body['returnUrl']);
        self::assertStringNotContainsString('https://example.test/', $charge_body['cancelUrl']);
        self::assertStringNotContainsString('https://example.test/', $charge_body['notificationUrl']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_site_url_calls']);
    }

    public function test_callback_urls_append_query_args_on_plain_wc_api_base(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $wc = $GLOBALS['supcheckout_test_subscription_presentation']['wc'];
        $wc->api_request_url_value = 'https://shop.example.test/store/?wc-api=wc_upayments';
        $charge_body = null;

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$charge_body) {
                if ($route === 'charge' && $method === 'POST' && is_string($body)) {
                    $charge_body = json_decode($body, true);
                }
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertIsArray($charge_body);
        self::assertSame(
            'https://shop.example.test/store/?wc-api=wc_upayments&page=success&wc_order_id=42',
            $charge_body['returnUrl']
        );
        self::assertSame(
            'https://shop.example.test/store/?wc-api=wc_upayments&page=error&wc_order_id=42',
            $charge_body['cancelUrl']
        );
        self::assertSame(
            'https://shop.example.test/store/?wc-api=wc_upayments&wc_order_id=42',
            $charge_body['notificationUrl']
        );
    }

    public function test_invalid_wc_api_url_fails_closed_before_provider_request(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $wc = $GLOBALS['supcheckout_test_subscription_presentation']['wc'];
        $wc->api_request_url_value = '';
        $provider_requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$provider_requests) {
                $provider_requests[] = array($route, $method, $body);
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $provider_requests);
    }

    public function test_overlong_callback_urls_still_fail_closed_before_provider_request(): void {
        $gateway = new CheckoutOrchestratorGateway();
        $order = new \WC_Order(
            42,
            'KWD',
            '10.000',
            array(new \WC_Order_Item_Product(new \WC_Product('simple')))
        );
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $wc = $GLOBALS['supcheckout_test_subscription_presentation']['wc'];
        $wc->api_request_url_value = 'https://shop.example.test/' . str_repeat('a', 220) . '/wc-api/wc_upayments/';
        $provider_requests = array();

        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route, $method, $body) use (&$provider_requests) {
                $provider_requests[] = array($route, $method, $body);
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        $result = $orchestrator->process(42);

        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $provider_requests);
    }

    /**
     * Drives a logged-in Classic white-label selected-card checkout (card source,
     * save-card enabled) through Phase A to the selected-card token gate.
     *
     * Characterizes the invariant that Section M persistence verification relies
     * on: the selected-card branch either fails closed or binds a canonical token
     * with a non-null scope, so a selected card never reaches Section M as an
     * ordinary (null-tuple) payment.
     *
     * @return array{0: array, 1: string[], 2: \WC_Order, 3: CheckoutOrchestratorGateway}
     */
    private function process_selected_card_checkout(): array {
        $_POST = array(
            'payment_method' => 'upayments',
            'upayment_payment_type' => 'cc',
            'card_token' => 'sc-probe-card-token',
            'upay_subscription_plan' => 'one_time',
        );
        $GLOBALS['supcheckout_test_status_logged_in'] = true;
        $GLOBALS['supcheckout_test_status_user_id'] = 7;
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->saveCardEnabled = 'yes';
        $gateway->paymentData = array(
            'whitelabled' => true,
            'payment' => array('knet' => 'KNET', 'cc' => 'Credit Card'),
        );
        $order = $this->stateful_order(array());
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $provider_routes = array();
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            static function ($route) use (&$provider_routes) {
                $provider_routes[] = $route;
                return array();
            },
            supcheckout_test_callback_url_resolver()
        );

        return array($orchestrator->process(42), $provider_routes, $order, $gateway);
    }

    private function assert_selected_card_failed_before_persistence(array $result, array $provider_routes, \WC_Order $order, CheckoutOrchestratorGateway $gateway): void {
        self::assertSame('failure', $result['result']);
        self::assertSame(array(), $gateway->savedCardRequests, 'no saved-card Retrieve request');
        self::assertSame(array(), $provider_routes, 'no Charge or other provider request');
        foreach (array('_upay_credit_card_token', '_upay_customer_unique_token', '_upay_customer_token_kind_v1', '_upay_customer_token_scope_v1', '_upay_customer_token_generation_v1') as $key) {
            self::assertSame('', $order->get_meta($key), 'no Section H snapshot is written: ' . $key);
        }
    }

    public function test_selected_card_without_a_valid_identity_secret_fails_before_persistence_and_charge(): void {
        [$result, $provider_routes, $order, $gateway] = $this->process_selected_card_checkout();

        $this->assert_selected_card_failed_before_persistence($result, $provider_routes, $order, $gateway);
        // Section J ran (the card source was recorded), so the generic notice below
        // comes from the selected-card identity gate, not an earlier shared gate.
        self::assertSame('cc', $order->get_meta('UPayments_Checkout_Selected'));
        self::assertSame(
            array(array('Payment request could not be completed. Please try again.', 'error')),
            $GLOBALS['supcheckout_test_subscription_presentation']['notices']
        );
    }

    public function test_selected_card_without_valid_provenance_fails_before_persistence_and_charge(): void {
        // A valid secret context (scope and generation), but no provenance record
        // for this user at that scope: the canonical token cannot be bound.
        $GLOBALS['supcheckout_test_migration_core']['context_override'] = array(
            'state' => 'valid',
            'scope' => str_repeat('1', 32),
            'generation_id' => str_repeat('0', 31) . '1',
        );

        [$result, $provider_routes, $order, $gateway] = $this->process_selected_card_checkout();

        $this->assert_selected_card_failed_before_persistence($result, $provider_routes, $order, $gateway);
        self::assertSame(
            array(array('Please log in to use a saved card.', 'error')),
            $GLOBALS['supcheckout_test_subscription_presentation']['notices'],
            'the provenance gate (not an earlier one) rejects the selected card'
        );
    }

    // --- A1-08: the cards the customer had before a new-card subscription Charge. ---

    private const RENEWAL_SCOPE = '11111111111111111111111111111111';
    private const RENEWAL_GENERATION = '22222222222222222222222222222222';

    /**
     * A new-card subscription checkout by customer 7.
     *
     * @param string $token_reason 'created' or 'existing' (get_or_establish_token()).
     * @param mixed  $saved_cards  getSavedCards() answer.
     * @param array  $meta         Order meta before checkout.
     * @param string $plan         Selected plan; 'one_time' saves the card without a plan.
     * @param array|null $charge_answer Charge transport outcome; null for an accepted Charge.
     * @param string|null $card    A saved card the customer chooses instead of a new one.
     * @return array{0: array, 1: list<array>, 2: \WC_Order, 3: CheckoutOrchestratorGateway} Result,
     *               the order meta saved when the Charge was sent (one per Charge), order, gateway.
     */
    private function new_card_checkout(string $token_reason, $saved_cards, array $meta = array(), string $plan = 'monthly', ?array $charge_answer = null, ?string $card = null): array {
        \supcheckout_test_reset_wp_options();
        $GLOBALS['supcheckout_test_migration_core']['context_override'] = array(
            'state' => 'valid',
            'scope' => self::RENEWAL_SCOPE,
            'generation_id' => self::RENEWAL_GENERATION,
        );
        $GLOBALS['supcheckout_test_token_result'] = array(
            'success' => true,
            'token' => '45871236',
            'reason' => $token_reason,
            'kind' => 'canonical',
            'scope' => self::RENEWAL_SCOPE,
            'secret_generation_id' => self::RENEWAL_GENERATION,
        );
        $_POST = array(
            'payment_method' => 'upayments',
            'upayment_payment_type' => 'cc',
            'upay_subscription_plan' => $plan,
            'upay_subscription_interval' => $plan === 'one_time' ? '' : '1',
        ) + ($card === null ? array('save_card' => '1') : array('card_token' => $card));
        $GLOBALS['supcheckout_test_migration_core']['provenance'][7][self::RENEWAL_SCOPE][self::RENEWAL_GENERATION] = array(
            'token' => '45871236', 'kind' => 'canonical', 'secret_generation_id' => self::RENEWAL_GENERATION,
        );
        $GLOBALS['supcheckout_test_status_logged_in'] = true;
        $GLOBALS['supcheckout_test_status_user_id'] = 7;
        $gateway = new CheckoutOrchestratorGateway();
        $gateway->saveCardEnabled = 'yes';
        $gateway->autoDeduction = 'yes';
        $gateway->savedCards = $saved_cards;
        $gateway->paymentData = array('whitelabled' => true, 'payment' => array('cc' => 'Credit Card'));
        $order = $this->stateful_order($meta);
        $reflection = new \ReflectionProperty(\WC_Order::class, 'items');
        $reflection->setValue($order, array(new \WC_Order_Item_Product(new \WC_Product($plan === 'one_time' ? 'simple' : 'custom_type'))));
        $GLOBALS['supcheckout_test_status_orders'][42] = $order;
        $at_charge = array();
        $orchestrator = new CheckoutOrchestrator(
            $gateway,
            static function () { return ''; },
            function ($route, $method, $body) use (&$at_charge, $order, $charge_answer) {
                $accepted = $this->charge_success_executor(static function () use (&$at_charge, $order) { $at_charge[] = $order->saved_meta; });
                $answer = $accepted($route, $method, $body);
                return $route === 'charge' && $charge_answer !== null ? $charge_answer : $answer;
            },
            supcheckout_test_callback_url_resolver()
        );

        return array($orchestrator->process(42), $at_charge, $order, $gateway);
    }

    public function test_new_card_subscription_stores_digest_baseline_before_charge(): void {
        $cards = array('result' => 'success', 'data' => array(
            array('token' => 'card-token-one', 'number' => '411111******1111', 'brand' => 'VISA', 'scheme' => 'VISA'),
            array('token' => 'card-token-two', 'number' => '511111******2222', 'brand' => 'MASTERCARD', 'scheme' => 'MASTERCARD'),
        ));
        [$result, $at_charge, $order, $gateway] = $this->new_card_checkout('existing', $cards);

        self::assertSame('success', $result['result']);
        self::assertCount(1, $at_charge);
        self::assertSame(array('45871236'), $gateway->savedCardRequests, 'one card read');
        self::assertSame(1, $gateway->displayReads, 'with the short time limit');
        $baseline = $at_charge[0]['_supcheckout_card_baseline_v1'];
        self::assertSame('known', $baseline['state']);
        self::assertSame($order->get_meta('UPayments_order_id'), $baseline['requested'], 'bound to this Charge');
        self::assertSame(self::RENEWAL_SCOPE, $baseline['scope']);
        self::assertSame(self::RENEWAL_GENERATION, $baseline['generation']);
        self::assertCount(2, $baseline['digests']);
        foreach ($baseline['digests'] as $digest) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $digest);
        }
        $this->assert_one_charge_time($at_charge[0]);
        $stored = json_encode($at_charge[0]) . json_encode($gateway->logs) . json_encode($order->notes);
        foreach (array('card-token-one', 'card-token-two', '411111', '511111') as $secret) {
            self::assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_created_token_uses_empty_baseline_without_a_call(): void {
        [$result, $at_charge, , $gateway] = $this->new_card_checkout('created', null);

        self::assertSame('success', $result['result']);
        self::assertSame(array(), $gateway->savedCardRequests);
        self::assertSame('known', $at_charge[0]['_supcheckout_card_baseline_v1']['state']);
        self::assertSame(array(), $at_charge[0]['_supcheckout_card_baseline_v1']['digests']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusable_card_lists(): array {
        return array(
            'no answer' => array(null),
            'refused' => array(array('result' => 'failure')),
            'no list' => array(array('result' => 'success', 'data' => 'x')),
            'a row that is not a card' => array(array('result' => 'success', 'data' => array('x'))),
            'a card without a token' => array(array('result' => 'success', 'data' => array(array('token' => 'ok'), array('number' => '4111')))),
            'an exception' => array('throws'),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusable_card_lists')]
    public function test_baseline_failure_does_not_block_checkout($saved_cards): void {
        [$result, $at_charge] = $this->new_card_checkout('existing', $saved_cards);

        self::assertSame('success', $result['result']);
        self::assertCount(1, $at_charge);
        self::assertSame('unavailable', $at_charge[0]['_supcheckout_card_baseline_v1']['state']);
        self::assertSame(array(), $at_charge[0]['_supcheckout_card_baseline_v1']['digests']);
    }

    public function test_a_second_save_card_charge_of_the_same_order_makes_the_baseline_unavailable(): void {
        // The earlier payment page may still add its card after this read.
        [$result, $at_charge, , $gateway] = $this->new_card_checkout('existing', array('result' => 'success', 'data' => array()), array(
            self::CHARGE_KEY => array((\time() - 600) . '.000001'),
        ));

        self::assertSame('success', $result['result']);
        self::assertSame(array(), $gateway->savedCardRequests, 'the answer could not be used, so UPayments is not asked');
        self::assertSame('unavailable', $at_charge[0]['_supcheckout_card_baseline_v1']['state']);
    }

    /** @return array Order meta after a new-card subscription attempt, as a retry finds it. */
    private function meta_after_a_subscription_attempt(): array {
        [, , $order] = $this->new_card_checkout('created', null);
        // Checkout clears the earlier attempt's customer token record (the double does not).
        $meta = array_filter($order->meta, static function ($key) { return strpos((string) $key, '_upay_customer_') !== 0; }, ARRAY_FILTER_USE_KEY);
        self::assertSame('known', $meta['_supcheckout_card_baseline_v1']['state']);
        return $meta;
    }

    public function test_every_charge_with_the_customer_token_adds_its_own_time_for_the_paying_user(): void {
        $meta = $this->meta_after_a_subscription_attempt();
        $cards = array('result' => 'success', 'data' => array(array('token' => 'card-token-one')));

        [$result, $at_charge, $order] = $this->new_card_checkout('existing', $cards, $meta, 'one_time', null, 'card-token-one');

        self::assertSame('success', $result['result'], json_encode($GLOBALS['supcheckout_test_subscription_presentation']['notices']));
        self::assertCount(2, $at_charge[0][self::CHARGE_KEY] ?? array(), 'a payment with a saved card counts too, and before the Charge is sent');
        self::assertCount(2, array_unique($order->meta[self::CHARGE_KEY]));
    }

    public function test_an_ordinary_payment_stores_no_charge_time(): void {
        list(, $order) = $this->process_with_charge_response('no', array('link' => 'https://sandbox.upayments.com/pay/a'));

        self::assertSame(array(), array_filter(array_keys($order->meta), static function ($key) { return strpos((string) $key, '_supcheckout_token_charge') === 0; }));
    }

    /** @return array<string, array{0: array, 1: bool}> Charge outcome, and whether it can never be paid. */
    public static function unsuccessful_charges(): array {
        $answer = static function ($status, $body, array $more = array()) {
            return $more + array('transport_ok' => $status >= 200 && $status < 300, 'http_status' => $status, 'curl_errno' => 0, 'body' => $body);
        };
        return array(
            'never sent' => array($answer(0, null, array('signing_error' => 'secret_missing')), true),
            'refused' => array($answer(422, '{"status":false}'), true),
            'not signed in' => array($answer(401, '{"status":false}'), true),
            'declared failed' => array($answer(201, '{"status":false,"message":"no"}'), true),
            'timeout' => array(array('curl_errno' => 1) + $answer(0, null), false),
            'server error' => array($answer(502, 'bad gateway'), false),
            'request timeout' => array($answer(408, ''), false),
            'conflict' => array($answer(409, ''), false),
            'cut off' => array($answer(422, null), true),
            'unreadable' => array($answer(201, '<html>'), false),
            'empty' => array($answer(201, ''), false),
            'no status' => array($answer(201, '{"data":{}}'), false),
            'another success code' => array($answer(200, '{"status":false}'), false),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsuccessful_charges')]
    public function test_a_certainly_refused_charge_leaves_the_earlier_card_check_as_it_was(array $answer, bool $certain): void {
        $before = $this->meta_after_a_subscription_attempt();

        [$result, $at_charge, $order] = $this->new_card_checkout('existing', array('result' => 'success', 'data' => array()), $before, 'monthly', $answer);

        self::assertSame('failure', $result['result']);
        self::assertCount(2, $at_charge[0][self::CHARGE_KEY]);
        self::assertCount($certain ? 1 : 2, $order->saved_meta[self::CHARGE_KEY]);
        self::assertSame($certain, $order->saved_meta['_supcheckout_card_baseline_v1'] === $before['_supcheckout_card_baseline_v1']);
        if ($certain) {
            self::assertSame($before[self::CHARGE_KEY], $order->saved_meta[self::CHARGE_KEY]);
        }
    }

    public function test_a_refused_first_charge_leaves_nothing_and_the_next_try_is_known(): void {
        [, , $order] = $this->new_card_checkout('created', null, array(), 'monthly', array('transport_ok' => false, 'http_status' => 400, 'curl_errno' => 0, 'body' => '{}'));

        self::assertArrayNotHasKey(self::CHARGE_KEY, $order->saved_meta);
        self::assertArrayNotHasKey('_supcheckout_card_baseline_v1', $order->saved_meta);
    }

    public function test_an_order_of_another_customer_has_no_usable_baseline(): void {
        $GLOBALS['supcheckout_test_checkout_customer'] = 8;
        [$result, $at_charge, , $gateway] = $this->new_card_checkout('existing', array('result' => 'success', 'data' => array()));
        unset($GLOBALS['supcheckout_test_checkout_customer']);

        self::assertSame('success', $result['result']);
        self::assertSame(array(), $gateway->savedCardRequests);
        self::assertSame('unavailable', $at_charge[0]['_supcheckout_card_baseline_v1']['state']);
        $this->assert_one_charge_time($at_charge[0]);
    }

    public function test_buying_again_with_a_saved_card_records_it_within_a_day_of_another_new_card_payment(): void {
        // The first purchase of this customer ended as "Card needed" a moment ago.
        $this->meta_after_a_subscription_attempt();
        $cards = array('result' => 'success', 'data' => array(array('token' => 'card-token-one'), array('token' => 'card-token-two')));

        [$result, , $order] = $this->new_card_checkout('existing', $cards, array(), 'monthly', null, 'card-token-two');

        self::assertSame('success', $result['result']);
        AttemptPlan::apply($order, $order->get_meta('UPayments_order_id'));
        self::assertSame('card-token-two', $order->get_meta('_upay_credit_card_token'), 'the verified capture keeps it as the renewal card');
        self::assertSame('monthly', $order->get_meta('_upay_subscription_plan'));
        self::assertSame('active', $order->get_meta('_upay_subscription_status'));
        self::assertFalse(\Simplixi\SUPCheckout\Subscription\RenewalCardCapture::stamp($order, array('merchant_requested_order_id' => $order->get_meta('UPayments_order_id'))), 'no card check is needed');
        self::assertFalse(\Simplixi\SUPCheckout\Subscription\RenewalCardCapture::needs_card($order));
    }

    private const CHARGE_KEY = '_supcheckout_token_charge_v1_7';

    private function assert_one_charge_time(array $meta): void {
        self::assertCount(1, $meta[self::CHARGE_KEY] ?? array());
        self::assertMatchesRegularExpression('/^[0-9]{10}\.[0-9]{6}$/D', $meta[self::CHARGE_KEY][0]);
        self::assertEqualsWithDelta(\time(), (int) $meta[self::CHARGE_KEY][0], 5);
    }

    public function test_a_one_time_save_card_charge_stores_its_time_but_no_baseline(): void {
        [$result, $at_charge, , $gateway] = $this->new_card_checkout('existing', array('result' => 'success', 'data' => array()), array(), 'one_time');

        self::assertSame('success', $result['result']);
        self::assertSame(array(), $gateway->savedCardRequests);
        self::assertArrayNotHasKey('_supcheckout_card_baseline_v1', $at_charge[0]);
        $this->assert_one_charge_time($at_charge[0]);
    }

    // --- L4: every attempt keeps the plan it was made with. ---

    private const STORED_PLAN = array(
        '_upay_subscription_plan' => 'monthly',
        '_upay_subscription_interval' => '3',
        '_upay_subscription_status' => 'active',
        'UPayments_AutoDeduction' => 'no',
    );

    public function test_a_one_time_retry_takes_the_plan_off_the_order_but_the_earlier_attempt_keeps_it(): void {
        [$result, , $order] = $this->new_card_checkout('existing', null, self::STORED_PLAN + array(
            'UPayments_order_id' => 'attempt-p1',
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-p0'),
        ), 'one_time');

        self::assertSame('success', $result['result']);
        self::assertSame(array(), array_intersect_key($order->meta, self::STORED_PLAN));
        $current = $order->get_meta('UPayments_order_id');
        foreach (array('attempt-p0' => 'monthly', 'attempt-p1' => 'monthly', $current => 'one_time') as $attempt => $plan) {
            self::assertSame($plan, AttemptPlan::of($order, $attempt)['plan'], $attempt);
        }
        self::assertSame('3', AttemptPlan::of($order, 'attempt-p1')['interval']);
    }

    public function test_a_plan_attempt_keeps_its_plan_and_never_rewrites_an_earlier_one(): void {
        [, , $order] = $this->new_card_checkout('existing', null, array(), 'one_time');
        $first = $order->get_meta('UPayments_order_id');

        // Checkout clears the earlier attempt's customer token record (the double does not).
        $meta = array_filter($order->meta, static function ($key) { return strpos($key, '_upay_customer_') !== 0; }, ARRAY_FILTER_USE_KEY);
        [$result, , $order] = $this->new_card_checkout('existing', null, $meta, 'monthly');
        self::assertSame('success', $result['result']);

        self::assertSame('monthly', $order->get_meta('_upay_subscription_plan'));
        self::assertSame('one_time', AttemptPlan::of($order, $first)['plan']);
        self::assertSame('monthly', AttemptPlan::of($order, $order->get_meta('UPayments_order_id'))['plan']);
    }

    public function test_an_accepted_attempt_without_a_payment_link_keeps_its_plan(): void {
        [$result, , $order] = $this->new_card_checkout('existing', null, array('UPayments_order_id' => 'attempt-p1'), 'monthly', array(
            'transport_ok' => true, 'http_status' => 201, 'curl_errno' => 0, 'body' => '{"status":true,"data":{}}',
        ));

        self::assertSame('failure', $result['result']);
        self::assertSame('attempt-p1', $order->get_meta('UPayments_order_id'));
        $linkless = $order->get_meta('_simplixpay_upayments_prior_requested_v1')[0];
        self::assertSame('monthly', AttemptPlan::of($order, $linkless)['plan']);
        self::assertSame('1', AttemptPlan::of($order, $linkless)['interval']);
    }

    public function test_a_plan_attempt_after_a_one_time_attempt_of_an_older_version_leaves_that_one_without_a_plan(): void {
        // WooCommerce stores the newly chosen plan on the order before the payment starts.
        [, , $order] = $this->new_card_checkout('existing', null, array('UPayments_order_id' => 'attempt-p1', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1'), 'monthly');

        self::assertSame('one_time', (AttemptPlan::of($order, 'attempt-p1') ?? array('plan' => null))['plan']);
        self::assertSame('monthly', AttemptPlan::of($order, $order->get_meta('UPayments_order_id'))['plan']);
    }

    public function test_the_card_chosen_now_is_never_kept_for_an_attempt_of_an_older_version(): void {
        $cards = array('result' => 'success', 'data' => array(array('token' => 'card-token-one')));
        [$result, , $order] = $this->new_card_checkout('existing', $cards, self::STORED_PLAN + array('UPayments_order_id' => 'attempt-p1'), 'one_time', null, 'card-token-one');
        self::assertSame('success', $result['result']);

        AttemptPlan::apply($order, 'attempt-p1');

        self::assertSame('monthly', $order->get_meta('_upay_subscription_plan'));
        self::assertSame('', $order->get_meta('_upay_credit_card_token'));
    }

    public function test_a_store_without_subscriptions_stores_no_attempt_plans(): void {
        list(, $order) = $this->process_with_charge_response('no', array('link' => 'https://sandbox.upayments.com/pay/a'));

        self::assertSame('', $order->get_meta(AttemptPlan::META));
    }
}
