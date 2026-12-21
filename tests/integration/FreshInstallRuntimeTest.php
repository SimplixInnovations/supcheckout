<?php
/**
 * Real WordPress/WooCommerce certification of the first-boot classification
 * (WordPress.org readiness B3).
 *
 * SUPCHECKOUT_CERT_STORE names the store the CI cell set up:
 * - fresh: SUPCheckout was activated on a clean store. It must have recorded a finalized
 *   `fresh_install` state with no cutover, run the gateway, Blocks method, settings,
 *   callback route and subscription product type under SUPCheckout's own names, and
 *   still serve the permanent `wc_upayments` route;
 * - legacy: the cell seeded legacy gateway settings before activation. The store must
 *   have recorded the idle state it always read as and keep every legacy name.
 */

require_once __DIR__ . '/bootstrap.php';

use Simplixi\SUPCheckout\Takeover\FreshInstall;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

$supcheckout_store = (string) getenv('SUPCHECKOUT_CERT_STORE');
supcheckout_cert_assert(in_array($supcheckout_store, array('fresh', 'legacy'), true), 'SUPCHECKOUT_CERT_STORE names the fresh or legacy store under test');
$supcheckout_fresh = 'fresh' === $supcheckout_store;

// supcheckout_cert_identity() asserts the pinned store type, every Keys name and both
// WC-API listeners.
$identity = supcheckout_cert_identity();

// The classification record, as stored.
TakeoverState::flush_cache();
$supcheckout_raw = get_option(TakeoverState::OPTION, null);
supcheckout_cert_assert(is_string($supcheckout_raw), 'the first boot recorded the takeover state');
$supcheckout_record = json_decode((string) $supcheckout_raw, true);
supcheckout_cert_assert(is_array($supcheckout_record), 'the takeover state record is valid JSON');
if ($supcheckout_fresh) {
    supcheckout_cert_assert('finalized' === $supcheckout_record['status'], 'a fresh store is recorded finalized');
    supcheckout_cert_assert(isset($supcheckout_record['fresh_install']) && true === $supcheckout_record['fresh_install'], 'a fresh store is marked fresh_install');
    supcheckout_cert_assert(0 === (int) $supcheckout_record['cut_over_at'], 'a fresh store never cut over');
    supcheckout_cert_assert(TakeoverState::is_fresh_install() && TakeoverState::is_cut_over(), 'a fresh store reads as fresh and past cutover');
} else {
    supcheckout_cert_assert('idle' === $supcheckout_record['status'], 'a legacy store is recorded idle');
    supcheckout_cert_assert(!array_key_exists('fresh_install', $supcheckout_record), 'a legacy store carries no fresh_install mark');
    supcheckout_cert_assert(!TakeoverState::is_fresh_install() && !TakeoverState::is_cut_over(), 'a legacy store reads as legacy and before cutover');
}
supcheckout_cert_assert(false === get_option(FreshInstall::RETRY_OPTION, false), 'a decided classification leaves no retry marker');
supcheckout_cert_assert(FreshInstall::RECORDED === FreshInstall::boot(), 'a recorded store is never classified again');

// The WooCommerce gateway registry.
$supcheckout_gateways = WC()->payment_gateways()->payment_gateways();
supcheckout_cert_assert(isset($supcheckout_gateways[$identity['gateway']]), 'WooCommerce registers the gateway as ' . $identity['gateway']);
supcheckout_cert_assert(
    $supcheckout_gateways[$identity['gateway']] instanceof \Simplixi\SUPCheckout\Gateway\Gateway,
    'the registered ' . $identity['gateway'] . ' gateway is SUPCheckout'
);
$supcheckout_other_id = $supcheckout_fresh ? 'upayments' : 'supcheckout';
supcheckout_cert_assert(!isset($supcheckout_gateways[$supcheckout_other_id]), 'WooCommerce registers no ' . $supcheckout_other_id . ' gateway');
supcheckout_cert_assert(
    $supcheckout_gateways[$identity['gateway']]->get_option_key() === $identity['settings'],
    'the gateway keeps its settings in ' . $identity['settings']
);
// The gateway's priority-10 listener is on both routes once the gateway exists.
foreach (array('woocommerce_api_wc_upayments', 'woocommerce_api_supcheckout') as $supcheckout_hook) {
    supcheckout_cert_assert(
        10 === has_action($supcheckout_hook, array($supcheckout_gateways[$identity['gateway']], 'check_ipn_response')),
        'the gateway listens on ' . $supcheckout_hook
    );
}

// The Blocks / Store API payment method.
$supcheckout_registry = new Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry();
$supcheckout_registry->initialize();
supcheckout_cert_assert($supcheckout_registry->is_registered($identity['gateway']), 'Blocks registers the payment method as ' . $identity['gateway']);
supcheckout_cert_assert(!$supcheckout_registry->is_registered($supcheckout_other_id), 'Blocks registers no ' . $supcheckout_other_id . ' payment method');

// A fresh merchant's settings save writes woocommerce_supcheckout_settings only; the legacy
// name is never created. (The legacy cell's seeded settings are deliberately malformed, so
// a save there would exercise WooCommerce's observer instead; its legacy option key is
// asserted above.)
if ($supcheckout_fresh) {
    supcheckout_cert_assert(null === get_option('woocommerce_upayments_settings', null), 'a fresh store holds no legacy gateway settings');
    $supcheckout_settings_before = get_option($identity['settings'], null);
    $supcheckout_gateway = $supcheckout_gateways[$identity['gateway']];
    $supcheckout_gateway->update_option('title', 'Fresh install certification title');
    $supcheckout_saved = get_option($identity['settings']);
    supcheckout_cert_assert(
        is_array($supcheckout_saved) && isset($supcheckout_saved['title']) && 'Fresh install certification title' === $supcheckout_saved['title'],
        'a settings save lands in ' . $identity['settings']
    );
    supcheckout_cert_assert(null === get_option('woocommerce_upayments_settings', null), 'a settings save never creates woocommerce_upayments_settings');
    if (null === $supcheckout_settings_before) {
        delete_option($identity['settings']);
    } else {
        supcheckout_cert_store_option_raw($identity['settings'], $supcheckout_settings_before);
    }
}

// The subscription product type, created and read back through WooCommerce.
\Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
$supcheckout_product = supcheckout_cert_new_subscription_product();
$supcheckout_product->set_name('Fresh install certification subscription');
$supcheckout_product->set_regular_price('10.00');
$supcheckout_product->set_price('10.00');
$supcheckout_product_id = (int) $supcheckout_product->save();
supcheckout_cert_assert($supcheckout_product_id > 0, 'the subscription product persists');
$supcheckout_read = wc_get_product($supcheckout_product_id);
supcheckout_cert_assert($supcheckout_read instanceof WC_Product, 'WooCommerce reads the subscription product back');
supcheckout_cert_assert($supcheckout_read->get_type() === $identity['product_type'], 'the subscription product reads back as ' . $identity['product_type']);
supcheckout_cert_assert(
    get_class($supcheckout_read) === ($supcheckout_fresh ? \Simplixi\SUPCheckout\Subscription\ProductType::class : \Simplixi\SUPCheckout\Subscription\LegacyProductType::class),
    'WooCommerce maps ' . $identity['product_type'] . ' to its SUPCheckout product class'
);
supcheckout_cert_assert(Keys::is_subscription_product_type($supcheckout_read->get_type()), 'SUPCheckout treats the product as a subscription');
supcheckout_cert_assert(
    has_term($identity['product_type'], 'product_type', $supcheckout_product_id),
    'the product carries the ' . $identity['product_type'] . ' product_type term'
);
if ($supcheckout_fresh) {
    supcheckout_cert_assert(!has_term('custom_type', 'product_type', $supcheckout_product_id), 'a fresh product carries no legacy custom_type term');
    // Final review F9: a fresh store never claims another plugin's generic custom_type.
    supcheckout_cert_assert(!Keys::is_subscription_product_type('custom_type'), 'a fresh store does not treat custom_type as a SUPCheckout subscription');
    supcheckout_cert_assert(false === has_action('woocommerce_custom_type_add_to_cart', 'woocommerce_simple_add_to_cart'), 'a fresh store adds no custom_type add-to-cart template');
    supcheckout_cert_assert('WC_Product_Simple' === apply_filters('woocommerce_product_class', 'WC_Product_Simple', 'custom_type', 'product', 0), 'a fresh store leaves the custom_type product class alone');
} else {
    supcheckout_cert_assert(Keys::is_subscription_product_type('supcheckout_subscription') && Keys::is_subscription_product_type('custom_type'), 'a legacy store recognises both subscription product types');
}
$supcheckout_read->delete(true);

supcheckout_cert_note('first-boot classification certified on the ' . $supcheckout_store . ' store');
