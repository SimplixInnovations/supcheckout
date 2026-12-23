<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookSignature;

/** What the signature of a notification may and may not change, from the request to the HTTP answer. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NotificationSignatureTest extends TestCase {
    private const BODY = 'track_id=track-1&requested_order_id=attempt-1';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/wordpress-payment-runtime.php';
        require_once dirname(__DIR__, 2) . '/support/lost-callback-fixture.php';
        require_once dirname(__DIR__, 2) . '/support/php-input.php';
        // The real code ends the request after status_header(); the exception takes the place of exit().
        eval('namespace Simplixi\SUPCheckout\Payment; function status_header($code) { throw new \RuntimeException("answer", (int) $code); }');
        eval('function home_url($path = "", $scheme = null) { return "https://example.test" . $path; }');
        $this->shop();
    }

    private function shop(): void {
        \supcheckout_test_reset_lost_callback();
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-1');
        $this->provider_answers(201);
    }

    private function provider_answers(int $code, string $error = ''): void {
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => $code), 'body' => json_encode($error !== '' ? array('error' => $error) : array('status' => true, 'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-1',
            'merchant_requested_order_id' => 'attempt-1',
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'reference' => '42',
            'payment_id' => 'payment-1',
            'payment_type' => 'knet',
        )))));
    }

    /**
     * @param string $form    none, valid, wrong, no_header, unknown_format or other_order.
     * @param bool   $adapter Through the legacy adapter instead of the notification route.
     * @return array<string, mixed> The answer, the requests and the saved order.
     */
    private function deliver(string $form, bool $adapter = false): array {
        // Correctly signed, but the signed address names no order: the order comes from the body.
        $body = ($form === 'other_order' ? 'wc_order_id=42&' : '') . self::BODY;
        $uri = '/wc-api/supcheckout/' . ($form === 'other_order' ? '' : '?wc_order_id=42');
        $time = (string) time();
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
        parse_str($body, $_POST);
        $_SERVER = array('REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri);
        if ($form !== 'none') {
            $signature = base64_encode(hash_hmac('sha256', $time . 'POSThttps://example.test' . $uri . $body, 'test-hmac-secret', true));
            $sent = array('wrong' => base64_encode(str_repeat('x', 32)), 'unknown_format' => bin2hex((string) base64_decode($signature)));
            $_SERVER += array('HTTP_X_TIMESTAMP' => $time, 'HTTP_X_SIGNATURE' => $sent[$form] ?? $signature);
            if ($form === 'no_header') {
                unset($_SERVER['HTTP_X_SIGNATURE']);
            }
        }
        $calls = count($GLOBALS['supcheckout_test_http_calls']);
        \SUPCheckout_Test_Php_Input::set($body);
        try {
            if ($adapter) {
                PaymentLifecycle::handle_compat_callback('webhook', $_GET + $_POST);
            } else {
                PaymentLifecycle::handle_callback();
            }
            self::fail('the request must be answered');
        } catch (\RuntimeException $answer) {
            self::assertSame('answer', $answer->getMessage());
        } finally {
            \SUPCheckout_Test_Php_Input::restore();
        }
        $order = \SUPCheckout_Test_Lost_Callback_Order::$saved[42];
        $order['created'] = 0;
        foreach ($order['meta'] as $key => $value) {
            $order['meta'][$key] = is_string($value) ? preg_replace('/^[0-9]{12}:/', 'minute:', $value) : $value;
        }
        return array(
            'answer' => $answer->getCode(),
            'requests' => array_column(array_slice($GLOBALS['supcheckout_test_http_calls'], $calls), 'url'),
            'order' => $order,
        );
    }

    /** @return mixed */
    private static function stored() {
        return \get_option(WebhookDiagnostics::OPTION);
    }

    private static function use_up_the_slots_of_unsigned_callbacks(): void {
        $gateway = \WC()->gateway;
        for ($i = 0; $i < 40; $i++) {
            StatusRateGate::acquire($gateway, 'webhook');
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string|null}> Form, result, and the field that is stored. */
    public static function forms(): array {
        return array(
            'valid' => array('valid', WebhookSignature::VALID, 'valid_at'),
            'wrong' => array('wrong', WebhookSignature::MISMATCH, 'failed_at'),
            'no signature, only a time' => array('no_header', WebhookSignature::UNSIGNED, null),
            'a format SUPCheckout does not know' => array('unknown_format', WebhookSignature::MALFORMED, 'unknown_at'),
            'a signature for another order' => array('other_order', WebhookSignature::OTHER_ORDER, null),
        );
    }

    #[DataProvider('forms')]
    public function test_a_signature_never_changes_the_payment_or_the_answer(string $form, string $result, ?string $field): void {
        $unsigned = $this->deliver('none');
        self::assertSame(200, $unsigned['answer']);
        self::assertSame('processing', $unsigned['order']['status']);
        self::assertCount(1, $unsigned['requests']);
        self::assertFalse(self::stored());

        $this->shop();
        self::assertSame($unsigned, $this->deliver($form));

        // The form is what it says: the same request gives this result.
        \SUPCheckout_Test_Php_Input::set(($form === 'other_order' ? 'wc_order_id=42&' : '') . self::BODY);
        self::assertSame($result, WebhookSignature::check_request(\WC()->gateway, 42));
        \SUPCheckout_Test_Php_Input::restore();
        $stored = self::stored();
        self::assertSame($field === null ? array() : array($field), $stored === false ? array() : array_keys(array_filter(array_intersect_key($stored, array('valid_at' => 1, 'failed_at' => 1, 'unknown_at' => 1)))));
    }

    /** Ruling 8: only the notification route is checked. The adapters stay as they were. */
    public function test_the_legacy_adapter_is_never_checked(): void {
        self::use_up_the_slots_of_unsigned_callbacks();
        $adapter = $this->deliver('valid', true);
        self::assertSame(array(200, array(), 'pending'), array($adapter['answer'], $adapter['requests'], $adapter['order']['status']), 'a valid signature earns nothing there');
        self::assertFalse(self::stored());

        $this->shop();
        self::use_up_the_slots_of_unsigned_callbacks();
        self::assertSame('processing', $this->deliver('valid')['order']['status'], 'on the route it earns its check');
    }

    /** UPayments refused our own request: that says nothing about the notification. */
    public function test_a_refused_status_check_is_no_failure_of_the_notification(): void {
        $this->provider_answers(401, 'Invalid signature');
        $result = $this->deliver('wrong');
        self::assertSame(array(200, 'pending'), array($result['answer'], $result['order']['status']));
        self::assertCount(1, $result['requests']);
        self::assertFalse(self::stored());
    }

    /** A paid order is answered locally, so anyone who knows it could repeat this for free. */
    public function test_a_notification_answered_without_a_status_check_is_no_failure(): void {
        $this->deliver('none');
        $again = $this->deliver('wrong');
        self::assertSame(array(200, array()), array($again['answer'], $again['requests']));
        self::assertFalse(self::stored());
    }
}
