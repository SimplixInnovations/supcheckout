<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * Payment checks that UPayments never answered because of the saved credentials: the API key
 * or the Secret Key (HMAC) is missing or wrong. Such a check is not a check, so it must not
 * use up an order's place in the hourly sweep, a queued track's runs or a lookup's runs, and
 * the open orders are checked again soon after working credentials are saved.
 */
final class CredentialRecheck {
    /** StatusVerifier reasons that say nothing about the payment asked about. */
    public const REASONS = array('credentials_missing', 'signing_secret_missing', 'signing_unsignable', 'signature_rejected');

    /** @return void */
    public static function register() {
        foreach (Keys::all_settings_option_names() as $option) {
            add_action('update_option_' . $option, array(self::class, 'settings_updated'), 10, 3);
            add_action('add_option_' . $option, array(self::class, 'settings_added'), 10, 2);
        }
    }

    /**
     * @param mixed $outcome PaymentLifecycle outcome, or null when no check was made.
     * @return bool Whether the credentials are why UPayments did not answer.
     */
    public static function is_blocked($outcome) {
        return is_array($outcome) && isset($outcome['reason']) && in_array($outcome['reason'], self::REASONS, true);
    }

    /**
     * @param mixed $gateway The active gateway, or null when it is not loaded.
     * @return bool Whether a request can be sent and signed at all.
     */
    public static function gateway_can_ask($gateway) {
        return is_object($gateway) && isset($gateway->apiKey) && method_exists($gateway, 'getMode')
            && self::can_ask($gateway->apiKey, isset($gateway->hmacSecret) ? $gateway->hmacSecret : null, $gateway->getMode() === true);
    }

    private static function can_ask($api_key, $secret, $sandbox) {
        return is_string($api_key) && trim($api_key) !== '' && SigningSecret::resolve($secret, $api_key, $sandbox) !== null;
    }

    /**
     * Gives an order its earlier sweep time back after a blocked check, on a fresh read: what a
     * callback changed during the request stays, and so does the time of a later sweep.
     *
     * @param int    $order_id WooCommerce order ID.
     * @param string $meta_key The sweep time's meta key.
     * @param int    $written  The time this sweep wrote.
     * @param mixed  $earlier  The value before that; '' when there was none.
     * @return void
     */
    public static function restore_sweep_time($order_id, $meta_key, $written, $earlier) {
        $order = wc_get_order($order_id);
        if (!is_object($order) || (int) $order->get_meta($meta_key) !== $written) {
            return;
        }
        if ((string) $earlier === '') {
            $order->delete_meta_data($meta_key);
        } else {
            $order->update_meta_data($meta_key, $earlier);
        }
        $order->save();
    }

    /**
     * `add_option_{name}`.
     *
     * @param string $option Option name.
     * @param mixed  $value  Saved settings.
     * @return void
     */
    public static function settings_added($option, $value) {
        self::settings_updated(array(), $value, $option);
    }

    /**
     * `update_option_{name}`: schedules one check when the API key, the Secret Key (HMAC) or
     * the mode really changed to a set that can be used. Only the option the gateway reads
     * now counts, so the takeover's copy of the same settings starts nothing. The values are
     * only compared here, never stored or logged, and no request is sent during the save.
     *
     * @param mixed  $old    Settings before.
     * @param mixed  $new    Saved settings.
     * @param string $option Option name.
     * @return void
     */
    public static function settings_updated($old, $new, $option) {
        if ($option !== Keys::settings_option_names()[0]) {
            return;
        }
        $credentials = self::credentials($new);
        if ($credentials !== self::credentials($old) && self::can_ask(...$credentials)) {
            ReconciliationSweep::schedule_credential_check();
        }
    }

    /** @return array{0:string,1:string,2:bool} API key, Secret Key (HMAC) and test mode. */
    private static function credentials($settings) {
        $settings = is_array($settings) ? $settings : array();
        $api_key = isset($settings['api_key']) && is_string($settings['api_key']) ? trim($settings['api_key']) : '';
        $secret = isset($settings[SigningSecret::SETTING]) ? $settings[SigningSecret::SETTING] : null;
        return array($api_key, SigningSecret::normalize($secret), isset($settings['test_mode']) && $settings['test_mode'] === 'yes');
    }

    private function __construct() {}
}
