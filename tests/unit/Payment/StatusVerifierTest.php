<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ProviderResult;
use Simplixi\SUPCheckout\Payment\StatusVerifier;

final class StatusVerifierGateway {
    public $apiKey = 'test-api-key-secret';
    public $hmacSecret = 'test-hmac-secret';
    public $test_mode = true;
    public $scheme = 'https';
    public $userinfo = '';
    public $host = 'sandboxapi.upayments.com';
    public $port = '';
    public $path_prefix = '/api/v1/';
    public $url_suffix = '';

    public function getMode() {
        return $this->test_mode;
    }

    public function getAPIUrl($route = '') {
        return $this->scheme . '://' . $this->userinfo . $this->host . $this->port
            . $this->path_prefix . $route . $this->url_suffix;
    }

    public function getCurrencyCode($currency) {
        return strtoupper((string) $currency);
    }
}

final class StatusVerifierOrder {
    private $id;
    private $requested_order_id;

    public $currency = 'KWD';
    public $total = '10.000';
    /** @var string|null What a woocommerce_order_get_total filter reports (view context), or null for no filter. */
    public $filtered_total = null;
    /** @var array<string,mixed> Other order meta (the Charge amount snapshot). */
    public $meta = array();

    public function __construct($id, $requested_order_id) {
        $this->id = (int) $id;
        $this->requested_order_id = (string) $requested_order_id;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_currency() {
        return $this->currency;
    }

    public function get_total($context = 'view') {
        return ($context === 'view' && $this->filtered_total !== null) ? $this->filtered_total : $this->total;
    }

    public function get_meta($key) {
        if ($key === 'UPayments_order_id') {
            return $this->requested_order_id;
        }
        return array_key_exists($key, $this->meta) ? $this->meta[$key] : '';
    }
}

final class StatusVerifierTest extends TestCase {
    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_wp_http();
        unset($GLOBALS['supcheckout_test_price_decimals']);
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'] = array();
        // Every bind also reads the persisted total (R-1). The default order is unedited.
        $this->persist_order_total(42, '10.000');
    }

    public function test_invalid_boundaries_fail_before_rate_or_http_mutation(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');

        self::assertSame('invalid_request', StatusVerifier::verify(null, $order, 'track-abc')['reason']);
        self::assertSame('invalid_request', StatusVerifier::verify($gateway, null, 'track-abc')['reason']);
        self::assertSame('invalid_track_id', StatusVerifier::verify($gateway, $order, "bad\ntrack")['reason']);
        $gateway->apiKey = '';
        self::assertSame('credentials_missing', StatusVerifier::verify($gateway, $order, 'track-abc')['reason']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
    }

    /**
     * Round 1 L-5: a callback's track ID is unauthenticated. Dot segments survive
     * rawurlencode(), and HTTP clients collapse them ("get-payment-status/.." is sent as
     * "/api/v1/"), so the path signed would differ from the path sent and the answer would
     * be a 401 INVALID_SIGNATURE that raises the admin notice. Anything outside the
     * provider's track ID characters is refused before any URL, request, rate slot or
     * diagnosis.
     *
     * @return array<string, array{0:string}>
     */
    public static function path_changing_track_ids(): array {
        return array(
            'dot' => array('.'),
            'dot dot' => array('..'),
            'traversal to another route' => array('../charge'),
            'inner traversal' => array('a/../b'),
            'slash' => array('track/abc'),
            'encoded slash' => array('a%2F..'),
            'backslash' => array('a\\..'),
            'dot inside' => array('track.abc'),
            'query' => array('track?x=1'),
            'fragment' => array('track#x'),
            'tilde' => array('~track'),
            'leading hyphen' => array('-track'),
            'too long' => array(str_repeat('a', 256)),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('path_changing_track_ids')]
    public function test_a_track_id_that_could_change_the_signed_path_is_refused_before_any_request(string $track_id): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->transaction($order));
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 401),
            'body'     => '{"status":false,"message":"INVALID_SIGNATURE"}',
        );

        $result = StatusVerifier::verify($gateway, $order, $track_id);

        $this->assert_unauthenticated_failure('invalid_track_id', $result);
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], 'no request');
        self::assertSame(array(), $GLOBALS['supcheckout_test_options'], 'no rate slot and no signature diagnosis');
    }

    public function test_the_documented_track_id_shape_and_the_existing_identifiers_are_still_verified(): void {
        foreach (array('019ae3cc7da914644b7efd5638cdc83fv2', '01a2745aa38a88a034ff31bb30639a1bv2', 'track-abc', 'TRACK_42', str_repeat('a', 255)) as $track_id) {
            \supcheckout_test_reset_wp_http();
            \supcheckout_test_reset_wp_options();
            $gateway = new StatusVerifierGateway();
            $order = new StatusVerifierOrder(42, 'merchant-42');
            $this->persist_order_total(42, '10.000');
            $this->respond_with_transaction($this->transaction($order));

            self::assertNotSame('invalid_track_id', StatusVerifier::verify($gateway, $order, $track_id)['reason'], $track_id);
            self::assertCount(1, $GLOBALS['supcheckout_test_http_calls'], $track_id);
        }
    }

    public function test_disallowed_destination_is_rejected_before_bearer_or_rate_slot(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $invalid_destinations = array(
            'plaintext scheme' => array('scheme', 'http'),
            'user info'        => array('userinfo', 'user@'),
            'password info'    => array('userinfo', 'user:password@'),
            'explicit port'    => array('port', ':8443'),
            'foreign host'     => array('host', 'attacker.example'),
            'query string'     => array('url_suffix', '?redirect=attacker.example'),
            'fragment'         => array('url_suffix', '#fragment'),
            'wrong path'       => array('path_prefix', '/api/v2/'),
        );

        foreach ($invalid_destinations as $label => $case) {
            $gateway = new StatusVerifierGateway();
            $gateway->{$case[0]} = $case[1];
            $this->assert_destination_rejected_before_mutation($gateway, $order, $label);
        }
    }

    public function test_hardened_transport_binds_an_exact_captured_transaction(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->transaction($order));

        $result = StatusVerifier::verify($gateway, $order, 'track-abc');

        self::assertTrue($result['authenticated']);
        self::assertTrue($result['bound']);
        self::assertSame(ProviderResult::CAPTURED, $result['classification']);
        self::assertSame('captured', $result['reason']);
        self::assertCount(1, $GLOBALS['supcheckout_test_http_calls']);
        $call = $GLOBALS['supcheckout_test_http_calls'][0];
        self::assertSame('https://sandboxapi.upayments.com/api/v1/get-payment-status/track-abc', $call['url']);
        self::assertSame(15, $call['args']['timeout']);
        self::assertSame(1048576, $call['args']['limit_response_size']);
        self::assertSame(0, $call['args']['redirection']);
        self::assertTrue($call['args']['sslverify']);
        self::assertSame('application/json', $call['args']['headers']['Accept']);
        self::assertSame('Bearer test-api-key-secret', $call['args']['headers']['Authorization']);
        self::assertStringNotContainsString('test-api-key-secret', implode('|', array_keys($GLOBALS['supcheckout_test_options'])));
        // UPayments request signing (HMAC): a GET signs the path after /api/v1/ and an empty body.
        self::assertSame('application/json', $call['args']['headers']['Content-Type']);
        $timestamp = $call['args']['headers']['X-Timestamp'];
        self::assertMatchesRegularExpression('/^[0-9]+$/', $timestamp);
        self::assertLessThanOrEqual(5, abs((int) $timestamp - time()));
        self::assertSame(
            base64_encode(hash_hmac('sha256', $timestamp . 'GET' . 'get-payment-status/track-abc', 'test-hmac-secret', true)),
            $call['args']['headers']['X-Signature']
        );
        self::assertArrayNotHasKey('body', $call['args']);
        self::assertStringNotContainsString('test-hmac-secret', serialize($GLOBALS['supcheckout_test_options']));
    }

    public function test_live_mode_without_a_secret_makes_no_status_call_and_takes_no_rate_slot(): void {
        $gateway = new StatusVerifierGateway();
        $gateway->test_mode = false;
        $gateway->host = 'apiv2api.upayments.com';
        $gateway->hmacSecret = '';
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->transaction($order));

        $result = StatusVerifier::verify($gateway, $order, 'track-abc');

        $this->assert_unauthenticated_failure('signing_secret_missing', $result);
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_options'], 'no rate slot and no diagnosis write');
    }

    public function test_a_gateway_without_the_secret_property_fails_closed(): void {
        $gateway = new class {
            public $apiKey = 'test-api-key-secret';
            public function getAPIUrl($route = '') {
                return 'https://apiv2api.upayments.com/api/v1/' . $route;
            }
            public function getCurrencyCode($currency) {
                return $currency;
            }
        };
        $order = new StatusVerifierOrder(42, 'merchant-42');

        self::assertSame('signing_secret_missing', StatusVerifier::verify($gateway, $order, 'track-abc')['reason']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
    }

    public function test_sandbox_with_the_public_key_and_no_secret_signs_with_the_public_sandbox_secret(): void {
        $gateway = new StatusVerifierGateway();
        $gateway->apiKey = \Simplixi\SUPCheckout\Provider\SigningSecret::PUBLIC_SANDBOX_API_KEYS[0];
        $gateway->hmacSecret = '';
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->transaction($order));

        self::assertTrue(StatusVerifier::verify($gateway, $order, 'track-abc')['bound']);
        $headers = $GLOBALS['supcheckout_test_http_calls'][0]['args']['headers'];
        self::assertSame(
            base64_encode(hash_hmac('sha256', $headers['X-Timestamp'] . 'GET' . 'get-payment-status/track-abc', \Simplixi\SUPCheckout\Provider\SigningSecret::PUBLIC_SANDBOX_SECRET, true)),
            $headers['X-Signature']
        );
    }

    public function test_a_signature_refusal_is_classified_unauthenticated_and_not_retried(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 401),
            'body'     => '{"status":false,"message":"INVALID_SIGNATURE"}',
        );

        $result = StatusVerifier::verify($gateway, $order, 'track-abc');

        $this->assert_unauthenticated_failure('signature_rejected', $result);
        self::assertSame(ProviderResult::INDETERMINATE, $result['classification']);
        self::assertNull($result['transaction']);
        self::assertCount(1, $GLOBALS['supcheckout_test_http_calls']);
        self::assertIsArray(\get_option(\Simplixi\SUPCheckout\Provider\SigningDiagnostics::REJECTED_OPTION));
    }

    public function test_live_status_host_uses_the_same_exact_authenticated_contract(): void {
        $gateway = new StatusVerifierGateway();
        $gateway->test_mode = false;
        $gateway->host = 'apiv2api.upayments.com';
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->transaction($order));

        $result = StatusVerifier::verify($gateway, $order, 'track-abc');

        self::assertTrue($result['authenticated']);
        self::assertTrue($result['bound']);
        self::assertSame(ProviderResult::CAPTURED, $result['classification']);
        self::assertCount(1, $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(
            'https://apiv2api.upayments.com/api/v1/get-payment-status/track-abc',
            $GLOBALS['supcheckout_test_http_calls'][0]['url']
        );
        self::assertSame(
            'Bearer test-api-key-secret',
            $GLOBALS['supcheckout_test_http_calls'][0]['args']['headers']['Authorization']
        );
    }

    private const SESSION = '202513323503122837348352398992325171488591617987212';

    /** The documented answer for a payment link nobody has used yet. */
    private function unpaid_session(array $changes = array()): array {
        return array_merge(array(
            'order_id'                    => 'merchant-42',
            'payment_id'                  => null,
            'result'                      => 'NOT CAPTURED',
            'error_message'               => 'Not Processed',
            'track_id'                    => null,
            'reference'                   => '42',
            'total_price'                 => '10.000',
            'currency_type'               => 'KWD',
            'status'                      => 'PENDING',
            'session_id'                  => self::SESSION,
            'merchant_requested_order_id' => 'merchant-42',
        ), $changes);
    }

    public function test_discover_track_signs_the_query_and_uses_the_reconcile_gate(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->unpaid_session(array('track_id' => 'track-abc', 'result' => 'CAPTURED', 'payment_id' => 'payment-123')));

        $found = StatusVerifier::discover_track($gateway, $order, self::SESSION, 'merchant-42');

        self::assertSame(array('state' => 'found', 'track' => 'track-abc', 'reason' => 'track_found'), $found, 'the answer carries no result, amount or payment ID');
        self::assertCount(1, $GLOBALS['supcheckout_test_http_calls']);
        $call = $GLOBALS['supcheckout_test_http_calls'][0];
        self::assertSame('https://sandboxapi.upayments.com/api/v1/get-payment-status?session_id=' . self::SESSION, $call['url']);
        self::assertSame(array(15, 1048576, 0, true), array($call['args']['timeout'], $call['args']['limit_response_size'], $call['args']['redirection'], $call['args']['sslverify']));
        $headers = $call['args']['headers'];
        self::assertSame('Bearer test-api-key-secret', $headers['Authorization']);
        self::assertSame(
            base64_encode(hash_hmac('sha256', $headers['X-Timestamp'] . 'GETget-payment-status?session_id=' . self::SESSION, 'test-hmac-secret', true)),
            $headers['X-Signature'],
            'the signed path includes the query string'
        );
        $slots = array_filter(array_keys($GLOBALS['supcheckout_test_options']), static function ($name) { return preg_match('/_29$/', $name) === 1; });
        self::assertCount(1, $slots, 'the lookup takes a re-check slot, never one kept for callbacks');
        self::assertStringNotContainsString(self::SESSION, serialize($GLOBALS['supcheckout_test_options']));
    }

    public function test_discover_track_returns_awaiting_for_null_track(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->respond_with_transaction($this->unpaid_session());

        self::assertSame(
            array('state' => 'awaiting', 'track' => null, 'reason' => 'no_track_yet'),
            StatusVerifier::discover_track(new StatusVerifierGateway(), $order, self::SESSION, 'merchant-42')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 404), 'body' => '{"status":false,"message":"Transaction not found"}');
        self::assertSame('awaiting', StatusVerifier::discover_track(new StatusVerifierGateway(), $order, self::SESSION, 'merchant-42')['state']);
    }

    public function test_discover_track_rejects_other_session_order_or_reference(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        foreach (array(
            'session_id' => '999999999999',
            'merchant_requested_order_id' => 'merchant-43',
            'reference' => '43',
        ) as $field => $value) {
            foreach (array('track-abc', null) as $track) {
                $this->reset_fixtures();
                $this->respond_with_transaction($this->unpaid_session(array($field => $value, 'track_id' => $track)));
                $answer = StatusVerifier::discover_track(new StatusVerifierGateway(), $order, self::SESSION, 'merchant-42');
                self::assertSame(array('state' => 'mismatch', 'track' => null, 'reason' => 'lookup_' . $field), $answer);
            }
        }
    }

    public function test_discover_track_without_a_usable_answer_is_unavailable(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        foreach (array(
            'server error' => array('response' => array('code' => 503), 'body' => 'x'),
            'too many requests' => array('response' => array('code' => 429), 'body' => '{}'),
            'plain 401' => array('response' => array('code' => 401), 'body' => '{}'),
            'not JSON' => array('response' => array('code' => 201), 'body' => '<html>'),
            'network' => new \SUPCheckout_Test_WP_Error(),
        ) as $label => $response) {
            $this->reset_fixtures();
            $GLOBALS['supcheckout_test_http_response'] = $response;
            self::assertSame('unavailable', StatusVerifier::discover_track(new StatusVerifierGateway(), $order, self::SESSION, 'merchant-42')['state'], $label);
        }
        foreach (array(
            'no session in the answer' => array('session_id' => null),
            'a number that lost its digits' => array('session_id' => 2.0E+50),
            'unusable track' => array('track_id' => '../charge'),
            'numeric track' => array('track_id' => 123),
        ) as $label => $changes) {
            $this->reset_fixtures();
            $this->respond_with_transaction($this->unpaid_session($changes));
            $answer = StatusVerifier::discover_track(new StatusVerifierGateway(), $order, self::SESSION, 'merchant-42');
            self::assertSame(array('state' => 'unavailable', 'track' => null, 'reason' => 'invalid_status_response'), $answer, $label);
        }
    }

    public function test_discover_track_sends_nothing_for_a_bad_session_destination_or_missing_secret(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $cases = array(array('session', '../x'), array('session', '123'), array('session', self::SESSION . '&invoice_id=1'));
        foreach (array('scheme' => 'http', 'userinfo' => 'user@', 'port' => ':8443', 'host' => 'attacker.example', 'path_prefix' => '/api/v2/', 'url_suffix' => '&invoice_id=1') as $property => $value) {
            $cases[] = array($property, $value);
        }
        $cases[] = array('url_suffix', '#x');
        $cases[] = array('apiKey', '');
        $cases[] = array('hmacSecret', '');
        foreach ($cases as list($property, $value)) {
            $this->reset_fixtures();
            $gateway = new StatusVerifierGateway();
            $session = self::SESSION;
            if ($property === 'session') {
                $session = $value;
            } else {
                $gateway->{$property} = $value;
            }
            self::assertSame('unavailable', StatusVerifier::discover_track($gateway, $order, $session, 'merchant-42')['state'], $property . ' ' . $value);
            self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], $property . ' ' . $value);
            self::assertSame(array(), $GLOBALS['supcheckout_test_options'], $property . ' ' . $value . ': no rate slot');
        }
    }

    public function test_track_status_url_still_rejects_any_query_string(): void {
        $order = new StatusVerifierOrder(42, 'merchant-42');
        foreach (array('?session_id=' . self::SESSION, '?', '?x=1') as $suffix) {
            $this->reset_fixtures();
            $gateway = new StatusVerifierGateway();
            $gateway->url_suffix = $suffix;
            $reason = StatusVerifier::verify($gateway, $order, 'track-abc')['reason'];
            self::assertSame('status_url_invalid', $reason, $suffix);
            self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], $suffix);
        }
    }

    public function test_network_and_protocol_failures_remain_unauthenticated(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');

        $GLOBALS['supcheckout_test_http_response'] = new \SUPCheckout_Test_WP_Error();
        $this->assert_unauthenticated_failure(
            'network_error',
            StatusVerifier::verify($gateway, $order, 'track-network')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 200), 'body' => '{}');
        $this->assert_unauthenticated_failure(
            'unexpected_http_200',
            StatusVerifier::verify($gateway, $order, 'track-http')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 201), 'body' => '');
        $this->assert_unauthenticated_failure(
            'empty_response',
            StatusVerifier::verify($gateway, $order, 'track-empty')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 201),
            'body'     => str_repeat('x', 1048576),
        );
        $this->assert_unauthenticated_failure(
            'invalid_status_response',
            StatusVerifier::verify($gateway, $order, 'track-oversized')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => 201), 'body' => '{bad-json');
        $this->assert_unauthenticated_failure(
            'invalid_status_response',
            StatusVerifier::verify($gateway, $order, 'track-json')
        );

        $this->reset_fixtures();
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 201),
            'body'     => json_encode(array('status' => false, 'data' => array())),
        );
        $this->assert_unauthenticated_failure(
            'invalid_status_response',
            StatusVerifier::verify($gateway, $order, 'track-status')
        );
    }

    public function test_binding_rejects_identity_currency_and_amount_mismatches(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $base = $this->transaction($order);
        $variants = array(
            'track_id'                    => array('different', 'binding_track_id'),
            'merchant_requested_order_id' => array('different', 'binding_merchant_requested_order_id'),
            'reference'                   => array('99', 'binding_reference'),
            'currency_type'               => array('USD', 'binding_currency'),
            'total_price'                 => array('9.000', 'binding_amount'),
        );

        foreach ($variants as $field => $case) {
            $transaction = $base;
            $transaction[$field] = $case[0];
            $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);
            self::assertTrue($result['authenticated'], $field);
            self::assertFalse($result['bound'], $field);
            self::assertSame($case[1], $result['reason'], $field);
        }
    }

    public function test_dispatched_capture_is_rejected_if_authoritative_order_amount_changes_before_binding(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $dispatched_transaction = $this->transaction($order);

        // The provider result reflects the originally dispatched 10.000 amount,
        // but Woo's authoritative economics changed before callback reconciliation.
        $order->total = '12.000';
        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $dispatched_transaction);

        self::assertTrue($result['authenticated']);
        self::assertFalse($result['bound']);
        self::assertSame('binding_amount', $result['reason']);
        self::assertNotSame(ProviderResult::CAPTURED, $result['classification']);
    }

    public function test_capture_requires_payment_id_while_nonterminal_results_bind_fail_closed(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');

        $captured = $this->transaction($order);
        unset($captured['payment_id']);
        self::assertSame(
            'captured_payment_id_missing',
            StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $captured)['reason']
        );

        foreach (array('PENDING', null, 'Processing') as $provider_result) {
            $transaction = $this->transaction($order, $provider_result);
            unset($transaction['payment_id']);
            $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);
            self::assertTrue($result['authenticated']);
            self::assertTrue($result['bound']);
            self::assertNotSame(ProviderResult::CAPTURED, $result['classification']);
        }
    }

    public function test_only_a_json_true_flag_makes_a_result_terminal(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $classes = array(
            'CAPTURED' => ProviderResult::CAPTURED,
            'NOT CAPTURED' => ProviderResult::FAILED,
            'CANCELED' => ProviderResult::CANCELLED,
            'PENDING' => ProviderResult::PENDING,
            'REFUND' => ProviderResult::INDETERMINATE,
        );
        foreach ($classes as $provider_result => $classification) {
            $transaction = $this->transaction($order, $provider_result);
            foreach (array(false, 0, 1, '0', '1', 'true', '', null, array(true)) as $flag) {
                $flagged = array('isTerminalStatus' => $flag) + $transaction;
                $bound = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $flagged);
                self::assertSame(array(true, $classification, false), array($bound['bound'], $bound['classification'], $bound['terminal']), $provider_result . ' ' . var_export($flag, true));
            }
            $absent = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);
            self::assertSame(array(true, $classification, false), array($absent['bound'], $absent['classification'], $absent['terminal']), $provider_result . ' without the flag');
            $final = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', array('isTerminalStatus' => true) + $transaction);
            self::assertSame(array(true, $classification, true), array($final['bound'], $final['classification'], $final['terminal']), $provider_result . ' final');
        }
    }

    public function test_not_captured_with_status_pending_is_not_paid_yet_unless_it_is_final(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $classify = function ($provider_result, array $fields) use ($gateway, $order) {
            $bound = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $fields + $this->transaction($order, $provider_result));
            return array($bound['bound'], $bound['classification'], $bound['terminal'], $bound['reason']);
        };

        $waiting = array(true, ProviderResult::PENDING, false, 'pending');
        foreach (array('PENDING', 'pending', 'Pending', " PENDING\n") as $status) {
            self::assertSame($waiting, $classify('NOT CAPTURED', array('status' => $status, 'error_message' => 'Not Processed')), var_export($status, true));
            self::assertSame($waiting, $classify('NOT CAPTURED', array('status' => $status, 'isTerminalStatus' => false)), var_export($status, true) . ', not final');
            // Only the flag says that a result is final, and then it always wins.
            self::assertSame(array(true, ProviderResult::FAILED, true, 'failed'), $classify('NOT CAPTURED', array('status' => $status, 'isTerminalStatus' => true)), var_export($status, true) . ', final');
        }
        foreach (array(1, '1', 'true', null) as $flag) {
            self::assertSame($waiting, $classify('NOT CAPTURED', array('status' => 'PENDING', 'isTerminalStatus' => $flag)), 'only JSON true is final');
        }
        // A real decline: any other status, or none.
        foreach (array(array(), array('status' => 'done'), array('status' => 'error'), array('status' => null), array('status' => array('PENDING')), array('status' => 'PENDING REVIEW')) as $fields) {
            self::assertSame(array(true, ProviderResult::FAILED, true, 'failed'), $classify('NOT CAPTURED', array('isTerminalStatus' => true) + $fields), json_encode($fields));
        }
        // Only NOT CAPTURED is softened, and the status never makes a payment.
        foreach (array('FAILED' => ProviderResult::FAILED, 'CANCELED' => ProviderResult::CANCELLED, 'CAPTURED' => ProviderResult::CAPTURED, 'not captured' => ProviderResult::INDETERMINATE, ' NOT CAPTURED' => ProviderResult::INDETERMINATE) as $provider_result => $class) {
            self::assertSame($class, $classify($provider_result, array('status' => 'PENDING'))[1], $provider_result);
        }
    }

    public function test_a_transaction_that_does_not_bind_is_never_terminal(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $transaction = array('isTerminalStatus' => true, 'reference' => '43') + $this->transaction($order, 'NOT CAPTURED');

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertFalse($result['bound']);
        self::assertFalse($result['terminal']);
        self::assertFalse(StatusVerifier::verify($gateway, $order, '')['terminal'], 'a refused lookup carries the key too');
    }

    public function test_exact_decimal_binding_accepts_only_numeric_equality(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '10.00';

        $trailing = $this->transaction($order);
        $trailing['total_price'] = '10.0000';
        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $trailing)['bound']);

        $fraction = $this->transaction($order);
        $fraction['total_price'] = '10.004';
        self::assertSame(
            'binding_amount',
            StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $fraction)['reason']
        );

        $exponent = $this->transaction($order);
        $exponent['total_price'] = '1e1';
        self::assertSame(
            'amount_invalid',
            StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $exponent)['reason']
        );
    }

    public function test_a1_07_three_decimal_charge_binds_when_the_request_context_has_two_decimals(): void {
        // A KWD order charged at 12.345 is reloaded in a webhook/cron request whose
        // store precision is 2, so WooCommerce's set_total() re-rounds it to 12.35.
        // The provider reports the exact amount that was charged.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.35';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.345');
        $this->persist_order_total(42, '12.345');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.345';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertTrue($result['bound'], (string) $result['reason']);
        self::assertSame(ProviderResult::CAPTURED, $result['classification']);
    }

    public function test_a1_07_an_edit_inside_the_same_rounding_bucket_fails_binding(): void {
        // Charged 12.341, then edited to 12.344. A 2-decimal request reads both as
        // 12.34, so only the persisted total, read independently of the request's
        // decimals, can show the edit.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.34';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.341');
        $this->persist_order_total(42, '12.344');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.341';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertFalse($result['bound']);
        self::assertSame('binding_amount', $result['reason']);
    }

    public function test_a1_07_the_snapshot_binds_only_when_it_equals_the_persisted_total_exactly(): void {
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.34';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.341');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.341';

        // Unedited: CPT '_order_total' and the HPOS decimal(26,8) form both bind.
        foreach (array('12.341', '12.34100000') as $persisted) {
            $this->persist_order_total(42, $persisted);
            self::assertTrue(
                StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound'],
                $persisted
            );
        }
        // Unreadable or not a plain decimal: fail closed, as a retryable reason.
        foreach (array(null, '', 'abc', '-12.341', '1.2341e1', array('12.341')) as $persisted) {
            $this->persist_order_total(42, $persisted);
            self::assertSame(
                'binding_persisted_total_unreadable',
                StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason'],
                var_export($persisted, true)
            );
        }
    }

    /**
     * R-1. Formerly "a1_07 an exact request total needs no persisted read": an exact
     * get_total() match bound without the persisted total, which let a 2-decimal
     * request bind a capture after a 3-decimal edit inside the rounding bucket.
     */
    public function test_r1_an_exact_request_total_still_needs_the_persisted_total(): void {
        $GLOBALS['supcheckout_test_price_decimals'] = 3;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.341';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.341');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.341';

        $this->persist_order_total(42, '12.341');
        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound']);

        // Unreadable: fail closed.
        $this->persist_order_total(42, null);
        self::assertSame('binding_persisted_total_unreadable', StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason']);
    }

    public function test_r1_a_two_decimal_charge_edited_at_three_decimals_does_not_bind_with_a_snapshot(): void {
        // Charged 12.34 in a 2-decimal context (snapshot 12.34). An admin in a
        // 3-decimal context edits the order to 12.344. A 2-decimal webhook reloads it
        // as 12.34, equal to both the snapshot and the provider amount.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.34';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.34');
        $this->persist_order_total(42, '12.344');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.34';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertFalse($result['bound']);
        self::assertSame('binding_amount', $result['reason']);
    }

    public function test_r1_a_two_decimal_charge_edited_at_three_decimals_does_not_bind_without_a_snapshot(): void {
        // The same edit on an order charged before the snapshot existed.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.34';
        $this->persist_order_total(42, '12.344');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.34';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertFalse($result['bound']);
        self::assertSame('binding_amount', $result['reason']);

        // Unedited, it still binds exactly as before.
        $this->persist_order_total(42, '12.34');
        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound']);
        $this->persist_order_total(42, '12.34000000');
        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound']);
    }

    public function test_r1_a_missing_persisted_total_fails_closed_on_every_bind(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $this->persist_order_total(42, null);

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $this->transaction($order));

        self::assertTrue($result['authenticated']);
        self::assertFalse($result['bound']);
        // Review round 1: not binding_amount, which is final and clears the re-check.
        self::assertSame('binding_persisted_total_unreadable', $result['reason']);
        self::assertNotSame(ProviderResult::CAPTURED, $result['classification']);
    }

    /**
     * Batch 2 final review M-2: a woocommerce_order_get_total filter makes the total
     * WooCommerce reports differ from the stored one. When the provider amount equals
     * the stored total, or the filtered total, the mismatch is the filter, not a
     * changed order: it fails closed with its own reason, never binding_amount.
     */
    public function test_m2_a_filtered_total_that_hides_a_stored_match_has_its_own_reason(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->filtered_total = '11.000';
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '10.000';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertTrue($result['authenticated']);
        self::assertFalse($result['bound']);
        self::assertSame('binding_total_filtered', $result['reason']);
        self::assertNotSame(ProviderResult::CAPTURED, $result['classification']);
    }

    public function test_m2_a_charge_of_the_filtered_total_that_differs_from_the_stored_one_has_its_own_reason(): void {
        // The Charge sent the filtered total; the stored total is still the unfiltered one.
        foreach (array('no snapshot' => false, 'snapshot' => true) as $case => $with_snapshot) {
            $gateway = new StatusVerifierGateway();
            $order = new StatusVerifierOrder(42, 'merchant-42');
            $order->filtered_total = '11.000';
            if ($with_snapshot) {
                $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '11.000');
            }
            $transaction = $this->transaction($order);
            self::assertSame('11.000', $transaction['total_price'], $case);

            $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

            self::assertFalse($result['bound'], $case);
            self::assertSame('binding_total_filtered', $result['reason'], $case);
        }
    }

    public function test_m2_a_filtered_order_whose_amount_matches_neither_total_is_still_binding_amount(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->filtered_total = '11.000';
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.000';

        self::assertSame('binding_amount', StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason']);

        // An unreadable stored total on a filtered order cannot show a match either.
        $this->persist_order_total(42, null);
        $transaction['total_price'] = '10.000';
        self::assertSame('binding_amount', StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason']);
    }

    public function test_m2_an_unfiltered_order_keeps_binding_amount_and_binds_as_before(): void {
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->filtered_total = '10.000';
        $transaction = $this->transaction($order);

        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound'], 'a filter that changes nothing binds');

        // Stored total edited, no filter: still the plain amount mismatch.
        $this->persist_order_total(42, '11.000');
        self::assertSame('binding_amount', StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a1_07_hpos_reads_total_amount_from_the_orders_table(): void {
        eval('namespace Automattic\WooCommerce\Utilities;
            final class OrderUtil {
                public static function custom_orders_table_usage_is_enabled() { return true; }
            }');
        $wpdb = new class() {
            public $prefix = 'wp_';
            public $queries = array();
            public function prepare($query, ...$args) {
                return array($query, $args);
            }
            public function get_var($prepared) {
                $this->queries[] = $prepared;
                return '12.34100000';
            }
        };
        $GLOBALS['wpdb'] = $wpdb;
        // A CPT value that would bind must not be consulted under HPOS.
        $this->persist_order_total(42, '12.344');
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.34';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.341');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.341';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertTrue($result['bound'], (string) $result['reason']);
        self::assertSame(
            array(array('SELECT total_amount FROM %i WHERE id = %d LIMIT 1', array('wp_wc_orders', 42))),
            $wpdb->queries
        );
    }

    public function test_a1_07_snapshot_never_binds_a_provider_amount_other_than_the_charged_one(): void {
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.35';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.345');
        // Unedited, so only the snapshot comparison can reject (review round 1).
        $this->persist_order_total(42, '12.345');

        // The request-rounded total is not what was charged, so it cannot bind either.
        foreach (array('12.35', '12.34', '12.3449', '12.3451') as $provider_amount) {
            $transaction = $this->transaction($order);
            $transaction['total_price'] = $provider_amount;
            $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);
            self::assertFalse($result['bound'], $provider_amount);
            self::assertSame('binding_amount', $result['reason'], $provider_amount);
        }
    }

    public function test_a1_07_an_order_edited_after_the_charge_fails_binding(): void {
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        // The snapshot rounded to this request's precision (12.35) is not the order total.
        $order->total = '12.40';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.345');
        // The stored total is the edited one, read consistently (review round 1).
        $this->persist_order_total(42, '12.40');
        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.345';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);

        self::assertFalse($result['bound']);
        self::assertSame('binding_amount', $result['reason']);

        // In a request with the order's own precision the edit is an exact mismatch too.
        $GLOBALS['supcheckout_test_price_decimals'] = 3;
        $order->total = '12.350';
        $this->persist_order_total(42, '12.350');
        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction);
        self::assertSame('binding_amount', $result['reason']);
    }

    public function test_a1_07_snapshot_in_the_charge_precision_context_matches_todays_exact_binding(): void {
        $GLOBALS['supcheckout_test_price_decimals'] = 3;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.345';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.345');
        $this->persist_order_total(42, '12.345');

        $transaction = $this->transaction($order);
        $transaction['total_price'] = '12.3450';
        self::assertTrue(StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound']);

        $transaction['total_price'] = '12.346';
        self::assertSame(
            'binding_amount',
            StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason']
        );
    }

    public function test_a1_07_unusable_snapshots_fall_back_to_the_order_total(): void {
        // Orders charged before the snapshot existed, a snapshot of another attempt,
        // another currency, or a malformed value: today's exact order-total binding.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $unusable = array(
            'missing'          => null,
            'other attempt'    => $this->snapshot('merchant-41', '12.345'),
            'other currency'   => $this->snapshot('merchant-42', '12.345', 'USD'),
            'malformed amount' => $this->snapshot('merchant-42', '1.2e1'),
            'not an array'     => '12.345',
            'missing amount'   => array('requested_order_id' => 'merchant-42', 'currency' => 'KWD'),
        );

        foreach ($unusable as $label => $snapshot) {
            $order = new StatusVerifierOrder(42, 'merchant-42');
            $order->total = '12.35';
            $this->persist_order_total(42, '12.35');
            if ($snapshot !== null) {
                $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $snapshot;
            }
            $transaction = $this->transaction($order);

            $transaction['total_price'] = '12.345';
            self::assertSame(
                'binding_amount',
                StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['reason'],
                $label
            );
            $transaction['total_price'] = '12.35';
            self::assertTrue(
                StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction)['bound'],
                $label
            );
        }
    }

    public function test_a1_07_snapshot_binds_only_the_attempt_it_was_recorded_for(): void {
        // A late callback for an earlier attempt is bound with the order total, as today.
        $GLOBALS['supcheckout_test_price_decimals'] = 2;
        $gateway = new StatusVerifierGateway();
        $order = new StatusVerifierOrder(42, 'merchant-42');
        $order->total = '12.35';
        $order->meta[StatusVerifier::CHARGE_AMOUNT_META] = $this->snapshot('merchant-42', '12.345');
        // Unedited, so only the attempt binding can reject (review round 1).
        $this->persist_order_total(42, '12.35');
        $transaction = $this->transaction($order);
        $transaction['merchant_requested_order_id'] = 'merchant-41';
        $transaction['total_price'] = '12.345';

        $result = StatusVerifier::bind_transaction($gateway, $order, 'track-abc', $transaction, 'merchant-41');

        self::assertSame('binding_amount', $result['reason']);
    }

    /**
     * The CPT `_order_total` post meta, through the get_post_meta() test stub.
     *
     * @param int   $order_id Order ID.
     * @param mixed $total    Stored value; null removes it.
     */
    private function persist_order_total($order_id, $total): void {
        if ($total === null) {
            unset($GLOBALS['supcheckout_test_subscription_presentation']['meta'][$order_id]['_order_total']);
            return;
        }
        $GLOBALS['supcheckout_test_subscription_presentation']['meta'][$order_id]['_order_total'] = $total;
    }

    private function snapshot($requested_order_id, $amount, $currency = 'KWD'): array {
        return array(
            'requested_order_id' => $requested_order_id,
            'amount'             => $amount,
            'currency'           => $currency,
        );
    }

    private function reset_fixtures(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_wp_http();
    }

    private function assert_unauthenticated_failure($reason, array $result): void {
        self::assertSame($reason, $result['reason']);
        self::assertFalse($result['authenticated']);
        self::assertFalse($result['bound']);
    }

    private function assert_destination_rejected_before_mutation(
        StatusVerifierGateway $gateway,
        StatusVerifierOrder $order,
        $label
    ): void {
        $result = StatusVerifier::verify($gateway, $order, 'track-abc');
        self::assertSame('status_url_invalid', $result['reason'], $label);
        self::assertFalse($result['authenticated'], $label);
        self::assertFalse($result['bound'], $label);
        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls'], $label);
        self::assertSame(array(), $GLOBALS['supcheckout_test_options'], $label);
    }

    private function transaction(StatusVerifierOrder $order, $result = 'CAPTURED'): array {
        return array(
            'result'                      => $result,
            'track_id'                    => 'track-abc',
            'merchant_requested_order_id' => $order->get_meta('UPayments_order_id'),
            'total_price'                 => $order->get_total(),
            'currency_type'               => $order->get_currency(),
            'reference'                   => (string) $order->get_id(),
            'payment_id'                  => 'payment-123',
        );
    }

    private function respond_with_transaction(array $transaction): void {
        $GLOBALS['supcheckout_test_http_response'] = array(
            'response' => array('code' => 201),
            'body'     => json_encode(array(
                'status' => true,
                'data'   => array('transaction' => $transaction),
            )),
        );
    }
}
