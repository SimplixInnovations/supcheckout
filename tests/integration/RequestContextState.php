<?php
/**
 * Seed persisted gateway state for the real HTTP request-context certification.
 *
 * The compatibility sequence intentionally leaves malformed gateway settings
 * behind to prove activation/read safety. Request-context certification must
 * replace that fixture without firing WooCommerce's settings-change observer,
 * because the observer itself assumes its previous option value is an array.
 */

require_once __DIR__ . '/bootstrap.php';

$currency = getenv('SUPCHECKOUT_CERT_CURRENCY');
$enabled = getenv('SUPCHECKOUT_CERT_ENABLED');
$api_key = getenv('SUPCHECKOUT_CERT_API_KEY');
// Optional: unset means a synthetic certification Secret Key (HMAC); an explicit empty
// string stores none, so live mode must not offer the gateway (UPayments request signing).
$hmac_secret = getenv('SUPCHECKOUT_CERT_HMAC_SECRET');
if (!is_string($hmac_secret)) {
    $hmac_secret = 'certification-hmac-secret';
}

if (!is_string($currency) || $currency === '') {
    throw new RuntimeException('SUPCHECKOUT_CERT_CURRENCY is required.');
}
if (!is_string($enabled) || ($enabled !== 'yes' && $enabled !== 'no')) {
    throw new RuntimeException('SUPCHECKOUT_CERT_ENABLED must be yes or no.');
}
if (!is_string($api_key)) {
    throw new RuntimeException('SUPCHECKOUT_CERT_API_KEY must be present, including an explicit empty string.');
}

// WordPress.org readiness B3: the settings this store reads first (a clean activation is a
// fresh install, so woocommerce_supcheckout_settings), never a legacy fallback.
$identity = supcheckout_cert_identity();

supcheckout_cert_store_option_raw(
    $identity['settings'],
    array(
        'enabled' => $enabled,
        'api_key' => $api_key,
        // Live mode also needs a Secret Key (HMAC) to be offered (UPayments request
        // signing); a synthetic certification value, never sent anywhere.
        'hmac_signature_key' => $hmac_secret,
    )
);

update_option('woocommerce_currency', $currency);
wp_cache_flush();

supcheckout_cert_note(
    sprintf(
        'HTTP context state seeded: currency=%s enabled=%s api_key=%s hmac_secret=%s',
        $currency,
        $enabled,
        $api_key === '' ? 'empty' : 'present',
        $hmac_secret === '' ? 'empty' : 'present'
    )
);
