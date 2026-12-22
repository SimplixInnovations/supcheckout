<?php
/**
 * SUPCheckout real WordPress/WooCommerce certification assertions.
 */

if (!defined('ABSPATH')) {
    throw new RuntimeException('Integration assertions must run inside WordPress.');
}

/**
 * @param bool   $condition Assertion condition.
 * @param string $message   Failure message.
 * @return void
 */
function supcheckout_cert_assert($condition, $message) {
    if ($condition) {
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::log('PASS: ' . $message);
        }
        return;
    }

    throw new RuntimeException('FAIL: ' . $message);
}

/**
 * @param string $message Evidence note.
 * @return void
 */
function supcheckout_cert_note($message) {
    if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::log('CERT: ' . $message);
    }
}

/**
 * Persist an option without firing update_option hooks.
 *
 * This is used only to characterize malformed storage that may already exist
 * before WooCommerce/SUPCheckout boots. It intentionally bypasses observers so
 * the certification target is the plugin's read boundary, not Woo's settings
 * change hook.
 *
 * @param string $name  Option name.
 * @param mixed  $value Raw option value.
 * @return void
 */
function supcheckout_cert_store_option_raw($name, $value) {
    global $wpdb;

    $exists = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s",
            $name
        )
    );

    $serialized = maybe_serialize($value);

    if (null === $exists) {
        $result = $wpdb->insert(
            $wpdb->options,
            array(
                'option_name'  => $name,
                'option_value' => $serialized,
                'autoload'     => 'no',
            ),
            array('%s', '%s', '%s')
        );
    } else {
        $result = $wpdb->update(
            $wpdb->options,
            array('option_value' => $serialized),
            array('option_name' => $name),
            array('%s'),
            array('%s')
        );
    }

    supcheckout_cert_assert(false !== $result, 'raw certification option persistence succeeds: ' . $name);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');

    // Direct SQL intentionally bypasses update_option(), so WordPress does not
    // remove a previously cached "option does not exist" entry for us. This
    // matters when a real plugin has already read a missing option earlier in
    // the request (for example an active gateway reading fresh-install
    // settings). Clear that negative-cache entry explicitly so the raw fixture
    // becomes observable immediately without relying on another request.
    $notoptions = wp_cache_get('notoptions', 'options');
    if (is_array($notoptions) && isset($notoptions[$name])) {
        unset($notoptions[$name]);
        wp_cache_set('notoptions', $notoptions, 'options');
    }
}

/**
 * The identity contract of the store under test (WordPress.org readiness B3), read from
 * its live takeover record and spelled out here as literals so Keys is checked, not
 * trusted:
 * - a store SUPCheckout was activated on clean is a fresh install: gateway, settings,
 *   Blocks, callback route, table, cron hook, options and subscription product type are
 *   SUPCheckout's own;
 * - a store that had a legacy footprint keeps the legacy names until it runs the
 *   takeover, whose cutover moves every name but the product type.
 * Either way the permanent `wc_upayments` listener stays hooked beside `supcheckout`.
 *
 * SUPCHECKOUT_CERT_STORE=fresh|legacy pins which one the CI cell set up, so a clean store
 * that classified as legacy (or the reverse) fails instead of silently testing the
 * other path.
 *
 * @return array{fresh:bool, switched:bool, gateway:string, route:string, settings:string, table:string, cron:string, schema_option:string, product_type:string}
 */
function supcheckout_cert_identity() {
    $state = '\\Simplixi\\SUPCheckout\\Takeover\\TakeoverState';
    $keys = '\\Simplixi\\SUPCheckout\\Takeover\\Keys';
    supcheckout_cert_assert(class_exists($state) && class_exists($keys), 'SUPCheckout takeover state and Keys are loaded');
    global $wpdb;

    $fresh = $state::is_fresh_install();
    $switched = $state::is_cut_over();
    $pinned = getenv('SUPCHECKOUT_CERT_STORE');
    if ($pinned === 'fresh' || $pinned === 'legacy') {
        supcheckout_cert_assert($fresh === ($pinned === 'fresh'), 'the store under test is the ' . $pinned . ' store the CI cell set up');
    }
    if ($fresh) {
        $record = $state::get();
        supcheckout_cert_assert($record['status'] === 'finalized' && (int) $record['cut_over_at'] === 0, 'a fresh install records finalized with no cutover');
    }

    $identity = $switched
        ? array(
            'gateway' => 'supcheckout',
            'route' => 'supcheckout',
            'settings' => 'woocommerce_supcheckout_settings',
            'table' => $wpdb->prefix . 'supcheckout_billing_attempts',
            'cron' => 'supcheckout_process_subscriptions',
            'schema_option' => 'supcheckout_billing_cycle_schema_version',
            'product_type' => $fresh ? 'supcheckout_subscription' : 'custom_type',
        )
        : array(
            'gateway' => 'upayments',
            'route' => 'wc_upayments',
            'settings' => 'woocommerce_upayments_settings',
            'table' => $wpdb->prefix . 'upayments_billing_attempts',
            'cron' => 'upay_process_subscriptions',
            'schema_option' => 'upay_billing_cycle_schema_version',
            'product_type' => 'custom_type',
        );
    $identity = array('fresh' => $fresh, 'switched' => $switched) + $identity;

    supcheckout_cert_assert($keys::gateway_id() === $identity['gateway'], 'Keys gateway id is ' . $identity['gateway']);
    supcheckout_cert_assert($keys::callback_route() === $identity['route'], 'Keys callback route is ' . $identity['route']);
    supcheckout_cert_assert($keys::settings_option_names()[0] === $identity['settings'], 'Keys reads settings first from ' . $identity['settings']);
    supcheckout_cert_assert($keys::table('upayments_billing_attempts') === $identity['table'], 'Keys billing table is ' . $identity['table']);
    supcheckout_cert_assert($keys::cron_hook('upay_process_subscriptions') === $identity['cron'], 'Keys renewal cron hook is ' . $identity['cron']);
    supcheckout_cert_assert($keys::write_keys('upay_billing_cycle_schema_version') === array($identity['schema_option']), 'Keys writes the schema option as ' . $identity['schema_option']);
    supcheckout_cert_assert($keys::subscription_product_type() === $identity['product_type'], 'Keys subscription product type is ' . $identity['product_type']);

    // Both WC-API routes are served in every state; wc_upayments is permanent.
    // has_action() keys a static method by its class name without a leading backslash.
    $listeners = array(
        'woocommerce_api_wc_upayments' => 'Simplixi\\SUPCheckout\\Payment\\PaymentLifecycle',
        'woocommerce_api_supcheckout' => 'Simplixi\\SUPCheckout\\Takeover\\LegacyCallbackListener',
    );
    foreach ($listeners as $hook => $class) {
        supcheckout_cert_assert(
            has_action($hook, array($class, 'handle_callback')) === 5,
            $hook . ' reaches the verified callback lifecycle at priority 5'
        );
    }

    supcheckout_cert_note('store identity: ' . ($fresh ? 'fresh install' : ($switched ? 'switched legacy store' : 'legacy store')) . ', gateway=' . $identity['gateway'] . ', route=' . $identity['route']);
    return $identity;
}

/**
 * A new, unsaved subscription product of the type this store writes
 * (Keys::subscription_product_type(): `supcheckout_subscription` on a fresh install,
 * `custom_type` otherwise).
 *
 * @return WC_Product
 */
function supcheckout_cert_new_subscription_product() {
    $type = \Simplixi\SUPCheckout\Takeover\Keys::subscription_product_type();
    $class = $type === 'supcheckout_subscription'
        ? '\\Simplixi\\SUPCheckout\\Subscription\\ProductType'
        : '\\Simplixi\\SUPCheckout\\Subscription\\LegacyProductType';
    supcheckout_cert_assert(class_exists($class), 'subscription product class for ' . $type . ' is available');
    $product = new $class();
    supcheckout_cert_assert($product->get_type() === $type, 'subscription product class writes the ' . $type . ' type');
    return $product;
}
