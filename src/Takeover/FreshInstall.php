<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * Fresh installs start in the SUPCheckout namespace (WordPress.org readiness B3).
 *
 * Once per site, on the first boot that finds no takeover-state record (Plugin::boot(),
 * which also runs while WordPress activates the plugin), FreshInstall looks for any
 * legacy footprint and records the site's first state with
 * TakeoverState::record_classification():
 *
 * - no footprint: `finalized` with `fresh_install: true`, so every Keys name resolves to
 *   its SUPCheckout identity (gateway `supcheckout`, `woocommerce_supcheckout_settings`,
 *   `supcheckout_*` options, cron hooks, table and meta) and writes go to the new names
 *   only. The `wc_upayments` listener stays registered as it always does;
 * - any footprint: the `idle` record the store always read as, so nothing changes;
 * - a check that cannot answer (no database, a failed query, an unnamed table): nothing
 *   is recorded, the store keeps today's legacy names, and the next boot tries again.
 *
 * Footprint (fail-closed toward legacy; a generic match keeps the legacy names):
 * - a plugin directory whose main file is UPayments.php (OfficialFootprint::plugins());
 * - an option: a settings source, a Keys::options() legacy name, an official-only
 *   option or transient, an official update-checker name, or a row of a legacy ephemeral
 *   option/transient family (Keys::ephemeral_storage());
 * - a legacy or official WP-Cron hook, or a legacy Action Scheduler action;
 * - the legacy billing table or the official subscriptions table;
 * - post, HPOS order or user meta under `_upay_`, `UPayments_`, `_simplixpay_upayments_`
 *   or `simplixpay_upayments_`, or any legacy name of a Keys meta map;
 * - the legacy subscription product-type term;
 * - on multisite, the official update checker's network option.
 *
 * Read-only: every query goes through Environment (plain SELECT only) and counts at
 * most one row per family, so an unanswered query (null) is never mistaken for "none".
 * Per site: options, posts and orders are the site's own tables; user meta is
 * network-wide, so a legacy user meta anywhere on the network keeps this site legacy.
 * Network activation classifies each site lazily, on its own first boot.
 */
final class FreshInstall {
    public const FRESH = 'fresh';
    public const LEGACY = 'legacy';
    /** A check could not answer; nothing recorded. */
    public const UNKNOWN = 'unknown';
    /** The site already had a record (classified earlier, or it ran the takeover). */
    public const RECORDED = 'recorded';
    /** Another worker recorded the site's first state first; its record stands. */
    public const LOST_RACE = 'lost_race';

    /** Legacy meta families (WordPress.org readiness B3), matched as prefixes. */
    private const META_PREFIXES = array('_upay_', 'UPayments_', '_simplixpay_upayments_', 'simplixpay_upayments_');

    /** The legacy subscription product type (a product_type term). */
    private const LEGACY_PRODUCT_TYPE = 'custom_type';

    /**
     * Plugin::boot(): classify the current site when it has no record yet. The common
     * path is one cached get_option() read; no Environment is built.
     *
     * @return string One of the class constants.
     */
    public static function boot() {
        try {
            if (TakeoverState::is_recorded()) {
                return self::RECORDED;
            }
            return self::classify(Environment::from_wordpress());
        } catch (\Throwable $e) {
            unset($e);
            return self::UNKNOWN;
        }
    }

    /**
     * @param Environment $env Environment.
     * @return string One of the class constants.
     */
    public static function classify(Environment $env) {
        if (TakeoverState::is_recorded()) {
            return self::RECORDED;
        }
        $found = self::legacy_footprint($env);
        if ($found === null) {
            return self::UNKNOWN;
        }
        $fresh = $found === array();
        if (!TakeoverState::record_classification($fresh)) {
            return TakeoverState::is_recorded() ? self::LOST_RACE : self::UNKNOWN;
        }
        return $fresh ? self::FRESH : self::LEGACY;
    }

    /**
     * Which legacy families this site holds.
     *
     * @param Environment $env Environment.
     * @return list<string>|null The families found (empty: none), or null when a check
     *                           could not answer and none was found.
     */
    public static function legacy_footprint(Environment $env) {
        if (!$env->has_db()) {
            return null;
        }
        $tables = self::present_tables($env);
        $checks = array(
            'plugins' => OfficialFootprint::plugins($env) !== array(),
            'options' => self::options($env),
            'cron' => self::cron($env),
            'tables' => $tables === null ? null : self::legacy_table_present($env, $tables),
            'post_meta' => self::meta($env, $env->table('postmeta'), 'legacy_postmeta'),
            'orders_meta' => $tables === null ? null
                : (in_array($env->table('orders_meta'), $tables, true) ? self::meta($env, $env->table('orders_meta'), 'legacy_orders_meta') : false),
            'user_meta' => self::meta($env, $env->table('usermeta'), 'legacy_usermeta'),
            'terms' => self::terms($env),
            'actions' => $tables === null ? null
                : (in_array($env->table('actionscheduler_actions'), $tables, true) ? self::actions($env) : false),
            'network' => $env->table('sitemeta') === '' ? false : self::network($env),
        );
        $found = array();
        $unknown = false;
        foreach ($checks as $family => $present) {
            if ($present === null) {
                $unknown = true;
            } elseif ($present) {
                $found[] = $family;
            }
        }
        return ($found === array() && $unknown) ? null : $found;
    }

    /**
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function options(Environment $env) {
        $official = Keys::official_only();
        $exact = array_merge(Keys::settings_sources(), array_keys(Keys::options()), $official['options']);
        foreach ($official['transients'] as $transient) {
            $exact[] = '_transient_' . $transient;
            $exact[] = '_transient_timeout_' . $transient;
        }
        $prefixes = $official['option_prefixes'];
        foreach (Keys::ephemeral_storage() as $prefix => $storage) {
            if ($storage === 'option') {
                $prefixes[] = $prefix;
            } elseif ($storage === 'transient') {
                $prefixes[] = '_transient_' . $prefix;
                $prefixes[] = '_transient_timeout_' . $prefix;
            }
        }
        return self::exists($env, 'legacy_options', $env->table('options'), 'option_name', $exact, $prefixes);
    }

    /**
     * WP-Cron is one autoloaded option: a legacy or official hook name in it.
     *
     * @param Environment $env Environment.
     * @return bool
     */
    private static function cron(Environment $env) {
        $official = Keys::official_only();
        $hooks = array_merge(array_keys(Keys::cron_hooks()), $official['cron_hooks']);
        $cron = $env->option('cron', array());
        foreach (is_array($cron) ? $cron : array() as $events) {
            foreach (is_array($events) ? array_keys($events) : array() as $hook) {
                $hook = (string) $hook;
                if (in_array($hook, $hooks, true)) {
                    return true;
                }
                foreach ($official['cron_hook_prefixes'] as $prefix) {
                    if (strpos($hook, $prefix) === 0) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Which of the tables FreshInstall cares about exist. One query that always returns a
     * row on success ('|a|b|', or '||' for none), so a failure is null, not "none".
     *
     * @param Environment $env Environment.
     * @return list<string>|null
     */
    private static function present_tables(Environment $env) {
        $names = array();
        foreach (array_keys(Keys::tables()) as $legacy) {
            $names[] = $env->table('prefix') . $legacy;
        }
        foreach (Keys::official_only()['tables'] as $official) {
            $names[] = $env->table('prefix') . $official;
        }
        $names[] = $env->table('orders_meta');
        $names[] = $env->table('actionscheduler_actions');
        $list = $env->select_var(
            "SELECT CONCAT('|', COALESCE(GROUP_CONCAT(TABLE_NAME SEPARATOR '|'), ''), '|') AS present"
                . ' FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
                . implode(', ', array_fill(0, count($names), '%s')) . ')',
            $names
        );
        if (!is_string($list) || strlen($list) < 2 || $list[0] !== '|' || substr($list, -1) !== '|') {
            return null;
        }
        return array_values(array_filter(explode('|', $list), static function ($name) {
            return $name !== '';
        }));
    }

    /**
     * @param Environment  $env    Environment.
     * @param list<string> $tables present_tables().
     * @return bool
     */
    private static function legacy_table_present(Environment $env, array $tables) {
        foreach (array_merge(array_keys(Keys::tables()), Keys::official_only()['tables']) as $name) {
            if (in_array($env->table('prefix') . $name, $tables, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Environment $env   Environment.
     * @param string      $table Meta table ('' when unnamed: unknown).
     * @param string      $alias Derived-table alias (also the query's tag).
     * @return bool|null
     */
    private static function meta(Environment $env, $table, $alias) {
        $exact = array_merge(array_keys(Keys::order_meta()), array_keys(Keys::product_meta()), array_keys(Keys::user_meta()));
        return self::exists($env, $alias, $table, 'meta_key', $exact, self::META_PREFIXES);
    }

    /**
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function terms(Environment $env) {
        if ($env->table('terms') === '' || $env->table('term_taxonomy') === '') {
            return null;
        }
        return self::count_positive($env->select_var(
            'SELECT COUNT(*) FROM (SELECT 1 FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id'
                . ' WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1) AS legacy_terms',
            array($env->table('terms'), $env->table('term_taxonomy'), 'product_type', self::LEGACY_PRODUCT_TYPE)
        ));
    }

    /**
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function actions(Environment $env) {
        $hooks = array_merge(array_keys(Keys::cron_hooks()), Keys::official_only()['cron_hooks']);
        return self::exists($env, 'legacy_actions', $env->table('actionscheduler_actions'), 'hook', $hooks, array());
    }

    /**
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function network(Environment $env) {
        return self::exists($env, 'legacy_network', $env->table('sitemeta'), 'meta_key',
            array(Keys::OFFICIAL_UPDATE_CHECKER_OPTION), Keys::official_only()['option_prefixes']);
    }

    /**
     * Whether one row of $table has $column in $exact or starting with one of $prefixes.
     *
     * @param Environment  $env      Environment.
     * @param string       $alias    Derived-table alias.
     * @param string       $table    Table ('' when unnamed: unknown).
     * @param string       $column   Column.
     * @param list<string> $exact    Exact values.
     * @param list<string> $prefixes Literal prefixes.
     * @return bool|null
     */
    private static function exists(Environment $env, $alias, $table, $column, array $exact, array $prefixes) {
        if ($table === '') {
            return null;
        }
        $exact = array_values(array_unique($exact));
        $where = array();
        $args = array($table);
        if ($exact !== array()) {
            $where[] = $column . ' IN (' . implode(', ', array_fill(0, count($exact), '%s')) . ')';
            $args = array_merge($args, $exact);
        }
        foreach ($prefixes as $prefix) {
            $where[] = $column . ' LIKE %s';
            $args[] = $env->esc_like($prefix) . '%';
        }
        return self::count_positive($env->select_var(
            'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE ' . implode(' OR ', $where) . ' LIMIT 1) AS ' . $alias,
            $args
        ));
    }

    /**
     * @param string|null $count A COUNT(*) result.
     * @return bool|null Null when it is not a count (the query failed).
     */
    private static function count_positive($count) {
        if (!is_string($count) || preg_match('/^[0-9]+$/D', $count) !== 1) {
            return null;
        }
        return (int) $count > 0;
    }

    private function __construct() {}
}
