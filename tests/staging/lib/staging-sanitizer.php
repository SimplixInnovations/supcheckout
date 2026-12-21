<?php
/**
 * Sanitization of a staging copy of a production WooCommerce store.
 *
 * Removes customer personal data, stored payment/customer tokens and copied gateway
 * secrets, and stops jobs that act on customers. Keeps order IDs, totals, currencies,
 * statuses, payment methods and UPayments order metadata, so upgrade and payment tests
 * on the copy stay meaningful. Loaded by tests/staging/sanitize-staging.php and by the
 * CI integration test; it never runs on its own.
 */

defined('ABSPATH') || exit;

const SUPCHECKOUT_SANITIZER_ORDER_BATCH = 100;
const SUPCHECKOUT_SANITIZER_REMOVED_TEXT = '[removed on staging copy]';

/** Recurring hooks that UPayments plugins re-create on every page load. */
const SUPCHECKOUT_SANITIZER_SELF_RECREATING_CRON = array('upay_process_subscriptions', 'upay_hourly_cron_job');

/** Tables whose rows are personal data or customer-facing activity, never configuration. */
const SUPCHECKOUT_SANITIZER_DATA_TABLES = array(
    'woocommerce_sessions',
    'woocommerce_payment_tokens',
    'woocommerce_payment_tokenmeta',
    'wc_rate_limits',
    'wc_download_log',
    'bwfan_abandonedcarts',
    'bwf_contact',
    'bwf_contact_meta',
    'bwf_contact_fields',
    'bwf_wc_customers',
    'bwfan_automation_contact',
    'bwfan_automation_contact_trail',
    'bwfan_automation_complete_contact',
    'bwfan_automation_contact_claim',
    'bwfan_engagement_tracking',
    'bwfan_engagement_trackingmeta',
    'bwfan_conversions',
    'bwf_conversion_tracking',
    'bwfan_message_unsubscribe',
    'bwfan_contact_note',
    'bwf_optin_entries',
    'bwfan_wcs_subscriber',
    'wfocu_session',
    'asenha_email_delivery',
    'asenha_failed_logins',
    'transmail_failed_emails',
    'bitforms_form_entries',
    'bitforms_form_entrymeta',
    'bitforms_form_entry_log',
    'bitforms_form_entry_relatedinfo',
    'litespeed_avatar',
    'rank_math_404_logs',
);

/** Provider-side customer/card tokens kept on orders and users, and SUPCheckout's copies. */
const SUPCHECKOUT_SANITIZER_TOKEN_META = array(
    '_upay_customer_unique_token',
    '_upay_credit_card_token',
    '_supcheckout_customer_token',
    '_supcheckout_card_token',
);

/**
 * SUPCheckout's H12 customer-token records: user meta named <prefix><blog>_<scope>, whose
 * `token` is the raw provider customer token (historically phone-derived). Legacy prefix, then
 * the supcheckout copy. Used when SUPCheckout is not loaded; otherwise Keys::user_meta_prefixes()
 * is read. The staging guard harness pins both equal.
 */
const SUPCHECKOUT_SANITIZER_TOKEN_RECORD_PREFIXES = array('_upay_customer_token_v2_b', '_supcheckout_customer_token_v2_b');

/** Both names of the H12 token identity secret (legacy, then the Keys-mapped supcheckout name). */
const SUPCHECKOUT_SANITIZER_TOKEN_IDENTITY_SECRETS = array('upayments_token_identity_secret_v2', 'supcheckout_token_identity_secret_v2');

/**
 * User meta the official UPayments plugin (3.2+) writes: customer_unique_token holds a
 * billing phone. Used when SUPCheckout is not loaded; otherwise Keys::official_only() is
 * read. The staging guard harness pins both equal.
 */
const SUPCHECKOUT_SANITIZER_OFFICIAL_USER_META = array('customer_unique_token');

/**
 * Gateway settings fields that hold secrets or bank identifiers. The Secret Key (HMAC)
 * signs every UPayments request, so a copied live one is cleared like the API key.
 */
const SUPCHECKOUT_SANITIZER_SECRET_SETTINGS = array('api_key', 'hmac_signature_key', 'iban_number', 'multimerchant_accounts');

/**
 * Every gateway settings option a takeover can produce: woocommerce_supcheckout_settings
 * (copying, cut over, rolled back, finalized) and the legacy sources. Used when SUPCheckout
 * is not loaded on the copy (for example a store still on the official plugin); otherwise
 * Keys::all_settings_option_names() is read. The staging guard harness pins both equal.
 */
const SUPCHECKOUT_SANITIZER_SETTINGS_OPTIONS = array(
    'woocommerce_supcheckout_settings',
    'woocommerce_upayments_settings',
    'woocommerce_your_gateway_id_settings',
);

const SUPCHECKOUT_SANITIZER_PERSONAL_USER_META = array(
    'first_name', 'last_name', 'nickname', 'description',
    'billing_first_name', 'billing_last_name', 'billing_company', 'billing_address_1', 'billing_address_2',
    'billing_city', 'billing_postcode', 'billing_phone', 'billing_email',
    'shipping_first_name', 'shipping_last_name', 'shipping_company', 'shipping_address_1', 'shipping_address_2',
    'shipping_city', 'shipping_postcode', 'shipping_phone',
    'session_tokens',
);

const SUPCHECKOUT_SANITIZER_LEGACY_ORDER_META = array(
    '_billing_first_name', '_billing_last_name', '_billing_company', '_billing_address_1', '_billing_address_2',
    '_billing_city', '_billing_postcode', '_billing_email', '_billing_phone',
    '_shipping_first_name', '_shipping_last_name', '_shipping_company', '_shipping_address_1', '_shipping_address_2',
    '_shipping_city', '_shipping_postcode', '_shipping_phone',
    '_customer_ip_address', '_customer_user_agent', '_billing_address_index', '_shipping_address_index',
);

/**
 * Refuse unless this is an opted-in staging copy on a different host from production.
 *
 * @return array{ok: bool, reason: string}
 */
function supcheckout_sanitizer_canonical_host($host) {
    $host = rtrim(strtolower(trim((string) $host)), '.');
    return 0 === strpos($host, 'www.') ? substr($host, 4) : $host;
}

function supcheckout_sanitizer_preflight($env_type, $guard_defined, $home_host, $production_host) {
    // www and apex are the same site; compare both sides in one canonical form.
    $home_host = supcheckout_sanitizer_canonical_host($home_host);
    $production_host = supcheckout_sanitizer_canonical_host($production_host);
    if ('staging' !== $env_type) {
        return array('ok' => false, 'reason' => 'WP_ENVIRONMENT_TYPE must be staging (got ' . $env_type . ')');
    }
    if (true !== $guard_defined) {
        return array('ok' => false, 'reason' => 'SUPCHECKOUT_STAGING_GUARD must be defined as true in wp-config.php');
    }
    if ('' === $production_host) {
        return array('ok' => false, 'reason' => 'set SUPCHECKOUT_PRODUCTION_HOST to the production domain');
    }
    if ('' === $home_host || $home_host === $production_host) {
        return array('ok' => false, 'reason' => 'this site resolves to the production host ' . $home_host);
    }
    return array('ok' => true, 'reason' => 'staging copy at ' . $home_host);
}

function supcheckout_sanitizer_anon_email($kind, $id) {
    return $kind . '-' . (int) $id . '@example.invalid';
}

function supcheckout_sanitizer_is_anon_email($email) {
    $email = (string) $email;
    return '' === $email || '@example.invalid' === substr($email, -strlen('@example.invalid'));
}

function supcheckout_sanitizer_hpos_authoritative() {
    return class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

function supcheckout_sanitizer_table_exists($table) {
    global $wpdb;
    return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
}

/**
 * @param bool $apply False reports what would change; true changes it.
 * @return array<string, int|string> Per-step counts.
 */
function supcheckout_sanitizer_run($apply) {
    // Changing a user's email must not notify that (real) address.
    add_filter('send_email_change_email', '__return_false', PHP_INT_MAX);
    add_filter('send_password_change_email', '__return_false', PHP_INT_MAX);

    $report = supcheckout_sanitizer_gateway_settings_report($apply);
    $report['token_identity_secret'] = 0;
    foreach (supcheckout_sanitizer_token_identity_secret_names() as $secret_name) {
        $report['token_identity_secret'] += supcheckout_sanitizer_option_delete($secret_name, $apply);
    }
    $report['orders_anonymized'] = supcheckout_sanitizer_orders($apply);
    $report['legacy_order_meta_rows'] = supcheckout_sanitizer_legacy_order_meta($apply);
    $report['users_anonymized'] = supcheckout_sanitizer_users($apply);
    $report['customer_lookup_rows'] = supcheckout_sanitizer_customer_lookup($apply);
    $report['comment_authors'] = supcheckout_sanitizer_comments($apply);
    $report['token_meta_rows'] = supcheckout_sanitizer_token_meta($apply);
    $report['token_record_meta_rows'] = supcheckout_sanitizer_token_records($apply);
    $report['official_customer_token_meta_rows'] = supcheckout_sanitizer_official_user_meta($apply);
    $report['data_table_rows'] = supcheckout_sanitizer_data_tables($apply);
    // Last: saving orders and users above queues background jobs of its own.
    $report['upayments_cron_hooks'] = supcheckout_sanitizer_cron($apply);
    $report['pending_scheduled_actions'] = supcheckout_sanitizer_scheduled_actions($apply);
    $report['woocommerce_webhooks'] = supcheckout_sanitizer_webhooks($apply);
    $report['woocommerce_rest_api_keys'] = supcheckout_sanitizer_truncate_rows('woocommerce_api_keys', $apply);
    return $report;
}

/**
 * The official plugin's user meta to remove, behind Preflight's evidence gate: the keys are
 * not namespaced, so without evidence of the official plugin they may be another plugin's.
 *
 * @param bool $evidence supcheckout_sanitizer_official_evidence().
 * @return list<string>
 */
function supcheckout_sanitizer_official_user_meta_keys($evidence) {
    if (!$evidence) {
        return array();
    }
    $keys = \Simplixi\SUPCheckout\Takeover\Keys::class;
    if (class_exists($keys, false) && method_exists($keys, 'official_only')) {
        return array_values($keys::official_only()['user_meta']);
    }
    return SUPCHECKOUT_SANITIZER_OFFICIAL_USER_META;
}

/**
 * Preflight::official_evidence() when SUPCheckout is loaded. Otherwise (a copy still on the
 * official plugin) the evidence is the installed official plugin itself.
 *
 * @return bool
 */
function supcheckout_sanitizer_official_evidence() {
    $preflight = \Simplixi\SUPCheckout\Takeover\Preflight::class;
    $environment = \Simplixi\SUPCheckout\Takeover\Environment::class;
    if (class_exists($preflight) && class_exists($environment) && method_exists($preflight, 'official_evidence')) {
        return (bool) \Simplixi\SUPCheckout\Takeover\Preflight::official_evidence(\Simplixi\SUPCheckout\Takeover\Environment::from_wordpress());
    }
    if (!defined('WP_PLUGIN_DIR')) {
        return false;
    }
    foreach (glob(rtrim((string) WP_PLUGIN_DIR, '/\\') . '/*/UPayments.php') ?: array() as $file) {
        if (basename(dirname($file)) !== 'supcheckout' && is_file($file)) {
            return true;
        }
    }
    return false;
}

/**
 * Remove the official plugin's customer_unique_token user meta (evidence-gated).
 *
 * @param bool $apply False reports what would change; true changes it.
 * @return int Rows found.
 */
function supcheckout_sanitizer_official_user_meta($apply) {
    global $wpdb;
    $keys = supcheckout_sanitizer_official_user_meta_keys(supcheckout_sanitizer_official_evidence());
    $total = 0;
    foreach ($keys as $key) {
        $total += (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->usermeta, $key));
        if ($apply) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key = %s', $wpdb->usermeta, $key));
        }
    }
    if ($apply && $total > 0) {
        wp_cache_flush();
    }
    return $total;
}

/** @return list<string> H12 customer-token record prefixes, from SUPCheckout when it is loaded. */
function supcheckout_sanitizer_token_record_prefixes() {
    $keys = \Simplixi\SUPCheckout\Takeover\Keys::class;
    if (class_exists($keys, false) && method_exists($keys, 'user_meta_prefixes')) {
        $prefixes = $keys::user_meta_prefixes();
        return array_values(array_unique(array_merge(array_keys($prefixes), array_values($prefixes))));
    }
    return SUPCHECKOUT_SANITIZER_TOKEN_RECORD_PREFIXES;
}

/** @return list<string> Both token identity secret option names, from SUPCheckout when it is loaded. */
function supcheckout_sanitizer_token_identity_secret_names() {
    $keys = \Simplixi\SUPCheckout\Takeover\Keys::class;
    $legacy = SUPCHECKOUT_SANITIZER_TOKEN_IDENTITY_SECRETS[0];
    if (class_exists($keys, false) && method_exists($keys, 'options')) {
        $options = $keys::options();
        if (isset($options[$legacy]) && is_string($options[$legacy]) && '' !== $options[$legacy]) {
            return array($legacy, $options[$legacy]);
        }
    }
    return SUPCHECKOUT_SANITIZER_TOKEN_IDENTITY_SECRETS;
}

/**
 * Remove SUPCheckout's H12 customer-token records under both prefixes, on every blog.
 * SUPCheckout's own identities, so no official-plugin evidence gate applies.
 *
 * @param bool $apply False reports what would change; true changes it.
 * @return int Rows found.
 */
function supcheckout_sanitizer_token_records($apply) {
    global $wpdb;
    $total = 0;
    foreach (supcheckout_sanitizer_token_record_prefixes() as $prefix) {
        $like = $wpdb->esc_like($prefix) . '%';
        $total += (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $like));
        if ($apply) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $like));
        }
    }
    if ($apply && $total > 0) {
        wp_cache_flush();
    }
    return $total;
}

/** @return list<string> Gateway settings option names, from SUPCheckout when it is loaded. */
function supcheckout_sanitizer_settings_option_names() {
    $keys = \Simplixi\SUPCheckout\Takeover\Keys::class;
    if (class_exists($keys, false) && method_exists($keys, 'all_settings_option_names')) {
        return $keys::all_settings_option_names();
    }
    return SUPCHECKOUT_SANITIZER_SETTINGS_OPTIONS;
}

/**
 * The total and one count per existing gateway settings option, for the run report.
 *
 * @param bool $apply False reports what would change; true changes it.
 * @return array<string, int>
 */
function supcheckout_sanitizer_gateway_settings_report($apply) {
    $per_option = supcheckout_sanitizer_gateway_settings_by_option($apply);
    $report = array('gateway_secret_settings' => array_sum($per_option));
    foreach ($per_option as $name => $count) {
        $report['gateway_secret_settings:' . $name] = $count;
    }
    return $report;
}

/** @return int Changes across every existing gateway settings option. */
function supcheckout_sanitizer_gateway_settings($apply) {
    return array_sum(supcheckout_sanitizer_gateway_settings_by_option($apply));
}

/**
 * Clears the copied secrets, turns multi-merchant off and forces test mode in every
 * gateway settings option that exists. A missing or malformed option is left alone.
 *
 * @param bool $apply False reports what would change; true changes it.
 * @return array<string, int> Changes per existing option.
 */
function supcheckout_sanitizer_gateway_settings_by_option($apply) {
    $counts = array();
    foreach (supcheckout_sanitizer_settings_option_names() as $name) {
        $settings = get_option($name);
        if (!is_array($settings)) {
            continue;
        }
        $counts[$name] = supcheckout_sanitizer_one_gateway_settings($name, $settings, $apply);
    }
    return $counts;
}

/**
 * @param string               $name     Option name.
 * @param array<string, mixed> $settings Its value.
 * @param bool                 $apply    Write the sanitized value.
 * @return int Changes.
 */
function supcheckout_sanitizer_one_gateway_settings($name, array $settings, $apply) {
    $changed = 0;
    foreach (SUPCHECKOUT_SANITIZER_SECRET_SETTINGS as $key) {
        if (isset($settings[$key]) && '' !== $settings[$key]) {
            $settings[$key] = '';
            $changed++;
        }
    }
    if (isset($settings['enable_multimerchant']) && 'no' !== $settings['enable_multimerchant']) {
        $settings['enable_multimerchant'] = 'no';
        $changed++;
    }
    if (!isset($settings['test_mode']) || 'yes' !== $settings['test_mode']) {
        $settings['test_mode'] = 'yes';
        $changed++;
    }
    if ($apply && $changed > 0) {
        update_option($name, $settings);
    }
    return $changed;
}

function supcheckout_sanitizer_option_delete($name, $apply) {
    if (false === get_option($name, false)) {
        return 0;
    }
    if ($apply) {
        delete_option($name);
    }
    return 1;
}

/**
 * Remove scheduled UPayments jobs, including per-order jobs that carry arguments
 * (wp_clear_scheduled_hook() only matches argument-less events).
 *
 * The hourly upay_process_subscriptions and upay_hourly_cron_job events are left alone:
 * UPayments plugins (official 3.1.1 and SUPCheckout) re-create them on every page load,
 * and they cannot charge anyone once the key and tokens are gone and WP-Cron is disabled.
 *
 * @return int Number of events removed (or that would be removed).
 */
function supcheckout_sanitizer_cron($apply) {
    $cron = _get_cron_array();
    $events = 0;
    $hooks = array();
    if (is_array($cron)) {
        foreach ($cron as $by_hook) {
            foreach ((array) $by_hook as $hook => $instances) {
                if (in_array($hook, SUPCHECKOUT_SANITIZER_SELF_RECREATING_CRON, true)) {
                    continue;
                }
                if (0 === strpos($hook, 'upay') || 0 === strpos($hook, 'simplixpay_upayments_')) {
                    $hooks[$hook] = true;
                    $events += count((array) $instances);
                }
            }
        }
    }
    if ($apply) {
        foreach (array_keys($hooks) as $hook) {
            wp_unschedule_hook($hook);
        }
    }
    return $events;
}

function supcheckout_sanitizer_scheduled_actions($apply) {
    global $wpdb;
    $table = $wpdb->prefix . 'actionscheduler_actions';
    if (!supcheckout_sanitizer_table_exists($table)) {
        return 0;
    }
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status IN ('pending','in-progress')", $table));
    if ($apply && $count > 0) {
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'canceled' WHERE status IN ('pending','in-progress')", $table));
    }
    return $count;
}

function supcheckout_sanitizer_webhooks($apply) {
    global $wpdb;
    $table = $wpdb->prefix . 'wc_webhooks';
    if (!supcheckout_sanitizer_table_exists($table)) {
        return 0;
    }
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status <> 'disabled'", $table));
    if ($apply && $count > 0) {
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'disabled'", $table));
    }
    return $count;
}

function supcheckout_sanitizer_truncate_rows($suffix, $apply) {
    global $wpdb;
    $table = $wpdb->prefix . $suffix;
    if (!supcheckout_sanitizer_table_exists($table)) {
        return 0;
    }
    $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
    if ($apply && $count > 0) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
    }
    return $count;
}

function supcheckout_sanitizer_data_tables($apply) {
    $total = 0;
    foreach (SUPCHECKOUT_SANITIZER_DATA_TABLES as $suffix) {
        $total += supcheckout_sanitizer_truncate_rows($suffix, $apply);
    }
    return $total;
}

function supcheckout_sanitizer_token_meta($apply) {
    global $wpdb;
    $placeholders = implode(',', array_fill(0, count(SUPCHECKOUT_SANITIZER_TOKEN_META), '%s'));
    $targets = array($wpdb->usermeta, $wpdb->postmeta);
    $orders_meta = $wpdb->prefix . 'wc_orders_meta';
    if (supcheckout_sanitizer_table_exists($orders_meta)) {
        $targets[] = $orders_meta;
    }
    $total = 0;
    foreach ($targets as $table) {
        $args = array_merge(array($table), SUPCHECKOUT_SANITIZER_TOKEN_META);
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders}/{$keys} is a generated %s list for IN (); every value is bound below.
        $total += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE meta_key IN ({$placeholders})", $args));
        if ($apply) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders}/{$keys} is a generated %s list for IN (); every value is bound below.
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key IN ({$placeholders})", $args));
        }
    }
    if ($apply) {
        wp_cache_flush();
    }
    return $total;
}

/**
 * Anonymize every order through WooCommerce CRUD so the authoritative store (HPOS or
 * legacy) and its caches stay consistent.
 */
function supcheckout_sanitizer_orders($apply) {
    $total = 0;
    $page = 1;
    do {
        $ids = wc_get_orders(array(
            'type' => 'shop_order',
            // 'any' skips checkout drafts and trash, which still hold personal data.
            'status' => array_merge(
                array_keys(wc_get_order_statuses()),
                array('wc-checkout-draft', 'checkout-draft', 'trash', 'auto-draft')
            ),
            'limit' => SUPCHECKOUT_SANITIZER_ORDER_BATCH,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'ids',
        ));
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order || !is_callable(array($order, 'set_billing_email'))) {
                continue;
            }
            if (supcheckout_sanitizer_is_anon_email($order->get_billing_email())
                && '' === (string) $order->get_customer_ip_address()
                && 'Customer' === $order->get_billing_first_name()
            ) {
                continue;
            }
            $total++;
            if (!$apply) {
                continue;
            }
            $order->set_billing_first_name('Customer');
            $order->set_billing_last_name((string) $id);
            $order->set_billing_company('');
            $order->set_billing_address_1('Anonymized');
            $order->set_billing_address_2('');
            $order->set_billing_city('Anonymized');
            $order->set_billing_postcode('');
            $order->set_billing_email(supcheckout_sanitizer_anon_email('customer', $id));
            $order->set_billing_phone('');
            $order->set_shipping_first_name('Customer');
            $order->set_shipping_last_name((string) $id);
            $order->set_shipping_company('');
            $order->set_shipping_address_1('Anonymized');
            $order->set_shipping_address_2('');
            $order->set_shipping_city('Anonymized');
            $order->set_shipping_postcode('');
            if (is_callable(array($order, 'set_shipping_phone'))) {
                $order->set_shipping_phone('');
            }
            $order->set_customer_ip_address('');
            $order->set_customer_user_agent('');
            $order->set_customer_note('');
            $order->save();
        }
        $page++;
    } while (count($ids) === SUPCHECKOUT_SANITIZER_ORDER_BATCH);
    return $total;
}

/**
 * With HPOS authoritative and sync off, pre-migration copies of address meta can remain
 * on the legacy placeholder posts. Blank them.
 */
function supcheckout_sanitizer_legacy_order_meta($apply) {
    global $wpdb;
    if (!supcheckout_sanitizer_hpos_authoritative()) {
        // Legacy store: postmeta is authoritative and the CRUD step anonymizes it.
        return 0;
    }
    $keys = implode(',', array_fill(0, count(SUPCHECKOUT_SANITIZER_LEGACY_ORDER_META), '%s'));
    $where = "pm.meta_key IN ({$keys}) AND pm.meta_value <> '' AND p.post_type IN ('shop_order','shop_order_placehold','shop_order_refund')";
    $args = array_merge(array($wpdb->postmeta, $wpdb->posts), SUPCHECKOUT_SANITIZER_LEGACY_ORDER_META);
    // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders}/{$keys} is a generated %s list for IN (); every value is bound below.
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE {$where}", $args));
    if ($apply && $count > 0) {
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders}/{$keys} is a generated %s list for IN (); every value is bound below.
        $wpdb->query($wpdb->prepare("UPDATE %i pm JOIN %i p ON p.ID = pm.post_id SET pm.meta_value = '' WHERE {$where}", $args));
    }
    return $count;
}

/**
 * Anonymize every account that cannot manage the store; store managers keep their login.
 */
function supcheckout_sanitizer_users($apply) {
    $total = 0;
    foreach (get_users(array('fields' => array('ID', 'user_email', 'user_login'))) as $user) {
        $id = (int) $user->ID;
        if (user_can($id, 'manage_woocommerce') || user_can($id, 'manage_options')) {
            continue;
        }
        if (supcheckout_sanitizer_is_anon_email($user->user_email)
            && 'customer-' . $id === $user->user_login
            && supcheckout_sanitizer_is_anon_email(get_user_meta($id, 'billing_email', true))
            && '' === (string) get_user_meta($id, 'billing_phone', true)
        ) {
            continue;
        }
        $total++;
        if (!$apply) {
            continue;
        }
        wp_update_user(array(
            'ID' => $id,
            'user_email' => supcheckout_sanitizer_anon_email('user', $id),
            'display_name' => 'User ' . $id,
            'user_url' => '',
        ));
        // Logins are often the customer's email, and copied password hashes would let any
        // customer sign in to staging with their production password.
        global $wpdb;
        $wpdb->update(
            $wpdb->users,
            array('user_login' => 'customer-' . $id, 'user_nicename' => 'customer-' . $id),
            array('ID' => $id)
        );
        wp_set_password(wp_generate_password(32, true, true), $id);
        clean_user_cache($id);
        foreach (SUPCHECKOUT_SANITIZER_PERSONAL_USER_META as $key) {
            delete_user_meta($id, $key);
        }
        update_user_meta($id, 'billing_email', supcheckout_sanitizer_anon_email('user', $id));
    }
    return $total;
}

function supcheckout_sanitizer_customer_lookup($apply) {
    global $wpdb;
    $table = $wpdb->prefix . 'wc_customer_lookup';
    if (!supcheckout_sanitizer_table_exists($table)) {
        return 0;
    }
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE email NOT LIKE '%%@example.invalid'", $table));
    if ($apply && $count > 0) {
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET first_name = 'Customer', last_name = CAST(customer_id AS CHAR), "
            . "email = CONCAT('customer-lookup-', customer_id, '@example.invalid'), "
            . "username = CONCAT('customer-', customer_id), city = 'Anonymized', postcode = ''",
            $table
        ));
    }
    return $count;
}

/**
 * Order notes, reviews and log comments can hold names, phones, addresses and payloads in
 * their bodies. Delete operational log comments; replace every other body, and anonymize
 * the author of everything except order notes (whose author is the store or staff).
 */
function supcheckout_sanitizer_comments($apply) {
    global $wpdb;
    $logs = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM %i WHERE comment_type IN ('action_log','webhook_delivery')",
        $wpdb->comments
    ));
    $bodies = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM %i WHERE comment_type NOT IN ('action_log','webhook_delivery') AND comment_content <> %s",
        $wpdb->comments,
        SUPCHECKOUT_SANITIZER_REMOVED_TEXT
    ));
    if ($apply && $logs > 0) {
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE comment_type IN ('action_log','webhook_delivery')", $wpdb->comments));
    }
    if ($apply && $bodies > 0) {
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET comment_content = %s WHERE comment_type NOT IN ('action_log','webhook_delivery')",
            $wpdb->comments,
            SUPCHECKOUT_SANITIZER_REMOVED_TEXT
        ));
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET comment_author = 'Reviewer', "
            . "comment_author_email = CONCAT('reviewer-', comment_ID, '@example.invalid'), "
            . "comment_author_IP = '', comment_agent = '', comment_author_url = '' WHERE comment_type <> 'order_note'",
            $wpdb->comments
        ));
        wp_cache_flush();
    }
    return $logs + $bodies;
}
