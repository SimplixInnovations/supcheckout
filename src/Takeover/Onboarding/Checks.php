<?php

namespace Simplixi\SUPCheckout\Takeover\Onboarding;

use Simplixi\SUPCheckout\Admin\GatewaySettings;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Preflight;

defined('ABSPATH') || exit;

/**
 * The check builders SelfTest and SetupChecks share (Sub-project 0c Task 5).
 *
 * Check: array{id: string, result: 'pass'|'warn'|'fail'|'skipped'|'deferred', code: ?string,
 * message: string (translatable), data: array}. Data holds counts, names, modes and
 * currencies, never a value, a key or a token. Every builder only reads: the provider
 * probe and the loopback GETs go through Preflight's seams and Environment, and WooCommerce
 * Multilingual settings are reported, never changed.
 *
 * Report: array{ok: bool, ran_at: int, checks: list<check>}, where ok is true when no check
 * failed (a warning, a skipped or a deferred check never fails a report).
 */
final class Checks {
    public const PASS = 'pass';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const SKIPPED = 'skipped';
    public const DEFERRED = 'deferred';

    public const WCML_SETTINGS_OPTION = '_wcml_settings';
    public const WCML_LOCATION_OPTION_PREFIX = 'wcml_payment_gateway_';
    private const WCML_MULTI_CURRENCY = 2;
    /** WooCommerce's price decimals option and its default (wc_get_price_decimals()). */
    private const PRICE_DECIMALS_OPTION = 'woocommerce_price_num_decimals';
    private const PRICE_DECIMALS_DEFAULT = 2;
    /** WCML's WPML String Translation context for gateway texts (WCML_WC_Gateways::STRINGS_CONTEXT). */
    private const WPML_GATEWAY_CONTEXT = 'admin_texts_woocommerce_gateways';
    /** WPML's ICL_TM_COMPLETE string translation status. */
    private const WPML_STATUS_COMPLETE = 10;
    /** Rows read from WPML String Translation at most: 3 texts x 2 IDs x 33 languages. */
    private const WPML_ROWS_LIMIT = 200;

    /**
     * @param string               $id      Check ID.
     * @param string               $result  One of the result constants.
     * @param string|null          $code    Stable code, or null.
     * @param string               $message Translated message.
     * @param array<string, mixed> $data    Counts, names and flags; never values.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function check($id, $result, $code, $message, array $data = array()) {
        return array('id' => $id, 'result' => $result, 'code' => $code, 'message' => $message, 'data' => $data);
    }

    /**
     * @param list<array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}> $checks Checks.
     * @param int                                                                                              $now    Unix time.
     * @return array{ok:bool, ran_at:int, checks:list<array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}>}
     */
    public static function report(array $checks, $now) {
        $ok = true;
        foreach ($checks as $check) {
            if ($check['result'] === self::FAIL) {
                $ok = false;
            }
        }
        return array('ok' => $ok, 'ran_at' => (int) $now, 'checks' => $checks);
    }

    /**
     * The settings the gateway itself uses in the current takeover state: the first name of
     * Keys::settings_option_names(), which is the option WooCommerce builds from
     * Keys::gateway_id(). A leftover under any other name is not read: the gateway does not
     * use it either.
     *
     * @param Environment $env Environment.
     * @return array<string, mixed> The saved gateway settings; the key is only ever passed on to the probe.
     */
    public static function settings(Environment $env) {
        $settings = $env->option(Keys::settings_option_names()[0], array());
        return is_array($settings) ? $settings : array();
    }

    /**
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Findings.
     * @param string                                                                              $code     Finding code.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function finding(array $findings, $code) {
        foreach ($findings as $finding) {
            if ($finding['code'] === $code) {
                return $finding;
            }
        }
        return null;
    }

    /**
     * The credential check from Preflight::credential_findings(). A cooldown is a warning,
     * never a failure: UPayments allows one availability request per minute and a verdict
     * was not reached.
     *
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Credential findings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function credential(array $findings) {
        $unverified = self::finding($findings, Preflight::CREDENTIAL_UNVERIFIED);
        if ($unverified === null) {
            $mode = self::finding($findings, Preflight::ACCOUNT_MODE);
            $data = $mode === null ? array() : $mode['data'];
            return self::check('credential', self::PASS, null, __('UPayments accepted the saved API key.', 'supcheckout'), array(
                'mode' => isset($data['mode']) ? $data['mode'] : 'unknown',
                'methods' => isset($data['methods']) ? $data['methods'] : array(),
                'test_mode' => isset($data['test_mode']) ? $data['test_mode'] === true : false,
            ));
        }
        if (isset($unverified['data']['reason']) && $unverified['data']['reason'] === 'cooldown') {
            return self::check('credential', self::WARN, 'cooldown', $unverified['message'], $unverified['data']);
        }
        if (isset($unverified['data']['reason']) && $unverified['data']['reason'] === 'secret_missing') {
            // Not judged: nothing is sent without a signature; hmac_secret fails instead.
            return self::check('credential', self::SKIPPED, 'secret_missing', $unverified['message'], $unverified['data']);
        }
        return self::check('credential', self::FAIL, Preflight::CREDENTIAL_UNVERIFIED, $unverified['message'], $unverified['data']);
    }

    /**
     * UPayments request signing: whether a Secret Key (HMAC) signs every request. Fails
     * when none resolves (live mode, or test mode with a key other than the documented
     * public sandbox key), since nothing is then sent, and when this run's credential
     * probe was refused for its signature; passes on a saved secret or on the public
     * sandbox default otherwise. The data names the source, never the secret.
     *
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Credential findings.
     * @param array<string, mixed>                                                                $settings Gateway settings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function hmac_secret(array $findings, array $settings) {
        $missing = self::finding($findings, Preflight::HMAC_SECRET_MISSING);
        if ($missing !== null) {
            return self::check('hmac_secret', self::FAIL, Preflight::HMAC_SECRET_MISSING, $missing['message'], $missing['data']);
        }
        $source = SigningSecret::source_for_settings($settings);
        $test_mode = isset($settings['test_mode']) && $settings['test_mode'] === 'yes';
        $unverified = self::finding($findings, Preflight::CREDENTIAL_UNVERIFIED);
        if ($unverified !== null && isset($unverified['data']['reason']) && $unverified['data']['reason'] === SigningDiagnostics::REASON_SIGNATURE_REJECTED) {
            // This run's probe was signed with that secret and UPayments refused the signature.
            return self::check('hmac_secret', self::FAIL, SigningDiagnostics::REASON_SIGNATURE_REJECTED, $unverified['message'], array(
                'test_mode' => $test_mode,
                'source' => $source,
                'reason' => SigningDiagnostics::REASON_SIGNATURE_REJECTED,
            ));
        }
        $message = $source === SigningSecret::PUBLIC_SANDBOX
            ? __('Requests are signed with the public UPayments sandbox Secret Key (HMAC) that belongs to the public sandbox API key.', 'supcheckout')
            : __('A Secret Key (HMAC) is saved, so every UPayments request is signed.', 'supcheckout');
        return self::check('hmac_secret', self::PASS, null, $message, array('test_mode' => $test_mode, 'source' => $source));
    }

    /**
     * UPayments accepts a signature for 60 seconds. The skew is the difference between
     * the local clock and the Date header of the provider response the credential probe
     * received in this run (SigningDiagnostics::observe()); no probe answer, no verdict.
     *
     * @param int|null $skew Local time minus provider time, in seconds.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function clock_skew($skew) {
        if (!is_int($skew)) {
            return self::check('clock_skew', self::SKIPPED, 'clock_unchecked',
                __('The server clock was not compared with UPayments because no UPayments answer arrived.', 'supcheckout'));
        }
        $data = array('skew_seconds' => $skew, 'limit_seconds' => SigningDiagnostics::CLOCK_SKEW_WARN_SECONDS);
        if (abs($skew) > SigningDiagnostics::CLOCK_SKEW_WARN_SECONDS) {
            return self::check('clock_skew', self::WARN, 'clock_skew',
                /* translators: %d: seconds between the server clock and the UPayments clock. */
                sprintf(__('The server clock differs from UPayments by %d seconds. UPayments rejects a request signature older than 60 seconds; synchronise the server clock (NTP).', 'supcheckout'), abs($skew)),
                $data);
        }
        return self::check('clock_skew', self::PASS, null, __('The server clock agrees with UPayments.', 'supcheckout'), $data);
    }

    /**
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Credential findings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function account_mode(array $findings) {
        $mode = self::finding($findings, Preflight::ACCOUNT_MODE);
        $data = $mode === null ? array() : $mode['data'];
        if ($mode === null || !isset($data['mode']) || $data['mode'] === 'unknown') {
            return self::check('account_mode', self::SKIPPED, 'account_mode_unknown',
                __('The UPayments account mode is unknown until the API key is verified.', 'supcheckout'), $data);
        }
        return self::check('account_mode', self::PASS, null, $mode['message'], $data);
    }

    /**
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Callback findings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function callback_reachable(array $findings) {
        $unreachable = self::finding($findings, Preflight::CALLBACK_UNREACHABLE);
        if ($unreachable !== null) {
            return self::check('callback_reachable', self::FAIL, Preflight::CALLBACK_UNREACHABLE, $unreachable['message'], $unreachable['data']);
        }
        return self::check('callback_reachable', self::PASS, null, __('The payment callback address answered a test request.', 'supcheckout'));
    }

    /**
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Callback findings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function cache_exclusion(array $findings) {
        $missing = self::finding($findings, Preflight::CACHE_EXCLUSION_MISSING);
        if ($missing !== null) {
            return self::check('cache_exclusion', self::WARN, Preflight::CACHE_EXCLUSION_MISSING, $missing['message'], $missing['data']);
        }
        return self::check('cache_exclusion', self::PASS, null, __('No cache answered the payment callback test request.', 'supcheckout'));
    }

    /**
     * Signed UPayments notifications (WebhookDiagnostics). Information, never a failure:
     * payments are confirmed by the authenticated status check, signed or not. A counted
     * notification had its status check accepted, so its text never sends the merchant to the
     * Secret Key. While our own requests are not accepted, payments are affected, and only the
     * Secret Key (HMAC) check and its notice speak. The API key can be refused at the same
     * time (the credential check), so every text speaks only for the signature.
     *
     * @param Environment                                                                         $env      Environment.
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Credential findings of this run.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function webhook_signature(Environment $env, array $findings) {
        $status = WebhookDiagnostics::status($env->option(WebhookDiagnostics::OPTION, null), $env->now());
        $refused_at = self::own_requests_refused_at($env, $findings, $status['last_at']);
        if ($refused_at !== null && $refused_at <= $env->now() - SigningDiagnostics::REJECTION_NOTICE_TTL) {
            return self::check('webhook_signature', self::SKIPPED, 'own_requests_unknown', sprintf(
                /* translators: %s: date and time in UTC, for example 2026-12-23 14:05. */
                __('UPayments refused the signature of a request from SUPCheckout on %s UTC, and this check does not know whether it accepts them now. Notification signatures can be judged once it does.', 'supcheckout'),
                gmdate('Y-m-d H:i', $refused_at)
            ));
        }
        if ($refused_at !== null) {
            return self::check('webhook_signature', self::SKIPPED, 'own_requests_first',
                __('Notification signatures can be judged only while UPayments accepts the requests SUPCheckout sends. See the Secret Key (HMAC) check and any notice about a rejected signature.', 'supcheckout'));
        }
        if ($status['unconfirmed']) {
            return self::check('webhook_signature', self::WARN, 'webhook_signature_unconfirmed',
                __('The signature of recent payment notifications could not be confirmed. The Secret Key (HMAC) SUPCheckout uses works: UPayments accepted it when SUPCheckout checked these payments. This warning alone needs no change for payments to work. A proxy or firewall that changes the address or content of a request can be the cause.', 'supcheckout'),
                array('last_valid_at' => $status['valid_at'] > 0 ? $status['valid_at'] : null, 'reason' => $status['reason']));
        }
        $unknown_format = $status['unknown_format']
            ? __('A notification arrived with a signature in a format SUPCheckout does not know yet. This does not affect payments.', 'supcheckout')
            : '';
        if ($status['valid_at'] === 0 && $unknown_format !== '') {
            return self::check('webhook_signature', self::SKIPPED, 'signature_format_unknown', $unknown_format);
        }
        if ($status['valid_at'] === 0) {
            return self::check('webhook_signature', self::SKIPPED, 'no_signed_notification',
                __('No UPayments notification with a confirmed signature has been seen yet. This is only information; there is nothing to do.', 'supcheckout'));
        }
        /* translators: %s: date and time in UTC, for example 2026-12-23 14:05. */
        $message = sprintf(__('The last UPayments notification with a valid signature arrived on %s UTC.', 'supcheckout'), gmdate('Y-m-d H:i', $status['valid_at']));
        $data = array('last_valid_at' => $status['valid_at']);
        if ($unknown_format !== '') {
            // Anyone can send an odd signature: it never replaces the last valid time.
            $message .= ' ' . $unknown_format;
            $data['unknown_format'] = true;
        }
        return self::check('webhook_signature', self::PASS, null, $message, $data);
    }

    /**
     * When SUPCheckout's own requests were last known to be unsigned or refused. The probe of
     * this run decides; when it reached no verdict, a refusal later than the last recorded
     * notification does, and may be an old one.
     *
     * @param Environment                                                                         $env      Environment.
     * @param list<array{severity:string, code:string, message:string, data:array<string,mixed>}> $findings Credential findings of this run.
     * @param int                                                                                 $last_at  Time of the last recorded notification, or 0.
     * @return int|null Unix time; null when they are accepted, or nothing is known against it.
     */
    private static function own_requests_refused_at(Environment $env, array $findings, $last_at) {
        if (self::finding($findings, Preflight::HMAC_SECRET_MISSING) !== null) {
            return $env->now();
        }
        $unverified = self::finding($findings, Preflight::CREDENTIAL_UNVERIFIED);
        if ($unverified === null) {
            return null;
        }
        if (isset($unverified['data']['reason']) && $unverified['data']['reason'] === SigningDiagnostics::REASON_SIGNATURE_REJECTED) {
            return $env->now();
        }
        $refusal = $env->option(SigningDiagnostics::REJECTED_OPTION, null);
        return is_array($refusal) && isset($refusal['at']) && is_int($refusal['at']) && $refusal['at'] > $last_at ? $refusal['at'] : null;
    }

    /**
     * Whether the store currency is one UPayments supports.
     *
     * @param string      $id  Check ID.
     * @param Environment $env Environment.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function store_currency($id, Environment $env) {
        $supported = GatewaySettings::supported_currencies();
        if (in_array($env->currency(), $supported, true)) {
            return self::check($id, self::PASS, null, __('The store currency is supported by UPayments.', 'supcheckout'),
                array('currency' => $env->currency()));
        }
        return self::check($id, self::FAIL, Preflight::CURRENCY_UNSUPPORTED,
            __('The store currency is not supported by UPayments. Switch the store to a supported currency first.', 'supcheckout'),
            array('currency' => $env->currency(), 'supported' => $supported));
    }

    /**
     * Secondary WooCommerce Multilingual currencies outside UPayments' list, and (A4-10) a
     * fixed multi-merchant charge while multi-currency is on, reported only when the store
     * currency itself passed. Report-only: it never fails and never writes.
     *
     * @param Environment $env Environment.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function currency(Environment $env) {
        $store = self::store_currency('currency', $env);
        if ($store['result'] !== self::PASS) {
            return $store;
        }
        $wcml = self::wcml($env);
        $others = array();
        if ($wcml['multi_currency']) {
            foreach ($wcml['currencies'] as $currency) {
                if ($currency['code'] !== $env->currency()) {
                    $others[] = $currency['code'];
                }
            }
        }
        $unsupported = array_values(array_diff($others, GatewaySettings::supported_currencies()));

        $warnings = array();
        if ($unsupported !== array()) {
            $warnings[] = self::check('currency', self::WARN, 'wcml_currency_unsupported',
                __('A WooCommerce Multilingual secondary currency is not supported by UPayments. Orders in it cannot be paid with SUPCheckout; SUPCheckout does not change the multicurrency settings.', 'supcheckout'),
                array(
                    'currency' => $env->currency(),
                    'unsupported' => array_slice($unsupported, 0, Bounded::LIST_LIMIT),
                    'truncated' => count($unsupported) > Bounded::LIST_LIMIT,
                ));
        }
        $fixed = $others === array() ? array() : self::fixed_multimerchant_charges(self::settings($env));
        if ($fixed !== array()) {
            $warnings[] = self::check('currency', self::WARN, 'multimerchant_fixed_charge_multicurrency',
                __('A multi-merchant charge is a fixed amount and WooCommerce Multilingual multi-currency is on. The fixed amount is sent in the currency of each order, without conversion, so the commission differs by the exchange rate in another currency. Use a percentage charge, or check the amounts for each currency; SUPCheckout does not change the settings.', 'supcheckout'),
                array(
                    'currency' => $env->currency(),
                    'fixed_charges' => $fixed,
                    'other_currencies' => array_slice($others, 0, Bounded::LIST_LIMIT),
                    'other_currencies_truncated' => count($others) > Bounded::LIST_LIMIT,
                ));
        }
        return $warnings === array() ? $store : self::combined($warnings);
    }

    /**
     * @param array<string, mixed> $settings Gateway settings.
     * @return list<string> The multi-merchant charges ('knet', 'cc') set to a non-zero fixed amount.
     */
    private static function fixed_multimerchant_charges(array $settings) {
        if (!isset($settings['enable_multimerchant']) || $settings['enable_multimerchant'] !== 'yes') {
            return array();
        }
        $fixed = array();
        foreach (array('knet', 'cc') as $charge) {
            $type = isset($settings[$charge . '_charge_type']) ? $settings[$charge . '_charge_type'] : null;
            $amount = isset($settings[$charge . '_charge']) ? $settings[$charge . '_charge'] : null;
            if ($type === 'fixed' && is_string($amount) && is_numeric($amount) && (float) $amount > 0) {
                $fixed[] = $charge;
            }
        }
        return $fixed;
    }

    /**
     * One check from one or more warnings of the same check: the first warning's code,
     * message and data lead; `codes` and `messages` list every warning's code and full message,
     * so none is hidden. Each message stays a separate string, so the report bounding
     * (Bounded::STRING_LIMIT per string) never cuts one off.
     *
     * @param non-empty-list<array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}> $warnings Warnings.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    private static function combined(array $warnings) {
        $data = array();
        foreach ($warnings as $warning) {
            $data += $warning['data'];
        }
        $data['codes'] = array_column($warnings, 'code');
        $data['messages'] = array_column($warnings, 'message');
        return self::check($warnings[0]['id'], self::WARN, $warnings[0]['code'], $warnings[0]['message'], $data);
    }

    /**
     * Report-only: warns when the store currency, or a WooCommerce Multilingual currency
     * while multi-currency is on, shows more price decimals than its ISO 4217 minor units.
     * Checkout refuses such an amount before the Charge, so this catches the setting
     * first. Unsupported currencies and unreadable decimals are left to the currency and
     * multilingual checks. It never fails and never writes.
     *
     * @param Environment $env Environment.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function currency_decimals(Environment $env) {
        $configured = array();
        $store = self::decimals_value($env->option(self::PRICE_DECIMALS_OPTION, self::PRICE_DECIMALS_DEFAULT));
        if ($store !== null) {
            $configured[] = array($env->currency(), $store);
        }
        $raw = $env->option(self::WCML_SETTINGS_OPTION, null);
        if (is_array($raw) && isset($raw['enable_multi_currency'], $raw['currency_options'])
            && $raw['enable_multi_currency'] === self::WCML_MULTI_CURRENCY && is_array($raw['currency_options'])
        ) {
            foreach ($raw['currency_options'] as $code => $entry) {
                $decimals = is_array($entry) && isset($entry['num_decimals']) ? self::decimals_value($entry['num_decimals']) : null;
                if ($decimals !== null) {
                    $configured[] = array((string) $code, $decimals);
                }
            }
        }

        $mismatches = array();
        foreach ($configured as $pair) {
            $allowed = GatewaySettings::currency_minor_units($pair[0]);
            if ($allowed !== null && $pair[1] > $allowed && !isset($mismatches[$pair[0]])) {
                $mismatches[$pair[0]] = array('currency' => $pair[0], 'decimals' => $pair[1], 'allowed' => $allowed);
            }
        }
        if ($mismatches === array()) {
            return self::check('currency_decimals', self::PASS, null,
                __('Every supported currency shows no more decimals than it allows.', 'supcheckout'));
        }

        $list = array_values($mismatches);
        $first = $list[0];
        return self::check('currency_decimals', self::WARN, 'currency_decimals_exceed_minor_units',
            sprintf(
                /* translators: 1: ISO 4217 currency code, 2: configured price decimals, 3: decimals the currency allows. */
                __('%1$s is set to %2$d price decimals but allows only %3$d. SUPCheckout refuses a payment whose total uses the extra decimals, before UPayments is called. Set each listed currency to its allowed decimals in the WooCommerce or WooCommerce Multilingual currency settings; SUPCheckout does not change them.', 'supcheckout'),
                $first['currency'],
                $first['decimals'],
                $first['allowed']
            ),
            array(
                'currency' => $first['currency'],
                'decimals' => $first['decimals'],
                'allowed' => $first['allowed'],
                'mismatches' => array_slice($list, 0, Bounded::LIST_LIMIT),
                'truncated' => count($list) > Bounded::LIST_LIMIT,
            ));
    }

    /**
     * @param mixed $value A price-decimals setting.
     * @return int|null The decimals, or null when the value is not a plain non-negative integer.
     */
    private static function decimals_value($value) {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,2}$/D', $value) === 1) {
            return (int) $value;
        }
        return null;
    }

    /**
     * Report-only look at WPML / WooCommerce Multilingual gateway settings: per-currency
     * `gateways_settings`, the location rule and (A4-04) the WPML String Translation
     * translations of the gateway title, description and instructions. Reads two options and
     * at most two SHOW TABLES plus one bounded SELECT through Environment, and never writes.
     *
     * @param Environment $env Environment.
     * @return array{id:string, result:string, code:string|null, message:string, data:array<string,mixed>}
     */
    public static function multilingual(Environment $env) {
        $wcml = self::wcml($env);
        $data = array(
            'wpml_active' => defined('ICL_SITEPRESS_VERSION'),
            'wcml_active' => defined('WCML_VERSION'),
            'multi_currency' => $wcml['multi_currency'],
            'currencies' => array_slice($wcml['currencies'], 0, Bounded::LIST_LIMIT),
            'currencies_truncated' => count($wcml['currencies']) > Bounded::LIST_LIMIT,
            'location_rule' => $wcml['location_rule'],
        );
        if (!$wcml['shape_ok']) {
            return self::check('multilingual', self::WARN, 'unknown_shape',
                __('The WooCommerce Multilingual gateway settings do not have the shape SUPCheckout knows, so they were not checked. Review the payment gateway settings for each currency by hand.', 'supcheckout'), $data);
        }
        $strings = self::gateway_strings($env);
        $data['gateway_strings'] = $strings;

        $warnings = array();
        $legacy_only = $wcml['location_rule']['legacy'] && !$wcml['location_rule']['new'];
        foreach ($wcml['currencies'] as $currency) {
            $legacy_only = $legacy_only || ($currency['legacy_id'] && !$currency['new_id']);
        }
        if ($legacy_only) {
            $warnings[] = self::check('multilingual', self::WARN, 'wcml_gateway_settings_legacy_only',
                __('WooCommerce Multilingual gateway settings name only the previous UPayments gateway ID. Review the per-currency and location settings and add SUPCheckout; SUPCheckout does not change them.', 'supcheckout'), $data);
        }
        if ($strings['untranslated'] !== array()) {
            $first = $strings['untranslated'][0];
            $warnings[] = self::check('multilingual', self::WARN, 'wpml_gateway_strings_legacy_only',
                sprintf(
                    /* translators: 1: a WPML string name such as supcheckout_gateway_description, 2: a language code, 3: the WPML string domain admin_texts_woocommerce_gateways. */
                    __('WPML String Translation has translations of the previous UPayments gateway text that the SUPCheckout gateway text lacks, for example %1$s in %2$s. Once the gateway uses the SUPCheckout ID, shoppers in those languages see the untranslated text. Translate each listed string in WPML > String Translation, domain %3$s; SUPCheckout does not copy translations.', 'supcheckout'),
                    $first['string'],
                    $first['language'],
                    self::WPML_GATEWAY_CONTEXT
                ), $data);
        }
        if ($warnings !== array()) {
            return self::combined($warnings);
        }
        return self::check('multilingual', self::PASS, null, __('No multilingual gateway setting needs attention.', 'supcheckout'), $data);
    }

    /**
     * A4-04: WCML registers each gateway's title, description and instructions in WPML String
     * Translation as `{gateway id}_gateway_{key}` in context admin_texts_woocommerce_gateways,
     * so the switch to the SUPCheckout ID leaves earlier translations under the previous
     * names. Lists each (new string, language) with a completed translation under the previous
     * name only. Skipped, with `checked` false and no query, unless WPML String Translation is
     * active (WPML_ST_VERSION) and both of its tables exist: tables a removed WPML left behind
     * are never read.
     *
     * @param Environment $env Environment.
     * @return array{checked:bool, untranslated:list<array{string:string, language:string}>, truncated:bool}
     */
    private static function gateway_strings(Environment $env) {
        $result = array('checked' => false, 'untranslated' => array(), 'truncated' => false);
        $strings = $env->table('icl_strings');
        $translations = $env->table('icl_string_translations');
        if (!defined('WPML_ST_VERSION') || !$env->has_db() || !self::table_exists($env, $strings) || !self::table_exists($env, $translations)) {
            return $result;
        }
        $rows = $env->select_col(
            'SELECT CONCAT(s.name, %s, t.language) FROM %i s INNER JOIN %i t ON t.string_id = s.id'
                . ' WHERE s.context = %s AND (s.name LIKE %s OR s.name LIKE %s) AND t.status = %d'
                . ' AND t.value IS NOT NULL AND t.value <> %s ORDER BY s.name, t.language LIMIT ' . self::WPML_ROWS_LIMIT,
            array(
                '|', $strings, $translations, self::WPML_GATEWAY_CONTEXT,
                $env->esc_like(Keys::GATEWAY_LEGACY . '_gateway_') . '%',
                $env->esc_like(Keys::GATEWAY . '_gateway_') . '%',
                self::WPML_STATUS_COMPLETE, '',
            )
        );
        $translated = array();
        foreach ($rows as $row) {
            if (preg_match('/^(' . Keys::GATEWAY_LEGACY . '|' . Keys::GATEWAY . ')_gateway_(title|description|instructions)\|([A-Za-z0-9_-]{1,10})$/D', $row, $m) === 1) {
                $translated[$m[1]][$m[2] . '|' . $m[3]] = true;
            }
        }
        $missing = array();
        foreach (array_keys(isset($translated[Keys::GATEWAY_LEGACY]) ? $translated[Keys::GATEWAY_LEGACY] : array()) as $key) {
            if (!isset($translated[Keys::GATEWAY][$key])) {
                list($text, $language) = explode('|', $key, 2);
                $missing[] = array('string' => Keys::GATEWAY . '_gateway_' . $text, 'language' => $language);
            }
        }
        usort($missing, static function ($a, $b) {
            return strcmp($a['string'] . '|' . $a['language'], $b['string'] . '|' . $b['language']);
        });
        return array(
            'checked' => true,
            'untranslated' => array_slice($missing, 0, Bounded::LIST_LIMIT),
            'truncated' => count($missing) > Bounded::LIST_LIMIT || count($rows) >= self::WPML_ROWS_LIMIT,
        );
    }

    /**
     * @param Environment $env   Environment.
     * @param string      $table Full table name.
     * @return bool
     */
    private static function table_exists(Environment $env, $table) {
        return $table !== '' && $env->select_var('SHOW TABLES LIKE %s', array($env->esc_like($table))) === $table;
    }

    /**
     * @param Environment $env Environment.
     * @return array{shape_ok:bool, multi_currency:bool, currencies:list<array{code:string, gateways_enabled:bool, new_id:bool, legacy_id:bool}>, location_rule:array{new:bool, legacy:bool}}
     */
    private static function wcml(Environment $env) {
        $shape_ok = true;
        $multi = false;
        $currencies = array();

        $raw = $env->option(self::WCML_SETTINGS_OPTION, null);
        if ($raw !== null && $raw !== false && $raw !== '' && $raw !== array()) {
            if (!is_array($raw)) {
                $shape_ok = false;
            } else {
                $multi = isset($raw['enable_multi_currency']) && $raw['enable_multi_currency'] === self::WCML_MULTI_CURRENCY;
                $options = isset($raw['currency_options']) ? $raw['currency_options'] : array();
                if (!is_array($options)) {
                    $shape_ok = false;
                    $options = array();
                }
                foreach ($options as $code => $entry) {
                    $row = self::wcml_currency((string) $code, $entry);
                    if ($row === null) {
                        $shape_ok = false;
                        continue;
                    }
                    $currencies[] = $row;
                }
            }
        }

        $rule = array('new' => false, 'legacy' => false);
        foreach (array('new' => Keys::GATEWAY, 'legacy' => Keys::GATEWAY_LEGACY) as $which => $gateway) {
            $value = $env->option(self::WCML_LOCATION_OPTION_PREFIX . $gateway, null);
            if ($value === null || $value === false) {
                continue;
            }
            $rule[$which] = true;
            if (!is_array($value)) {
                $shape_ok = false;
            }
        }

        return array('shape_ok' => $shape_ok, 'multi_currency' => $multi, 'currencies' => $currencies, 'location_rule' => $rule);
    }

    /**
     * @param string $code  Currency key.
     * @param mixed  $entry One currency_options entry.
     * @return array{code:string, gateways_enabled:bool, new_id:bool, legacy_id:bool}|null Null when the entry has an unknown shape.
     */
    private static function wcml_currency($code, $entry) {
        if (!is_array($entry)) {
            return null;
        }
        $settings = isset($entry['gateways_settings']) ? $entry['gateways_settings'] : array();
        if (!is_array($settings)) {
            return null;
        }
        return array(
            'code' => $code,
            'gateways_enabled' => !empty($entry['gateways_enabled']),
            'new_id' => array_key_exists(Keys::GATEWAY, $settings),
            'legacy_id' => array_key_exists(Keys::GATEWAY_LEGACY, $settings),
        );
    }

    private function __construct() {}
}
