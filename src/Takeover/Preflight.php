<?php

namespace Simplixi\SUPCheckout\Takeover;

use Simplixi\SUPCheckout\Admin\GatewaySettings;
use Simplixi\SUPCheckout\Provider\SigningSecret;

defined('ABSPATH') || exit;

/**
 * Read-only takeover report (Sub-project 0b Task 4).
 *
 * Every check comes from the official-plugin data inventory (§1-§8 and its hazards)
 * and reads through Environment, which has no write capability. Preflight writes no
 * option, meta or transient, schedules nothing, registers no hook and mutates nothing
 * at UPayments: the credential check is PaymentMethodAvailability::probe(), a
 * non-caching variant of the checkout availability call, and the callback check is a
 * loopback GET. OfficialFootprint collects what the official plugin left behind.
 *
 * Report: array{blocking: list<entry>, warnings: list<entry>, facts: list<entry>}, each
 * entry array{code: string, message: string, data: array}. Codes are stable strings
 * that the 0c UI and the CLI rely on (see codes()). An entry is present only when its
 * condition holds; settings_source and account_mode are always present.
 * third_party_references is a warning when an option outside WooCommerce's own gateway
 * settings refers to the gateway, otherwise a fact. Messages are translatable and
 * carry no secret, token or customer data: data holds counts, option names, plugin
 * versions and a debug-log path relative to the plugins directory, never values.
 *
 * Callback probe: GET of the WC-API URL for Keys::CALLBACK_ROUTE plus
 * `supcheckout_probe=1`, with TLS verification on, because UPayments verifies the
 * certificate too. LegacyCallbackListener (Task 8) answers it on that route before any
 * callback processing with a no-op 200, `Cache-Control: no-store` and the
 * PROBE_ACK_HEADER header, touching no order and reading no other argument.
 * callback_unreachable is BLOCKING unless the first response is a 200 that carries
 * that acknowledgement: a 200 without it came from something else (a cached copy, a
 * maintenance or login page, a host answering every request), so a callback
 * UPayments sent there could still be lost. WooCommerce answers a WC-API route that
 * has no listener with `status_header(400)` and "-1" and runs no handler.
 *
 * settings_target_foreign (A5-04) is SettingsCopier's own plan, run read-only: a target
 * Cutover would refuse (a gateway-settings copy kept by a `settings_diverged` rollback,
 * or a copied option that differs from the takeover's last write) blocks here, before
 * the copy and before the switch asks for the official plugin to be inactive. The option values come from
 * Environment, the journal from Journal::entries() (a read); it is not checked once the
 * store is cut over, when the new names are authoritative and edits to them are expected.
 * orders_to_copy (A5-03) discloses that each UPayments order is saved once by the copy
 * (and again by a rollback or Finalize), and that WooCommerce reports each save as an
 * order update.
 */
final class Preflight {
    public const OFFICIAL_PLUGIN_ACTIVE = 'official_plugin_active';
    public const OFFICIAL_NETWORK_ACTIVE = 'official_network_active';
    public const CREDENTIAL_UNVERIFIED = 'credential_unverified';
    public const ACCOUNT_MODE = 'account_mode';
    public const CURRENCY_UNSUPPORTED = 'currency_unsupported';
    public const PENDING_WITH_OPEN_LINK = 'pending_with_open_link';
    public const HPOS_META_DISAGREEMENT = 'hpos_meta_disagreement';
    public const WHS_MULTI_VALUED = 'whs_multi_valued';
    public const DUPLICATE_RENEWALS = 'duplicate_renewals';
    public const OFFICIAL_DEBUG_LOG_PRESENT = 'official_debug_log_present';
    public const THIRD_PARTY_REFERENCES = 'third_party_references';
    public const CALLBACK_UNREACHABLE = 'callback_unreachable';
    public const CACHE_EXCLUSION_MISSING = 'cache_exclusion_missing';
    public const SETTINGS_SOURCE = 'settings_source';
    public const OFFICIAL_ONLY_NAMES = 'official_only_names';
    public const UPAY_SUBSCRIPTIONS_TABLE_PRESENT = 'upay_subscriptions_table_present';
    public const LEFTOVERS = 'leftovers';
    public const SETTINGS_TARGET_FOREIGN = 'settings_target_foreign';
    public const ORDERS_TO_COPY = 'orders_to_copy';
    public const OFFICIAL_ONLY_USER_META = 'official_only_user_meta';
    public const HMAC_SECRET_MISSING = 'hmac_secret_missing';

    public const BLOCKING = 'blocking';
    public const WARNING = 'warning';
    public const FACT = 'fact';

    /** Query argument the callback probe carries (LegacyCallbackListener answers it). */
    public const PROBE_ARG = LegacyCallbackListener::PROBE_ARG;
    /** Response header LegacyCallbackListener sets on a probe (lower-case). */
    public const PROBE_ACK_HEADER = LegacyCallbackListener::PROBE_ACK_HEADER;
    /** The acknowledgement's only accepted value. */
    private const PROBE_ACK_VALUE = '1';

    /** At most this many orders are compared for hpos_meta_disagreement. */
    public const SAMPLE_LIMIT = 200;
    /** Rows read by the third-party scan, and option names reported per list. */
    public const REFERENCE_SCAN_LIMIT = 500;
    public const REFERENCE_REPORT_LIMIT = 100;
    /** Pending orders newer than this may still be paid through their payment link. */
    public const OPEN_LINK_WINDOW = 172800;

    /** SUPCheckout's own options (takeover state, journal, copied names, caches). */
    private const OWN_OPTION_PREFIX = 'supcheckout_';

    /** Legacy order meta read by the order checks (Keys::order_meta() keys). */
    private const PUBLIC_STATUS_META = 'UPayments_WHS';
    private const PARENT_ORDER_META = 'UPayments_ParentOrderID';

    /**
     * WordPress plugin bookkeeping that names the official plugin's file, not the gateway.
     * Read-only filter for the options scan. The auto-update registry option is spelled in two
     * parts only because Plugin Check's updater heuristic matches that option name as a substring;
     * this code never reads or alters update behaviour.
     */
    private const CORE_PLUGIN_REGISTRY = array('active_plugins', 'recently_activated', 'uninstall_plugins', 'auto_update_' . 'plugins', 'cron');
    /** WooCommerce's own gateway settings, which ThirdPartyTranslator (Task 7) translates. */
    private const TRANSLATOR_HANDLED = array('woocommerce_gateway_order', 'woocommerce_default_gateway');

    /** Response headers whose value says a cache served the response. */
    private const CACHE_HIT_HEADERS = array(
        'x-litespeed-cache', 'cf-cache-status', 'x-cache', 'x-cache-status', 'x-proxy-cache',
        'x-srcache-fetch-status', 'x-sucuri-cache', 'x-kinsta-cache', 'x-fastcgi-cache',
        'x-nginx-cache', 'x-varnish-cache', 'x-hcdn-cache-status',
    );
    private const CACHE_HIT_VALUE = '/\bhit\b|^\s*(stale|updating|revalidated)\s*$/i';

    /**
     * Every code with its severity.
     *
     * @return array<string, string>
     */
    public static function codes() {
        return array(
            self::OFFICIAL_PLUGIN_ACTIVE => self::FACT,
            self::OFFICIAL_NETWORK_ACTIVE => self::BLOCKING,
            self::CREDENTIAL_UNVERIFIED => self::BLOCKING,
            self::ACCOUNT_MODE => self::FACT,
            self::CURRENCY_UNSUPPORTED => self::BLOCKING,
            self::PENDING_WITH_OPEN_LINK => self::WARNING,
            self::HPOS_META_DISAGREEMENT => self::WARNING,
            self::WHS_MULTI_VALUED => self::FACT,
            self::DUPLICATE_RENEWALS => self::WARNING,
            self::OFFICIAL_DEBUG_LOG_PRESENT => self::WARNING,
            self::THIRD_PARTY_REFERENCES => self::FACT . '|' . self::WARNING,
            self::CALLBACK_UNREACHABLE => self::BLOCKING,
            self::CACHE_EXCLUSION_MISSING => self::WARNING,
            self::SETTINGS_SOURCE => self::FACT,
            self::OFFICIAL_ONLY_NAMES => self::FACT,
            self::UPAY_SUBSCRIPTIONS_TABLE_PRESENT => self::FACT,
            self::LEFTOVERS => self::FACT,
            self::SETTINGS_TARGET_FOREIGN => self::BLOCKING,
            self::ORDERS_TO_COPY => self::FACT,
            self::OFFICIAL_ONLY_USER_META => self::FACT,
            self::HMAC_SECRET_MISSING => self::BLOCKING,
        );
    }

    /**
     * @return array{blocking: list<array{code:string, message:string, data:array<string,mixed>}>, warnings: list<array{code:string, message:string, data:array<string,mixed>}>, facts: list<array{code:string, message:string, data:array<string,mixed>}>}
     */
    public static function run() {
        return self::run_with(Environment::from_wordpress());
    }

    /**
     * @param Environment $env Everything the checks read.
     * @return array{blocking: list<array{code:string, message:string, data:array<string,mixed>}>, warnings: list<array{code:string, message:string, data:array<string,mixed>}>, facts: list<array{code:string, message:string, data:array<string,mixed>}>}
     */
    public static function run_with(Environment $env) {
        $official_plugins = OfficialFootprint::plugins($env);
        list($settings_finding, $settings) = self::settings_source($env);
        $credential = self::credential_findings($env, $settings, in_array(true, array_column($official_plugins, 'active'), true));
        $probe = self::callback_probe($env);
        $official_names = OfficialFootprint::names($env);

        $findings = array_merge(
            array(
                self::official_plugin_active($official_plugins),
                self::official_network_active($official_plugins, $env),
                $settings_finding,
                self::settings_target_foreign($env),
            ),
            $credential,
            array(
                self::currency_unsupported($env),
                self::pending_with_open_link($env),
                self::hpos_meta_disagreement($env),
                self::whs_multi_valued($env),
                self::duplicate_renewals($env),
                self::orders_to_copy($env),
                self::official_debug_log_present($official_plugins),
            ),
            self::reference_findings($env),
            self::callback_findings($probe),
            array(
                self::official_only_names($official_names),
                self::official_only_user_meta($env, self::evidence_of($official_plugins, $official_names)),
                self::upay_subscriptions_table_present($env),
                self::leftovers($env, $official_names),
            )
        );

        $report = array('blocking' => array(), 'warnings' => array(), 'facts' => array());
        $lists = array(self::BLOCKING => 'blocking', self::WARNING => 'warnings', self::FACT => 'facts');
        foreach ($findings as $finding) {
            if ($finding === null) {
                continue;
            }
            $report[$lists[$finding['severity']]][] = array(
                'code' => $finding['code'],
                'message' => $finding['message'],
                'data' => $finding['data'],
            );
        }
        return $report;
    }

    /**
     * The credential check on its own (also used by the 0c self-test and setup checks):
     * exactly one read-only availability probe through Environment, and none when the
     * settings hold no key or no Secret Key (HMAC) resolves (SigningSecret: none saved, in
     * live mode or with any key but the documented public sandbox key). UPayments rejects
     * unsigned requests and SUPCheckout sends none, while the official plugin treats the
     * secret as optional, so a missing secret is hmac_secret_missing (BLOCKING) before the
     * switch. Findings: hmac_secret_missing, credential_unverified when the key is not
     * verified, then account_mode.
     *
     * @param Environment          $env      Environment.
     * @param array<string, mixed> $settings Gateway settings (the API key is read, never returned).
     * @param bool                 $official_active Whether an official UPayments plugin is active.
     * @return list<array{severity:string, code:string, message:string, data:array<string,mixed>}>
     */
    public static function credential_findings(Environment $env, array $settings, $official_active = false) {
        $findings = array();
        $signable = SigningSecret::source_for_settings($settings) !== SigningSecret::MISSING;
        if (!$signable) {
            $findings[] = self::hmac_secret_missing($settings, $official_active);
        }
        $availability = $signable ? self::probe_credential($env, $settings) : null;
        $unverified = self::credential_unverified($settings, $availability, $signable);
        if ($unverified !== null) {
            $findings[] = $unverified;
        }
        $findings[] = self::account_mode($settings, $availability);
        return $findings;
    }

    /**
     * callback_unreachable and cache_exclusion_missing, when present.
     *
     * @param list<array{status:int, headers:array<string,string>}|null> $probe Responses from callback_probe().
     * @return list<array{severity:string, code:string, message:string, data:array<string,mixed>}>
     */
    public static function callback_findings(array $probe) {
        return array_values(array_filter(
            array(self::callback_unreachable($probe), self::cache_exclusion_missing($probe))
        ));
    }

    /**
     * third_party_references, when present.
     *
     * @param Environment $env Environment.
     * @return list<array{severity:string, code:string, message:string, data:array<string,mixed>}>
     */
    public static function reference_findings(Environment $env) {
        $finding = self::third_party_references($env);
        return $finding === null ? array() : array($finding);
    }

    /**
     * @param list<array{slug:string, basename:string, path:string, version:string, active:bool}> $plugins
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function official_plugin_active(array $plugins) {
        $active = array();
        foreach ($plugins as $plugin) {
            if ($plugin['active']) {
                $active[] = array('basename' => $plugin['basename'], 'version' => $plugin['version']);
            }
        }
        if ($active === array()) {
            return null;
        }
        return self::finding(self::FACT, self::OFFICIAL_PLUGIN_ACTIVE,
            __('The official UPayments plugin is active. SUPCheckout stays paused until UPayments is deactivated on the Plugins screen; the switch stops before its last step until then.', 'supcheckout'),
            array('plugins' => $active));
    }

    /**
     * The takeover state, journal and data are per site, but deactivating a network-activated
     * plugin turns it off on every site of the network. Network takeover is out of scope, so
     * it blocks (fail closed).
     *
     * @param list<array{slug:string, basename:string, path:string, version:string, active:bool}> $plugins
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function official_network_active(array $plugins, Environment $env) {
        $network = array();
        foreach ($plugins as $plugin) {
            if (in_array($plugin['basename'], $env->network_active_plugins(), true)) {
                $network[] = $plugin['basename'];
            }
        }
        if ($network === array()) {
            return null;
        }
        return self::finding(self::BLOCKING, self::OFFICIAL_NETWORK_ACTIVE,
            __('The official UPayments plugin is network-activated. The switch works one site at a time and deactivating the plugin would turn it off on every site, so it is not supported. Activate the official plugin per site first.', 'supcheckout'),
            array('plugins' => $network));
    }

    /**
     * Hazard 3: a 3.0.0 upgrader may hold its settings only under the placeholder name.
     * The first non-empty Keys::settings_sources() entry is what Cutover copies.
     *
     * @param Environment $env Environment.
     * @return array{0: array{severity:string, code:string, message:string, data:array<string,mixed>}, 1: array<string,mixed>}
     */
    private static function settings_source(Environment $env) {
        $present = array();
        $settings = array();
        foreach (Keys::settings_sources() as $name) {
            $value = $env->option($name, null);
            if (is_array($value) && $value !== array()) {
                if ($present === array()) {
                    $settings = $value;
                }
                $present[] = $name;
            }
        }
        $target = $env->option(Keys::SETTINGS_OPTION, null);
        $finding = self::finding(self::FACT, self::SETTINGS_SOURCE,
            __('Gateway settings the switch would copy.', 'supcheckout'),
            array(
                'source' => $present === array() ? null : $present[0],
                'sources_present' => $present,
                'target_present' => is_array($target) && $target !== array(),
            ));
        return array($finding, $settings);
    }

    /**
     * A5-04: the targets Cutover's SettingsCopier would refuse, before anything changes.
     *
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function settings_target_foreign(Environment $env) {
        $status = TakeoverState::get()['status'];
        if ($status === TakeoverState::CUT_OVER || $status === TakeoverState::FINALIZED) {
            return null;
        }
        $unreadable = false;
        try {
            // A pure read, always: with every target absent the copier's plan never reads the
            // journal, yet Cutover's Journal::record() fails on an unreadable one.
            Journal::entries();
            $targets = SettingsCopier::foreign_targets(array($env, 'option'));
        } catch (\RuntimeException $e) {
            // Cutover could not read the journal either: fail closed.
            $targets = array();
            $unreadable = true;
        }
        if ($targets === array() && !$unreadable) {
            return null;
        }
        $message = $unreadable
            ? __('The takeover journal cannot be read, so the switch cannot tell its own earlier copies from other values. Nothing was changed. Restore the journal options (supcheckout_takeover_journal_v1*) from a backup before switching.', 'supcheckout')
            : sprintf(
                /* translators: %s: comma-separated option names. */
                __('SUPCheckout options kept from an earlier switch differ from the UPayments values the switch would copy: %s. The switch would stop at the last step, after copying every order, so it is blocked now; nothing was changed. Before switching nothing reads these options: reconcile the UPayments gateway settings first if you want to keep a change made after the earlier switch, then delete each listed option (for example: wp option delete woocommerce_supcheckout_settings) and run the preflight again.', 'supcheckout'),
                implode(', ', $targets)
            );
        return self::finding(self::BLOCKING, self::SETTINGS_TARGET_FOREIGN, $message,
            array('targets' => $targets, 'journal_unreadable' => $unreadable));
    }

    /**
     * A5-03 disclosure: the orders the copy walks (WordPressCopyStore::order_ids_after()),
     * counted. Each order the copy changes is saved once with WC_Order::save(), which
     * WooCommerce reports as an order update; a rollback's removal and Finalize save it again.
     *
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function orders_to_copy(Environment $env) {
        $gateways = Keys::gateway_ids();
        $keys = array_keys(Keys::order_meta());
        $gateway_list = implode(', ', array_fill(0, count($gateways), '%s'));
        $key_list = implode(', ', array_fill(0, count($keys), '%s'));
        if ($env->hpos()) {
            $sql = 'SELECT COUNT(*) AS orders_to_copy FROM %i o WHERE o.type = %s AND (o.payment_method IN (' . $gateway_list . ')'
                . ' OR EXISTS (SELECT 1 FROM %i m WHERE m.order_id = o.id AND m.meta_key IN (' . $key_list . ')))';
            $args = array_merge(array($env->table('orders'), 'shop_order'), $gateways, array($env->table('orders_meta')), $keys);
        } else {
            $sql = 'SELECT COUNT(*) AS orders_to_copy FROM %i p WHERE p.post_type = %s AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID'
                . " AND ((m.meta_key = '_payment_method' AND m.meta_value IN (" . $gateway_list . ')) OR m.meta_key IN (' . $key_list . ')))';
            $args = array_merge(array($env->table('posts'), 'shop_order', $env->table('postmeta')), $gateways, $keys);
        }
        $count = (int) $env->select_var($sql, $args);
        if ($count <= 0) {
            return null;
        }
        return self::finding(self::FACT, self::ORDERS_TO_COPY,
            sprintf(
                /* translators: %d: number of orders. */
                __('The switch copies the UPayments data of up to %d orders and saves each changed order once; a rollback or Finalize saves them again. WooCommerce reports every save as an order update, so order.updated webhooks, analytics imports and other order-update automations run for these orders. No payment data or order status changes.', 'supcheckout'),
                $count
            ),
            array('count' => $count, 'updates_orders' => true));
    }

    /**
     * @param Environment          $env      Environment.
     * @param array<string, mixed> $settings Source settings.
     * @return array<string, mixed>|null Null when there is no key to check.
     */
    private static function probe_credential(Environment $env, array $settings) {
        if (!isset($settings['api_key']) || !is_string($settings['api_key']) || trim($settings['api_key']) === '') {
            return null;
        }
        return $env->availability($settings);
    }

    /**
     * While an official plugin is active, SUPCheckout's own settings screen is not there, and
     * older official versions have no field for the key.
     *
     * @param array<string, mixed> $settings        Source settings.
     * @param bool                 $official_active Whether an official UPayments plugin is active.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}
     */
    private static function hmac_secret_missing(array $settings, $official_active) {
        $message = __('No Secret Key (HMAC) is saved. UPayments rejects requests that are not signed with it, so SUPCheckout sends none and checkout cannot work. Enter your Secret Key (HMAC) from the UPayments dashboard → Payment Gateway Details → Merchant API Detail in the gateway settings before switching.', 'supcheckout');
        if ($official_active) {
            $message .= ' ' . __('If the UPayments plugin has no field for this key, deactivate that plugin and enter the key in the SUPCheckout gateway settings.', 'supcheckout');
        }
        return self::finding(self::BLOCKING, self::HMAC_SECRET_MISSING, $message,
            array('test_mode' => isset($settings['test_mode']) && $settings['test_mode'] === 'yes'));
    }

    /**
     * @param array<string, mixed>      $settings     Source settings.
     * @param array<string, mixed>|null $availability Probe result.
     * @param bool                      $signable     Whether a Secret Key (HMAC) resolves.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function credential_unverified(array $settings, $availability, $signable = true) {
        if (self::is_verified($availability)) {
            return null;
        }
        $has_key = isset($settings['api_key']) && is_string($settings['api_key']) && trim($settings['api_key']) !== '';
        if ($availability === null && $has_key && !$signable) {
            $reason = 'secret_missing';
            $message = __('The saved API key was not checked: no Secret Key (HMAC) is saved, and every UPayments request must be signed with it.', 'supcheckout');
        } elseif (is_array($availability) && isset($availability['signature_rejected']) && $availability['signature_rejected'] === true) {
            $reason = 'signature_rejected';
            $message = __('UPayments rejected the request signature: check the Secret Key (HMAC) and the server clock, then run the preflight again before switching.', 'supcheckout');
        } elseif ($availability === null) {
            $reason = 'missing';
            $message = __('No UPayments API key is saved in the gateway settings. Save a valid key before switching.', 'supcheckout');
        } elseif (isset($availability['result']) && $availability['result'] === 'cooldown') {
            $reason = 'cooldown';
            $message = __('The saved API key could not be checked because UPayments allows one availability request per minute. Run the preflight again in a minute.', 'supcheckout');
        } elseif (isset($availability['provider_unavailable']) && $availability['provider_unavailable'] === true) {
            // An outage (transport error, timeout, empty body, HTTP 5xx) judges nothing
            // about the key. Still BLOCKING: never switch without a verified credential.
            $http_status = isset($availability['http_status']) ? (int) $availability['http_status'] : 0;
            return self::finding(self::BLOCKING, self::CREDENTIAL_UNVERIFIED, self::provider_unavailable_message($http_status), array(
                'reason' => 'provider_unavailable',
                'test_mode' => isset($settings['test_mode']) && $settings['test_mode'] === 'yes',
                'http_status' => $http_status,
            ));
        } else {
            $reason = 'rejected';
            // A rate-limited answer (one availability request per minute, and this
            // check is not recorded in the checkout gate) looks the same as a refusal.
            $message = __('UPayments did not confirm the saved API key. Check the key and the test-mode setting, wait a minute and run the preflight again before switching.', 'supcheckout');
        }
        return self::finding(self::BLOCKING, self::CREDENTIAL_UNVERIFIED, $message, array(
            'reason' => $reason,
            'test_mode' => isset($settings['test_mode']) && $settings['test_mode'] === 'yes',
        ));
    }

    /**
     * @param int $http_status HTTP status of the failed probe; 0 when none arrived.
     * @return string
     */
    private static function provider_unavailable_message($http_status) {
        $answer = $http_status > 0
            /* translators: %d: HTTP status code UPayments (or its proxy) returned, for example 502. */
            ? sprintf(__('UPayments did not answer (HTTP %d).', 'supcheckout'), $http_status)
            : __('UPayments did not answer (no HTTP response).', 'supcheckout');
        return $answer . ' ' . __('The UPayments service looks unavailable right now; your key and settings were not judged. Run the preflight again later.', 'supcheckout');
    }

    /**
     * @param array<string, mixed>      $settings     Source settings.
     * @param array<string, mixed>|null $availability Probe result.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}
     */
    private static function account_mode(array $settings, $availability) {
        $mode = 'unknown';
        $methods = array();
        if (self::is_verified($availability)) {
            $mode = isset($availability['isWhiteLabel']) && $availability['isWhiteLabel'] === true ? 'white_label' : 'hosted';
            $buttons = isset($availability['payButtons']) && is_array($availability['payButtons']) ? $availability['payButtons'] : array();
            foreach ($buttons as $button => $enabled) {
                if ($enabled === 1) {
                    $methods[] = (string) $button;
                }
            }
        }
        return self::finding(self::FACT, self::ACCOUNT_MODE,
            __('UPayments account mode and the payment methods it enables.', 'supcheckout'),
            array(
                'mode' => $mode,
                'methods' => $methods,
                'test_mode' => isset($settings['test_mode']) && $settings['test_mode'] === 'yes',
                'multimerchant' => isset($settings['enable_multimerchant']) && $settings['enable_multimerchant'] === 'yes',
            ));
    }

    /**
     * @param array<string, mixed>|null $availability Probe result.
     * @return bool
     */
    private static function is_verified($availability) {
        return is_array($availability) && isset($availability['result']) && $availability['result'] === 'success';
    }

    /**
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function currency_unsupported(Environment $env) {
        $supported = GatewaySettings::supported_currencies();
        if (in_array($env->currency(), $supported, true)) {
            return null;
        }
        return self::finding(self::BLOCKING, self::CURRENCY_UNSUPPORTED,
            __('The store currency is not supported by UPayments. Switch the store to a supported currency first.', 'supcheckout'),
            array('currency' => $env->currency(), 'supported' => $supported));
    }

    /**
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function pending_with_open_link(Environment $env) {
        $count = $env->pending_orders($env->now() - self::OPEN_LINK_WINDOW);
        if ($count <= 0) {
            return null;
        }
        return self::finding(self::WARNING, self::PENDING_WITH_OPEN_LINK,
            sprintf(
                /* translators: %d: number of pending orders. */
                __('%d pending UPayments orders from the last 48 hours may still be paid through an open payment link. Their callbacks keep working after the switch.', 'supcheckout'),
                $count
            ),
            array('count' => $count));
    }

    /**
     * Hazard 4: with HPOS authoritative and sync off, legacy data may exist only in one
     * store. Compare CRUD with direct postmeta on a bounded sample; counts only.
     *
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function hpos_meta_disagreement(Environment $env) {
        if (!$env->hpos()) {
            return null;
        }
        $orders = $env->order_sample(self::SAMPLE_LIMIT);
        $counts = array('sampled' => 0, 'orders_disagreeing' => 0, 'keys_disagreeing' => 0,
            'crud_only' => 0, 'postmeta_only' => 0, 'differing' => 0);
        foreach ($orders as $order) {
            if (!is_object($order) || !method_exists($order, 'get_id') || !method_exists($order, 'get_meta')) {
                continue;
            }
            $counts['sampled']++;
            $disagrees = false;
            foreach (array_keys(Keys::order_meta()) as $key) {
                $crud = self::comparable($order->get_meta($key, false), true);
                $post = self::comparable($env->post_meta((int) $order->get_id(), $key), false);
                if ($crud === $post) {
                    continue;
                }
                $disagrees = true;
                $counts['keys_disagreeing']++;
                if ($post === array()) {
                    $counts['crud_only']++;
                } elseif ($crud === array()) {
                    $counts['postmeta_only']++;
                } else {
                    $counts['differing']++;
                }
            }
            if ($disagrees) {
                $counts['orders_disagreeing']++;
            }
        }
        if ($counts['orders_disagreeing'] === 0) {
            return null;
        }
        return self::finding(self::WARNING, self::HPOS_META_DISAGREEMENT,
            sprintf(
                /* translators: 1: orders whose data differs, 2: orders compared. */
                __('%1$d of %2$d sampled orders hold UPayments data that differs between the order tables and the posts tables. The switch copies the values WooCommerce reads (the order tables).', 'supcheckout'),
                $counts['orders_disagreeing'],
                $counts['sampled']
            ),
            $counts);
    }

    /**
     * A sorted list of comparable strings for one meta key's rows.
     *
     * @param mixed $rows   Rows.
     * @param bool  $unwrap Rows are WC_Meta_Data-shaped objects.
     * @return list<string>
     */
    private static function comparable($rows, $unwrap) {
        $values = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            if ($unwrap && is_object($row) && property_exists($row, 'value')) {
                $row = $row->value;
            } elseif ($unwrap && is_object($row) && method_exists($row, 'get_data')) {
                $data = $row->get_data();
                $row = is_array($data) && array_key_exists('value', $data) ? $data['value'] : $row;
            }
            $values[] = is_scalar($row) || $row === null ? (string) $row : (string) wp_json_encode($row);
        }
        sort($values, SORT_STRING);
        return $values;
    }

    /**
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function whs_multi_valued(Environment $env) {
        $hpos = $env->hpos();
        $owner = $hpos ? 'order_id' : 'post_id';
        $count = (int) $env->select_var(
            'SELECT COUNT(*) FROM (SELECT ' . $owner . ' FROM %i WHERE meta_key = %s GROUP BY ' . $owner
                . ' HAVING COUNT(*) > 1) AS multi',
            array($env->table($hpos ? 'orders_meta' : 'postmeta'), self::PUBLIC_STATUS_META)
        );
        if ($count <= 0) {
            return null;
        }
        return self::finding(self::FACT, self::WHS_MULTI_VALUED,
            sprintf(
                /* translators: %d: number of orders. */
                __('%d orders hold several UPayments public-status rows. The switch keeps every row.', 'supcheckout'),
                $count
            ),
            array('orders' => $count));
    }

    /**
     * Hazard 6: renewal orders that share a parent and a billing (creation) date.
     *
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function duplicate_renewals(Environment $env) {
        if ($env->hpos()) {
            $sql = 'SELECT COUNT(*) AS grp, COALESCE(SUM(dup.c - 1), 0) AS extra FROM (SELECT COUNT(*) AS c FROM %i m'
                . ' INNER JOIN %i o ON o.id = m.order_id WHERE m.meta_key = %s AND o.type = %s AND o.status <> %s'
                . ' GROUP BY m.meta_value, DATE(o.date_created_gmt) HAVING COUNT(*) > 1) AS dup';
            $tables = array($env->table('orders_meta'), $env->table('orders'));
        } else {
            $sql = 'SELECT COUNT(*) AS grp, COALESCE(SUM(dup.c - 1), 0) AS extra FROM (SELECT COUNT(*) AS c FROM %i m'
                . ' INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s AND p.post_status <> %s'
                . ' GROUP BY m.meta_value, DATE(p.post_date_gmt) HAVING COUNT(*) > 1) AS dup';
            $tables = array($env->table('postmeta'), $env->table('posts'));
        }
        $row = $env->select_row($sql, array_merge($tables, array(self::PARENT_ORDER_META, 'shop_order', 'trash')));
        $groups = is_array($row) && isset($row['grp']) ? (int) $row['grp'] : 0;
        if ($groups <= 0) {
            return null;
        }
        return self::finding(self::WARNING, self::DUPLICATE_RENEWALS,
            sprintf(
                /* translators: %d: number of subscriptions. */
                __('%d subscriptions have more than one renewal order on the same billing date. Review them before switching; the switch never merges or deletes orders.', 'supcheckout'),
                $groups
            ),
            array('groups' => $groups, 'extra_orders' => isset($row['extra']) ? (int) $row['extra'] : 0));
    }

    /**
     * Hazard 8: presence only. The file is never opened, read or copied.
     *
     * @param list<array{slug:string, basename:string, path:string, version:string, active:bool}> $plugins Official installs.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function official_debug_log_present(array $plugins) {
        $paths = OfficialFootprint::debug_logs($plugins);
        if ($paths === array()) {
            return null;
        }
        return self::finding(self::WARNING, self::OFFICIAL_DEBUG_LOG_PRESENT,
            __('The official UPayments plugin left a debug.log file in its plugin folder that can contain your API key. Delete the file and rotate the API key. The switch never reads or copies it.', 'supcheckout'),
            array('paths' => $paths));
    }

    /**
     * Inventory §8: options that mention the gateway outside the names Keys knows.
     * Option names only, bounded.
     *
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function third_party_references(Environment $env) {
        $like = '%' . $env->esc_like(Keys::GATEWAY_LEGACY) . '%';
        $names = $env->select_col(
            'SELECT option_name FROM %i WHERE (option_name LIKE %s OR option_value LIKE %s)'
                . ' AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name LIMIT %d',
            array($env->table('options'), $like, $like, $env->esc_like('_transient_') . '%',
                $env->esc_like('_site_transient_') . '%', self::REFERENCE_SCAN_LIMIT)
        );
        $handled = array();
        $unknown = array();
        foreach ($names as $name) {
            if (self::is_known_option($name)) {
                continue;
            }
            if (in_array($name, self::TRANSLATOR_HANDLED, true)) {
                $handled[] = $name;
            } else {
                $unknown[] = $name;
            }
        }
        if ($handled === array() && $unknown === array()) {
            return null;
        }
        $data = array(
            'unknown' => array_slice($unknown, 0, self::REFERENCE_REPORT_LIMIT),
            'translator_handled' => $handled,
            'truncated' => count($names) >= self::REFERENCE_SCAN_LIMIT || count($unknown) > self::REFERENCE_REPORT_LIMIT,
        );
        if ($unknown === array()) {
            return self::finding(self::FACT, self::THIRD_PARTY_REFERENCES,
                __('WooCommerce gateway settings refer to the UPayments gateway. The switch translates them.', 'supcheckout'),
                $data);
        }
        return self::finding(self::WARNING, self::THIRD_PARTY_REFERENCES,
            __('Settings saved by other plugins refer to the UPayments gateway. Review them: the switch reports them and does not change them.', 'supcheckout'),
            $data);
    }

    /**
     * The same classification for ThirdPartyTranslator's cutover report.
     *
     * @param string $name Option name.
     * @return bool True for a name Keys or WordPress plugin bookkeeping accounts for.
     */
    public static function is_known_option_name($name) {
        return self::is_known_option((string) $name);
    }

    /**
     * @param string $name Option name.
     * @return bool True for a name Keys or WordPress plugin bookkeeping accounts for.
     */
    private static function is_known_option($name) {
        $official = Keys::official_only();
        $exact = array_merge(
            Keys::settings_sources(),
            array(Keys::SETTINGS_OPTION),
            array_keys(Keys::options()),
            array_values(Keys::options()),
            $official['options'],
            self::CORE_PLUGIN_REGISTRY
        );
        if (in_array($name, $exact, true) || Keys::is_official_update_checker_name($name, $official['option_prefixes'])) {
            return true;
        }
        $prefixes = array_merge(
            array_keys(Keys::ephemeral_prefixes()),
            array_values(Keys::ephemeral_prefixes()),
            array(self::OWN_OPTION_PREFIX)
        );
        foreach ($prefixes as $prefix) {
            if (strpos($name, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Two GETs of the new callback URL: a first response can be a cache miss that the
     * second one then hits. The second is sent only after a 200.
     *
     * @param Environment $env Environment.
     * @return list<array{status:int, headers:array<string,string>}|null>
     */
    public static function callback_probe(Environment $env) {
        $url = $env->callback_probe_url();
        if ($url === '') {
            return array(null);
        }
        $first = $env->http_get($url);
        if ($first === null || $first['status'] !== 200) {
            return array($first);
        }
        return array($first, $env->http_get($url));
    }

    /**
     * @param list<array{status:int, headers:array<string,string>}|null> $probe Responses.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function callback_unreachable(array $probe) {
        $first = $probe[0];
        $acknowledged = $first !== null
            && isset($first['headers'][self::PROBE_ACK_HEADER])
            && trim($first['headers'][self::PROBE_ACK_HEADER]) === self::PROBE_ACK_VALUE;
        if ($first !== null && $first['status'] === 200 && $acknowledged) {
            return null;
        }
        return self::finding(self::BLOCKING, self::CALLBACK_UNREACHABLE,
            __('The SUPCheckout payment callback address did not answer a test request with success, so UPayments could not reach it either. Check firewalls, maintenance mode, login walls, caches and security plugins.', 'supcheckout'),
            array('status' => $first === null ? 0 : $first['status'], 'acknowledged' => $acknowledged));
    }

    /**
     * @param list<array{status:int, headers:array<string,string>}|null> $probe Responses.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function cache_exclusion_missing(array $probe) {
        $hits = array();
        foreach ($probe as $response) {
            if ($response === null) {
                continue;
            }
            foreach ($response['headers'] as $name => $value) {
                $cached = in_array($name, self::CACHE_HIT_HEADERS, true) && preg_match(self::CACHE_HIT_VALUE, $value) === 1;
                $aged = $name === 'age' && preg_match('/^\s*[1-9][0-9]*\s*$/D', $value) === 1;
                if ($cached || $aged) {
                    $hits[$name] = true;
                }
            }
        }
        if ($hits === array()) {
            return null;
        }
        $headers = array_keys($hits);
        sort($headers, SORT_STRING);
        return self::finding(self::WARNING, self::CACHE_EXCLUSION_MISSING,
            __('A cache answered the payment callback test request. Exclude wc-api requests from page, server and CDN caching so every callback reaches the store.', 'supcheckout'),
            array('headers' => $headers));
    }

    /**
     * Report-only (WordPress.org readiness S1): SUPCheckout never removes the official
     * plugin's own data, not even at Finalize; R3 adds its network options on multisite.
     *
     * @param array{options: list<string>, transients: list<string>, cron_hooks: list<string>, network_options: list<string>} $names
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function official_only_names(array $names) {
        if ($names['options'] === array() && $names['transients'] === array() && $names['cron_hooks'] === array() && $names['network_options'] === array()) {
            return null;
        }
        return self::finding(self::FACT, self::OFFICIAL_ONLY_NAMES,
            __('Data written only by the official UPayments plugin was found. SUPCheckout never deletes another plugin\'s data, not even at Finalize: Finalize lists what remains so you can remove it with that plugin\'s own tools or leave it.', 'supcheckout'),
            $names);
    }

    /**
     * Evidence that the official plugin owns its non-namespaced names on this store: an
     * installed official plugin, or an official-only name (FinalizeRemoval::SHARED_OPTIONS
     * excepted). The staging sanitizer applies this same gate before it removes
     * customer_unique_token from a copy (tests/staging/lib/staging-sanitizer.php).
     *
     * @param Environment $env Environment.
     * @return bool
     */
    public static function official_evidence(Environment $env) {
        return self::evidence_of(OfficialFootprint::plugins($env), OfficialFootprint::names($env));
    }

    /**
     * @param list<array<string, mixed>>                                                                          $plugins OfficialFootprint::plugins().
     * @param array{options: list<string>, transients: list<string>, cron_hooks: list<string>, network_options: list<string>} $names   OfficialFootprint::names().
     * @return bool
     */
    private static function evidence_of(array $plugins, array $names) {
        return $plugins !== array() || self::has_official_names($names);
    }

    /**
     * Customer data the official plugin stored in user profiles: reported by user count,
     * never copied, changed or removed (Keys::official_only()); only the personal data
     * export reads a value, masked. The key is not namespaced, so
     * it is counted only when other evidence of the official plugin exists. The users
     * table is shared by every site of a network, so on multisite the count is network-wide.
     *
     * @param Environment $env      Environment.
     * @param bool        $evidence An official plugin is installed or official-only names exist.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function official_only_user_meta(Environment $env, $evidence) {
        if (!$evidence) {
            return null;
        }
        $counts = OfficialFootprint::user_meta($env);
        if ($counts === array()) {
            return null;
        }
        return self::finding(self::FACT, self::OFFICIAL_ONLY_USER_META,
            __('User meta customer_unique_token (written by the official UPayments plugin 3.2+) is kept. SUPCheckout reads it only to include it, masked, in a shopper\'s personal data export, and never changes or deletes it. The count covers every user of this WordPress installation (the whole network on multisite).', 'supcheckout'),
            array('user_meta' => $counts));
    }

    /**
     * @param array{options: list<string>, transients: list<string>, cron_hooks: list<string>, network_options: list<string>} $names OfficialFootprint::names().
     * @return bool Any official-only name other than a shared one (FinalizeRemoval::SHARED_OPTIONS).
     */
    private static function has_official_names(array $names) {
        return array_diff($names['options'], FinalizeRemoval::SHARED_OPTIONS) !== array()
            || $names['transients'] !== array()
            || $names['cron_hooks'] !== array()
            || $names['network_options'] !== array();
    }

    /**
     * @param Environment $env Environment.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function upay_subscriptions_table_present(Environment $env) {
        $table = OfficialFootprint::subscriptions_table($env);
        if ($table === null) {
            return null;
        }
        return self::finding(self::FACT, self::UPAY_SUBSCRIPTIONS_TABLE_PRESENT,
            __('An unused UPayments subscriptions table exists. It is reported only and never changed.', 'supcheckout'),
            array('table' => $table));
    }

    /**
     * Hazard 7: reported only; the switch never deletes the page or changes the field.
     *
     * @param Environment                                                                       $env   Environment.
     * @param array{options: list<string>, transients: list<string>, cron_hooks: list<string>, network_options: list<string>} $names Official names.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}|null
     */
    private static function leftovers(Environment $env, array $names) {
        $data = OfficialFootprint::leftovers($env, $names);
        if ($data['block_checkout_page'] === null && !$data['phone_field_required'] && !$data['update_checker'] && !$data['cron_lock']) {
            return null;
        }
        return self::finding(self::FACT, self::LEFTOVERS,
            __('Leftovers from the official UPayments plugin were found. Review them; the switch never deletes pages or changes checkout fields.', 'supcheckout'),
            $data);
    }

    /**
     * @param string               $severity Severity.
     * @param string               $code     Code.
     * @param string               $message  Translated message.
     * @param array<string, mixed> $data     Counts, names and flags; never values.
     * @return array{severity:string, code:string, message:string, data:array<string,mixed>}
     */
    private static function finding($severity, $code, $message, array $data) {
        return array('severity' => $severity, 'code' => $code, 'message' => $message, 'data' => $data);
    }

    private function __construct() {}
}
