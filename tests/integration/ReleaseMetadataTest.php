<?php
/**
 * Real-runtime release support metadata certification.
 */

require_once __DIR__ . '/bootstrap.php';

$plugin_file = SUPCHECKOUT_PLUGIN_FILE;
$headers = get_file_data(
    $plugin_file,
    array(
        'requires_wp'    => 'Requires at least',
        'tested_wp'      => 'Tested up to',
        'requires_php'   => 'Requires PHP',
        'requires_wc'    => 'WC requires at least',
        'tested_wc'      => 'WC tested up to',
    )
);

supcheckout_cert_assert('6.9' === $headers['requires_wp'], 'WordPress minimum support series is matrix-proven 6.9');
// WordPress.org Plugin Check (plugin_header_tested_up_to_not_allowed) allows `Tested up to`
// only in readme.txt, so the main file header must leave it empty and the readme carries it.
$readme = get_file_data(dirname($plugin_file) . '/readme.txt', array('tested_wp' => 'Tested up to'));
supcheckout_cert_assert('' === $headers['tested_wp'], 'the main plugin header does not declare Tested up to');
supcheckout_cert_assert('7.2' === $readme['tested_wp'], 'WordPress tested series in readme.txt is matrix-proven 7.2');
supcheckout_cert_assert('7.4' === $headers['requires_php'], 'PHP runtime floor is matrix-proven 7.4');
supcheckout_cert_assert('10.8' === $headers['requires_wc'], 'WooCommerce minimum support series is matrix-proven 10.8');
supcheckout_cert_assert('11.4' === $headers['tested_wc'], 'WooCommerce tested series is matrix-proven 11.4');

supcheckout_cert_assert(did_action('woocommerce_init') > 0, 'WooCommerce initialized before feature compatibility inspection');

$plugin_name = plugin_basename($plugin_file);
$feature_compatibility = Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_features_for_plugin($plugin_name);

supcheckout_cert_assert(
    isset($feature_compatibility['compatible']) && is_array($feature_compatibility['compatible']),
    'WooCommerce returns the compatible-feature registry for SUPCheckout'
);
supcheckout_cert_assert(
    isset($feature_compatibility['incompatible']) && is_array($feature_compatibility['incompatible']),
    'WooCommerce returns the incompatible-feature registry for SUPCheckout'
);
supcheckout_cert_assert(
    in_array('cart_checkout_blocks', $feature_compatibility['compatible'], true),
    'Cart and Checkout Blocks compatibility remains declared in the real WooCommerce registry'
);
supcheckout_cert_assert(
    !in_array('cart_checkout_blocks', $feature_compatibility['incompatible'], true),
    'Cart and Checkout Blocks are not simultaneously declared incompatible'
);
supcheckout_cert_assert(
    in_array('custom_order_tables', $feature_compatibility['compatible'], true),
    'HPOS custom_order_tables compatibility is declared in the real WooCommerce registry'
);
supcheckout_cert_assert(
    !in_array('custom_order_tables', $feature_compatibility['incompatible'], true),
    'HPOS custom_order_tables is not simultaneously declared incompatible'
);

// A4-01 (U7): with no `ar` language pack in WP_LANG_DIR, WordPress's own just-in-time loader
// and load_script_textdomain() find the bundled Arabic files through `lang_dir_for_domain`.
$domain_path = get_file_data($plugin_file, array('domain_path' => 'Domain Path'));
supcheckout_cert_assert('/languages' === $domain_path['domain_path'], 'plugin header names the bundled languages directory');
supcheckout_cert_assert(!is_readable(WP_LANG_DIR . '/plugins/supcheckout-ar.mo'), 'fixture: no Arabic language pack is installed, so only the bundled file exists');
$supcheckout_ar_locale = static function () {
    return 'ar';
};
unload_textdomain('supcheckout', true);
add_filter('pre_determine_locale', $supcheckout_ar_locale);
$arabic = __('Pay securely with', 'supcheckout');
// WordPress.org readiness S6: the release package leaves out the unwired admin bundle and its
// script translations, so only a repository install (the Compatibility cells) has them. A
// packaged install (Release Artifact) must ship no admin script JSON at all.
$admin_build_dir = dirname($plugin_file) . '/assets/admin/build';
$admin_json = null;
if (is_dir($admin_build_dir)) {
    wp_register_script('supcheckout-admin-i18n-cert', plugins_url('assets/admin/build/app.js', $plugin_file), array(), null, array('in_footer' => true));
    $admin_json = load_script_textdomain('supcheckout-admin-i18n-cert', 'supcheckout');
    wp_deregister_script('supcheckout-admin-i18n-cert');
}
remove_filter('pre_determine_locale', $supcheckout_ar_locale);
unload_textdomain('supcheckout', true);
supcheckout_cert_assert('ادفع بأمان عبر' === $arabic, 'with the ar locale active, "Pay securely with" resolves to the bundled Arabic translation: ' . $arabic);
if (is_dir($admin_build_dir)) {
    $admin_translations = is_string($admin_json) ? json_decode($admin_json, true) : null;
    supcheckout_cert_assert(
        is_array($admin_translations) && 'ar' === ($admin_translations['locale_data']['messages']['']['lang'] ?? null),
        'repository install: the admin app script translations resolve to the bundled Arabic JSON'
    );
} else {
    $shipped_script_json = glob(dirname($plugin_file) . '/languages/supcheckout-*.json');
    supcheckout_cert_assert(
        is_array($shipped_script_json) && array() === $shipped_script_json,
        'packaged install: no admin bundle, so no admin script translation JSON is shipped'
    );
    supcheckout_cert_assert(!is_dir(dirname($plugin_file) . '/assets/admin'), 'packaged install: assets/admin is not shipped');
}
supcheckout_cert_assert('Pay securely with' === __('Pay securely with', 'supcheckout'), 'the site locale is English again after the Arabic check');

supcheckout_cert_note('release support metadata and feature compatibility certification complete');
