<?php
/**
 * Bounded UPayments public-sandbox Charge initialization certification.
 *
 * This script performs exactly one non-whitelabel Charge initialization with
 * UPayments' documented public sandbox API key, signed (HMAC) with the documented
 * public sandbox Secret Key through SUPCheckout's own RequestSigner. It then asks once,
 * with one signed GET through StatusVerifier::discover_track(), which track that unpaid
 * session has. It does not complete a payment, follow the returned payment link, poll
 * status, retry, issue a refund, save a card, or dispatch a recurring charge.
 */

declare(strict_types=1);

// The SUPCheckout source files guard on ABSPATH; this CLI script loads only pure classes.
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) {
        return parse_url((string) $url, $component);
    }
}


$root = dirname(__DIR__, 2);

require_once $root . '/src/Provider/EndpointResolver.php';
require_once $root . '/src/Provider/RequestSigner.php';
require_once $root . '/src/Provider/SigningSecret.php';
require_once $root . '/src/Payment/CheckoutPayload.php';
require_once __DIR__ . '/sandbox-session-lookup.php';

use Simplixi\SUPCheckout\Payment\CheckoutPayload;
use Simplixi\SUPCheckout\Provider\EndpointResolver;
use Simplixi\SUPCheckout\Provider\RequestSigner;
use Simplixi\SUPCheckout\Provider\SigningSecret;

function supcheckout_provider_assert(bool $condition, string $message): void {
    if ($condition) {
        echo "PASS: {$message}\n";
        return;
    }

    throw new RuntimeException("FAIL: {$message}");
}

function supcheckout_provider_env(string $name): string {
    $value = getenv($name);
    return is_string($value) ? $value : '';
}

$token = supcheckout_provider_env('SUPCHECKOUT_UPAYMENTS_SANDBOX_TOKEN');
supcheckout_provider_assert(
    hash_equals(SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], $token),
    'only the documented public non-whitelabel sandbox API key is accepted'
);
$hmac_secret = supcheckout_provider_env('SUPCHECKOUT_UPAYMENTS_SANDBOX_HMAC_SECRET');
supcheckout_provider_assert(
    hash_equals(SigningSecret::PUBLIC_SANDBOX_SECRET, $hmac_secret),
    'only the documented public sandbox Secret Key (HMAC) is accepted'
);
supcheckout_provider_assert(
    SigningSecret::resolve('', $token, true) === $hmac_secret,
    'the plugin resolves the same public sandbox secret for this key in test mode'
);

$run_id = preg_replace('/[^0-9]/', '', supcheckout_provider_env('GITHUB_RUN_ID'));
$attempt = preg_replace('/[^0-9]/', '', supcheckout_provider_env('GITHUB_RUN_ATTEMPT'));

if (!is_string($run_id) || $run_id === '') {
    $run_id = '0';
}
if (!is_string($attempt) || $attempt === '') {
    $attempt = '1';
}

$order_id = substr('supcheckout-cert-' . $run_id . '-' . $attempt, 0, 40);
$reference_id = substr('supcheckout-' . $run_id . '-' . $attempt, 0, 35);

$resolver = new EndpointResolver(true);
$url = $resolver->resolve('charge');

supcheckout_provider_assert(
    $url === EndpointResolver::SANDBOX_BASE . 'charge',
    'Charge endpoint is derived from the SUPCheckout sandbox resolver'
);

$endpoint_parts = parse_url($url);
supcheckout_provider_assert(
    is_array($endpoint_parts)
        && ($endpoint_parts['scheme'] ?? '') === 'https'
        && ($endpoint_parts['host'] ?? '') === 'sandboxapi.upayments.com'
        && ($endpoint_parts['path'] ?? '') === '/api/v1/charge',
    'sandbox Charge endpoint is exact HTTPS UPayments host/path'
);

$payload = array(
    'products' => array(
        array(
            'name'        => 'SUPCheckout Certification',
            'description' => 'Bounded sandbox initialization only',
            'price'       => 1.0,
            'quantity'    => 1,
        ),
    ),
    'order' => array(
        'id'          => $order_id,
        // The same value as reference.id, so the lookup below has one expected reference.
        'reference'   => $reference_id,
        'description' => 'SUPCheckout bounded sandbox initialization',
        'currency'    => 'KWD',
        'amount'      => 1.0,
    ),
    'language' => 'en',
    'tokens' => new stdClass(),
    'reference' => array(
        'id' => $reference_id,
    ),
    'returnUrl' => 'https://example.com/supcheckout-return',
    'cancelUrl' => 'https://example.com/supcheckout-cancel',
    'notificationUrl' => 'https://example.com/supcheckout-webhook',
    'plugin' => array(
        'src' => 'woocommerce',
    ),
    'paymentLinkExpiryInMinutes' => 1,
);

$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
supcheckout_provider_assert(is_string($json) && $json !== '', 'sandbox request JSON encodes successfully');

// Signed exactly as the plugin signs: the body below is the exact string sent.
$signature = RequestSigner::headers($url, 'POST', $json, $hmac_secret);
supcheckout_provider_assert(
    is_array($signature) && isset($signature[RequestSigner::HEADER_TIMESTAMP], $signature[RequestSigner::HEADER_SIGNATURE]),
    'request is signed with X-Timestamp and X-Signature'
);
supcheckout_provider_assert(
    hash_equals(
        base64_encode(hash_hmac('sha256', $signature[RequestSigner::HEADER_TIMESTAMP] . 'POST' . 'charge' . $json, $hmac_secret, true)),
        $signature[RequestSigner::HEADER_SIGNATURE]
    ),
    'signature covers timestamp, POST, the charge path and the exact body'
);

$ch = curl_init();
supcheckout_provider_assert($ch !== false, 'cURL handle initializes');

curl_setopt_array(
    $ch,
    array(
        CURLOPT_URL            => $url,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS      => 0,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'SUPCheckout-Enterprise-Certification/0.1.0',
        CURLOPT_HTTPHEADER     => array(
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
            RequestSigner::HEADER_TIMESTAMP . ': ' . $signature[RequestSigner::HEADER_TIMESTAMP],
            RequestSigner::HEADER_SIGNATURE . ': ' . $signature[RequestSigner::HEADER_SIGNATURE],
        ),
    )
);

$body = curl_exec($ch);
$curl_errno = curl_errno($ch);
$http_status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$ch = null;

supcheckout_provider_assert($curl_errno === 0, 'sandbox Charge transport completes without cURL error');
supcheckout_provider_assert(is_string($body) && $body !== '', 'sandbox Charge returns a response body');
supcheckout_provider_assert(
    !RequestSigner::is_signature_rejection($http_status, $body),
    'sandbox accepts the request signature (no 401 INVALID_SIGNATURE)'
);
supcheckout_provider_assert($http_status === 201, 'sandbox Charge returns exact HTTP 201');

$decoded = json_decode($body, true);
supcheckout_provider_assert(is_array($decoded), 'sandbox Charge response is valid JSON object');
supcheckout_provider_assert(
    array_key_exists('status', $decoded) && $decoded['status'] === true,
    'sandbox Charge response has strict status=true'
);
supcheckout_provider_assert(
    isset($decoded['data']) && is_array($decoded['data']),
    'sandbox Charge response contains structured data'
);

$redirect = null;
if (isset($decoded['data']['link']) && is_string($decoded['data']['link'])) {
    $redirect = $decoded['data']['link'];
} elseif (
    isset($decoded['data']['transactionData'])
    && is_array($decoded['data']['transactionData'])
    && isset($decoded['data']['transactionData']['redirect_url'])
    && is_string($decoded['data']['transactionData']['redirect_url'])
) {
    $redirect = $decoded['data']['transactionData']['redirect_url'];
}

$normalized = CheckoutPayload::normalize_upayments_redirect_url($redirect);
supcheckout_provider_assert($normalized !== null, 'provider payment link passes the production redirect normalizer');

$redirect_parts = parse_url($normalized);
$redirect_host = is_array($redirect_parts) && isset($redirect_parts['host'])
    ? strtolower((string) $redirect_parts['host'])
    : '';
$redirect_scheme = is_array($redirect_parts) && isset($redirect_parts['scheme'])
    ? strtolower((string) $redirect_parts['scheme'])
    : '';

supcheckout_provider_assert($redirect_scheme === 'https', 'provider payment link uses HTTPS');
supcheckout_provider_assert(
    in_array($redirect_host, array('sandbox.upayments.com', 'sandboxapi.upayments.com'), true),
    'provider payment link stays on the bounded UPayments sandbox host allowlist'
);

// One signed GET, no retry: the lookup that finds a payment whose callback never arrived.
$transport = static function (string $url, array $args): array {
    $headers = array();
    foreach ($args['headers'] as $name => $value) {
        $headers[] = $name . ': ' . $value;
    }
    $lookup = curl_init();
    curl_setopt_array($lookup, array(
        CURLOPT_URL            => $url,
        CURLOPT_HTTPGET        => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS      => 0,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'SUPCheckout-Enterprise-Certification/0.1.0',
        CURLOPT_HTTPHEADER     => $headers,
    ));
    $lookup_body = curl_exec($lookup);
    return array(
        'response' => array('code' => (int) curl_getinfo($lookup, CURLINFO_HTTP_CODE)),
        'body'     => is_string($lookup_body) ? $lookup_body : '',
    );
};
$lookup = supcheckout_provider_session_lookup($decoded['data'], $order_id, $reference_id, $token, $hmac_secret, $transport);

if ($lookup['outcome'] === 'no_session') {
    echo "NOT EXERCISED: the sandbox Charge returned no session ID, so the session lookup was not sent.\n";
    echo "CERT: UPayments public-sandbox signed Charge initialization verified; no payment completion attempted.\n";
    exit(0);
}
supcheckout_provider_assert($lookup['requests'] === 1, 'exactly one session lookup is sent');
supcheckout_provider_assert(
    $lookup['outcome'] === 'awaiting:no_track_yet',
    'the production lookup finds no track for the unpaid session (' . $lookup['outcome'] . ', HTTP ' . $lookup['http_status'] . ')'
);
supcheckout_provider_assert(
    $lookup['http_status'] === 201 && $lookup['track_is_null'],
    'the unpaid session has the documented shape: HTTP 201 and track_id null'
);

echo "CERT: UPayments public-sandbox signed Charge initialization and one unpaid session lookup verified; no payment completion attempted.\n";
