<?php
/**
 * Production WordPress HTTP transport contract for the gateway helper.
 */

$transport_calls = array();
$transport_response = array('response' => array('code' => 201), 'body' => '{"ok":true}');

final class SUPCheckout_Transport_Error {}

function wp_remote_request($url, $args = array()) {
    global $transport_calls, $transport_response;
    $transport_calls[] = array('url' => $url, 'args' => $args);
    return $transport_response;
}
function is_wp_error($value) {
    return $value instanceof SUPCheckout_Transport_Error;
}
function wp_remote_retrieve_response_code($response) {
    return is_array($response) && isset($response['response']['code'])
        ? (int) $response['response']['code']
        : 0;
}
function wp_remote_retrieve_body($response) {
    return is_array($response) && isset($response['body']) ? (string) $response['body'] : '';
}

require __DIR__ . '/_bootstrap.php';

class SUPCheckout_Production_Transport_Testable extends \Simplixi\SUPCheckout\Gateway\Gateway {
    public function __construct() {}
    public function call_transport($route, $method, $body = null) {
        return parent::execute_upayments_request($route, $method, $body);
    }
    public function getAPIUrl($route = '') {
        return 'https://sandboxapi.upayments.com/api/v1/' . ltrim((string) $route, '/');
    }
    public function getUserAgent() {
        return 'SUPCheckoutTransportTest/1';
    }
}

$pass = 0;
$fail = 0;
function sut_assert($condition, $message) {
    global $pass, $fail;
    if ($condition) {
        ++$pass;
        echo "PASS: {$message}\n";
        return;
    }
    ++$fail;
    echo "FAIL: {$message}\n";
}

// The gateway source is the main file plus the gateway class it registers
// (src/Gateway/Gateway.php since Sub-project 0a Task 3).
$gateway_main = file_get_contents(dirname(__DIR__, 2) . '/supcheckout.php');
$gateway_class = file_get_contents(dirname(__DIR__, 2) . '/src/Gateway/Gateway.php');
$gateway_source = is_string($gateway_main) && is_string($gateway_class) ? $gateway_main . "\n" . $gateway_class : false;
sut_assert(
    is_string($gateway_source)
        && strpos($gateway_source, 'wp_remote_request(') !== false
        && !preg_match('/\\bcurl_(?:init|setopt|exec|errno|error|getinfo|close)\\s*\\(/', $gateway_source),
    'production gateway transport is WordPress HTTP API before behavioral dispatch'
);
if ($fail !== 0) {
    echo "\nSUPCheckout Production HTTP Transport: {$pass} PASS / {$fail} FAIL\n";
    exit(1);
}

$gateway = new SUPCheckout_Production_Transport_Testable();
$gateway->apiKey = 'test-secret';
$gateway->hmacSecret = 'harness-hmac-secret';

$transport_calls = array();
$transport_response = array('response' => array('code' => 201), 'body' => '{"status":true}');
$result = $gateway->call_transport('charge', 'POST', '{"amount":1}');
sut_assert(count($transport_calls) === 1, 'POST dispatches exactly one WordPress HTTP request');
if (isset($transport_calls[0])) {
    $call = $transport_calls[0];
    $args = isset($call['args']) && is_array($call['args']) ? $call['args'] : array();
    sut_assert($call['url'] === 'https://sandboxapi.upayments.com/api/v1/charge', 'POST targets exact provider route');
    sut_assert(isset($args['method']) && $args['method'] === 'POST', 'POST method is explicit');
    sut_assert(isset($args['timeout']) && (int) $args['timeout'] === 15, 'transport timeout remains bounded at 15 seconds');
    sut_assert(isset($args['limit_response_size']) && (int) $args['limit_response_size'] === 1048576, 'provider response body remains bounded to 1 MiB');
    sut_assert(isset($args['redirection']) && (int) $args['redirection'] === 0, 'redirect following remains disabled');
    sut_assert(isset($args['sslverify']) && $args['sslverify'] === true, 'TLS certificate verification remains enabled');
    sut_assert(isset($args['user-agent']) && $args['user-agent'] === 'SUPCheckoutTransportTest/1', 'user agent is preserved');
    sut_assert(isset($args['headers']['Accept']) && $args['headers']['Accept'] === 'application/json', 'Accept header is preserved');
    sut_assert(isset($args['headers']['Content-Type']) && $args['headers']['Content-Type'] === 'application/json', 'Content-Type header is preserved');
    sut_assert(isset($args['headers']['Authorization']) && $args['headers']['Authorization'] === 'Bearer test-secret', 'Bearer authorization is preserved');
    sut_assert(isset($args['body']) && $args['body'] === '{"amount":1}', 'POST body bytes are preserved');
    // UPayments request signing (HMAC): X-Timestamp plus X-Signature over
    // timestamp . METHOD . path-after-/api/v1/ . the exact body bytes sent.
    $timestamp = isset($args['headers']['X-Timestamp']) ? $args['headers']['X-Timestamp'] : '';
    sut_assert(is_string($timestamp) && preg_match('/^[0-9]+$/', $timestamp) === 1 && abs((int) $timestamp - time()) <= 5, 'POST carries a fresh Unix-seconds X-Timestamp');
    sut_assert(
        isset($args['headers']['X-Signature'], $args['body'])
            && $args['headers']['X-Signature'] === base64_encode(hash_hmac('sha256', $timestamp . 'POST' . 'charge' . $args['body'], 'harness-hmac-secret', true)),
        'POST X-Signature signs exactly the body bytes that are sent'
    );
}
sut_assert(is_array($result) && $result['transport_ok'] === true, '201 response is transport-ok');
sut_assert(isset($result['http_status']) && $result['http_status'] === 201, 'HTTP status is preserved');
sut_assert(isset($result['body']) && $result['body'] === '{"status":true}', 'response body is preserved');
sut_assert(isset($result['curl_errno']) && $result['curl_errno'] === 0, 'legacy transport error field remains zero on success');

$transport_calls = array();
$transport_response = array('response' => array('code' => 200), 'body' => '{}');
$result = $gateway->call_transport('check-payment-button-status', 'GET');
sut_assert(count($transport_calls) === 1, 'GET dispatches exactly one WordPress HTTP request');
sut_assert(isset($transport_calls[0]['args']['method']) && $transport_calls[0]['args']['method'] === 'GET', 'GET method is explicit');
sut_assert(!isset($transport_calls[0]['args']['body']), 'GET request sends no body');
$get_timestamp = isset($transport_calls[0]['args']['headers']['X-Timestamp']) ? (string) $transport_calls[0]['args']['headers']['X-Timestamp'] : '';
sut_assert(
    $get_timestamp !== ''
        && isset($transport_calls[0]['args']['headers']['X-Signature'])
        && $transport_calls[0]['args']['headers']['X-Signature'] === base64_encode(hash_hmac('sha256', $get_timestamp . 'GET' . 'check-payment-button-status', 'harness-hmac-secret', true)),
    'GET X-Signature signs an empty body'
);
sut_assert($result['transport_ok'] === true && $result['http_status'] === 200, 'GET 200 succeeds');

$transport_calls = array();
$transport_response = new SUPCheckout_Transport_Error();
$result = $gateway->call_transport('charge', 'POST', '{}');
sut_assert(count($transport_calls) === 1, 'WP_Error still represents one attempted request');
sut_assert($result['transport_ok'] === false && $result['http_status'] === 0, 'WP_Error fails closed with zero HTTP status');
sut_assert($result['body'] === null && $result['curl_errno'] !== 0, 'WP_Error exposes no body and nonzero compatibility transport code');

$transport_calls = array();
$transport_response = array('response' => array('code' => 500), 'body' => '{"error":true}');
$result = $gateway->call_transport('charge', 'POST', '{}');
sut_assert($result['transport_ok'] === false && $result['http_status'] === 500, 'non-2xx HTTP response is not transport-ok');
sut_assert($result['body'] === '{"error":true}', 'non-2xx response body remains available for bounded caller classification');

$transport_calls = array();
$transport_response = array('response' => array('code' => 201), 'body' => str_repeat('x', 1048576));
$result = $gateway->call_transport('charge', 'POST', '{}');
sut_assert(count($transport_calls) === 1, 'response-cap case dispatches exactly one request');
sut_assert($result['transport_ok'] === false, 'response body at the 1 MiB cap fails closed');
sut_assert($result['http_status'] === 201, 'response-cap failure preserves HTTP status for diagnostics');
sut_assert($result['body'] === null, 'response-cap failure does not expose a potentially truncated body');
sut_assert($result['curl_errno'] === 0, 'response-cap failure is not misclassified as a raw transport error');

$transport_calls = array();
$result = $gateway->call_transport('charge', 'DELETE', null);
sut_assert(count($transport_calls) === 0, 'unsupported HTTP method performs no request');
sut_assert($result['transport_ok'] === false && $result['http_status'] === 0, 'unsupported HTTP method fails closed');

// U5 (A3-01): a shopper render may wait at most 5 seconds for the saved-card listing.
// The 15-second default above is unchanged. Availability keeps 15 seconds even on a
// render (review round 1, I-1): a render that timed out early would write the shared
// failure sentinel that place-order and Charge read. Charge, token and status calls
// never get the shorter budget, even when they run inside a display read.
$display_routes = array(
    array('check-payment-button-status', 'GET', null),
    array('retrieve-customer-cards', 'POST', '{}'),
    array('charge', 'POST', '{}'),
    array('create-customer-unique-token', 'POST', '{}'),
    array('get-payment-status/abc', 'GET', null),
);
$transport_calls = array();
$transport_response = array('response' => array('code' => 201), 'body' => '{}');
$display_return = $gateway->read_for_display(function () use ($gateway, $display_routes) {
    foreach ($display_routes as $route) {
        $gateway->call_transport($route[0], $route[1], $route[2]);
    }
    return 'display-result';
});
$display_timeouts = array_map(static function ($call) {
    return isset($call['args']['timeout']) ? (int) $call['args']['timeout'] : null;
}, $transport_calls);
sut_assert($display_return === 'display-result', 'a display read returns what its callback returns');
sut_assert($display_timeouts === array(15, 5, 15, 15, 15), 'only the saved-card listing gets the 5-second display budget; availability, Charge, token and status calls keep 15 seconds');

$transport_calls = array();
$gateway->call_transport('check-payment-button-status', 'GET');
$gateway->call_transport('retrieve-customer-cards', 'POST', '{}');
sut_assert(
    count($transport_calls) === 2
        && (int) $transport_calls[0]['args']['timeout'] === 15
        && (int) $transport_calls[1]['args']['timeout'] === 15,
    'outside a display read, availability and card listing keep the 15-second budget'
);

$transport_calls = array();
try {
    $gateway->read_for_display(function () {
        throw new RuntimeException('render failed');
    });
} catch (RuntimeException $e) {
    // Expected: the display read rethrows.
}
$gateway->call_transport('check-payment-button-status', 'GET');
sut_assert(isset($transport_calls[0]) && (int) $transport_calls[0]['args']['timeout'] === 15, 'a display read that throws still ends its shorter budget');

// The gateway's own availability read uses the display copy and the shorter budget
// only inside a display read. The place-order and Charge paths call it outside one.
$availability_gateway = new SUPCheckout_Production_Transport_Testable();
$availability_gateway->apiKey = 'availability-secret';
$availability_gateway->hmacSecret = 'harness-hmac-secret';
$availability_service = new \Simplixi\SUPCheckout\Provider\PaymentMethodAvailability(false, 'availability-secret', static function () {
    return null;
});
$lkg_reader = new ReflectionMethod($availability_service, 'last_known_good_name');
if (\PHP_VERSION_ID < 80100) {
    $lkg_reader->setAccessible(true);
}
$lkg_name = $lkg_reader->invoke($availability_service);
$state =& upay_test_state();
$state['transients'] = array();
$state['options']['upayments_payment_methods_rate_gate_live'] = time() - 1;
$state['options'][$lkg_name] = array(
    'saved_at' => time() - 120,
    'value'    => array(
        'schema'       => 3,
        'result'       => 'success',
        'isWhiteLabel' => false,
        'payButtons'   => array('knet' => 1, 'credit_card' => 0, 'apple_pay_knet' => 0, 'apple_pay' => 0, 'samsung_pay' => 0, 'google_pay' => 0),
    ),
);
$transport_calls = array();
$display_availability = $availability_gateway->read_for_display(function () use ($availability_gateway) {
    return $availability_gateway->getUpayPaymentMethods();
});
sut_assert(count($transport_calls) === 0, 'a render inside the display window makes no availability call');
sut_assert(is_array($display_availability) && ($display_availability['result'] ?? null) === 'success', 'the render is served the recent display copy');

$transport_response = array('response' => array('code' => 201), 'body' => '{"status":true,"data":{"isWhiteLabel":false,"payButtons":{"knet":1}}}');
$authoritative = $availability_gateway->getUpayPaymentMethods();
sut_assert(count($transport_calls) === 1 && $transport_calls[0]['url'] === 'https://sandboxapi.upayments.com/api/v1/check-payment-button-status', 'the authoritative read ignores the display copy and asks UPayments');
sut_assert(isset($transport_calls[0]['args']['timeout']) && (int) $transport_calls[0]['args']['timeout'] === 15, 'the authoritative availability read keeps the 15-second budget');
sut_assert(is_array($authoritative) && ($authoritative['result'] ?? null) === 'success', 'the authoritative read succeeds');

$state['transients'] = array();
$state['options']['upayments_payment_methods_rate_gate_live'] = time() - 1;
$state['options'][$lkg_name]['saved_at'] = time() - 601;
$transport_calls = array();
$availability_gateway->read_for_display(function () use ($availability_gateway) {
    return $availability_gateway->getUpayPaymentMethods();
});
sut_assert(count($transport_calls) === 1, 'a render past the display window refreshes availability once');
sut_assert(isset($transport_calls[0]['args']['timeout']) && (int) $transport_calls[0]['args']['timeout'] === 15, 'a render-triggered availability refresh uses the default 15-second timeout, never 5');

// Hardening T5 (A6-01): the availability getter runs on render paths (the payment box, every
// order-review refresh, the Blocks payment data), so a failure must not queue a storefront
// notice there. It keeps the legacy failure shape; the place-order path reports the error
// once (CheckoutOrchestrator).
$state['transients'] = array();
$state['notices'] = array();
$state['options']['upayments_payment_methods_rate_gate_live'] = time() + 65;
unset($state['options'][$lkg_name]);
$transport_calls = array();
$failed_display = $availability_gateway->read_for_display(function () use ($availability_gateway) {
    return $availability_gateway->getUpayPaymentMethods();
});
$failed_authoritative = $availability_gateway->getUpayPaymentMethods();
sut_assert(count($transport_calls) === 0, 'a closed rate gate with no last-known-good copy makes no availability call');
sut_assert(
    $failed_display === array('result' => 'failure', 'redirect' => 'https://example.test/checkout/')
        && $failed_authoritative === array('result' => 'failure', 'redirect' => 'https://example.test/checkout/'),
    'an availability failure keeps the legacy failure shape on render and authoritative reads'
);
sut_assert($state['notices'] === array(), 'an availability failure queues no WooCommerce notice from the getter');

// ---- UPayments request signing: fail closed, public sandbox default, signature refusal ----
class SUPCheckout_Production_Transport_Live_Testable extends SUPCheckout_Production_Transport_Testable {
    public function getAPIUrl($route = '') {
        return \Simplixi\SUPCheckout\Provider\EndpointResolver::LIVE_BASE . ltrim((string) $route, '/');
    }
}
$live = new SUPCheckout_Production_Transport_Live_Testable();
$live->apiKey = 'live-merchant-key';
$live->hmacSecret = '';
$transport_calls = array();
$transport_response = array('response' => array('code' => 201), 'body' => '{"status":true}');
$result = $live->call_transport('charge', 'POST', '{"amount":1}');
sut_assert(count($transport_calls) === 0, 'live mode with no Secret Key (HMAC) sends no request');
sut_assert(
    $result['transport_ok'] === false && $result['http_status'] === 0 && $result['body'] === null,
    'an unsignable request fails closed without a provider answer'
);
sut_assert(isset($result['signing_error']) && $result['signing_error'] === 'secret_missing', 'an unsignable request names its cause for the caller');

$live->apiKey = \Simplixi\SUPCheckout\Provider\SigningSecret::PUBLIC_SANDBOX_API_KEYS[0];
$transport_calls = array();
$live->call_transport('check-payment-button-status', 'GET');
sut_assert(count($transport_calls) === 0, 'the public sandbox secret is never used toward production');

$sandbox = new SUPCheckout_Production_Transport_Testable();
$sandbox->apiKey = \Simplixi\SUPCheckout\Provider\SigningSecret::PUBLIC_SANDBOX_API_KEYS[0];
$sandbox->hmacSecret = '';
$transport_calls = array();
$sandbox->call_transport('check-payment-button-status', 'GET');
$sandbox_ts = isset($transport_calls[0]['args']['headers']['X-Timestamp']) ? (string) $transport_calls[0]['args']['headers']['X-Timestamp'] : '';
sut_assert(
    count($transport_calls) === 1
        && $transport_calls[0]['args']['headers']['X-Signature'] === base64_encode(hash_hmac('sha256', $sandbox_ts . 'GET' . 'check-payment-button-status', \Simplixi\SUPCheckout\Provider\SigningSecret::PUBLIC_SANDBOX_SECRET, true)),
    'sandbox with the public sandbox key and no secret signs with the public sandbox secret'
);

$sandbox->apiKey = 'merchant-sandbox-key';
$transport_calls = array();
$sandbox->call_transport('check-payment-button-status', 'GET');
sut_assert(count($transport_calls) === 0, 'sandbox with any other key and no secret sends no request');

$state =& upay_test_state();
unset($state['options'][\Simplixi\SUPCheckout\Provider\SigningDiagnostics::REJECTED_OPTION]);
$transport_calls = array();
$transport_response = array('response' => array('code' => 401), 'body' => '{"status":false,"message":"INVALID_SIGNATURE"}');
$result = $gateway->call_transport('charge', 'POST', '{"amount":1}');
sut_assert(count($transport_calls) === 1, '401 INVALID_SIGNATURE is never retried by the transport');
sut_assert($result['transport_ok'] === false && $result['http_status'] === 401, '401 INVALID_SIGNATURE is a failed request');
sut_assert(isset($result['signature_rejected']) && $result['signature_rejected'] === true, '401 INVALID_SIGNATURE is classified explicitly');
sut_assert(
    isset($state['options'][\Simplixi\SUPCheckout\Provider\SigningDiagnostics::REJECTED_OPTION]['at']),
    '401 INVALID_SIGNATURE records the admin diagnosis'
);
// Round 4: the exact body the sandbox returned for an invalid signature on 2026-12-21.
unset($state['options'][\Simplixi\SUPCheckout\Provider\SigningDiagnostics::REJECTED_OPTION]);
$transport_calls = array();
$transport_response = array('response' => array('code' => 401), 'body' => '{"error":"Invalid signature"}');
$result = $gateway->call_transport('charge', 'POST', '{"amount":1}');
sut_assert(count($transport_calls) === 1, 'the observed sandbox 401 "Invalid signature" is never retried');
sut_assert(isset($result['signature_rejected']) && $result['signature_rejected'] === true, 'the observed sandbox 401 "Invalid signature" is classified explicitly');
sut_assert(
    isset($state['options'][\Simplixi\SUPCheckout\Provider\SigningDiagnostics::REJECTED_OPTION]['at']),
    'the observed sandbox 401 "Invalid signature" records the admin diagnosis'
);
$transport_response = array('response' => array('code' => 201), 'body' => '{"status":true}');

echo "\nSUPCheckout Production HTTP Transport: {$pass} PASS / {$fail} FAIL\n";
echo 'HARNESS-COMPLETE: ' . basename(__FILE__) . "\n";
exit($fail === 0 ? 0 : 1);
