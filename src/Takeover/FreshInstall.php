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
 * - a check that cannot answer (no database, a failed query, an unnamed table, an
 *   unreadable plugins directory): nothing is recorded and the store keeps today's legacy
 *   names. Only a short retry-after marker (RETRY_OPTION, never a decision) is written, so
 *   the scan runs again at most every RETRY_AFTER seconds.
 *
 * Footprint (fail-closed toward legacy; a generic match keeps the legacy names). The
 * checks run in this order and stop at the first finding:
 * - a plugin directory whose main file is UPayments.php (OfficialFootprint::plugins());
 * - an option: a settings source, a Keys::options() legacy name, an official-only
 *   option or transient, an official update-checker name, or a row of a legacy ephemeral
 *   option/transient family (Keys::ephemeral_storage());
 * - a legacy or official WP-Cron hook;
 * - the legacy billing table or the official subscriptions table;
 * - post, HPOS order or user meta under `_upay_`, `UPayments_`, `_simplixpay_upayments_`
 *   or `simplixpay_upayments_`, or any legacy name of a Keys meta map;
 * - the legacy subscription product-type term;
 * - a legacy Action Scheduler action;
 * - on multisite, the official update checker's network option;
 * - a saved payment token, or an order (HPOS table or post meta), of the `upayments` gateway.
 *
 * Read-only: every query goes through Environment (a plain SELECT, or SHOW TABLES LIKE for
 * a table's presence) and counts at most one row per family, so an unanswered query (null)
 * is never mistaken for "none". Database errors are suppressed while the scan runs and the
 * previous setting is restored. Per site: options, posts and orders are the site's own
 * tables; user meta is network-wide, so a legacy user meta anywhere on the network keeps
 * this site legacy. Network activation classifies each site lazily, on its own first boot.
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

    /** Non-autoloaded retry-after timestamp written after an UNKNOWN result; never a decision. */
    public const RETRY_OPTION = 'supcheckout_fresh_install_retry_at';
    /** Seconds before an UNKNOWN classification is tried again. */
    public const RETRY_AFTER = 900;

    /** Legacy meta families (WordPress.org readiness B3), matched as prefixes. */
    private const META_PREFIXES = array('_upay_', 'UPayments_', '_simplixpay_upayments_', 'simplixpay_upayments_');

    /**
     * Plugin::boot(): classify the current site when it has no record yet. The common
     * path is one cached get_option() read (two while a retry is pending); no Environment
     * is built.
     *
     * @param callable|null $environment Builds the Environment (tests); default WordPress.
     * @return string One of the class constants.
     */
    public static function boot($environment = null) {
        try {
            if (TakeoverState::is_recorded()) {
                return self::RECORDED;
            }
            if ((int) get_option(self::RETRY_OPTION, 0) > time()) {
                return self::UNKNOWN;
            }
            $result = self::quietly(static function () use ($environment) {
                return self::classify($environment === null ? Environment::from_wordpress() : $environment());
            });
        } catch (\Throwable $e) {
            unset($e);
            $result = self::UNKNOWN;
        }
        self::remember($result);
        return $result;
    }

    /**
     * No database error is printed while the scan runs at plugin include.
     *
     * @param callable(): string $scan The classification.
     * @return string
     */
    private static function quietly(callable $scan) {
        global $wpdb;
        $can = is_object($wpdb) && method_exists($wpdb, 'suppress_errors');
        $previous = $can ? $wpdb->suppress_errors(true) : false;
        try {
            return $scan();
        } finally {
            if ($can) {
                $wpdb->suppress_errors((bool) $previous);
            }
        }
    }

    /**
     * After UNKNOWN only a retry-after marker is stored; a decision clears it.
     *
     * @param string $result One of the class constants.
     * @return void
     */
    private static function remember($result) {
        try {
            if ($result === self::UNKNOWN) {
                update_option(self::RETRY_OPTION, time() + self::RETRY_AFTER, false);
            } elseif (get_option(self::RETRY_OPTION, false) !== false) {
                delete_option(self::RETRY_OPTION);
            }
        } catch (\Throwable $e) {
            unset($e);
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
     * The first legacy family this site holds; the scan stops there.
     *
     * @param Environment $env Environment.
     * @return list<string>|null The family found (empty: none), or null when a check
     *                           could not answer and none was found.
     */
    public static function legacy_footprint(Environment $env) {
        if (!$env->has_db()) {
            return null;
        }
        $unknown = false;
        foreach (self::checks($env) as $family => $check) {
            $present = $check();
            if ($present === null) {
                $unknown = true;
            } elseif ($present) {
                return array($family);
            }
        }
        return $unknown ? null : array();
    }

    /**
     * The footprint checks in scan order, evaluated lazily.
     *
     * @param Environment $env Environment.
     * @return array<string, callable(): (bool|null)>
     */
    private static function checks(Environment $env) {
        return array(
            'plugins' => static function () use ($env) {
                return self::plugins($env);
            },
            'options' => static function () use ($env) {
                return self::options($env);
            },
            'cron' => static function () use ($env) {
                return self::cron($env);
            },
            'tables' => static function () use ($env) {
                return self::legacy_table_present($env);
            },
            'post_meta' => static function () use ($env) {
                return self::meta($env, $env->table('postmeta'), 'legacy_postmeta');
            },
            'orders_meta' => static function () use ($env) {
                return self::if_table($env, 'orders_meta', static function () use ($env) {
                    return self::meta($env, $env->table('orders_meta'), 'legacy_orders_meta');
                });
            },
            'user_meta' => static function () use ($env) {
                return self::meta($env, $env->table('usermeta'), 'legacy_usermeta');
            },
            'terms' => static function () use ($env) {
                return self::terms($env);
            },
            'actions' => static function () use ($env) {
                return self::if_table($env, 'actionscheduler_actions', static function () use ($env) {
                    return self::actions($env);
                });
            },
            'network' => static function () use ($env) {
                return $env->table('sitemeta') === '' ? false : self::network($env);
            },
            'tokens' => static function () use ($env) {
                return self::if_table($env, 'payment_tokens', static function () use ($env) {
                    return self::exists($env, 'legacy_tokens', $env->table('payment_tokens'), 'gateway_id', array(Keys::GATEWAY_LEGACY), array());
                });
            },
            'orders' => static function () use ($env) {
                return self::orders($env);
            },
        );
    }

    /**
     * An official plugin directory. An unnamed or unreadable plugins directory, or a
     * failed listing, is "cannot look" (null), never "none".
     *
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function plugins(Environment $env) {
        $root = rtrim(str_replace('\\', '/', $env->plugins_dir()), '/');
        if ($root === '' || !is_dir($root) || !is_readable($root) || glob($root . '/*', GLOB_ONLYDIR) === false) {
            return null;
        }
        return OfficialFootprint::plugins($env) !== array();
    }

    /**
     * Runs $check only when the named table exists.
     *
     * @param Environment             $env   Environment.
     * @param string                  $table An Environment::table() name.
     * @param callable(): (bool|null) $check The check.
     * @return bool|null
     */
    private static function if_table(Environment $env, $table, callable $check) {
        $present = $env->table_present($env->table($table));
        return $present === true ? $check() : $present;
    }

    /**
     * An order paid with the legacy gateway: in the HPOS orders table when it exists, and
     * in post meta (`_payment_method`), so a store whose other traces were removed still
     * stays legacy. Each is a LIMIT 1 probe.
     *
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function orders(Environment $env) {
        $hpos = self::if_table($env, 'orders', static function () use ($env) {
            return self::exists($env, 'legacy_orders', $env->table('orders'), 'payment_method', array(Keys::GATEWAY_LEGACY), array());
        });
        if ($hpos === true) {
            return true;
        }
        $posts = self::count_positive($env->select_var(
            'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1) AS legacy_order_payment_method',
            array($env->table('postmeta'), '_payment_method', Keys::GATEWAY_LEGACY)
        ));
        if ($posts === true) {
            return true;
        }
        return ($hpos === null || $posts === null) ? null : false;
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
        // The official update-checker family is matched exactly below (Task 1 R1): the bare
        // `upayments` slug belongs to whoever registered it.
        $prefixes = array();
        foreach (Keys::ephemeral_storage() as $prefix => $storage) {
            if ($storage === 'option') {
                $prefixes[] = $prefix;
            } elseif ($storage === 'transient') {
                $prefixes[] = '_transient_' . $prefix;
                $prefixes[] = '_transient_timeout_' . $prefix;
            }
        }
        $found = self::exists($env, 'legacy_options', $env->table('options'), 'option_name', $exact, $prefixes);
        if ($found === true) {
            return true;
        }
        $checker = self::update_checker($env, 'legacy_update_checker', $env->table('options'), 'option_name');
        return $checker === true ? true : (($found === null || $checker === null) ? null : false);
    }

    /** Most candidate update-checker names read; a full page without a match is unknown. */
    private const UPDATE_CHECKER_NAMES_LIMIT = 100;

    /**
     * An official update-checker name (`<prefix>-V<version>`) in $table, matched through
     * Keys::is_official_update_checker_name() as Preflight and Finalize match it. A LIMIT 1
     * probe first; only when a candidate exists are the candidates read and checked in PHP.
     *
     * @param Environment $env    Environment.
     * @param string      $alias  Derived-table alias (also the query's tag).
     * @param string      $table  Table ('' when unnamed: unknown).
     * @param string      $column Name column.
     * @return bool|null
     */
    private static function update_checker(Environment $env, $alias, $table, $column) {
        if ($table === '') {
            return null;
        }
        $prefixes = Keys::official_only()['option_prefixes'];
        $likes = array();
        foreach ($prefixes as $prefix) {
            $likes[] = $env->esc_like($prefix . '-V') . '%';
        }
        $where = implode(' OR ', array_fill(0, count($likes), $column . ' LIKE %s'));
        $candidate = self::count_positive($env->select_var(
            'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE ' . $where . ' LIMIT 1) AS ' . $alias,
            array_merge(array($table), $likes)
        ));
        if ($candidate !== true) {
            return $candidate;
        }
        $names = $env->select_col(
            'SELECT name FROM (SELECT ' . $column . ' AS name FROM %i WHERE ' . $where . ' ORDER BY ' . $column
                . ' LIMIT ' . self::UPDATE_CHECKER_NAMES_LIMIT . ') AS ' . $alias . '_names',
            array_merge(array($table), $likes)
        );
        foreach ($names as $name) {
            if (Keys::is_official_update_checker_name($name, $prefixes)) {
                return true;
            }
        }
        // No list (a failed read) or a full page without a match: cannot say "none".
        return ($names === array() || count($names) >= self::UPDATE_CHECKER_NAMES_LIMIT) ? null : false;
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
                if (Keys::is_official_update_checker_name($hook, $official['cron_hook_prefixes'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The legacy billing table or the official subscriptions table, one portable
     * SHOW TABLES LIKE probe each (Environment::table_present(), case-insensitive).
     *
     * @param Environment $env Environment.
     * @return bool|null
     */
    private static function legacy_table_present(Environment $env) {
        $unknown = false;
        foreach (array_merge(array_keys(Keys::tables()), Keys::official_only()['tables']) as $name) {
            $present = $env->table_present($env->table('prefix') . $name);
            if ($present === true) {
                return true;
            }
            $unknown = $unknown || $present === null;
        }
        return $unknown ? null : false;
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
            array($env->table('terms'), $env->table('term_taxonomy'), 'product_type', Keys::SUBSCRIPTION_PRODUCT_TYPE_LEGACY)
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
        $found = self::exists($env, 'legacy_network', $env->table('sitemeta'), 'meta_key',
            array(Keys::OFFICIAL_UPDATE_CHECKER_OPTION), array());
        if ($found === true) {
            return true;
        }
        $checker = self::update_checker($env, 'legacy_sitemeta_update_checker', $env->table('sitemeta'), 'meta_key');
        return $checker === true ? true : (($found === null || $checker === null) ? null : false);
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
