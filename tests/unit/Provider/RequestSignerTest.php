<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\EndpointResolver;
use Simplixi\SUPCheckout\Provider\RequestSigner;

/**
 * UPayments request signing (HMAC). The vectors are copied verbatim from the provider's
 * "HMAC Authentication" page (https://developers.upayments.com/reference/hmac-authentication):
 * Secret Key (HMAC) `test_secret_123`, X-Timestamp `1766059200`.
 */
final class RequestSignerTest extends TestCase {
    private const SECRET = 'test_secret_123';
    private const TIMESTAMP = '1766059200';

    /**
     * @return array<string, array{0:string, 1:string, 2:string, 3:string}>
     */
    public static function provider_test_vectors(): array {
        return array(
            'POST charge' => array(
                'POST',
                'charge',
                '{"amount":100,"currency":"USD","order_id":"ORD123"}',
                'feKuwX7ZctMvsrGEYZT4poQ3LGHZQ8dkHr2jTT7ObZM=',
            ),
            'GET get-payment-status/{track_id}' => array(
                'GET',
                'get-payment-status/019ae3cc7da914644b7efd5638cdc83fv2',
                '',
                'SCpJAA4ee7wDxjB7lh6Rz04+ir+Nyhx5OpoghVqdm88=',
            ),
            'GET get-payment-status?session_id=' => array(
                'GET',
                'get-payment-status?session_id=2025133235031228373483523989923251714885916179872',
                '',
                'UVa4bxzEm2FcL2HWlBs3r5RTogjtTKRtuH1xt7jDPvM=',
            ),
        );
    }

    #[DataProvider('provider_test_vectors')]
    public function test_signature_matches_every_documented_test_vector(string $method, string $path, string $body, string $expected): void {
        self::assertSame($expected, RequestSigner::sign(self::SECRET, self::TIMESTAMP, $method, $path, $body));
    }

    public function test_documented_example_payload_strings_are_what_gets_signed(): void {
        // "Example Payload" and "Payload for a lookup by session_id" from the provider page.
        self::assertSame(
            '1718365200POSTcharge{"amount":100,"currency":"USD","order_id":"ORD123"}',
            RequestSigner::payload('1718365200', 'POST', 'charge', '{"amount":100,"currency":"USD","order_id":"ORD123"}')
        );
        self::assertSame(
            '1766059200GETget-payment-status?session_id=2025133235031228373483523989923251714885916179872',
            RequestSigner::payload(self::TIMESTAMP, 'GET', 'get-payment-status?session_id=2025133235031228373483523989923251714885916179872', '')
        );
        self::assertSame(
            base64_encode(hash_hmac('sha256', '1718365200POSTcharge{"amount":100,"currency":"USD","order_id":"ORD123"}', self::SECRET, true)),
            RequestSigner::sign(self::SECRET, '1718365200', 'POST', 'charge', '{"amount":100,"currency":"USD","order_id":"ORD123"}')
        );
    }

    public function test_method_is_upper_cased_before_signing(): void {
        self::assertSame(
            'feKuwX7ZctMvsrGEYZT4poQ3LGHZQ8dkHr2jTT7ObZM=',
            RequestSigner::sign(self::SECRET, self::TIMESTAMP, 'post', 'charge', '{"amount":100,"currency":"USD","order_id":"ORD123"}')
        );
    }

    public function test_a_single_changed_body_byte_changes_the_signature(): void {
        self::assertNotSame(
            'feKuwX7ZctMvsrGEYZT4poQ3LGHZQ8dkHr2jTT7ObZM=',
            RequestSigner::sign(self::SECRET, self::TIMESTAMP, 'POST', 'charge', '{"amount": 100,"currency":"USD","order_id":"ORD123"}')
        );
    }

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function provider_signed_paths(): array {
        return array(
            'sandbox base, charge' => array(EndpointResolver::SANDBOX_BASE . 'charge', 'charge'),
            'production base, charge' => array(EndpointResolver::LIVE_BASE . 'charge', 'charge'),
            'production base, route with dashes' => array(EndpointResolver::LIVE_BASE . 'check-payment-button-status', 'check-payment-button-status'),
            'path parameter' => array(
                'https://sandboxapi.upayments.com/api/v1/get-payment-status/019ae3cc7da914644b7efd5638cdc83fv2',
                'get-payment-status/019ae3cc7da914644b7efd5638cdc83fv2',
            ),
            'query string by session_id' => array(
                'https://sandboxapi.upayments.com/api/v1/get-payment-status?session_id=2025133235031228373483523989923251714885916179872',
                'get-payment-status?session_id=2025133235031228373483523989923251714885916179872',
            ),
            'query string by invoice_id' => array(
                'https://sandboxapi.upayments.com/api/v1/get-payment-status?invoice_id=R9kA7oMzL4',
                'get-payment-status?invoice_id=R9kA7oMzL4',
            ),
            'percent-encoded path parameter stays as sent' => array(
                EndpointResolver::LIVE_BASE . 'get-payment-status/a%2Fb',
                'get-payment-status/a%2Fb',
            ),
        );
    }

    #[DataProvider('provider_signed_paths')]
    public function test_signed_path_is_everything_after_api_v1_exactly_as_in_the_url(string $url, string $expected): void {
        self::assertSame($expected, RequestSigner::signed_path($url));
    }

    /**
     * @return array<string, array{0:mixed}>
     */
    public static function provider_unsignable_urls(): array {
        return array(
            'no /api/v1/ segment' => array('https://sandboxapi.upayments.com/charge'),
            'older api version' => array('https://sandboxapi.upayments.com/api/v2/charge'),
            'nothing after /api/v1/' => array('https://sandboxapi.upayments.com/api/v1/'),
            'fragment is never sent so it cannot be signed' => array('https://sandboxapi.upayments.com/api/v1/charge#x'),
            'empty' => array(''),
            'not a string' => array(null),
        );
    }

    /**
     * @param mixed $url
     */
    #[DataProvider('provider_unsignable_urls')]
    public function test_a_url_without_api_v1_fails_closed($url): void {
        self::assertNull(RequestSigner::signed_path($url));
        self::assertNull(RequestSigner::headers($url, 'GET', '', self::SECRET, static function () {
            return 1766059200;
        }));
    }

    public function test_headers_sign_with_the_injected_clock(): void {
        $headers = RequestSigner::headers(
            'https://sandboxapi.upayments.com/api/v1/get-payment-status/019ae3cc7da914644b7efd5638cdc83fv2',
            'GET',
            '',
            self::SECRET,
            static function () {
                return 1766059200;
            }
        );

        self::assertSame(array(
            'X-Timestamp' => '1766059200',
            'X-Signature' => 'SCpJAA4ee7wDxjB7lh6Rz04+ir+Nyhx5OpoghVqdm88=',
        ), $headers);
    }

    public function test_headers_sign_the_exact_post_body(): void {
        $headers = RequestSigner::headers(
            EndpointResolver::SANDBOX_BASE . 'charge',
            'POST',
            '{"amount":100,"currency":"USD","order_id":"ORD123"}',
            self::SECRET,
            static function () {
                return 1766059200;
            }
        );

        self::assertIsArray($headers);
        self::assertSame('feKuwX7ZctMvsrGEYZT4poQ3LGHZQ8dkHr2jTT7ObZM=', $headers['X-Signature']);
    }

    public function test_default_clock_is_unix_seconds_now(): void {
        $before = time();
        $headers = RequestSigner::headers(EndpointResolver::LIVE_BASE . 'charge', 'POST', '{}', self::SECRET);
        $after = time();

        self::assertIsArray($headers);
        self::assertMatchesRegularExpression('/^[0-9]+$/', $headers['X-Timestamp']);
        self::assertGreaterThanOrEqual($before, (int) $headers['X-Timestamp']);
        self::assertLessThanOrEqual($after, (int) $headers['X-Timestamp']);
        self::assertSame(
            RequestSigner::sign(self::SECRET, $headers['X-Timestamp'], 'POST', 'charge', '{}'),
            $headers['X-Signature']
        );
    }

    /**
     * @return array<string, array{0:mixed, 1:mixed, 2:mixed}>
     */
    public static function provider_unusable_inputs(): array {
        return array(
            'empty secret' => array('', 'GET', ''),
            'whitespace secret' => array('   ', 'GET', ''),
            'secret not a string' => array(null, 'GET', ''),
            'unsupported method' => array(self::SECRET, 'DELETE', ''),
            'body not a string' => array(self::SECRET, 'POST', array('amount' => 1)),
        );
    }

    /**
     * @param mixed $secret
     * @param mixed $method
     * @param mixed $body
     */
    #[DataProvider('provider_unusable_inputs')]
    public function test_unusable_inputs_fail_closed($secret, $method, $body): void {
        self::assertNull(RequestSigner::headers(EndpointResolver::LIVE_BASE . 'charge', $method, $body, $secret, static function () {
            return 1766059200;
        }));
    }

    public function test_a_clock_that_returns_no_positive_integer_fails_closed(): void {
        self::assertNull(RequestSigner::headers(EndpointResolver::LIVE_BASE . 'charge', 'GET', '', self::SECRET, static function () {
            return 'soon';
        }));
        self::assertNull(RequestSigner::headers(EndpointResolver::LIVE_BASE . 'charge', 'GET', '', self::SECRET, static function () {
            return 0;
        }));
    }

    /**
     * @return array<string, array{0:int, 1:mixed, 2:bool}>
     */
    public static function provider_rejections(): array {
        return array(
            'documented 401 INVALID_SIGNATURE' => array(401, '{"status":false,"message":"INVALID_SIGNATURE"}', true),
            'code field' => array(401, '{"status":false,"error_code":"INVALID_SIGNATURE"}', true),
            'other 401' => array(401, '{"message":"Unauthenticated."}', false),
            '401 with no body' => array(401, '', false),
            'not 401' => array(422, '{"message":"INVALID_SIGNATURE"}', false),
            'body not a string' => array(401, null, false),
            // Round 1 L-1: the error code must equal INVALID_SIGNATURE exactly.
            'code field "code"' => array(401, '{"status":false,"code":"INVALID_SIGNATURE"}', true),
            'nested error code' => array(401, '{"status":false,"error":{"code":"INVALID_SIGNATURE"}}', true),
            'bare code body' => array(401, ' INVALID_SIGNATURE ', true),
            'mentioned in another field' => array(401, '{"status":false,"message":"Unauthenticated.","hint":"not INVALID_SIGNATURE"}', false),
            'mentioned inside the message text' => array(401, '{"status":false,"message":"Unauthenticated: INVALID_SIGNATURE would mean the secret"}', false),
            'echoed request text' => array(401, '{"status":false,"message":"Unauthenticated.","request":{"note":"INVALID_SIGNATURE"}}', false),
            'not JSON, contains the code' => array(401, '<html>INVALID_SIGNATURE</html>', false),
            // Round 4: the sandbox answered a real invalid signature on 2026-12-21 with exactly this body.
            'observed sandbox 401 body (2026-12-21)' => array(401, '{"error":"Invalid signature"}', true),
            'observed phrase in message' => array(401, '{"status":false,"message":"Invalid signature"}', true),
            'observed phrase inside an error object' => array(401, '{"error":{"message":"invalid signature"}}', true),
            'observed phrase, padded and upper case' => array(401, '{"error":"  INVALID SIGNATURE "}', true),
            'lower case code' => array(401, '{"message":"invalid_signature"}', true),
            'bare observed phrase body' => array(401, ' Invalid signature ', true),
            'observed body, not 401' => array(403, '{"error":"Invalid signature"}', false),
            'phrase inside a sentence' => array(401, '{"error":"Invalid signature header supplied by proxy"}', false),
            'phrase with trailing punctuation' => array(401, '{"error":"Invalid signature."}', false),
            'hyphenated phrase' => array(401, '{"error":"invalid-signature"}', false),
            'phrase in another field' => array(401, '{"error":"Unauthenticated.","detail":"Invalid signature"}', false),
            'phrase in echoed request' => array(401, '{"error":"Unauthenticated.","request":{"error":"Invalid signature"}}', false),
            'phrase not a string' => array(401, '{"error":["Invalid signature"]}', false),
        );
    }

    /**
     * @param mixed $body
     */
    #[DataProvider('provider_rejections')]
    public function test_signature_rejection_is_classified_explicitly(int $status, $body, bool $expected): void {
        self::assertSame($expected, RequestSigner::is_signature_rejection($status, $body));
    }
}
