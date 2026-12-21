<?php
/**
 * Real-runtime characterization of the Store API checkout classifier after S5 (WordPress.org
 * readiness, review F6): CheckoutPayload::is_store_api_checkout_request() reads REQUEST_URI
 * through core's real esc_url_raw(). The unit suite stubs esc_url_raw() as a pass-through, so
 * this proves on real WordPress that the sanitization keeps every Store API checkout route
 * shape classified as before, and still refuses the others.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Payment\CheckoutPayload;

if (!defined('REST_REQUEST')) {
    define('REST_REQUEST', true);
}
supcheckout_cert_assert(REST_REQUEST === true, 'fixture: REST_REQUEST is on for this process');

$supcheckout_route_cases = array(
    // Route shapes that must stay a Store API checkout request.
    array('/wp-json/wc/store/v1/checkout', 'POST', true),
    array('/wp-json/wc/store/v1/checkout?_locale=user', 'POST', true),
    array('/shop/wp-json/wc/store/v1/checkout?_locale=user', 'POST', true),
    array('/?rest_route=%2Fwc%2Fstore%2Fv1%2Fcheckout', 'POST', true),
    array('/?rest_route=/wc/store/v1/checkout&_locale=user', 'POST', true),
    array('/index.php?rest_route=%2Fwc%2Fstore%2Fv1%2Fcheckout&_locale=user', 'POST', true),
    array('/index.php/wc/store/v1/checkout', 'POST', true),
    // Shapes that must stay refused.
    array('/wp-json/wc/store/v1/cart', 'POST', false),
    array('/wp-json/wc/store/v1/checkout', 'GET', false),
    array('/wp-json/wc/store/v1/checkout/123', 'POST', false),
    array('/wp-json/wp/v2/posts', 'POST', false),
    array('', 'POST', false),
);

foreach ($supcheckout_route_cases as $supcheckout_case) {
    list($uri, $method, $expected) = $supcheckout_case;
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['REQUEST_METHOD'] = $method;
    $label = $method . ' ' . ($uri === '' ? '(empty)' : $uri);
    if ($uri !== '') {
        // The sanitization itself is a no-op on every route shape used here.
        supcheckout_cert_assert($uri === esc_url_raw(wp_unslash($uri)), 'real esc_url_raw keeps the route bytes: ' . $label);
    }
    supcheckout_cert_assert(
        $expected === CheckoutPayload::is_store_api_checkout_request(),
        ($expected ? 'is' : 'is not') . ' a Store API checkout request on real WordPress: ' . $label
    );
}

// A REQUEST_URI that real esc_url_raw does rewrite (a space, a CR/LF octet) is classified on the
// sanitized value, which still names the checkout route only when the route survives intact.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout?_locale=user%0d%0a';
supcheckout_cert_assert(CheckoutPayload::is_store_api_checkout_request(), 'a stripped CR/LF octet in the query keeps the checkout route');
$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/check out';
supcheckout_cert_assert(!CheckoutPayload::is_store_api_checkout_request(), 'a space inside the route never becomes the checkout route');

unset($_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
supcheckout_cert_note('Store API checkout route classification under real esc_url_raw certified');
