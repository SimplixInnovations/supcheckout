<?php

namespace Simplixi\SUPCheckout\Provider;

use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * Merchant-facing diagnosis for UPayments request signing.
 *
 * - A request that cannot be signed is never sent. The cause is a missing Secret Key
 *   (HMAC), which the admin notice derives from the saved settings, so nothing is
 *   stored; refused() writes one log line.
 * - A 401 INVALID_SIGNATURE answer (wrong secret, or a server clock outside the
 *   provider's 60-second window) is recorded once in REJECTED_OPTION (time and the
 *   observed clock skew, never a value from the request) and shown as an admin notice
 *   for a day, or until the gateway settings are saved.
 * - observe() also compares each response's Date header with the local clock; the last
 *   skew is kept in memory only, for the setup checks.
 *
 * Nothing here ever reads, logs or stores the secret, the API key, a signature or a body.
 */
final class SigningDiagnostics {
    /** Non-autoloaded option holding the last signature refusal: array{at:int, clock_skew:int|null}. */
    public const REJECTED_OPTION = 'supcheckout_signature_rejected_v1';
    /** How long a recorded refusal is shown. */
    public const REJECTION_NOTICE_TTL = 86400;
    /** The provider accepts a signature for 60 seconds; warn well inside that. */
    public const CLOCK_SKEW_WARN_SECONDS = 30;

    /** Fixed cause codes for order notes, logs and results; never a request value. */
    public const REASON_SECRET_MISSING = 'secret_missing';
    public const REASON_UNSIGNABLE_REQUEST = 'unsignable_request';
    public const REASON_SIGNATURE_REJECTED = 'signature_rejected';

    private const LOG_SOURCE = 'supcheckout-signing';

    /** @var int|null Seconds the local clock is ahead (+) or behind (-) UPayments, from the last response. */
    private static $last_clock_skew = null;

    /**
     * Hooks: the admin notice, and clearing a recorded refusal on any write of a gateway
     * settings option (the settings screen, the WooCommerce REST API, WP-CLI or the
     * takeover copy), since the merchant has then acted on it. A save that changes
     * nothing writes nothing, so the diagnosis stays while it is still true.
     *
     * @return void
     */
    public static function register() {
        add_action('admin_notices', array(self::class, 'render_notice'));
        foreach (Keys::all_settings_option_names() as $option) {
            add_action('update_option_' . $option, array(self::class, 'clear_rejection'), 10, 0);
            add_action('add_option_' . $option, array(self::class, 'clear_rejection'), 10, 0);
        }
    }

    /**
     * The request was not sent because it could not be signed.
     *
     * @param string $reason REASON_SECRET_MISSING or REASON_UNSIGNABLE_REQUEST.
     * @return void
     */
    public static function refused($reason = self::REASON_SECRET_MISSING) {
        if ($reason === self::REASON_SECRET_MISSING) {
            self::log('error', self::reason_prefix(self::REASON_SECRET_MISSING) . self::missing_secret_message());
            return;
        }
        self::log('error', self::reason_prefix(self::REASON_UNSIGNABLE_REQUEST) . self::unsignable_message());
    }

    /**
     * Why a request got no signature: no secret resolved, or the URL has no signable path.
     *
     * @param string|null $secret The resolved secret, or null.
     * @return string REASON_SECRET_MISSING or REASON_UNSIGNABLE_REQUEST.
     */
    public static function refusal_reason($secret) {
        return $secret === null ? self::REASON_SECRET_MISSING : self::REASON_UNSIGNABLE_REQUEST;
    }

    /**
     * Inspect one provider response: record the clock skew, and a signature refusal.
     *
     * @param int   $http_status Response status.
     * @param mixed $body        Raw response body (only searched for the error code).
     * @param mixed $date_header Response Date header.
     * @param int|null $now      Local Unix time; time() when null.
     * @param bool  $record      Store and log a refusal; false for read-only probes.
     * @return bool True when the response is a 401 INVALID_SIGNATURE.
     */
    public static function observe($http_status, $body, $date_header, $now = null, $record = true) {
        $now = $now === null ? time() : (int) $now;
        $skew = self::clock_skew($date_header, $now);
        if ($skew !== null) {
            self::$last_clock_skew = $skew;
        }
        if (!RequestSigner::is_signature_rejection((int) $http_status, $body)) {
            return false;
        }
        if (!$record) {
            return true;
        }
        if (function_exists('update_option')) {
            update_option(self::REJECTED_OPTION, array('at' => $now, 'clock_skew' => $skew), false);
        }
        self::log('error', self::reason_prefix(self::REASON_SIGNATURE_REJECTED) . self::rejected_message());
        return true;
    }

    /**
     * The Date header of a WordPress HTTP API response, or ''.
     *
     * @param mixed $response wp_remote_*() result.
     * @return string
     */
    public static function response_date($response) {
        if (function_exists('wp_remote_retrieve_header')) {
            $value = wp_remote_retrieve_header($response, 'date');
            return is_string($value) ? $value : '';
        }
        if (!function_exists('wp_remote_retrieve_headers')) {
            return '';
        }
        $headers = wp_remote_retrieve_headers($response);
        if (!is_array($headers)) {
            return '';
        }
        foreach ($headers as $name => $value) {
            if (is_string($name) && strtolower($name) === 'date' && is_string($value)) {
                return $value;
            }
        }
        return '';
    }

    /**
     * @param mixed $date_header HTTP Date value.
     * @param int   $now         Local Unix time.
     * @return int|null Local time minus provider time, or null when the header is unusable.
     */
    public static function clock_skew($date_header, $now) {
        if (!is_string($date_header) || trim($date_header) === '') {
            return null;
        }
        $provider = strtotime($date_header);
        return $provider === false ? null : (int) $now - $provider;
    }

    /** @return int|null The skew seen on the last provider response in this request. */
    public static function last_clock_skew() {
        return self::$last_clock_skew;
    }

    /** @return void Forget the in-memory skew (tests and long-running workers). */
    public static function reset() {
        self::$last_clock_skew = null;
    }

    /** @return void Gateway settings were saved: the merchant has acted on the notice. */
    public static function clear_rejection() {
        if (function_exists('delete_option')) {
            delete_option(self::REJECTED_OPTION);
            WebhookDiagnostics::forget_failures();
        }
    }

    /**
     * `admin_notices`: shown to store managers on WooCommerce and plugin screens.
     *
     * @return void
     */
    public static function render_notice() {
        if (!function_exists('current_user_can') || !current_user_can('manage_woocommerce') || !self::is_store_admin_screen()) {
            return;
        }
        $settings = Keys::get_settings(array());
        $rejection = function_exists('get_option') ? get_option(self::REJECTED_OPTION, null) : null;
        echo self::notice_html(is_array($settings) ? $settings : array(), $rejection, time()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_html() escapes every part.
    }

    /**
     * @param array<string, mixed> $settings  Gateway settings.
     * @param mixed                $rejection REJECTED_OPTION value.
     * @param int                  $now       Unix time.
     * @return string Escaped notice markup, or ''.
     */
    public static function notice_html(array $settings, $rejection, $now) {
        $enabled = !isset($settings['enabled']) || $settings['enabled'] === 'yes';
        $has_key = isset($settings['api_key']) && is_string($settings['api_key']) && trim($settings['api_key']) !== '';
        if (!$enabled || !$has_key) {
            return '';
        }
        if (SigningSecret::source_for_settings($settings) === SigningSecret::MISSING) {
            return '<div class="notice notice-error"><p><strong>'
                . esc_html__('UPayments payments are blocked.', 'supcheckout')
                . '</strong> ' . esc_html(self::missing_secret_message()) . '</p></div>';
        }
        if (is_array($rejection) && isset($rejection['at']) && is_int($rejection['at'])
            && $rejection['at'] > (int) $now - self::REJECTION_NOTICE_TTL
        ) {
            return '<div class="notice notice-error"><p><strong>'
                . esc_html__('UPayments rejected the request signature.', 'supcheckout')
                . '</strong> ' . esc_html(self::rejected_message()) . '</p></div>';
        }
        return '';
    }

    /** @return string Unescaped. */
    public static function missing_secret_message() {
        return __('Every UPayments request must be signed, and no Secret Key (HMAC) is saved, so SUPCheckout sends no request and checkout fails. Enter your Secret Key (HMAC) from the UPayments dashboard → Payment Gateway Details → Merchant API Detail in the gateway settings.', 'supcheckout');
    }

    /** @return string Unescaped. */
    public static function unsignable_message() {
        return __('A UPayments request was not sent because its address is not a UPayments API address that can be signed. No order was marked paid or failed because of it.', 'supcheckout');
    }

    /** @return string Unescaped. */
    public static function rejected_message() {
        return __('Signature rejected: check the Secret Key (HMAC) in the gateway settings and the server clock (UPayments accepts a signature for 60 seconds). No order was marked paid or failed because of it. Saving the gateway settings dismisses this notice.', 'supcheckout');
    }

    /**
     * @param string $reason A REASON_* constant.
     * @return string
     */
    private static function reason_prefix($reason) {
        return '[reason=' . $reason . '] ';
    }

    /**
     * @param string $level   Logger level.
     * @param string $message Message; never a credential.
     * @return void
     */
    private static function log($level, $message) {
        if (!function_exists('wc_get_logger')) {
            return;
        }
        $logger = wc_get_logger();
        if (is_object($logger) && is_callable(array($logger, $level))) {
            $logger->{$level}($message, array('source' => self::LOG_SOURCE));
        }
    }

    /** @return bool A WooCommerce or plugins screen. */
    private static function is_store_admin_screen() {
        if (!function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        // @phpstan-ignore isset.property (the global current screen can be any object another plugin set, so a missing id must read as no screen)
        $screen_id = is_object($screen) && isset($screen->id) ? $screen->id : null;
        if (!is_string($screen_id)) {
            return false;
        }
        if ($screen_id === 'plugins') {
            return true;
        }
        return function_exists('wc_get_screen_ids') && in_array($screen_id, (array) wc_get_screen_ids(), true);
    }

    private function __construct() {}
}
