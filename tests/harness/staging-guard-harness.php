<?php
/**
 * Staging guard + sanitizer preflight harness.
 *
 * The guard is a must-use plugin installed on a staging copy of a production store. It
 * must do nothing outside an opted-in staging environment, and inside one it must block
 * mail, non-allowlisted HTTP (live UPayments unless explicitly allowed), webhooks,
 * indexing and side-effect plugins. Run without arguments; it re-invokes itself in an
 * "active" child process because the guard registers its hooks at include time.
 */

define('ABSPATH', __DIR__ . '/');

$GLOBALS['sg_env'] = 'production';
$GLOBALS['sg_filters'] = array();
$GLOBALS['sg_home'] = 'https://staging.example.test';

function wp_get_environment_type() { return $GLOBALS['sg_env']; }
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['sg_filters'][$hook] = $callback; return true; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['sg_filters'][$hook] = $callback; return true; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function home_url() { return $GLOBALS['sg_home']; }
function __return_false() { return false; }
class WP_Error {
    public $code;
    public function __construct($code = '', $message = '') { $this->code = $code; }
}

$pass = 0;
$fail = 0;
function sg_ok($condition, $label) {
    global $pass, $fail;
    if ($condition) { $pass++; echo "PASS: $label\n"; } else { $fail++; echo "FAIL: $label\n"; }
}

$mode = isset($argv[1]) ? $argv[1] : 'inactive';

if ('active' === $mode) {
    $GLOBALS['sg_env'] = 'staging';
    define('SUPCHECKOUT_STAGING_GUARD', true);
    require __DIR__ . '/../staging/supcheckout-staging-guard.php';

    foreach (array('option_active_plugins', 'pre_wp_mail', 'pre_http_request', 'woocommerce_webhook_should_deliver', 'pre_option_blog_public', 'admin_notices') as $hook) {
        sg_ok(isset($GLOBALS['sg_filters'][$hook]), "active guard hooks $hook");
    }
    sg_ok(false === call_user_func($GLOBALS['sg_filters']['pre_wp_mail']), 'active guard blocks every email');
    sg_ok('0' === call_user_func($GLOBALS['sg_filters']['pre_option_blog_public']), 'active guard asks search engines not to index');

    $http = $GLOBALS['sg_filters']['pre_http_request'];
    sg_ok(false === $http(false, array(), 'https://sandboxapi.upayments.com/api/v1/charge'), 'UPayments sandbox is allowed');
    sg_ok(false === $http(false, array(), 'https://staging.example.test/wp-cron.php'), 'own site is allowed');
    sg_ok($http(false, array(), 'https://apiv2api.upayments.com/api/v1/charge') instanceof WP_Error, 'live UPayments is blocked by default');
    sg_ok($http(false, array(), 'https://api.zeptomail.com/v1.1/email') instanceof WP_Error, 'mail API is blocked');
    sg_ok($http(false, array(), 'https://merchants.google.com/x') instanceof WP_Error, 'Google Merchant sync is blocked');
    sg_ok($http(false, array(), 'https://myorganicworld.net/') instanceof WP_Error, 'production site is blocked');

    $plugins = supcheckout_staging_guard_filter_plugins(array(
        'woocommerce/woocommerce.php',
        'zoho-zeptomail/zeptomail.php',
        'transmail/transmail.php',
        'wp-marketing-automations/wp-marketing-automations.php',
        'wp-marketing-automations-pro/wp-marketing-automations-pro.php',
        'google-listings-and-ads/google-listings-and-ads.php',
        'modular-connector/init.php',
        'litespeed-cache/litespeed-cache.php',
        'upayments/UPayments.php',
        'supcheckout/supcheckout.php',
        'funnel-builder-pro/funnel-builder-pro.php',
    ));
    sg_ok($plugins === array('woocommerce/woocommerce.php', 'upayments/UPayments.php', 'supcheckout/supcheckout.php', 'funnel-builder-pro/funnel-builder-pro.php'),
        'side-effect plugins stop; WooCommerce, both UPayments plugins and the FunnelKit checkout keep running');
    // A guard file and constant copied to production by mistake must stay inert.
    $GLOBALS['sg_env'] = 'production';
    sg_ok(!supcheckout_staging_guard_is_active(), 'constant present on a production environment is not active');
    echo "ACTIVE: $pass PASS / $fail FAIL\n";
    exit($fail === 0 ? 0 : 1);
}

// Inactive: production environment, constant undefined.
require __DIR__ . '/../staging/supcheckout-staging-guard.php';
sg_ok(array() === $GLOBALS['sg_filters'], 'on production the guard registers nothing');
sg_ok(!supcheckout_staging_guard_is_active(), 'production environment is never active');
$GLOBALS['sg_env'] = 'staging';
sg_ok(!supcheckout_staging_guard_is_active(), 'staging without SUPCHECKOUT_STAGING_GUARD is not active');

sg_ok(supcheckout_staging_guard_host_allowed('sandboxapi.upayments.com', 'stg.test', false), 'host allowlist: sandbox');
sg_ok(!supcheckout_staging_guard_host_allowed('apiv2api.upayments.com', 'stg.test', false), 'host allowlist: live provider blocked by default');
sg_ok(supcheckout_staging_guard_host_allowed('apiv2api.upayments.com', 'stg.test', true), 'host allowlist: live provider only when explicitly allowed');
sg_ok(!supcheckout_staging_guard_host_allowed('evil-apiv2api.upayments.com.attacker.test', 'stg.test', true), 'host allowlist: exact host match only');
sg_ok(!supcheckout_staging_guard_host_allowed('', 'stg.test', true), 'host allowlist: empty host blocked');
sg_ok(supcheckout_staging_guard_host_allowed('STG.TEST.', 'stg.test', false), 'host allowlist: case and trailing dot normalized');

// Sanitizer preflight refusals.
require __DIR__ . '/../staging/lib/staging-sanitizer.php';
$ok = supcheckout_sanitizer_preflight('staging', true, 'staging.myorganicworld.net', 'myorganicworld.net');
sg_ok($ok['ok'], 'sanitizer allows an opted-in staging copy on another host');
sg_ok(!supcheckout_sanitizer_preflight('production', true, 'staging.example', 'myorganicworld.net')['ok'], 'sanitizer refuses production environment');
sg_ok(!supcheckout_sanitizer_preflight('staging', null, 'staging.example', 'myorganicworld.net')['ok'], 'sanitizer refuses without the guard constant');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'myorganicworld.net', 'myorganicworld.net')['ok'], 'sanitizer refuses the production host');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'MyOrganicWorld.net', 'myorganicworld.net')['ok'], 'sanitizer production-host check ignores case');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'myorganicworld.net', 'www.myorganicworld.net')['ok'], 'sanitizer refuses the apex of a www production host');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'staging.example', '')['ok'], 'sanitizer refuses when the production host is not given');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'www.myorganicworld.net', 'myorganicworld.net')['ok'], 'sanitizer refuses a www production site given its apex');
sg_ok(!supcheckout_sanitizer_preflight('staging', true, 'myorganicworld.net.', 'MYORGANICWORLD.NET')['ok'], 'sanitizer production-host check ignores trailing dot and case');
sg_ok(supcheckout_sanitizer_preflight('staging', true, 'staging.myorganicworld.net', 'www.myorganicworld.net')['ok'], 'a staging subdomain is not the production host');

// Gateway secrets on a production copy: the Secret Key (HMAC) is a live signing
// credential and is cleared exactly like the API key (dry run reports, apply blanks).
$GLOBALS['sg_options'] = array();
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['sg_options']) ? $GLOBALS['sg_options'][$name] : $default; }
function update_option($name, $value) { $GLOBALS['sg_options'][$name] = $value; return true; }
$sg_copied_settings = array(
    'enabled' => 'yes',
    'api_key' => 'live-merchant-key',
    'hmac_signature_key' => 'live-merchant-hmac-secret',
    'test_mode' => 'yes',
    'enable_multimerchant' => 'no',
    'title' => 'UPayments',
);
sg_ok(in_array('hmac_signature_key', SUPCHECKOUT_SANITIZER_SECRET_SETTINGS, true) && in_array('api_key', SUPCHECKOUT_SANITIZER_SECRET_SETTINGS, true), 'sanitizer secret settings list the API key and the Secret Key (HMAC)');
$GLOBALS['sg_options']['woocommerce_upayments_settings'] = $sg_copied_settings;
sg_ok(2 === supcheckout_sanitizer_gateway_settings(false), 'sanitizer dry run reports the API key and the Secret Key (HMAC)');
sg_ok($sg_copied_settings === $GLOBALS['sg_options']['woocommerce_upayments_settings'], 'sanitizer dry run keeps the copied gateway settings');
sg_ok(2 === supcheckout_sanitizer_gateway_settings(true), 'sanitizer apply clears the API key and the Secret Key (HMAC)');
$sg_after = $GLOBALS['sg_options']['woocommerce_upayments_settings'];
sg_ok('' === $sg_after['api_key'] && '' === $sg_after['hmac_signature_key'], 'sanitizer apply blanks the API key and the Secret Key (HMAC)');
sg_ok('UPayments' === $sg_after['title'] && 'yes' === $sg_after['test_mode'], 'sanitizer apply keeps the non-secret settings');
sg_ok(0 === supcheckout_sanitizer_gateway_settings(false), 'a sanitized copy reports no remaining gateway secrets');

// Every gateway settings option the takeover can produce (HMAC Round 3): a copy of a
// switched store keeps its live settings in woocommerce_supcheckout_settings, beside the
// legacy option (copying, cut over, rolled back) or alone (finalized). Each is cleared
// like the legacy option, with per-option counts in the report.
require_once __DIR__ . '/../../src/Takeover/Keys.php';
$sg_keys_names = \Simplixi\SUPCheckout\Takeover\Keys::all_settings_option_names();
sg_ok(array('woocommerce_supcheckout_settings', 'woocommerce_upayments_settings', 'woocommerce_your_gateway_id_settings') === $sg_keys_names, 'Keys names every gateway settings option the takeover can produce');
sg_ok(SUPCHECKOUT_SANITIZER_SETTINGS_OPTIONS === $sg_keys_names, 'the sanitizer fallback option list equals Keys::all_settings_option_names()');
sg_ok($sg_keys_names === supcheckout_sanitizer_settings_option_names(), 'the sanitizer reads the option list from Keys when SUPCheckout is loaded');
$sg_live_settings = array(
    'enabled' => 'yes',
    'api_key' => 'live-merchant-key',
    'hmac_signature_key' => 'live-merchant-hmac-secret',
    'test_mode' => 'no',
    'enable_multimerchant' => 'no',
    'title' => 'UPayments',
);
// Cut over: the legacy option and the SUPCheckout option both hold live settings.
$GLOBALS['sg_options'] = array(
    'woocommerce_upayments_settings' => $sg_live_settings,
    'woocommerce_supcheckout_settings' => $sg_live_settings,
);
$sg_dry = supcheckout_sanitizer_gateway_settings_by_option(false);
sg_ok(array('woocommerce_supcheckout_settings' => 3, 'woocommerce_upayments_settings' => 3) === $sg_dry, 'cut-over copy: dry run reports API key, Secret Key (HMAC) and live mode per existing option');
sg_ok($sg_live_settings === $GLOBALS['sg_options']['woocommerce_supcheckout_settings'] && $sg_live_settings === $GLOBALS['sg_options']['woocommerce_upayments_settings'], 'cut-over copy: dry run changes nothing');
sg_ok(!array_key_exists('woocommerce_your_gateway_id_settings', $GLOBALS['sg_options']), 'cut-over copy: an absent option is not created');
$sg_report = supcheckout_sanitizer_gateway_settings_report(false);
sg_ok(6 === $sg_report['gateway_secret_settings'] && 3 === $sg_report['gateway_secret_settings:woocommerce_supcheckout_settings'] && 3 === $sg_report['gateway_secret_settings:woocommerce_upayments_settings'], 'cut-over copy: the report carries the total and per-option counts');
supcheckout_sanitizer_gateway_settings_by_option(true);
foreach (array('woocommerce_supcheckout_settings', 'woocommerce_upayments_settings') as $sg_option) {
    $sg_clean = $GLOBALS['sg_options'][$sg_option];
    sg_ok('' === $sg_clean['api_key'] && '' === $sg_clean['hmac_signature_key'] && 'yes' === $sg_clean['test_mode'] && 'UPayments' === $sg_clean['title'], "cut-over copy: apply clears the secrets and forces test mode in $sg_option");
}
sg_ok(array('woocommerce_supcheckout_settings' => 0, 'woocommerce_upayments_settings' => 0) === supcheckout_sanitizer_gateway_settings_by_option(false), 'cut-over copy: a second dry run reports 0 per option');
// Finalized: only the SUPCheckout option remains.
$GLOBALS['sg_options'] = array('woocommerce_supcheckout_settings' => $sg_live_settings);
sg_ok(array('woocommerce_supcheckout_settings' => 3) === supcheckout_sanitizer_gateway_settings_by_option(false), 'finalized copy: dry run reports the SUPCheckout option');
sg_ok(3 === supcheckout_sanitizer_gateway_settings(true), 'finalized copy: apply clears the SUPCheckout option');
$sg_clean = $GLOBALS['sg_options']['woocommerce_supcheckout_settings'];
sg_ok('' === $sg_clean['api_key'] && '' === $sg_clean['hmac_signature_key'] && 'yes' === $sg_clean['test_mode'], 'finalized copy: no live secret or live mode remains');
sg_ok(array('woocommerce_supcheckout_settings') === array_keys($GLOBALS['sg_options']), 'finalized copy: no legacy option is created');

// Privacy (WordPress.org readiness): the official plugin's customer_unique_token user meta
// (it holds a billing phone) is removed from a staging copy, behind the same evidence gate as
// Preflight: the key is not namespaced, so without an installed official plugin or an
// official-only name it may belong to another plugin and is left alone.
sg_ok(defined('SUPCHECKOUT_SANITIZER_OFFICIAL_USER_META') && array('customer_unique_token') === SUPCHECKOUT_SANITIZER_OFFICIAL_USER_META, 'sanitizer fallback lists the official customer_unique_token user meta');
sg_ok(function_exists('supcheckout_sanitizer_official_user_meta_keys'), 'sanitizer has an evidence-gated official user meta list');
if (function_exists('supcheckout_sanitizer_official_user_meta_keys')) {
    sg_ok(array() === supcheckout_sanitizer_official_user_meta_keys(false), 'no official-plugin evidence: customer_unique_token is not touched');
    sg_ok(array('customer_unique_token') === supcheckout_sanitizer_official_user_meta_keys(true), 'official-plugin evidence: customer_unique_token is removed');
    sg_ok(\Simplixi\SUPCheckout\Takeover\Keys::official_only()['user_meta'] === SUPCHECKOUT_SANITIZER_OFFICIAL_USER_META, 'the fallback list equals Keys::official_only() user meta');
}
sg_ok(function_exists('supcheckout_sanitizer_official_evidence'), 'sanitizer evaluates the Preflight evidence gate');
$sg_sanitizer_source = (string) file_get_contents(__DIR__ . '/../staging/lib/staging-sanitizer.php');
sg_ok(strpos($sg_sanitizer_source, 'Preflight::official_evidence(') !== false, 'the gate is Preflight::official_evidence() when SUPCheckout is loaded');
// SUPCheckout's own copies of the provider tokens (after a switch) are removed like the legacy ones.
foreach (array('_upay_customer_unique_token', '_upay_credit_card_token', '_supcheckout_customer_token', '_supcheckout_card_token') as $sg_token_key) {
    sg_ok(in_array($sg_token_key, SUPCHECKOUT_SANITIZER_TOKEN_META, true), "sanitizer removes token meta $sg_token_key");
}
$sg_keys_order = \Simplixi\SUPCheckout\Takeover\Keys::order_meta();
sg_ok(
    isset($sg_keys_order['_upay_credit_card_token'], $sg_keys_order['_upay_customer_unique_token'])
        && '_supcheckout_card_token' === $sg_keys_order['_upay_credit_card_token']
        && '_supcheckout_customer_token' === $sg_keys_order['_upay_customer_unique_token'],
    'the SUPCheckout token names match Keys::order_meta()'
);
// Fix round 1 (F2): SUPCheckout's own H12 customer-token records (raw provider customer tokens,
// possibly phone-derived) under the legacy and the supcheckout prefix, and both names of the
// token identity secret, are removed. They are SUPCheckout's identities, so no official-plugin
// evidence gate applies.
sg_ok(function_exists('supcheckout_sanitizer_token_record_prefixes'), 'sanitizer lists the H12 customer-token record prefixes');
sg_ok(function_exists('supcheckout_sanitizer_token_identity_secret_names'), 'sanitizer lists both token identity secret names');
sg_ok(function_exists('supcheckout_sanitizer_token_records'), 'sanitizer removes the H12 customer-token records');
if (function_exists('supcheckout_sanitizer_token_record_prefixes') && function_exists('supcheckout_sanitizer_token_identity_secret_names')) {
    $sg_prefixes = \Simplixi\SUPCheckout\Takeover\Keys::user_meta_prefixes();
    sg_ok(array('_upay_customer_token_v2_b', '_supcheckout_customer_token_v2_b') === supcheckout_sanitizer_token_record_prefixes(), 'both H12 record prefixes are removed');
    sg_ok(array_merge(array_keys($sg_prefixes), array_values($sg_prefixes)) === SUPCHECKOUT_SANITIZER_TOKEN_RECORD_PREFIXES, 'the fallback prefix list equals Keys::user_meta_prefixes()');
    sg_ok(array('upayments_token_identity_secret_v2', 'supcheckout_token_identity_secret_v2') === supcheckout_sanitizer_token_identity_secret_names(), 'both token identity secret names are removed');
    sg_ok(\Simplixi\SUPCheckout\Takeover\Keys::options()['upayments_token_identity_secret_v2'] === SUPCHECKOUT_SANITIZER_TOKEN_IDENTITY_SECRETS[1], 'the fallback secret names equal Keys::options()');
}
$sg_sanitizer_source = (string) file_get_contents(__DIR__ . '/../staging/lib/staging-sanitizer.php');
sg_ok(strpos($sg_sanitizer_source, "esc_like(\$prefix) . '%'") !== false, 'the H12 prefixes are matched with an escaped LIKE');
sg_ok(strpos($sg_sanitizer_source, "\$report['token_record_meta_rows'] = supcheckout_sanitizer_token_records(\$apply);") !== false, 'the run reports the H12 record rows');

$child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' active';
exec($child, $child_output, $child_rc);
echo implode("\n", $child_output) . "\n";
sg_ok(0 === $child_rc, 'active-guard child process passes');

echo "Staging guard harness: $pass PASS / $fail FAIL\n";
echo 'HARNESS-COMPLETE: ' . basename(__FILE__) . "\n";
exit($fail === 0 ? 0 : 1);
