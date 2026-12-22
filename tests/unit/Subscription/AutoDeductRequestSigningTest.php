<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\EndpointResolver;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;

/**
 * UPayments request signing on the auto-deduct POST. Automatic renewal charges stay
 * gated off (fix A1-01); if the gate ever opens, the request must be signed, and an
 * unsignable request must never be built.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AutoDeductRequestSigningTest extends TestCase {
    private const BODY = '{"order":{"id":"70","amount":"5.000","currency":"KWD"},"card":{"token":"t"}}';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/wc-order-revalidation-fixture.php';
        require_once dirname(__DIR__, 2) . '/support/action-scheduler-stubs.php';
    }

    /**
     * @param string $url  Request URL.
     * @param object $gateway Gateway double.
     * @return array<string, mixed>|string Request args, or the refusal reason code.
     */
    private static function args(string $url, $gateway) {
        $method = new \ReflectionMethod(Scheduler::class, 'auto_deduct_request_args');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $gateway, $url, self::BODY);
    }

    private static function gateway(string $api_key, $secret) {
        return new class($api_key, $secret) {
            public $apiKey;
            public $hmacSecret;
            public function __construct($api_key, $secret) {
                $this->apiKey = $api_key;
                $this->hmacSecret = $secret;
            }
            public function getUserAgent() {
                return 'AutoDeductSigningTest/1';
            }
        };
    }

    public function test_the_auto_deduct_post_signs_exactly_the_body_it_sends(): void {
        $url = EndpointResolver::LIVE_BASE . 'auto-deduct';
        $args = self::args($url, self::gateway('merchant-key', 'merchant-secret'));

        self::assertIsArray($args);
        self::assertSame('POST', $args['method']);
        self::assertSame(self::BODY, $args['body']);
        self::assertSame('Bearer merchant-key', $args['headers']['Authorization']);
        self::assertSame('application/json', $args['headers']['Accept']);
        self::assertSame('application/json', $args['headers']['Content-Type']);
        $timestamp = $args['headers']['X-Timestamp'];
        self::assertLessThanOrEqual(5, abs((int) $timestamp - time()));
        self::assertSame(
            base64_encode(hash_hmac('sha256', $timestamp . 'POST' . 'auto-deduct' . $args['body'], 'merchant-secret', true)),
            $args['headers']['X-Signature']
        );
        // UPayments gives up after 25 seconds; this call alone waits longer.
        self::assertSame(30, $args['timeout']);
        self::assertSame(1048576, $args['limit_response_size']);
        self::assertSame(0, $args['redirection']);
        self::assertTrue($args['sslverify']);
    }

    public function test_live_mode_without_a_secret_builds_no_request(): void {
        self::assertSame('secret_missing', self::args(EndpointResolver::LIVE_BASE . 'auto-deduct', self::gateway('merchant-key', '')));
        self::assertSame('secret_missing', self::args(EndpointResolver::LIVE_BASE . 'auto-deduct', self::gateway(SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], null)));
    }

    public function test_sandbox_with_the_public_key_and_no_secret_signs_with_the_public_sandbox_secret(): void {
        $args = self::args(EndpointResolver::SANDBOX_BASE . 'auto-deduct', self::gateway(SigningSecret::PUBLIC_SANDBOX_API_KEYS[1], ''));

        self::assertIsArray($args);
        self::assertSame(
            base64_encode(hash_hmac('sha256', $args['headers']['X-Timestamp'] . 'POST' . 'auto-deduct' . self::BODY, SigningSecret::PUBLIC_SANDBOX_SECRET, true)),
            $args['headers']['X-Signature']
        );
    }

    public function test_a_url_without_api_v1_builds_no_request(): void {
        self::assertSame('unsignable_request', self::args('https://apiv2api.upayments.com/auto-deduct', self::gateway('merchant-key', 'merchant-secret')));
    }
}
