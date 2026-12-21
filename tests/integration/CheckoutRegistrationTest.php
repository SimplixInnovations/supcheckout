<?php
/**
 * Real WooCommerce Classic + Blocks payment-method registration/availability certification.
 */

require_once __DIR__ . '/bootstrap.php';

supcheckout_cert_assert(
    class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\PaymentMethodRegistry'),
    'WooCommerce Blocks PaymentMethodRegistry is available'
);
supcheckout_cert_assert(
    did_action('woocommerce_blocks_loaded') > 0,
    'WooCommerce Blocks loaded hook fired in the real runtime'
);
supcheckout_cert_assert(
    false !== has_action('woocommerce_blocks_payment_method_type_registration'),
    'SUPCheckout registered a server-side Blocks payment-method callback'
);

// WordPress.org readiness B3: every name below is the one this store runs under (a clean
// activation is a fresh install: gateway, Blocks and settings are `supcheckout`).
$identity = supcheckout_cert_identity();
$gateway_id = $identity['gateway'];
$settings_option = $identity['settings'];

$original_settings = get_option($settings_option);
$original_currency = get_option('woocommerce_currency');

$cases = array(
    'configured-enabled' => array(
        'settings' => array('enabled' => 'yes', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'active'   => true,
    ),
    'configured-default-enabled' => array(
        'settings' => array('api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'active'   => true,
    ),
    'disabled' => array(
        'settings' => array('enabled' => 'no', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'active'   => false,
    ),
    'fresh-unconfigured' => array(
        'settings' => array(),
        'active'   => false,
    ),
    'missing-api-key' => array(
        'settings' => array('enabled' => 'yes'),
        'active'   => false,
    ),
    'blank-api-key' => array(
        'settings' => array('enabled' => 'yes', 'api_key' => '   '),
        'active'   => false,
    ),
    'malformed-object' => array(
        'settings' => (object) array('enabled' => 'yes', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'active'   => false,
    ),
    // UPayments request signing (HMAC Round 1, L-8): live mode without a resolvable
    // Secret Key (HMAC) is never offered; test mode with a published sandbox key is.
    'live-missing-secret' => array(
        'settings' => array('enabled' => 'yes', 'api_key' => 'certification-key'),
        'active'   => false,
    ),
    'live-blank-secret' => array(
        'settings' => array('enabled' => 'yes', 'api_key' => 'certification-key', 'test_mode' => 'no', 'hmac_signature_key' => '   '),
        'active'   => false,
    ),
    'test-public-sandbox-key' => array(
        'settings' => array('enabled' => 'yes', 'api_key' => 'NWty8gdjt79cf756hdtyu6u8jht5ns6gfhgy8hdjL', 'test_mode' => 'yes'),
        'active'   => true,
    ),
);

foreach ($cases as $label => $case) {
    supcheckout_cert_store_option_raw($settings_option, $case['settings']);

    $registry = new Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry();
    $registry->initialize();

    supcheckout_cert_assert($registry->is_registered($gateway_id), 'Blocks registry contains ' . $gateway_id . ' for case ' . $label);
    if ($identity['fresh']) {
        supcheckout_cert_assert(!$registry->is_registered('upayments'), 'a fresh store registers no legacy upayments Blocks method for case ' . $label);
    }

    $integration = $registry->get_registered($gateway_id);
    supcheckout_cert_assert($integration->get_name() === $gateway_id, 'Blocks integration name is ' . $gateway_id . ' for case ' . $label);
    supcheckout_cert_assert($integration instanceof \Simplixi\SUPCheckout\Blocks\PaymentMethodType, 'Blocks registry returns SUPCheckout integration for case ' . $label);
    supcheckout_cert_assert($integration->is_active() === $case['active'], 'Blocks availability is exact for case ' . $label);
    supcheckout_cert_assert(
        array('products') === $integration->get_supported_features(),
        'Blocks supported-feature contract remains products-only for case ' . $label
    );
}

// E1: Classic availability must own the same deterministic local configuration
// boundary as Blocks. This assertion calls Simplixi\SUPCheckout\Gateway\Gateway::is_available() directly
// so admin-ajax/custom checkout code cannot depend on the outer
// woocommerce_available_payment_gateways filter having executed first.
$classic_cases = array(
    'configured-supported-currency' => array(
        'settings'  => array('enabled' => 'yes', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'currency'  => 'KWD',
        'available' => true,
    ),
    'disabled' => array(
        'settings'  => array('enabled' => 'no', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'currency'  => 'KWD',
        'available' => false,
    ),
    'missing-api-key' => array(
        'settings'  => array('enabled' => 'yes'),
        'currency'  => 'KWD',
        'available' => false,
    ),
    'blank-api-key' => array(
        'settings'  => array('enabled' => 'yes', 'api_key' => '   '),
        'currency'  => 'KWD',
        'available' => false,
    ),
    'unsupported-currency' => array(
        'settings'  => array('enabled' => 'yes', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret'),
        'currency'  => 'JPY',
        'available' => false,
    ),
    'live-missing-secret' => array(
        'settings'  => array('enabled' => 'yes', 'api_key' => 'certification-key', 'test_mode' => 'no'),
        'currency'  => 'KWD',
        'available' => false,
    ),
    'test-public-sandbox-key' => array(
        'settings'  => array('enabled' => 'yes', 'api_key' => 'NWty8gdjt79cf756hdtyu6u8jht5ns6gfhgy8hdjL', 'test_mode' => 'yes'),
        'currency'  => 'KWD',
        'available' => true,
    ),
);

foreach ($classic_cases as $label => $case) {
    supcheckout_cert_store_option_raw($settings_option, $case['settings']);
    update_option('woocommerce_currency', $case['currency'], false);
    wp_cache_delete('woocommerce_currency', 'options');

    $gateway = new \Simplixi\SUPCheckout\Gateway\Gateway();
    supcheckout_cert_assert(
        $gateway->is_available() === $case['available'],
        'Classic gateway availability is exact for case ' . $label
    );
}

// WooCommerce gateway presentation must honor the merchant's configured title.
// This is an observable storefront contract and is intentionally characterized
// independently from provider mode or payment-state behavior.
supcheckout_cert_store_option_raw(
    $settings_option,
    array(
        'enabled'   => 'yes',
        'api_key'   => 'certification-key',
        'hmac_signature_key' => 'certification-hmac-secret',
        'title'     => 'Configured SUPCheckout title',
        'test_mode' => 'no',
    )
);
$title_gateway = new \Simplixi\SUPCheckout\Gateway\Gateway();
supcheckout_cert_assert(
    $title_gateway->get_title() === 'Configured SUPCheckout title',
    'Classic gateway exposes the merchant-configured checkout title'
);

// Preserve the inherited WooCommerce availability contract as SUPCheckout adds
// local API-key/currency eligibility. In particular, a gateway-level maximum
// transaction amount must still suppress availability when a cart exists.
if (!class_exists('SUPCheckoutAvailabilityLimitProbeGateway', false)) {
    class SUPCheckoutAvailabilityLimitProbeGateway extends \Simplixi\SUPCheckout\Gateway\Gateway {
        protected function get_order_total() {
            return 200.0;
        }
    }
}

supcheckout_cert_store_option_raw(
    $settings_option,
    array('enabled' => 'yes', 'api_key' => 'certification-key', 'hmac_signature_key' => 'certification-hmac-secret')
);
update_option('woocommerce_currency', 'KWD', false);
wp_cache_delete('woocommerce_currency', 'options');

$original_cart = WC()->cart;
if (!$original_cart) {
    WC()->cart = new WC_Cart();
}
$limit_gateway = new SUPCheckoutAvailabilityLimitProbeGateway();
$limit_gateway->max_amount = 100;
supcheckout_cert_assert(
    $limit_gateway->is_available() === false,
    'Classic gateway preserves WooCommerce inherited max-amount availability'
);
WC()->cart = $original_cart;

// The public available-gateways filter is also called by custom integrations
// outside the normal checkout rendering path. A valid gateway must remain
// filterable when WooCommerce has not initialized a customer session; policy
// that requires session state must simply be skipped rather than fataling.
$original_session = WC()->session;
WC()->session = null;
$sessionless_gateways = array(
    $gateway_id => (object) array('id' => $gateway_id),
    'cod'       => (object) array('id' => 'cod'),
);
$sessionless_result = \Simplixi\SUPCheckout\Gateway\GatewayRegistration::filter_available($sessionless_gateways);
supcheckout_cert_assert(
    isset($sessionless_result[$gateway_id]),
    'Classic available-gateways filter preserves eligible UPayments without a WooCommerce session'
);
supcheckout_cert_assert(
    isset($sessionless_result['cod']),
    'Classic available-gateways filter does not mutate unrelated gateways without a WooCommerce session'
);
WC()->session = $original_session;

// Registry inspection outside checkout must be observational. A session-backed
// account/custom integration that checks available gateways must not erase the
// customer's already chosen checkout payment method as a side effect.
supcheckout_cert_store_option_raw(
    $settings_option,
    array(
        'enabled'              => 'yes',
        'api_key'              => 'certification-key',
        'hmac_signature_key'   => 'certification-hmac-secret',
        'make_default_gateway' => 'no',
    )
);
supcheckout_cert_assert(!is_checkout(), 'Session-isolation fixture executes outside checkout context');
if (!WC()->session) {
    WC()->session = new WC_Session_Handler();
    WC()->session->init();
}
WC()->session->set('chosen_payment_method', $gateway_id);
$non_checkout_gateways = array(
    $gateway_id => (object) array('id' => $gateway_id),
    'cod'       => (object) array('id' => 'cod'),
);
$non_checkout_result = \Simplixi\SUPCheckout\Gateway\GatewayRegistration::filter_available($non_checkout_gateways);
supcheckout_cert_assert(
    isset($non_checkout_result[$gateway_id]),
    'Non-checkout availability inspection preserves eligible UPayments'
);
supcheckout_cert_assert(
    WC()->session->get('chosen_payment_method') === $gateway_id,
    'Non-checkout availability inspection does not mutate chosen payment method'
);
WC()->session = $original_session;

// Provider availability is one participant in WooCommerce checkout validation,
// not the owner of the shared notice queue. A deterministic live-mode cooldown
// produces the same gateway failure result without provider I/O; pre-existing
// notices from shipping/tax/address/fraud/funnel integrations must survive it.
$rate_gate_missing = '__supcheckout_rate_gate_missing__';
// The live rate gate under every name this store reads (supcheckout_pmgate_v1_live when fresh).
$rate_gate_names = \Simplixi\SUPCheckout\Takeover\Keys::ephemeral_names('upayments_payment_methods_rate_gate_live');
if ($identity['fresh']) {
    supcheckout_cert_assert($rate_gate_names === array('supcheckout_pmgate_v1_live'), 'a fresh store keeps its live rate gate under supcheckout_pmgate_v1_live');
}
$original_rate_gates = array();
foreach ($rate_gate_names as $rate_gate_name) {
    $original_rate_gates[$rate_gate_name] = get_option($rate_gate_name, $rate_gate_missing);
}
$notice_original_session = WC()->session;
if (!WC()->session) {
    WC()->session = new WC_Session_Handler();
    WC()->session->init();
}
supcheckout_cert_store_option_raw(
    $settings_option,
    array(
        'enabled'   => 'yes',
        'api_key'   => 'notice-isolation-certification-key',
        'test_mode' => 'no',
    )
);
$notice_gateway = new \Simplixi\SUPCheckout\Gateway\Gateway();
supcheckout_cert_assert($notice_gateway->getMode() === false, 'Notice-isolation fixture uses live availability scope');
foreach ($rate_gate_names as $rate_gate_name) {
    update_option($rate_gate_name, time() + 65, false);
}
wc_clear_notices();
$foreign_notice = 'Third-party checkout validation sentinel.';
wc_add_notice($foreign_notice, 'error');
$notice_result = $notice_gateway->getUpayPaymentMethods();
$notice_errors = wc_get_notices('error');
$notice_messages = array();
foreach ($notice_errors as $notice_error) {
    if (is_array($notice_error) && isset($notice_error['notice']) && is_string($notice_error['notice'])) {
        $notice_messages[] = $notice_error['notice'];
    }
}
wc_clear_notices();
foreach ($original_rate_gates as $rate_gate_name => $original_rate_gate) {
    if ($original_rate_gate === $rate_gate_missing) {
        delete_option($rate_gate_name);
    } else {
        update_option($rate_gate_name, $original_rate_gate, false);
    }
}
WC()->session = $notice_original_session;

supcheckout_cert_assert(
    is_array($notice_result)
        && isset($notice_result['result'])
        && $notice_result['result'] === 'failure',
    'Provider-method cooldown yields deterministic gateway availability failure'
);
// Hardening T5 (A6-01), retargeted on purpose: the getter runs on render paths (payment box,
// order-review refresh, Blocks payment data), so it queues no notice of its own. Place
// order reports the failure exactly once (CheckoutOrchestrator, unit-tested).
supcheckout_cert_assert(
    $notice_messages === array($foreign_notice),
    'Provider availability failure queues no SUPCheckout notice from the getter: only the third-party notice remains'
);
supcheckout_cert_assert(
    in_array($foreign_notice, $notice_messages, true),
    'Provider availability failure preserves pre-existing third-party WooCommerce notices'
);

supcheckout_cert_store_option_raw($settings_option, $original_settings);
update_option('woocommerce_currency', $original_currency, false);
wp_cache_delete('woocommerce_currency', 'options');
supcheckout_cert_note('Classic and Blocks registration/availability certification complete');
