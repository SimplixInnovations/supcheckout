<?php

namespace Simplixi\SUPCheckout\Provider;

defined('ABSPATH') || exit;

/**
 * Which Secret Key (HMAC) signs a UPayments request.
 *
 * The merchant's own secret (gateway setting `hmac_signature_key`, the name the official
 * plugin uses, so the takeover's verbatim settings copy carries it) always wins. With
 * none saved, the documented public sandbox secret is used only in test mode and only
 * with one of the two documented public sandbox API keys (the provider's Test Mode page,
 * https://developers.upayments.com/reference/test-environment-details). Every other case
 * has no secret, and the caller fails closed before any provider call: production rejects
 * unsigned requests, so there is no Bearer-only fallback.
 *
 * Pure. The public sandbox values are published by UPayments for sandbox testing; they
 * work only against the sandbox API and are not merchant credentials.
 */
final class SigningSecret {
    /** Gateway settings key of the Secret Key (HMAC). */
    public const SETTING = 'hmac_signature_key';

    /** The documented public sandbox API keys: non-whitelabel, then whitelabel. */
    public const PUBLIC_SANDBOX_API_KEYS = array(
        'NWty8gdjt79cf756hdtyu6u8jht5ns6gfhgy8hdjL',
        'Wty6udt79cf75fba327ff718jht5ns6gfgst7hsy6T',
    );

    /** The documented public sandbox Secret Key (HMAC). */
    public const PUBLIC_SANDBOX_SECRET = 'sk_test_01a0a4b450b4c4738b586d7f33134d44';

    /** Key of the keyed hash that fingerprints a secret for cache keys (never reversible to it). */
    private const FINGERPRINT_KEY = 'supcheckout-hmac-secret-fingerprint-v1';

    public const CONFIGURED = 'configured';
    public const PUBLIC_SANDBOX = 'public_sandbox';
    public const MISSING = 'missing';

    /**
     * @param mixed $secret Stored value.
     * @return bool True for a non-blank string.
     */
    public static function has_secret($secret) {
        return self::normalize($secret) !== '';
    }

    /**
     * The saved secret as it is used: a string, trimmed. Anything else reads as ''.
     *
     * @param mixed $secret Stored or submitted value.
     * @return string
     */
    public static function normalize($secret) {
        return is_string($secret) ? trim($secret) : '';
    }

    /**
     * A non-reversible fingerprint of a resolved secret for cache keys, so that a changed
     * secret invalidates cached provider answers. A keyed SHA-256, never the secret.
     *
     * @param mixed $secret Resolved secret, or null.
     * @return string 64 hex characters, or 'none'.
     */
    public static function fingerprint($secret) {
        $secret = self::normalize($secret);
        return $secret === '' ? 'none' : hash_hmac('sha256', $secret, self::FINGERPRINT_KEY);
    }

    /**
     * @param mixed $configured_secret The saved Secret Key (HMAC).
     * @param mixed $api_key           The saved API key.
     * @param bool  $sandbox           Test mode (the sandbox API).
     * @return string|null The secret to sign with, or null: do not send.
     */
    public static function resolve($configured_secret, $api_key, $sandbox) {
        $source = self::source($configured_secret, $api_key, $sandbox);
        if ($source === self::CONFIGURED) {
            return self::normalize($configured_secret);
        }
        return $source === self::PUBLIC_SANDBOX ? self::PUBLIC_SANDBOX_SECRET : null;
    }

    /**
     * Same as resolve(), with the mode read from the URL the request goes to: the public
     * sandbox secret is only ever sent to the sandbox base.
     *
     * @param mixed $configured_secret The saved Secret Key (HMAC).
     * @param mixed $api_key           The saved API key.
     * @param mixed $url               Full request URL.
     * @return string|null
     */
    public static function resolve_for_url($configured_secret, $api_key, $url) {
        $sandbox = is_string($url) && strpos($url, EndpointResolver::SANDBOX_BASE) === 0;
        return self::resolve($configured_secret, $api_key, $sandbox);
    }

    /**
     * @param mixed $configured_secret The saved Secret Key (HMAC).
     * @param mixed $api_key           The saved API key.
     * @param bool  $sandbox           Test mode.
     * @return string One of CONFIGURED, PUBLIC_SANDBOX or MISSING.
     */
    public static function source($configured_secret, $api_key, $sandbox) {
        if (self::has_secret($configured_secret)) {
            return self::CONFIGURED;
        }
        if ($sandbox === true && is_string($api_key) && in_array($api_key, self::PUBLIC_SANDBOX_API_KEYS, true)) {
            return self::PUBLIC_SANDBOX;
        }
        return self::MISSING;
    }

    /**
     * source() for a gateway settings array (test_mode 'yes' is the sandbox).
     *
     * @param array<string, mixed> $settings Gateway settings.
     * @return string
     */
    public static function source_for_settings(array $settings) {
        return self::source(
            isset($settings[self::SETTING]) ? $settings[self::SETTING] : null,
            isset($settings['api_key']) ? $settings['api_key'] : null,
            isset($settings['test_mode']) && $settings['test_mode'] === 'yes'
        );
    }

    private function __construct() {}
}
