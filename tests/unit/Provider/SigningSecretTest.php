<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\EndpointResolver;
use Simplixi\SUPCheckout\Provider\SigningSecret;

/**
 * Which Secret Key (HMAC) signs a request. The public sandbox values are the ones on the
 * provider's Test Mode page (https://developers.upayments.com/reference/test-environment-details).
 */
final class SigningSecretTest extends TestCase {
    private const PUBLIC_NON_WHITELABEL_KEY = 'NWty8gdjt79cf756hdtyu6u8jht5ns6gfhgy8hdjL';
    private const PUBLIC_WHITELABEL_KEY = 'Wty6udt79cf75fba327ff718jht5ns6gfgst7hsy6T';

    public function test_the_public_sandbox_values_are_the_documented_ones(): void {
        self::assertSame(array(self::PUBLIC_NON_WHITELABEL_KEY, self::PUBLIC_WHITELABEL_KEY), SigningSecret::PUBLIC_SANDBOX_API_KEYS);
        self::assertSame('sk_test_01a0a4b450b4c4738b586d7f33134d44', SigningSecret::PUBLIC_SANDBOX_SECRET);
    }

    public function test_a_configured_secret_always_wins(): void {
        self::assertSame('merchant-secret', SigningSecret::resolve('merchant-secret', 'merchant-key', false));
        self::assertSame('merchant-secret', SigningSecret::resolve('merchant-secret', self::PUBLIC_NON_WHITELABEL_KEY, true));
        self::assertSame(SigningSecret::CONFIGURED, SigningSecret::source('merchant-secret', 'merchant-key', false));
    }

    public function test_a_configured_secret_is_used_as_saved_apart_from_surrounding_whitespace(): void {
        // Round 1 L-6: surrounding whitespace (a pasted newline) is never part of a
        // dashboard secret, so it is trimmed; the inner value is used unchanged.
        self::assertSame('pad ded', SigningSecret::resolve(' pad ded ', 'merchant-key', false));
    }

    #[DataProvider('public_sandbox_keys')]
    public function test_sandbox_with_a_public_key_and_no_secret_uses_the_public_sandbox_secret(string $api_key): void {
        self::assertSame(SigningSecret::PUBLIC_SANDBOX_SECRET, SigningSecret::resolve('', $api_key, true));
        self::assertSame(SigningSecret::PUBLIC_SANDBOX_SECRET, SigningSecret::resolve(null, $api_key, true));
        self::assertSame(SigningSecret::PUBLIC_SANDBOX, SigningSecret::source('', $api_key, true));
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function public_sandbox_keys(): array {
        return array(
            'non-whitelabel' => array(self::PUBLIC_NON_WHITELABEL_KEY),
            'whitelabel' => array(self::PUBLIC_WHITELABEL_KEY),
        );
    }

    public function test_live_mode_never_falls_back_to_the_public_sandbox_secret(): void {
        self::assertNull(SigningSecret::resolve('', self::PUBLIC_NON_WHITELABEL_KEY, false));
        self::assertNull(SigningSecret::resolve('', 'merchant-key', false));
        self::assertSame(SigningSecret::MISSING, SigningSecret::source('', 'merchant-key', false));
    }

    public function test_sandbox_with_any_other_key_and_no_secret_has_no_secret(): void {
        self::assertNull(SigningSecret::resolve('', 'merchant-sandbox-key', true));
        self::assertNull(SigningSecret::resolve('   ', 'merchant-sandbox-key', true));
        self::assertNull(SigningSecret::resolve('', '', true));
        self::assertNull(SigningSecret::resolve('', null, true));
        // The public key is matched exactly, never by prefix or case.
        self::assertNull(SigningSecret::resolve('', strtolower(self::PUBLIC_NON_WHITELABEL_KEY), true));
        self::assertNull(SigningSecret::resolve('', ' ' . self::PUBLIC_NON_WHITELABEL_KEY, true));
    }

    public function test_a_blank_or_non_string_secret_is_not_a_secret(): void {
        self::assertFalse(SigningSecret::has_secret(''));
        self::assertFalse(SigningSecret::has_secret("  \t"));
        self::assertFalse(SigningSecret::has_secret(array('x')));
        self::assertTrue(SigningSecret::has_secret('x'));
    }

    public function test_url_resolution_binds_the_public_secret_to_the_sandbox_base_only(): void {
        self::assertSame(
            SigningSecret::PUBLIC_SANDBOX_SECRET,
            SigningSecret::resolve_for_url('', self::PUBLIC_NON_WHITELABEL_KEY, EndpointResolver::SANDBOX_BASE . 'get-payment-status/x')
        );
        self::assertNull(SigningSecret::resolve_for_url('', self::PUBLIC_NON_WHITELABEL_KEY, EndpointResolver::LIVE_BASE . 'charge'));
        self::assertNull(SigningSecret::resolve_for_url('', self::PUBLIC_NON_WHITELABEL_KEY, 'https://example.com/api/v1/charge?u=' . EndpointResolver::SANDBOX_BASE));
        self::assertNull(SigningSecret::resolve_for_url('', self::PUBLIC_NON_WHITELABEL_KEY, null));
        self::assertSame('merchant-secret', SigningSecret::resolve_for_url('merchant-secret', 'k', EndpointResolver::LIVE_BASE . 'charge'));
    }

    public function test_settings_resolution_reads_the_gateway_settings_keys(): void {
        self::assertSame(SigningSecret::MISSING, SigningSecret::source_for_settings(array('api_key' => 'k', 'test_mode' => 'no')));
        self::assertSame(SigningSecret::CONFIGURED, SigningSecret::source_for_settings(array('api_key' => 'k', 'hmac_signature_key' => 's')));
        self::assertSame(SigningSecret::PUBLIC_SANDBOX, SigningSecret::source_for_settings(array('api_key' => self::PUBLIC_WHITELABEL_KEY, 'test_mode' => 'yes')));
        self::assertSame(SigningSecret::MISSING, SigningSecret::source_for_settings(array('api_key' => self::PUBLIC_WHITELABEL_KEY, 'test_mode' => 'no')));
        self::assertSame(SigningSecret::MISSING, SigningSecret::source_for_settings(array()));
        self::assertSame('hmac_signature_key', SigningSecret::SETTING);
    }

    /** Round 1 L-6: a saved secret is trimmed when read; blank after trimming is missing. */
    public function test_a_saved_secret_is_trimmed_and_blank_after_trimming_is_missing(): void {
        self::assertSame('merchant-secret', SigningSecret::resolve("  merchant-secret\n", 'k', false));
        self::assertSame(SigningSecret::CONFIGURED, SigningSecret::source("\tmerchant-secret ", 'k', false));
        self::assertNull(SigningSecret::resolve(" \n\t", 'k', false));
        self::assertSame(SigningSecret::MISSING, SigningSecret::source(" \n", 'k', false));
        self::assertSame(SigningSecret::PUBLIC_SANDBOX_SECRET, SigningSecret::resolve('  ', SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], true));
        self::assertSame('a-b', SigningSecret::normalize(" a-b \r\n"));
        self::assertSame('', SigningSecret::normalize(array('x')));
    }

    /** Round 1 L-3: a non-reversible fingerprint of the resolved secret, never the secret. */
    public function test_the_fingerprint_is_a_stable_non_reversible_hash_that_changes_with_the_secret(): void {
        $one = SigningSecret::fingerprint('merchant-secret-one');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $one);
        self::assertSame($one, SigningSecret::fingerprint('merchant-secret-one'));
        self::assertNotSame($one, SigningSecret::fingerprint('merchant-secret-two'));
        self::assertStringNotContainsString('merchant-secret-one', $one);
        self::assertNotSame(hash('sha256', 'merchant-secret-one'), $one, 'keyed, not a bare hash of the secret');
        self::assertSame('none', SigningSecret::fingerprint(null));
    }
}
