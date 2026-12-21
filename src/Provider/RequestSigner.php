<?php

namespace Simplixi\SUPCheckout\Provider;

defined('ABSPATH') || exit;

/**
 * UPayments request signing (HMAC), as published on the provider's "HMAC Authentication"
 * page (https://developers.upayments.com/reference/hmac-authentication).
 *
 * Every authenticated request carries `X-Timestamp` (Unix seconds, UTC) and
 * `X-Signature` = Base64(raw HMAC-SHA256(timestamp . METHOD . path . body, secret)),
 * next to the Bearer API key. The path is everything in the request URL after
 * `/api/v1/`, path parameters and query string included, exactly as sent; the body is
 * the exact JSON string sent, '' for GET. A signature is valid for 60 seconds.
 *
 * Pure: no WordPress, no I/O, no logging. The clock is injectable. Nothing here keeps
 * or returns the secret.
 */
final class RequestSigner {
    /** The segment the signed path starts after. */
    public const API_PREFIX = '/api/v1/';

    public const HEADER_TIMESTAMP = 'X-Timestamp';
    public const HEADER_SIGNATURE = 'X-Signature';

    /** The provider's error code for a missing, expired or invalid signature (HTTP 401). */
    public const INVALID_SIGNATURE = 'INVALID_SIGNATURE';

    private const METHODS = array('GET', 'POST');

    /**
     * The string that is signed: timestamp . METHOD . path . body.
     *
     * @param string $timestamp X-Timestamp value.
     * @param string $method    HTTP method; upper-cased here.
     * @param string $path      Everything after /api/v1/.
     * @param string $body      Exact body sent; '' for GET.
     * @return string
     */
    public static function payload(string $timestamp, string $method, string $path, string $body): string {
        return $timestamp . strtoupper($method) . $path . $body;
    }

    /**
     * The X-Signature value.
     *
     * @param string $secret    Secret Key (HMAC).
     * @param string $timestamp X-Timestamp value.
     * @param string $method    HTTP method.
     * @param string $path      Everything after /api/v1/.
     * @param string $body      Exact body sent; '' for GET.
     * @return string
     */
    public static function sign(string $secret, string $timestamp, string $method, string $path, string $body): string {
        return base64_encode(hash_hmac('sha256', self::payload($timestamp, $method, $path, $body), $secret, true));
    }

    /**
     * The path to sign, taken from the URL the request is sent to: everything after the
     * first `/api/v1/`. Null (do not send) when the URL has no such segment, nothing after
     * it, or a fragment (which is never sent, so the provider could not sign it).
     *
     * @param mixed $url Full request URL.
     * @return string|null
     */
    public static function signed_path($url) {
        if (!is_string($url) || $url === '' || strpos($url, '#') !== false) {
            return null;
        }
        $at = strpos($url, self::API_PREFIX);
        if ($at === false) {
            return null;
        }
        $path = substr($url, $at + strlen(self::API_PREFIX));
        return $path === '' ? null : $path;
    }

    /**
     * The two signing headers for one request, or null when it must not be sent: no
     * usable secret, an unsupported method, a body that is not the exact string sent, a
     * URL without `/api/v1/`, or a clock that gave no positive Unix time.
     *
     * @param mixed         $url    Full request URL, exactly as sent.
     * @param mixed         $method 'GET' or 'POST'.
     * @param mixed         $body   Exact body string sent; '' for GET.
     * @param mixed         $secret Secret Key (HMAC).
     * @param callable|null $clock  (): int Unix seconds; time() when null.
     * @return array{X-Timestamp: string, X-Signature: string}|null
     */
    public static function headers($url, $method, $body, $secret, $clock = null) {
        if (!is_string($secret) || trim($secret) === '' || !is_string($body) || !is_string($method)) {
            return null;
        }
        $method = strtoupper($method);
        if (!in_array($method, self::METHODS, true)) {
            return null;
        }
        $path = self::signed_path($url);
        if ($path === null) {
            return null;
        }
        $now = $clock === null ? time() : call_user_func($clock);
        if (!is_int($now) || $now <= 0) {
            return null;
        }
        $timestamp = (string) $now;
        return array(
            self::HEADER_TIMESTAMP => $timestamp,
            self::HEADER_SIGNATURE => self::sign($secret, $timestamp, $method, $path, $method === 'GET' ? '' : $body),
        );
    }

    /** Top-level and `error.*` fields that can carry the provider's error code. */
    private const ERROR_CODE_FIELDS = array('message', 'code', 'error_code', 'errorCode', 'error');

    /**
     * Whole values that name a signature refusal, compared after trimming and lower-casing:
     * the documented code, and the text the sandbox returned for an invalid signature on
     * 2026-12-21 (HTTP 401, body exactly `{"error":"Invalid signature"}`).
     */
    private const REJECTION_VALUES = array('invalid_signature', 'invalid signature');

    /**
     * Whether a response is UPayments' explicit signature refusal: HTTP 401 whose error
     * code is INVALID_SIGNATURE (missing, expired or invalid signature) or the observed
     * text `Invalid signature`, trimmed and compared case-insensitively. The value
     * must be the whole value of an error-code field of the decoded JSON body
     * (`message`, `code`, `error_code`, `errorCode`, `error`, or the same inside an
     * `error` object), or the whole body. A body that only mentions the text elsewhere,
     * for example in an echoed request field or inside a sentence, is not a signature
     * refusal and is left to the caller's existing 401 handling.
     *
     * @param int   $http_status Response status.
     * @param mixed $body        Raw response body.
     * @return bool
     */
    public static function is_signature_rejection($http_status, $body) {
        if ((int) $http_status !== 401 || !is_string($body)) {
            return false;
        }
        if (self::is_rejection_value($body)) {
            return true;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return false;
        }
        if (self::names_the_code($decoded)) {
            return true;
        }
        return isset($decoded['error']) && is_array($decoded['error']) && self::names_the_code($decoded['error']);
    }

    /**
     * @param array<mixed> $fields Decoded JSON object.
     * @return bool
     */
    private static function names_the_code(array $fields) {
        foreach (self::ERROR_CODE_FIELDS as $field) {
            if (isset($fields[$field]) && self::is_rejection_value($fields[$field])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a value, as a whole, names a signature refusal. Never a substring match.
     *
     * @param mixed $value Field value or raw body.
     * @return bool
     */
    private static function is_rejection_value($value) {
        return is_string($value) && in_array(strtolower(trim($value)), self::REJECTION_VALUES, true);
    }

    private function __construct() {}
}
