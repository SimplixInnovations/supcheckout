<?php

namespace Simplixi\SUPCheckout\Takeover;

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;

defined('ABSPATH') || exit;

/**
 * CopyStore bound to WordPress and WooCommerce (Sub-project 0b Task 6).
 *
 * Every statement is prepared: values with %s / %d and every table and column name with
 * %i, so no identifier is interpolated. Selections are bounded and ascending. Objects are
 * loaded through WooCommerce CRUD (wc_get_order() / wc_get_product()), which reads HPOS or
 * legacy storage, whichever is authoritative. The direct queries are deliberate: a copy
 * cursor must see the live rows, never a cached page.
 */
final class WordPressCopyStore implements FinalizeStore {
    /** Keys::tables() legacy name of the billing-attempts journal (CycleClaim). */
    private const LEGACY_TABLE = 'upayments_billing_attempts';
    private const KEY_COLUMN = 'cycle_key';
    private const COLUMN_PATTERN = '/^[A-Za-z0-9_]{1,64}$/D';
    /** Rows a checksum read without an upper bound returns at most. */
    private const OPEN_RANGE_LIMIT = 1001;

    /** @var bool A billing-table read hit a database error since table_read_failed() last ran. */
    private $read_failed = false;

    public function order_ids_after($after_id, $limit) {
        return $this->orders_with_keys_after($after_id, $limit, array_keys(Keys::order_meta()));
    }

    public function rollback_order_ids_after($after_id, $limit) {
        $keys = array_merge(array_keys(Keys::order_meta()), array_values(Keys::order_meta()), Keys::takeover_markers());
        return $this->orders_with_keys_after($after_id, $limit, $keys);
    }

    public function finalize_order_ids_after($after_id, $limit) {
        return $this->orders_holding_keys_after($after_id, $limit, array_merge(array_keys(Keys::order_meta()), Keys::takeover_markers()));
    }

    /**
     * @param int          $after_id    Exclusive lower bound.
     * @param int          $limit       Maximum count.
     * @param list<string> $legacy_keys Meta keys that select an order besides its payment_method.
     * @return list<int>
     */
    private function orders_with_keys_after($after_id, $limit, array $legacy_keys) {
        global $wpdb;
        $gateways = Keys::gateway_ids();
        $key_list = self::placeholders(count($legacy_keys), '%s');
        $gateway_list = self::placeholders(count($gateways), '%s');
        if (Environment::hpos_enabled()) {
            // HPOS: payment_method is a column of the orders table.
            $sql = 'SELECT o.id FROM %i o WHERE o.id > %d AND o.type = %s AND (o.payment_method IN (' . $gateway_list . ')'
                . ' OR EXISTS (SELECT 1 FROM %i m WHERE m.order_id = o.id AND m.meta_key IN (' . $key_list . ')))'
                . ' ORDER BY o.id ASC LIMIT %d';
            $args = array_merge(array($wpdb->prefix . 'wc_orders', (int) $after_id, 'shop_order'), $gateways, array($wpdb->prefix . 'wc_orders_meta'), $legacy_keys, array((int) $limit));
        } else {
            // Legacy storage: payment_method is the order post's _payment_method meta.
            $sql = "SELECT p.ID FROM %i p WHERE p.ID > %d AND p.post_type = %s AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID"
                . " AND ((m.meta_key = '_payment_method' AND m.meta_value IN (" . $gateway_list . ')) OR m.meta_key IN (' . $key_list . ')))'
                . ' ORDER BY p.ID ASC LIMIT %d';
            $args = array_merge(array($wpdb->posts, (int) $after_id, 'shop_order', $wpdb->postmeta), $gateways, $legacy_keys, array((int) $limit));
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        return self::ids($wpdb->prepare($sql, $args));
    }

    /**
     * Orders holding any of $keys, whatever their payment_method (Finalize).
     *
     * @param int          $after_id Exclusive lower bound.
     * @param int          $limit    Maximum count.
     * @param list<string> $keys     Meta keys.
     * @return list<int>
     */
    private function orders_holding_keys_after($after_id, $limit, array $keys) {
        global $wpdb;
        $key_list = self::placeholders(count($keys), '%s');
        if (Environment::hpos_enabled()) {
            $sql = 'SELECT o.id FROM %i o WHERE o.id > %d AND o.type = %s'
                . ' AND EXISTS (SELECT 1 FROM %i m WHERE m.order_id = o.id AND m.meta_key IN (' . $key_list . '))'
                . ' ORDER BY o.id ASC LIMIT %d';
            $args = array_merge(array($wpdb->prefix . 'wc_orders', (int) $after_id, 'shop_order', $wpdb->prefix . 'wc_orders_meta'), $keys, array((int) $limit));
        } else {
            $sql = 'SELECT p.ID FROM %i p WHERE p.ID > %d AND p.post_type = %s'
                . ' AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key IN (' . $key_list . '))'
                . ' ORDER BY p.ID ASC LIMIT %d';
            $args = array_merge(array($wpdb->posts, (int) $after_id, 'shop_order', $wpdb->postmeta), $keys, array((int) $limit));
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        return self::ids($wpdb->prepare($sql, $args));
    }

    public function load_order($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : false;
        return is_object($order) ? $order : null;
    }

    public function order_post_meta_reader() {
        if (!Environment::hpos_enabled()) {
            return null;
        }
        return static function ($object_id, $key) {
            $values = get_post_meta((int) $object_id, (string) $key, false);
            return is_array($values) ? $values : array();
        };
    }

    public function flush_runtime_cache() {
        // wp_cache_flush_runtime() is WordPress 6.0+, wp_cache_supports() 6.1+.
        if (!function_exists('wp_cache_flush_runtime') || !function_exists('wp_cache_supports') || !wp_cache_supports('flush_runtime')) {
            return false;
        }
        return (bool) wp_cache_flush_runtime();
    }

    public function user_ids_after($after_id, $limit) {
        global $wpdb;
        list($clause, $clause_args) = self::user_key_clause();
        $sql = 'SELECT DISTINCT user_id FROM %i WHERE user_id > %d AND ' . $clause . ' ORDER BY user_id ASC LIMIT %d';
        $args = array_merge(array($wpdb->usermeta, (int) $after_id), $clause_args, array((int) $limit));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        return self::ids($wpdb->prepare($sql, $args));
    }

    public function legacy_user_meta_keys($user_id) {
        global $wpdb;
        list($clause, $clause_args) = self::user_key_clause();
        $sql = 'SELECT DISTINCT meta_key FROM %i WHERE user_id = %d AND ' . $clause . ' ORDER BY meta_key ASC';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, array_merge(array($wpdb->usermeta, (int) $user_id), $clause_args));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; the copy must see live user meta keys.
        $keys = $wpdb->get_col($prepared);
        return is_array($keys) ? array_values(array_map('strval', $keys)) : array();
    }

    public function user_meta($user_id, $key) {
        $values = get_user_meta((int) $user_id, (string) $key, false);
        return is_array($values) ? array_values($values) : array();
    }

    public function add_unique_user_meta($user_id, $key, $slashed_value) {
        return add_user_meta((int) $user_id, (string) $key, $slashed_value, true) !== false;
    }

    public function rollback_user_ids_after($after_id, $limit) {
        global $wpdb;
        list($clause, $clause_args) = self::user_key_clause(true);
        $sql = 'SELECT DISTINCT user_id FROM %i WHERE user_id > %d AND ' . $clause . ' ORDER BY user_id ASC LIMIT %d';
        $args = array_merge(array($wpdb->usermeta, (int) $after_id), $clause_args, array((int) $limit));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        return self::ids($wpdb->prepare($sql, $args));
    }

    public function new_user_meta_keys($user_id) {
        global $wpdb;
        list($clause, $clause_args) = self::user_key_clause(true);
        $sql = 'SELECT DISTINCT meta_key FROM %i WHERE user_id = %d AND ' . $clause . ' ORDER BY meta_key ASC';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, array_merge(array($wpdb->usermeta, (int) $user_id), $clause_args));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; the rollback must see live user meta keys.
        $keys = $wpdb->get_col($prepared);
        return is_array($keys) ? array_values(array_map('strval', $keys)) : array();
    }

    public function replace_user_meta($user_id, $key, array $slashed_values) {
        delete_user_meta((int) $user_id, (string) $key);
        foreach ($slashed_values as $value) {
            if (add_user_meta((int) $user_id, (string) $key, $value) === false) {
                return false;
            }
        }
        return true;
    }

    public function delete_user_meta_key($user_id, $key) {
        delete_user_meta((int) $user_id, (string) $key);
        return $this->user_meta($user_id, $key) === array();
    }

    public function rollback_product_ids_after($after_id, $limit) {
        return $this->products_with_keys_after($after_id, $limit, array_merge(array_values(Keys::product_meta()), Keys::takeover_markers()));
    }

    public function finalize_product_ids_after($after_id, $limit) {
        return $this->products_with_keys_after($after_id, $limit, array_merge(array_keys(Keys::product_meta()), Keys::takeover_markers()));
    }

    public function product_ids_after($after_id, $limit) {
        return $this->products_with_keys_after($after_id, $limit, array_keys(Keys::product_meta()));
    }

    /**
     * @param int          $after_id    Exclusive lower bound.
     * @param int          $limit       Maximum count.
     * @param list<string> $legacy_keys Meta keys that select a product.
     * @return list<int>
     */
    private function products_with_keys_after($after_id, $limit, array $legacy_keys) {
        global $wpdb;
        $sql = 'SELECT DISTINCT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id'
            . ' WHERE m.post_id > %d AND m.meta_key IN (' . self::placeholders(count($legacy_keys), '%s') . ')'
            . ' AND p.post_type IN (%s, %s) ORDER BY m.post_id ASC LIMIT %d';
        $args = array_merge(array($wpdb->postmeta, $wpdb->posts, (int) $after_id), $legacy_keys, array('product', 'product_variation', (int) $limit));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        return self::ids($wpdb->prepare($sql, $args));
    }

    public function load_product($product_id) {
        $product = function_exists('wc_get_product') ? wc_get_product((int) $product_id) : false;
        return is_object($product) ? $product : null;
    }

    public function table_exists($which) {
        global $wpdb;
        $table = self::table($which);
        $prepared = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; schema-existence probe must not be cached.
        return $wpdb->get_var($prepared) === $table;
    }

    public function create_new_table() {
        return $this->create_table(self::TABLE_NEW);
    }

    public function create_table($which) {
        global $wpdb;
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta(CycleClaim::schema_sql(self::table($which), $wpdb->get_charset_collate()));
        return $this->table_exists($which);
    }

    public function table_replace_into($target, array $columns, array $keys) {
        global $wpdb;
        if ($keys === array()) {
            return true;
        }
        $list = self::placeholders(count($columns), '%i');
        $sql = 'REPLACE INTO %i (' . $list . ') SELECT ' . $list . ' FROM %i WHERE %i IN (' . self::placeholders(count($keys), '%s') . ')';
        $args = array_merge(
            array(self::table($target)),
            $columns,
            $columns,
            array(self::table(self::other($target)), self::KEY_COLUMN),
            array_map('strval', $keys)
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and %i / %s placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above with a dynamic placeholder list; rollback back-syncs the plugin-owned billing tables.
        return $wpdb->query($prepared) !== false;
    }

    public function table_delete_orphans_from($target, $after_key, $upto_key) {
        global $wpdb;
        $sql = 'DELETE t FROM %i t LEFT JOIN %i s ON s.cycle_key = t.cycle_key WHERE t.cycle_key > %s'
            . ($upto_key === null ? '' : ' AND t.cycle_key <= %s')
            . ' AND s.cycle_key IS NULL AND t.state = %s';
        $args = array(self::table($target), self::table(self::other($target)), (string) $after_key);
        if ($upto_key !== null) {
            $args[] = (string) $upto_key;
        }
        $args[] = 'claimed';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; mirrors the plugin-owned billing tables row for row.
        return $wpdb->query($prepared) !== false;
    }

    public function table_states($which, array $keys) {
        global $wpdb;
        if ($keys === array()) {
            return array();
        }
        $sql = 'SELECT %i AS row_key, state AS row_state FROM %i WHERE %i IN (' . self::placeholders(count($keys), '%s') . ')';
        $args = array_merge(array(self::KEY_COLUMN, self::table($which), self::KEY_COLUMN), array_map('strval', $keys));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above with a dynamic placeholder list; the back-sync must compare live claim states.
        $rows = $wpdb->get_results($prepared, defined('ARRAY_A') ? constant('ARRAY_A') : 'ARRAY_A');
        $this->note_read();
        $states = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            if (is_array($row) && isset($row['row_key'], $row['row_state'])) {
                $states[(string) $row['row_key']] = (string) $row['row_state'];
            }
        }
        return $states;
    }

    public function table_count_state($which, $state) {
        global $wpdb;
        if (!$this->table_exists($which)) {
            return 0;
        }
        $prepared = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE state = %s', self::table($which), (string) $state);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the back-sync precheck must count live rows.
        $count = $wpdb->get_var($prepared);
        $this->note_read();
        return is_numeric($count) ? (int) $count : null;
    }

    public function table_delete_keys($which, array $keys) {
        global $wpdb;
        if ($keys === array()) {
            return true;
        }
        $sql = 'DELETE FROM %i WHERE %i IN (' . self::placeholders(count($keys), '%s') . ')';
        $args = array_merge(array(self::table($which), self::KEY_COLUMN), array_map('strval', $keys));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above with a dynamic placeholder list; removes the takeover's copies from the plugin-owned new table.
        return $wpdb->query($prepared) !== false;
    }

    public function table_columns($which) {
        global $wpdb;
        $prepared = $wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION ASC',
            self::table($which)
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; live schema read.
        $columns = $wpdb->get_col($prepared);
        $this->note_read();
        if (!is_array($columns)) {
            return array();
        }
        $out = array();
        foreach ($columns as $column) {
            if (!is_string($column) || preg_match(self::COLUMN_PATTERN, $column) !== 1) {
                return array();
            }
            $out[] = $column;
        }
        return $out;
    }

    public function table_keys_after($which, $after_key, $limit) {
        global $wpdb;
        $prepared = $wpdb->prepare(
            'SELECT %i FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d',
            self::KEY_COLUMN,
            self::table($which),
            self::KEY_COLUMN,
            (string) $after_key,
            self::KEY_COLUMN,
            (int) $limit
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the cursor must see live rows.
        $keys = $wpdb->get_col($prepared);
        $this->note_read();
        return is_array($keys) ? array_values(array_map('strval', $keys)) : array();
    }

    public function table_insert_missing(array $columns, $after_key, $upto_key) {
        global $wpdb;
        $list = self::placeholders(count($columns), '%i');
        $sql = 'INSERT IGNORE INTO %i (' . $list . ') SELECT ' . $list . ' FROM %i WHERE %i > %s AND %i <= %s ORDER BY %i ASC';
        $args = array_merge(
            array(self::table(self::TABLE_NEW)),
            $columns,
            $columns,
            array(self::table(self::TABLE_LEGACY), self::KEY_COLUMN, (string) $after_key, self::KEY_COLUMN, (string) $upto_key, self::KEY_COLUMN)
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and %i placeholders, one per column.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; copy into the takeover-owned new table.
        return $wpdb->query($prepared) !== false;
    }

    public function table_replace(array $columns, array $keys) {
        global $wpdb;
        if ($keys === array()) {
            return true;
        }
        $list = self::placeholders(count($columns), '%i');
        $sql = 'REPLACE INTO %i (' . $list . ') SELECT ' . $list . ' FROM %i WHERE %i IN (' . self::placeholders(count($keys), '%s') . ')';
        $args = array_merge(
            array(self::table(self::TABLE_NEW)),
            $columns,
            $columns,
            array(self::table(self::TABLE_LEGACY), self::KEY_COLUMN),
            array_map('strval', $keys)
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and %i / %s placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; refresh the takeover's own copies.
        return $wpdb->query($prepared) !== false;
    }

    public function table_delete_orphans($after_key, $upto_key) {
        global $wpdb;
        $sql = 'DELETE n FROM %i n LEFT JOIN %i l ON l.cycle_key = n.cycle_key WHERE n.cycle_key > %s'
            . ($upto_key === null ? '' : ' AND n.cycle_key <= %s')
            . ' AND l.cycle_key IS NULL';
        $args = array(self::table(self::TABLE_NEW), self::table(self::TABLE_LEGACY), (string) $after_key);
        if ($upto_key !== null) {
            $args[] = (string) $upto_key;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; removes orphan copies from the takeover-owned new table.
        return $wpdb->query($prepared) !== false;
    }

    public function table_checksums($which, array $columns, $after_key, $upto_key) {
        global $wpdb;
        $parts = array();
        $part_args = array();
        foreach ($columns as $column) {
            // HEX keeps the separator out of every value; ISNULL tells NULL from ''.
            $parts[] = 'HEX(%i), ISNULL(%i)';
            $part_args[] = $column;
            $part_args[] = $column;
        }
        $sql = "SELECT %i AS row_key, MD5(CONCAT_WS('|', " . implode(', ', $parts) . ')) AS row_sum FROM %i WHERE %i > %s';
        $args = array_merge(array(self::KEY_COLUMN), $part_args, array(self::table($which), self::KEY_COLUMN, (string) $after_key));
        if ($upto_key === null) {
            $sql .= ' ORDER BY %i ASC LIMIT %d';
            $args = array_merge($args, array(self::KEY_COLUMN, self::OPEN_RANGE_LIMIT));
        } else {
            $sql .= ' AND %i <= %s ORDER BY %i ASC';
            $args = array_merge($args, array(self::KEY_COLUMN, (string) $upto_key, self::KEY_COLUMN));
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal SQL and placeholders.
        $prepared = $wpdb->prepare($sql, $args);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; verification must read live rows.
        $rows = $wpdb->get_results($prepared, defined('ARRAY_A') ? constant('ARRAY_A') : 'ARRAY_A');
        $this->note_read();
        $sums = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            if (is_array($row) && isset($row['row_key'], $row['row_sum'])) {
                $sums[(string) $row['row_key']] = (string) $row['row_sum'];
            }
        }
        return $sums;
    }

    public function table_count($which) {
        global $wpdb;
        $prepared = $wpdb->prepare('SELECT COUNT(*) FROM %i', self::table($which));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; verification must read live rows.
        $count = $wpdb->get_var($prepared);
        $this->note_read();
        return is_numeric($count) ? (int) $count : null;
    }

    public function table_open_claims($since_gmt) {
        return $this->table_claims_open(self::TABLE_LEGACY, $since_gmt);
    }

    public function table_stale_claims($before_gmt) {
        return $this->table_claims_stale(self::TABLE_LEGACY, $before_gmt);
    }

    public function table_claims_open($which, $since_gmt) {
        global $wpdb;
        if (!$this->table_exists($which)) {
            return 0;
        }
        $prepared = $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE state IN (%s, %s) AND updated_gmt >= %s',
            self::table($which),
            'claimed',
            'dispatching',
            (string) $since_gmt
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the drain must see live claim state.
        $count = $wpdb->get_var($prepared);
        $this->note_read();
        return is_numeric($count) ? (int) $count : null;
    }

    public function table_claims_stale($which, $before_gmt) {
        global $wpdb;
        if (!$this->table_exists($which)) {
            return 0;
        }
        $prepared = $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE state = %s AND updated_gmt < %s',
            self::table($which),
            'claimed',
            (string) $before_gmt
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the drain must see live claim state.
        $count = $wpdb->get_var($prepared);
        $this->note_read();
        return is_numeric($count) ? (int) $count : null;
    }

    public function option_names_with_prefix($prefix, $after_name, $limit) {
        global $wpdb;
        $prepared = $wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name ASC LIMIT %d',
            $wpdb->options,
            $wpdb->esc_like((string) $prefix) . '%',
            (string) $after_name,
            (int) $limit
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; Finalize enumerates live option names by prefix (no API lists them).
        $names = $wpdb->get_col($prepared);
        return is_array($names) ? array_values(array_map('strval', $names)) : array();
    }

    /**
     * R3: on multisite, the sitemeta keys of the current network with this prefix. Read only,
     * for Finalize's report; nothing in sitemeta is ever written or deleted.
     *
     * @param string $prefix     Prefix.
     * @param string $after_name Exclusive lower bound.
     * @param int    $limit      Maximum count.
     * @return list<string>
     */
    public function network_option_names_with_prefix($prefix, $after_name, $limit) {
        global $wpdb;
        if (!function_exists('is_multisite') || !is_multisite() || !isset($wpdb->sitemeta) || !is_string($wpdb->sitemeta) || $wpdb->sitemeta === '') {
            return array();
        }
        $network_id = function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;
        $prepared = $wpdb->prepare(
            'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s AND meta_key > %s ORDER BY meta_key ASC LIMIT %d',
            $wpdb->sitemeta,
            $network_id,
            $wpdb->esc_like((string) $prefix) . '%',
            (string) $after_name,
            (int) $limit
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; Finalize reports network option names by prefix (no API lists them).
        $names = $wpdb->get_col($prepared);
        return is_array($names) ? array_values(array_map('strval', $names)) : array();
    }

    /**
     * Read-only presence (Finalize::plan() and the removal): never get_transient(), which
     * deletes an expired transient's rows. Without an external object cache, the value or
     * timeout row in the options table; with one, a cache lookup (wp_cache_get() never deletes).
     *
     * @param string $name Transient name.
     * @return bool
     */
    public function transient_exists($name) {
        global $wpdb;
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            $found = false;
            wp_cache_get((string) $name, 'transient', false, $found);
            return (bool) $found;
        }
        $prepared = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE option_name IN (%s, %s)', $wpdb->options, '_transient_' . $name, '_transient_timeout_' . $name);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; a read-only presence check that must not expire (delete) the transient as get_transient() does.
        $count = $wpdb->get_var($prepared);
        return is_numeric($count) && (int) $count > 0;
    }

    public function delete_transient($name) {
        delete_transient((string) $name);
        return !$this->transient_exists($name);
    }

    public function named_table_exists($unprefixed) {
        global $wpdb;
        $table = $wpdb->prefix . (string) $unprefixed;
        $prepared = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; schema-existence probe must not be cached.
        return $wpdb->get_var($prepared) === $table;
    }

    public function users_with_meta($key) {
        global $wpdb;
        $prepared = $wpdb->prepare('SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s', $wpdb->usermeta, (string) $key);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; Finalize reports a live count.
        return (int) $wpdb->get_var($prepared);
    }

    public function table_rows_updated_after($which, $since_gmt) {
        global $wpdb;
        if (!$this->table_exists($which)) {
            return 0;
        }
        $prepared = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE updated_gmt > %s', self::table($which), (string) $since_gmt);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; Finalize must count live rows.
        $count = $wpdb->get_var($prepared);
        $this->note_read();
        return is_numeric($count) ? (int) $count : null;
    }

    public function drop_legacy_table() {
        global $wpdb;
        $prepared = $wpdb->prepare('DROP TABLE IF EXISTS %i', self::table(self::TABLE_LEGACY));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above with the identifier through %i. Schema change by design: Finalize retires the plugin-owned legacy billing-attempts table (never the table in use) only under the Quiesce lease, after the drain, when no legacy row is claimed, dispatching or newer than the cutover and every legacy row is covered by an equal or later state in the new table (Finalize::table_verdict(), BillingTableCopier::covers()).
        $wpdb->query($prepared);
        return !$this->table_exists(self::TABLE_LEGACY);
    }

    public function post_status($post_id) {
        $status = function_exists('get_post_status') ? get_post_status((int) $post_id) : false;
        return is_string($status) && $status !== '' ? $status : null;
    }

    public function table_read_failed() {
        $failed = $this->read_failed;
        $this->read_failed = false;
        return $failed;
    }

    /**
     * Remember a database error on the billing-table read just made: wpdb returns an empty
     * list or null on an error, which must never pass for "no rows" (Finalize's table drop).
     *
     * @return void
     */
    private function note_read() {
        global $wpdb;
        if (isset($wpdb->last_error) && is_string($wpdb->last_error) && $wpdb->last_error !== '') {
            $this->read_failed = true;
        }
    }

    /**
     * @param string $which CopyStore::TABLE_LEGACY or CopyStore::TABLE_NEW.
     * @return string Prefixed table name.
     * @throws \InvalidArgumentException For any other role.
     */
    private static function table($which) {
        global $wpdb;
        $tables = Keys::tables();
        if ($which === self::TABLE_LEGACY) {
            return $wpdb->prefix . self::LEGACY_TABLE;
        }
        if ($which === self::TABLE_NEW && isset($tables[self::LEGACY_TABLE])) {
            return $wpdb->prefix . $tables[self::LEGACY_TABLE];
        }
        throw new \InvalidArgumentException('Unknown billing-attempts table role.');
    }

    /**
     * @param string $which CopyStore::TABLE_LEGACY or CopyStore::TABLE_NEW.
     * @return string The other role.
     */
    private static function other($which) {
        return $which === self::TABLE_LEGACY ? self::TABLE_NEW : self::TABLE_LEGACY;
    }

    /**
     * Legacy user meta names (Keys::user_meta() keys or anything under a legacy prefix), or
     * with $new the new names under the same rules.
     *
     * @param bool $new New names instead of legacy ones.
     * @return array{0:string, 1:list<string>} SQL clause and its arguments.
     */
    private static function user_key_clause($new = false) {
        global $wpdb;
        $exact = $new ? array_values(Keys::user_meta()) : array_keys(Keys::user_meta());
        $likes = array();
        foreach ($new ? array_values(Keys::user_meta_prefixes()) : array_keys(Keys::user_meta_prefixes()) as $prefix) {
            $likes[] = $wpdb->esc_like($prefix) . '%';
        }
        $clause = '(meta_key IN (' . self::placeholders(count($exact), '%s') . ')' . str_repeat(' OR meta_key LIKE %s', count($likes)) . ')';
        return array($clause, array_merge($exact, $likes));
    }

    /**
     * @param mixed $prepared Prepared statement.
     * @return list<int>
     */
    private static function ids($prepared) {
        global $wpdb;
        if (!is_string($prepared) || $prepared === '') {
            return array();
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller; the cursor must see live rows.
        $ids = $wpdb->get_col($prepared);
        $out = array();
        foreach (is_array($ids) ? $ids : array() as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $out[] = (int) $id;
            }
        }
        return $out;
    }

    /**
     * @param int    $count       Count.
     * @param string $placeholder '%s' or '%i'.
     * @return string Comma-separated placeholders.
     */
    private static function placeholders($count, $placeholder) {
        return implode(', ', array_fill(0, max(1, (int) $count), $placeholder));
    }
}
