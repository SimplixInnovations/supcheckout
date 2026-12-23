<?php

namespace Simplixi\SUPCheckout\Provider;

use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * Checks the signature of a UPayments payment notification, as published on the provider's
 * pages https://developers.upayments.com/reference/validating-incoming-webhook-signatures
 * and https://developers.upayments.com/reference/webhook.
 *
 * `X-Signature` = Base64(raw HMAC-SHA256(X-Timestamp . 'POST' . full notificationUrl . raw
 * body, Secret Key)); valid for 60 seconds.
 *
 * Defense in depth only. The result never decides a payment, never refuses a notification
 * and never changes the HTTP answer: UPayments does not send a notification again, so a
 * wrong clock or a proxy that changes the request must not lose a payment. Paid state comes
 * from the authenticated status check alone. A valid signature earns one thing: more slots
 * of StatusRateGate than an unsigned callback may use. A replay inside the 60 seconds only
 * causes one more status check.
 *
 * UPayments recommends the exact URL that was sent. No order stores it, so it is rebuilt
 * from the store's own configured addresses and the request target. The Host and
 * X-Forwarded-* headers are never read. Nothing here logs or stores a header, the body or
 * the secret.
 */
final class WebhookSignature {
    public const VALID = 'valid';
    /** No X-Signature header, whatever else is sent. */
    public const UNSIGNED = 'unsigned';
    /** No Secret Key (HMAC), not a POST request, or a body or address that cannot be used. */
    public const NOT_CHECKED = 'not_checked';
    /** There is a signature, but it or its time does not have the documented form. */
    public const MALFORMED = 'malformed';
    public const MISMATCH = 'mismatch';
    /** The signature is right, but its time is outside the window. */
    public const EXPIRED = 'expired';
    /** The signature is right, but the signed address names another order. */
    public const OTHER_ORDER = 'other_order';

    /** Seconds the signed time may differ from the server clock, in both directions. */
    public const WINDOW_SECONDS = 60;
    /** A notification is about 1 KB; more than this is not read. */
    private const MAX_BODY_BYTES = 65536;
    private const MAX_URI_BYTES = 4096;
    /** The documented time has 10 characters and the signature 44. */
    private const MAX_HEADER_BYTES = 100;
    /** WPML has one address per language at most. */
    private const MAX_ORIGINS = 50;

    private const TIMESTAMP_PATTERN = '/^[0-9]{10}\z/';
    /** Base64 of the 32 bytes of a SHA-256 HMAC. */
    private const SIGNATURE_PATTERN = '/^[A-Za-z0-9+\/]{43}=\z/';
    private const ORIGIN_PATTERN = '~^https?://[^/?#\s@]+~i';

    private const WPML_SETTINGS_OPTION = 'icl_sitepress_settings';
    /** WPML's language_negotiation_type for a different domain per language. */
    private const WPML_DOMAIN_PER_LANGUAGE = 2;

    /**
     * Checks the current request. Never throws and never prints.
     *
     * @param mixed $gateway  Active gateway; its Secret Key (HMAC) and mode are used as for requests.
     * @param int   $order_id The order that is processed.
     * @return string One of the result constants.
     */
    public static function check_request($gateway, $order_id) {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return self::NOT_CHECKED;
        }
        try {
            if (!isset($_SERVER['HTTP_X_SIGNATURE']) || $_SERVER['HTTP_X_SIGNATURE'] === '') {
                return self::UNSIGNED;
            }
            $secret = self::secret($gateway);
            // An offset that is set means a longer value. The lengths are checked before anything
            // is cleaned: sanitize_text_field() is slow on a long, hostile value.
            if ($secret === null || isset($_SERVER['REQUEST_URI'][self::MAX_URI_BYTES])) {
                return self::NOT_CHECKED;
            }
            if (isset($_SERVER['HTTP_X_SIGNATURE'][self::MAX_HEADER_BYTES]) || isset($_SERVER['HTTP_X_TIMESTAMP'][self::MAX_HEADER_BYTES])) {
                return self::MALFORMED;
            }
            // sanitize_text_field() keeps every timestamp and signature of the documented form as it is.
            $timestamp = isset($_SERVER['HTTP_X_TIMESTAMP']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_TIMESTAMP'])) : '';
            $signature = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_SIGNATURE']));
            // esc_url_raw() keeps every address SUPCheckout sends as it is: WooCommerce already
            // built the callback address with it. An address it would change cannot match.
            $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            return self::verify($secret, $timestamp, $signature, self::origins(), $uri, self::raw_body(), $order_id, time());
        } catch (\Throwable $e) {
            // Another plugin's code runs in the address filters. The notification goes on unsigned.
            return self::NOT_CHECKED;
        }
    }

    /**
     * Pure check of one notification.
     *
     * @param mixed        $secret    Secret Key (HMAC), or null.
     * @param mixed        $timestamp X-Timestamp value.
     * @param mixed        $signature X-Signature value.
     * @param list<string> $origins   Scheme, host and port of each configured store address.
     * @param mixed        $uri       Request target: path and query, exactly as received.
     * @param mixed        $body      Raw body, or null when it was not read.
     * @param int          $order_id  The order that is processed.
     * @param int          $now       Unix time.
     * @return string One of the result constants.
     */
    public static function verify($secret, $timestamp, $signature, array $origins, $uri, $body, $order_id, $now) {
        if (!SigningSecret::has_secret($secret)) {
            return self::NOT_CHECKED;
        }
        if ($signature === null || (is_string($signature) && trim($signature) === '')) {
            return self::UNSIGNED;
        }
        $timestamp = is_string($timestamp) ? trim($timestamp) : '';
        $signature = is_string($signature) ? trim($signature) : '';
        if (preg_match(self::TIMESTAMP_PATTERN, $timestamp) !== 1 || preg_match(self::SIGNATURE_PATTERN, $signature) !== 1) {
            return self::MALFORMED;
        }
        if (!is_string($body) || !is_string($uri) || $uri === '' || $uri[0] !== '/') {
            return self::NOT_CHECKED;
        }
        if (!self::matches(SigningSecret::normalize($secret), $timestamp, $signature, $origins, $uri, $body)) {
            return self::MISMATCH;
        }
        if (abs((int) $now - (int) $timestamp) > self::WINDOW_SECONDS) {
            return self::EXPIRED;
        }
        return self::signed_order_id($uri) === (string) $order_id ? self::VALID : self::OTHER_ORDER;
    }

    /**
     * @param string       $secret    Secret Key (HMAC).
     * @param string       $timestamp X-Timestamp value.
     * @param string       $signature X-Signature value.
     * @param list<string> $origins   Configured store addresses.
     * @param string       $uri       Request target.
     * @param string       $body      Raw body.
     * @return bool
     */
    private static function matches($secret, $timestamp, $signature, array $origins, $uri, $body) {
        foreach ($origins as $origin) {
            // The request formula, with the full URL in the place of the API path.
            if (hash_equals(RequestSigner::sign($secret, $timestamp, 'POST', $origin . $uri, $body), $signature)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The order named in the signed address. Read from the request target, not from $_GET,
     * because only the target is signed.
     *
     * @param string $uri Request target.
     * @return string The wc_order_id value, or ''.
     */
    private static function signed_order_id($uri) {
        $at = strpos($uri, '?');
        if ($at === false) {
            return '';
        }
        parse_str(substr($uri, $at + 1), $query);
        return isset($query['wc_order_id']) && is_string($query['wc_order_id']) ? $query['wc_order_id'] : '';
    }

    /**
     * The secret that signs this gateway's requests (SigningSecret), or null.
     *
     * @param mixed $gateway Active gateway.
     * @return string|null
     */
    private static function secret($gateway) {
        if (!is_object($gateway) || !method_exists($gateway, 'getAPIUrl')) {
            return null;
        }
        return SigningSecret::resolve_for_url(
            isset($gateway->hmacSecret) ? $gateway->hmacSecret : null,
            isset($gateway->apiKey) ? $gateway->apiKey : null,
            $gateway->getAPIUrl('get-payment-status')
        );
    }

    /**
     * Scheme, host and port of every address the store is configured with: the site and
     * WordPress addresses (stored and as WordPress builds them), the WooCommerce callback
     * address on both routes, and WPML's domain for each language.
     *
     * @return list<string>
     */
    private static function origins() {
        $urls = array(home_url(), site_url(), get_option('home'), get_option('siteurl'));
        $woocommerce = function_exists('WC') ? WC() : null;
        if (is_object($woocommerce) && method_exists($woocommerce, 'api_request_url')) {
            foreach (array(Keys::CALLBACK_ROUTE_LEGACY, Keys::CALLBACK_ROUTE) as $route) {
                $urls[] = $woocommerce->api_request_url($route);
            }
        }
        $origins = array();
        foreach (array_merge($urls, self::wpml_urls((string) home_url())) as $url) {
            if (is_string($url) && preg_match(self::ORIGIN_PATTERN, $url, $match) === 1) {
                $origins[$match[0]] = $match[0];
            }
        }
        return array_slice(array_values($origins), 0, self::MAX_ORIGINS);
    }

    /**
     * @param string $home Site address, for the scheme.
     * @return list<string> One URL per language domain set in WPML.
     */
    private static function wpml_urls($home) {
        $settings = get_option(self::WPML_SETTINGS_OPTION);
        if (!is_array($settings)
            || !isset($settings['language_negotiation_type'], $settings['language_domains'])
            || (int) $settings['language_negotiation_type'] !== self::WPML_DOMAIN_PER_LANGUAGE
            || !is_array($settings['language_domains'])
        ) {
            return array();
        }
        $scheme = stripos($home, 'https://') === 0 ? 'https://' : 'http://';
        $urls = array();
        foreach ($settings['language_domains'] as $domain) {
            if (is_string($domain) && $domain !== '') {
                $urls[] = preg_match('~^https?://~i', $domain) === 1 ? $domain : $scheme . $domain;
            }
        }
        return $urls;
    }

    /**
     * @return string|null The raw request body, or null when it is too large or unreadable.
     */
    private static function raw_body() {
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        return is_string($body) && strlen($body) <= self::MAX_BODY_BYTES ? $body : null;
    }

    private function __construct() {}
}
