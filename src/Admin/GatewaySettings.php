<?php

namespace Simplixi\SUPCheckout\Admin;

use Simplixi\SUPCheckout\Provider\MultiMerchantContract;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Subscription\AutoDeductResultVerifier;
use Simplixi\SUPCheckout\Subscription\Presentation as SubscriptionPresentation;
use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * Gateway settings schema, validation and admin presentation adapter.
 *
 * Runtime payment orchestration deliberately remains outside this class. The
 * multi-merchant surface represented here is the inherited single additional
 * merchant allocation only; it does not authorize arbitrary split routing.
 */
final class GatewaySettings {
    private const SUPPORTED_CURRENCIES = array('KWD', 'SAR', 'USD', 'BHD', 'EUR', 'OMR', 'QAR', 'AED');

    /**
     * ISO 4217 minor units of every supported currency: the most fractional
     * digits an amount in that currency can carry to the provider.
     */
    private const CURRENCY_MINOR_UNITS = array(
        'KWD' => 3,
        'SAR' => 2,
        'USD' => 2,
        'BHD' => 3,
        'EUR' => 2,
        'OMR' => 3,
        'QAR' => 2,
        'AED' => 2,
    );

    /**
     * Settings whose stored value is never shown or returned (A2-01): the UPayments API key
     * and the Secret Key (HMAC) used to sign every request. Each is rendered empty, kept on
     * a blank submission and blanked in the WooCommerce REST read.
     */
    public const WRITE_ONLY_FIELDS = array('api_key', 'hmac_signature_key');

    /**
     * Return the canonical checkout currency allowlist for server/client parity.
     *
     * @return array<int, string>
     */
    public static function supported_currencies() {
        return self::SUPPORTED_CURRENCIES;
    }

    /**
     * Return the ISO 4217 minor units of a supported currency.
     *
     * @param mixed $currency Upper-case ISO 4217 code.
     * @return int|null Null for an unsupported or malformed currency, which callers fail closed on.
     */
    public static function currency_minor_units($currency) {
        if (!is_string($currency) || !in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return null;
        }
        return self::CURRENCY_MINOR_UNITS[$currency];
    }

    /**
     * The customer-facing checkout description used while the merchant has not saved one.
     *
     * The method description is merchant-facing admin copy, so it is not the default the
     * shopper sees (U6, A4-07). A saved description, empty or not, is never replaced.
     *
     * @return string
     */
    public static function default_checkout_description() {
        return __('Choose your payment method and complete your payment on the secure UPayments page.', 'supcheckout');
    }

    /**
     * Build the inherited WooCommerce gateway field schema.
     *
     * @param string $domain Gateway text domain.
     * @param string $method_title Gateway method title.
     * @param string $method_description Gateway method description. Kept for the signature;
     *                                   since U6 it is no longer the checkout description default.
     * @return array
     */
    public static function fields($domain, $method_title, $method_description) {
        return array(
            'enabled' => array(
                'title' => __('Active', 'supcheckout'),
                'type' => 'checkbox',
                'label' => ' ',
                'default' => 'yes',
            ),
            'make_default_gateway' => array(
                'title' => __('Default Gateway', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Make UPayments the default payment method at checkout', 'supcheckout'),
                'default' => 'no',
                'description' => __('If enabled, UPayments will be preselected at checkout. Merchants can still reorder gateways.', 'supcheckout'),
            ),
            'title' => array(
                'title' => __('Title', 'supcheckout'),
                'type' => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'supcheckout'),
                'default' => $method_title,
                'desc_tip' => true,
            ),
            'description' => array(
                'title' => __('Description', 'supcheckout'),
                'type' => 'textarea',
                'description' => __('Instructions that the customer will see on your checkout.', 'supcheckout'),
                'default' => self::default_checkout_description(),
                'desc_tip' => true,
            ),
            'api_key' => array(
                'title' => __('Api Key', 'supcheckout'),
                'type' => 'password',
                'description' => __('Copy/paste values from UPayments dashboard', 'supcheckout'),
                'default' => '',
                'desc_tip' => true,
            ),
            // UPayments request signing: every provider request carries an HMAC-SHA256
            // signature made with this secret. Write-only, exactly like api_key.
            'hmac_signature_key' => array(
                'title' => __('Secret Key (HMAC)', 'supcheckout'),
                'type' => 'password',
                'description' => __('Copy it from the UPayments dashboard → Payment Gateway Details → Merchant API Detail. UPayments rejects requests that are not signed with it.', 'supcheckout'),
                'default' => '',
                'desc_tip' => true,
            ),
            'debug' => array(
                'title' => __('Debug logging', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Log non-sensitive UPayments diagnostic events to WooCommerce logs.', 'supcheckout'),
                'default' => 'no',
            ),
            'test_mode' => array(
                'title' => __('Test Mode', 'supcheckout'),
                'type' => 'checkbox',
                'label' => ' ',
                'default' => 'no',
            ),
            'is_order_complete' => array(
                'title' => __('Show paid orders as "Completed"?', 'supcheckout'),
                'type' => 'checkbox',
                'label' => ' ',
                'default' => 'no',
            ),
            'save_card_section_title' => array(
                'title' => __('Card Tokenization & Design', 'supcheckout'),
                'type' => 'title',
                'description' => '',
            ),
            'use_new_design' => array(
                'title' => __('Use New Design', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Use the modern design (if unchecked uses classic design)', 'supcheckout'),
                'default' => 'yes',
            ),
            'enable_save_card' => array(
                'title' => __('Enable Save Card', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Allow customers to save card details (Tokenization)', 'supcheckout'),
                'default' => 'yes',
            ),
            'multimerchant_section_title' => array(
                'title' => __('Multimerchant Configuration', 'supcheckout'),
                'type' => 'title',
            ),
            'enable_multimerchant' => array(
                'title' => __('Enable Multimerchant', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Handle Merchant Account & Charges', 'supcheckout'),
                'default' => 'no',
            ),
            'iban_number' => array(
                'type' => 'text',
                'css' => 'display:none;',
            ),
            'cc_charge' => array(
                'type' => 'text',
                'css' => 'display:none;',
            ),
            'cc_charge_type' => array(
                'type' => 'text',
                'css' => 'display:none;',
            ),
            'knet_charge' => array(
                'type' => 'text',
                'css' => 'display:none;',
            ),
            'knet_charge_type' => array(
                'type' => 'text',
                'css' => 'display:none;',
            ),
            'multimerchant_accounts' => array(
                'title' => __('Multimerchant Accounts', 'supcheckout'),
                'type' => 'multimerchant_repeater',
                'description' => __('Manage IBAN and charges for Main-Merchant.', 'supcheckout'),
            ),
            'autodeduction_section_title' => array(
                'title' => __('Subscription Configuration', 'supcheckout'),
                'type' => 'title',
            ),
            'enable_subscriptions' => array(
                'title' => __('Enable Subscriptions', 'supcheckout'),
                'type' => 'checkbox',
                'label' => __('Enable subscription payments', 'supcheckout'),
                'default' => 'no',
                // Fix A1-01: while automatic renewal charges are paused the statement is shown
                // under the field, not hidden in a tooltip, and shares its copy with the notice.
                'desc_tip' => AutoDeductResultVerifier::can_verify_success(),
                'description' => AutoDeductResultVerifier::can_verify_success()
                    ? __('Only Subscription Products are allowed at checkout If Subscription is enabled.', 'supcheckout')
                    : __('Only Subscription Products are allowed at checkout If Subscription is enabled.', 'supcheckout')
                        . ' ' . __('Automatic renewal charges are paused.', 'supcheckout')
                        . ' ' . SubscriptionPresentation::auto_renewal_paused_message(),
            ),
        );
    }

    /**
     * Decide whether persisted gateway configuration is eligible to appear at checkout.
     *
     * This is a local configuration boundary only; provider-method availability is
     * resolved separately and may still fail closed. In live mode it also requires a
     * Secret Key (HMAC), since an unsigned request is never sent.
     *
     * @param mixed  $settings Persisted WooCommerce gateway option.
     * @param mixed  $currency Current WooCommerce currency code.
     * @return bool
     */
    public static function is_runtime_eligible($settings, $currency) {
        if (!is_array($settings)) {
            return false;
        }

        $enabled = array_key_exists('enabled', $settings) ? $settings['enabled'] : 'yes';
        if (!is_string($enabled) || $enabled !== 'yes') {
            return false;
        }

        $api_key = array_key_exists('api_key', $settings) ? $settings['api_key'] : '';
        if (!is_string($api_key) || trim($api_key) === '') {
            return false;
        }

        // Live mode with no Secret Key (HMAC): every request would be refused before it
        // is sent, so customers are never offered a method that cannot work. The admin
        // notice names the missing secret. Test mode is left to the notice.
        $test_mode = isset($settings['test_mode']) && $settings['test_mode'] === 'yes';
        if (!$test_mode && SigningSecret::source_for_settings($settings) === SigningSecret::MISSING) {
            return false;
        }

        return is_string($currency)
            && in_array($currency, self::SUPPORTED_CURRENCIES, true);
    }

    /**
     * Preserve the inherited subscription/save-card dependency.
     *
     * @param array $settings Sanitized WooCommerce settings.
     * @return array{settings: array, forced_save_card: bool}
     */
    public static function normalize_dependencies(array $settings) {
        $save_card = isset($settings['enable_save_card']) && $settings['enable_save_card'] === 'yes';
        $subscriptions = isset($settings['enable_subscriptions']) && $settings['enable_subscriptions'] === 'yes';
        $forced = $subscriptions && !$save_card;
        if ($forced) {
            $settings['enable_save_card'] = 'yes';
        }
        return array('settings' => $settings, 'forced_save_card' => $forced);
    }

    /**
     * True when $api_key is a usable stored key: the same non-blank string boundary as
     * is_runtime_eligible() and prepare_post_data().
     *
     * @param mixed $api_key Stored value.
     * @return bool
     */
    public static function has_api_key($api_key) {
        return is_string($api_key) && trim($api_key) !== '';
    }

    /**
     * The `api_key` field for a settings screen that never shows the stored key (A2-01).
     *
     * The input is rendered empty (Gateway::generate_password_html()). With a key saved, a
     * visible statement under the field, tied to it by aria-describedby, says that the key
     * is saved and that leaving the field empty keeps it; the original help moves to the
     * tooltip. Password managers and spell checking stay off the field.
     *
     * @param array  $data      WooCommerce field data.
     * @param string $field_key The field's HTML id (WC_Settings_API::get_field_key()).
     * @param bool   $has_saved Whether a key is stored.
     * @return array
     */
    public static function api_key_field(array $data, $field_key, $has_saved) {
        $attributes = isset($data['custom_attributes']) && is_array($data['custom_attributes']) ? $data['custom_attributes'] : array();
        $attributes = array_merge($attributes, array(
            'autocomplete' => 'new-password',
            'autocapitalize' => 'off',
            'spellcheck' => 'false',
            'data-1p-ignore' => '',
            'data-lpignore' => 'true',
        ));
        if (!$has_saved) {
            return array_merge($data, array('custom_attributes' => $attributes));
        }
        $saved_id = $field_key . '-saved';
        $attributes['aria-describedby'] = $saved_id;
        return array_merge($data, array(
            'custom_attributes' => $attributes,
            'desc_tip' => isset($data['description']) && is_string($data['description']) && $data['description'] !== '' ? $data['description'] : false,
            'description' => '<span id="' . esc_attr($saved_id) . '">'
                . esc_html__('A key is saved. For security it is never shown. Leave this field empty to keep it, or enter a new key to replace it.', 'supcheckout')
                . '</span>',
        ));
    }

    /**
     * A blank (or absent) submitted key keeps the stored key, so the settings screen can
     * show the field empty (A2-01). The stored key is posted back slashed, as WordPress
     * posts form data; `api_key_missing` then applies only when no key is stored.
     *
     * The supported actions on a stored key are "replace the key" (submit a new one) or
     * "disable the gateway". There is no control to clear a stored key yet.
     *
     * The same applies to every WRITE_ONLY_FIELDS setting, named by $setting.
     *
     * @param array  $post_data  WooCommerce gateway post data.
     * @param string $gateway_id The current gateway id.
     * @param mixed  $stored     The stored key.
     * @param string $setting    The write-only setting: api_key or hmac_signature_key.
     * @return array
     */
    public static function keep_saved_api_key(array $post_data, $gateway_id, $stored, $setting = 'api_key') {
        $field = 'woocommerce_' . $gateway_id . '_' . $setting;
        $submitted = array_key_exists($field, $post_data) ? $post_data[$field] : null;
        if (self::has_api_key($submitted) || !self::has_api_key($stored) || ($submitted !== null && !is_string($submitted))) {
            return $post_data;
        }
        $post_data[$field] = wp_slash($stored);
        return $post_data;
    }

    /**
     * The Secret Key (HMAC) as it is stored: surrounding whitespace (a pasted newline)
     * is never part of a dashboard secret. Other settings are returned unchanged.
     *
     * @param array<string, mixed> $settings Settings about to be stored.
     * @return array<string, mixed>
     */
    public static function trim_signing_secret(array $settings) {
        if (isset($settings[SigningSecret::SETTING]) && is_string($settings[SigningSecret::SETTING])) {
            $settings[SigningSecret::SETTING] = SigningSecret::normalize($settings[SigningSecret::SETTING]);
        }
        return $settings;
    }

    /**
     * `woocommerce_rest_prepare_payment_gateway`: the WooCommerce REST read of this gateway
     * never returns the stored key or the Secret Key (HMAC) (A2-01).
     *
     * @param mixed $response The REST response.
     * @param mixed $gateway  The gateway being read.
     * @return mixed
     */
    public static function mask_rest_api_key($response, $gateway) {
        if (!is_object($response) || !method_exists($response, 'get_data') || !method_exists($response, 'set_data')
            || !is_object($gateway) || !isset($gateway->id) || !Keys::is_our_gateway((string) $gateway->id)
        ) {
            return $response;
        }
        $data = $response->get_data();
        $masked = false;
        foreach (self::WRITE_ONLY_FIELDS as $setting) {
            if (is_array($data) && isset($data['settings'][$setting]) && is_array($data['settings'][$setting])) {
                $data['settings'][$setting]['value'] = '';
                $masked = true;
            }
        }
        if ($masked) {
            $response->set_data($data);
        }
        return $response;
    }

    /**
     * `woocommerce_gateway_{id}_settings_values` (the WooCommerce REST write): a key or
     * Secret Key (HMAC) sent back blank, as the masked read returns it, keeps the stored one.
     *
     * @param mixed $settings Settings about to be stored.
     * @param mixed $gateway  The gateway.
     * @return mixed
     */
    public static function keep_saved_api_key_on_rest_save($settings, $gateway) {
        if (!is_array($settings) || !is_object($gateway) || !method_exists($gateway, 'get_option_key')) {
            return $settings;
        }
        $settings = self::trim_signing_secret($settings);
        $stored = null;
        foreach (self::WRITE_ONLY_FIELDS as $setting) {
            if (self::has_api_key(isset($settings[$setting]) ? $settings[$setting] : null)) {
                continue;
            }
            if ($stored === null) {
                $stored = get_option($gateway->get_option_key(), array());
            }
            if (is_array($stored) && isset($stored[$setting]) && self::has_api_key($stored[$setting])) {
                $settings[$setting] = $stored[$setting];
            }
        }
        return $settings;
    }

    /**
     * `woocommerce_settings_api_sanitized_fields_{id}`: apply the Save Card dependency to
     * the settings being saved and tell the merchant when Save Card was turned on.
     *
     * The save runs in wp-admin, where WooCommerce has no session, so the change is
     * reported as a WooCommerce admin settings message (shown with "Your settings have
     * been saved"). The storefront notice API is never used here (A6-02): wc_add_notice()
     * would dereference the null session, and wp-admin never prints storefront notices.
     *
     * @param mixed $settings Sanitized WooCommerce settings.
     * @return mixed The settings to store.
     */
    public static function sanitize_saved_settings($settings) {
        if (!is_array($settings)) {
            return $settings;
        }
        $normalized = self::normalize_dependencies($settings);
        if ($normalized['forced_save_card'] && class_exists('WC_Admin_Settings')) {
            \WC_Admin_Settings::add_message(__('Save Card must be enabled when Subscriptions are enabled, so it was turned on.', 'supcheckout'));
        }
        return $normalized['settings'];
    }

    /**
     * Validate/normalize the gateway post data before Woo field processing.
     *
     * The raw WooCommerce checkbox contract is intentionally strict here: an
     * unchecked checkbox is absent, while an enabled checkbox is the exact
     * string "1". Any other present value is malformed and must fail before
     * WooCommerce's generic checkbox validator can normalize it to "yes".
     *
     * @param array $post_data WooCommerce gateway post data.
     * @param string $gateway_id The current gateway id (Keys::gateway_id()); the legacy id by default.
     * @return array{post_data: array, api_key_missing: bool, multimerchant_missing: bool, multimerchant_invalid: bool}
     */
    public static function prepare_post_data(array $post_data, $gateway_id = Keys::GATEWAY_LEGACY) {
        // WC_Settings_API posts plugin_id . gateway id . "_" . field (0b Task 7: the current id).
        $prefix = 'woocommerce_' . $gateway_id . '_';
        $api_key = array_key_exists($prefix . 'api_key', $post_data)
            ? $post_data[$prefix . 'api_key']
            : null;
        $api_key_missing = !is_string($api_key) || trim($api_key) === '';
        $multimerchant_missing = false;
        $multimerchant_invalid = false;

        if (!$api_key_missing) {
            $checkbox_key = $prefix . 'enable_multimerchant';
            $checkbox_present = array_key_exists($checkbox_key, $post_data);

            if ($checkbox_present && $post_data[$checkbox_key] !== '1') {
                // Do not rewrite any submitted allocation value on malformed raw
                // input. The existing gateway save path treats missing/invalid
                // multi-merchant configuration as an atomic save failure.
                $multimerchant_invalid = true;
                $multimerchant_missing = true;
            } elseif ($checkbox_present) {
                $required = array(
                    $prefix . 'iban_number',
                    $prefix . 'cc_charge',
                    $prefix . 'cc_charge_type',
                    $prefix . 'knet_charge',
                    $prefix . 'knet_charge_type',
                );
                foreach ($required as $key) {
                    if (!array_key_exists($key, $post_data)
                        || !is_string($post_data[$key])
                        || $post_data[$key] === ''
                    ) {
                        $multimerchant_missing = true;
                        break;
                    }
                }
                if (!$multimerchant_missing) {
                    $iban = $post_data[$prefix . 'iban_number'];
                    $cc_charge = $post_data[$prefix . 'cc_charge'];
                    $cc_charge_type = $post_data[$prefix . 'cc_charge_type'];
                    $knet_charge = $post_data[$prefix . 'knet_charge'];
                    $knet_charge_type = $post_data[$prefix . 'knet_charge_type'];

                    if (!MultiMerchantContract::is_valid_iban($iban)
                        || !MultiMerchantContract::is_valid_commission_token($cc_charge)
                        || !MultiMerchantContract::is_valid_charge_type($cc_charge_type)
                        || !MultiMerchantContract::is_valid_commission_token($knet_charge)
                        || !MultiMerchantContract::is_valid_charge_type($knet_charge_type)
                    ) {
                        $multimerchant_invalid = true;
                        $multimerchant_missing = true;
                    }
                }
            } else {
                $post_data[$prefix . 'iban_number'] = null;
                $post_data[$prefix . 'cc_charge'] = null;
                $post_data[$prefix . 'cc_charge_type'] = null;
                $post_data[$prefix . 'knet_charge'] = null;
                $post_data[$prefix . 'knet_charge_type'] = null;
            }
        }

        return array(
            'post_data' => $post_data,
            'api_key_missing' => $api_key_missing,
            'multimerchant_missing' => $multimerchant_missing,
            'multimerchant_invalid' => $multimerchant_invalid,
        );
    }

    /**
     * Sanitize the historical JSON-backed presentation field.
     *
     * Runtime Charge allocation continues to use the five legacy scalar
     * settings; this method does not broaden routing to arbitrary rules.
     *
     * @param mixed $value Raw field value.
     * @return string
     */
    public static function sanitize_multimerchant_accounts($value) {
        if (!is_string($value)) {
            return '[]';
        }

        $rules = json_decode(stripslashes($value), true);
        if (!is_array($rules)) {
            return '[]';
        }

        $sanitized_rules = array();
        foreach ($rules as $rule) {
            $sanitized_rules[] = array(
                'iban_number' => sanitize_text_field(isset($rule['iban_number']) ? $rule['iban_number'] : ''),
                'knet_charge' => sanitize_text_field(isset($rule['knet_charge']) ? $rule['knet_charge'] : ''),
                'knet_charge_type' => wc_clean(isset($rule['knet_charge_type']) ? $rule['knet_charge_type'] : ''),
                'cc_charge' => sanitize_text_field(isset($rule['cc_charge']) ? $rule['cc_charge'] : ''),
                'cc_charge_type' => wc_clean(isset($rule['cc_charge_type']) ? $rule['cc_charge_type'] : ''),
            );
        }
        $encoded = json_encode($sanitized_rules);
        return is_string($encoded) ? $encoded : '[]';
    }

    /**
     * Render the inherited single additional-merchant settings row.
     *
     * @param string   $key Field key.
     * @param array    $data WooCommerce field data.
     * @param callable $get_option Gateway option reader.
     * @param string   $gateway_id Gateway ID.
     * @param string   $domain Gateway text domain.
     * @return string
     */
    public static function render_multimerchant($key, array $data, callable $get_option, $gateway_id, $domain) {
        $default = array_key_exists('default', $data) ? $data['default'] : null;
        $settings = call_user_func($get_option, $key, $default);
        $conditions = array(
            'fixed' => __('Fixed', 'supcheckout'),
            'percentage' => __('Percentage', 'supcheckout'),
        );

        ob_start();
        ?>
        <tr valign="top" class="upayments-multimerchant-repeater">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp forminp-<?php echo esc_attr(sanitize_title($data['type'])); ?>">
                <p class="description"><?php echo wp_kses_post($data['description']); ?></p>
                <div id="multimerchant_repeater_container">
                    <table class="widefat wc_input_multimerchant_repeater" cellspacing="0">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('IBAN Number', 'supcheckout'); ?></th>
                                <th><?php esc_html_e('Knet Charge', 'supcheckout'); ?></th>
                                <th><?php esc_html_e('Knet Charge Type', 'supcheckout'); ?></th>
                                <th><?php esc_html_e('CC Charge', 'supcheckout'); ?></th>
                                <th><?php esc_html_e('CC Charge Type', 'supcheckout'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><input type="text" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_iban_number" data-field="iban_number" value="<?php echo esc_attr(call_user_func($get_option, 'iban_number')); ?>" placeholder="<?php esc_html_e('KWK00445...', 'supcheckout'); ?>" style="width: 400px;"/></td>
                                <td><input type="number" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_knet_charge" data-field="knet_charge" value="<?php echo esc_attr(call_user_func($get_option, 'knet_charge')); ?>" placeholder="<?php esc_html_e('0.000', 'supcheckout'); ?>" min="0.000" max="10.000" step="0.010"/></td>
                                <td>
                                    <select data-field="knet_charge_type" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_knet_charge_type">
                                        <option value=""><?php esc_html_e('Select', 'supcheckout'); ?></option>
                                        <?php foreach ($conditions as $value => $label) : ?>
                                            <option value="<?php echo esc_attr($value); ?>" <?php selected($value, call_user_func($get_option, 'knet_charge_type')); ?>><?php echo esc_html($label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="number" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_cc_charge" data-field="cc_charge" value="<?php echo esc_attr(call_user_func($get_option, 'cc_charge')); ?>" placeholder="<?php esc_html_e('0.000', 'supcheckout'); ?>" min="0.000" max="10.000" step="0.010"/></td>
                                <td>
                                    <select data-field="cc_charge_type" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_cc_charge_type">
                                        <option value=""><?php esc_html_e('Select', 'supcheckout'); ?></option>
                                        <?php foreach ($conditions as $value => $label) : ?>
                                            <option value="<?php echo esc_attr($value); ?>" <?php selected($value, call_user_func($get_option, 'cc_charge_type')); ?>><?php echo esc_html($label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <input type="hidden" name="woocommerce_<?php echo esc_attr($gateway_id); ?>_<?php echo esc_attr($key); ?>" id="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($settings); ?>" />
            </td>
        </tr>
        <?php
        $output = ob_get_clean();
        return is_string($output) ? $output : '';
    }

    /**
     * Enqueue the inherited settings-page assets behind explicit page checks.
     *
     * @param string $plugin_url Plugin base URL.
     * @param string $gateway_id Gateway ID.
     * @param array  $query Request query.
     * @param string $screen_id Current screen ID.
     * @return void
     */
    public static function enqueue_admin_assets($plugin_url, $gateway_id, array $query, $screen_id) {
        $is_gateway_settings = $screen_id === 'woocommerce_page_wc-settings'
            && isset($query['page'], $query['tab'], $query['section'])
            && $query['page'] === 'wc-settings'
            && $query['tab'] === 'checkout'
            && $query['section'] === $gateway_id;

        if (!$is_gateway_settings) {
            return;
        }

        wp_enqueue_style(
            'upayments-multimerchant-style',
            $plugin_url . 'assets/css/admin-style.css',
            array(),
            \Simplixi\SUPCheckout\Release\Identity::VERSION
        );
        wp_enqueue_script(
            'upayments-admin-logic',
            $plugin_url . 'assets/js/admin-settings.js',
            array('jquery'),
            \Simplixi\SUPCheckout\Release\Identity::VERSION,
            true
        );

        $hidden_compatibility_rows = implode(', ', array(
            '.woocommerce table.form-table tr:has(#woocommerce_' . $gateway_id . '_iban_number)',
            '.woocommerce table.form-table tr:has(#woocommerce_' . $gateway_id . '_cc_charge)',
            '.woocommerce table.form-table tr:has(#woocommerce_' . $gateway_id . '_cc_charge_type)',
            '.woocommerce table.form-table tr:has(#woocommerce_' . $gateway_id . '_knet_charge)',
            '.woocommerce table.form-table tr:has(#woocommerce_' . $gateway_id . '_knet_charge_type)',
        ));
        wp_add_inline_style(
            'woocommerce_admin_styles',
            '.upayments-disabled-setting { opacity: 0.5; pointer-events: none; } '
                . $hidden_compatibility_rows . ' { display: none; }'
        );
    }
}
