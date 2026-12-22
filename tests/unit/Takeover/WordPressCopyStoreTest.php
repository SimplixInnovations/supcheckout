<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\CopyStore;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\WordPressCopyStore;

/**
 * 0b Task 6: the SQL the WordPress copy store sends. Real MySQL behaviour is the Task 12
 * migration matrix; this pins the statement shapes: prepared, identifiers through %i,
 * bounded, ascending, INSERT IGNORE for the copy, and the one CycleClaim schema.
 */
final class WordPressCopyStoreTest extends TestCase {
    /** @var object */
    private $db;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        $this->db = new class() {
            public $prefix = 'wp_';
            public $posts = 'wp_posts';
            public $postmeta = 'wp_postmeta';
            public $usermeta = 'wp_usermeta';
            public $options = 'wp_options';
            /** @var string */
            public $last_error = '';
            /** @var list<array{query:string,args:list<mixed>}> */
            public $prepared = array();
            /** @var list<string> */
            public $executed = array();
            /** @var list<mixed> */
            public $col = array();
            /** @var mixed */
            public $var = null;
            /** @var mixed */
            public $results = array();

            public function prepare($query, ...$args) {
                if (count($args) === 1 && is_array($args[0])) {
                    $args = $args[0];
                }
                $this->prepared[] = array('query' => (string) $query, 'args' => array_values($args));
                return 'prepared#' . (count($this->prepared) - 1);
            }
            public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
            public function get_col($sql) { $this->executed[] = $sql; return $this->col; }
            public function get_var($sql) { $this->executed[] = $sql; return $this->var; }
            public function get_results($sql, $output = null) { $this->executed[] = $sql; return $this->results; }
            public function query($sql) { $this->executed[] = $sql; return 1; }
            public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
        };
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
    }

    public function test_the_legacy_storage_order_selection_is_bounded_ascending_and_covers_both_gateways_and_every_legacy_key(): void {
        $this->db->col = array('7', '9', 'x', '0');

        $ids = (new WordPressCopyStore())->order_ids_after(5, 50);

        self::assertSame(array(7, 9), $ids, 'only positive numeric IDs');
        $statement = $this->db->prepared[0];
        self::assertStringContainsString('p.ID > %d', $statement['query']);
        self::assertStringContainsString("m.meta_key = '_payment_method'", $statement['query']);
        self::assertStringEndsWith('ORDER BY p.ID ASC LIMIT %d', $statement['query']);
        self::assertSame(array('wp_posts', 5, 'shop_order', 'wp_postmeta'), array_slice($statement['args'], 0, 4));
        self::assertSame(Keys::gateway_ids(), array_slice($statement['args'], 4, 2));
        self::assertSame(array_keys(Keys::order_meta()), array_slice($statement['args'], 6, count(Keys::order_meta())));
        self::assertSame(50, end($statement['args']));
        self::assertSame(substr_count($statement['query'], '%'), count($statement['args']), 'one argument per placeholder');
        self::assertSame(array('prepared#0'), $this->db->executed);
    }

    public function test_user_selection_matches_the_exact_keys_and_the_escaped_provenance_prefix(): void {
        (new WordPressCopyStore())->user_ids_after(10, 50);
        (new WordPressCopyStore())->legacy_user_meta_keys(11);

        foreach ($this->db->prepared as $statement) {
            self::assertContains('\\_upay\\_customer\\_token\\_v2\\_b%', $statement['args']);
            foreach (array_keys(Keys::user_meta()) as $key) {
                self::assertContains($key, $statement['args']);
            }
            self::assertSame(substr_count($statement['query'], '%'), count($statement['args']));
        }
        self::assertStringEndsWith('ORDER BY user_id ASC LIMIT %d', $this->db->prepared[0]['query']);
        self::assertStringContainsString('user_id = %d', $this->db->prepared[1]['query']);
    }

    public function test_product_selection_is_bounded_to_products_carrying_the_legacy_flag(): void {
        (new WordPressCopyStore())->product_ids_after(0, 50);

        $statement = $this->db->prepared[0];
        self::assertStringEndsWith('ORDER BY m.post_id ASC LIMIT %d', $statement['query']);
        self::assertSame(array('wp_postmeta', 'wp_posts', 0, '_upay_disable_subscription', 'product', 'product_variation', 50), $statement['args']);
    }

    public function test_the_table_copy_is_insert_ignore_by_key_range_with_identifiers_as_placeholders(): void {
        $columns = array('cycle_key', 'state');

        self::assertTrue((new WordPressCopyStore())->table_insert_missing($columns, 'aa', 'ff'));

        $statement = $this->db->prepared[0];
        self::assertSame('INSERT IGNORE INTO %i (%i, %i) SELECT %i, %i FROM %i WHERE %i > %s AND %i <= %s ORDER BY %i ASC', $statement['query']);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'cycle_key', 'state', 'cycle_key', 'state', 'wp_upayments_billing_attempts', 'cycle_key', 'aa', 'cycle_key', 'ff', 'cycle_key'), $statement['args']);
    }

    public function test_refresh_replaces_exactly_the_listed_keys_from_the_legacy_table(): void {
        (new WordPressCopyStore())->table_replace(array('cycle_key', 'state'), array('k1', 'k2'));

        $statement = $this->db->prepared[0];
        self::assertSame('REPLACE INTO %i (%i, %i) SELECT %i, %i FROM %i WHERE %i IN (%s, %s)', $statement['query']);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'cycle_key', 'state', 'cycle_key', 'state', 'wp_upayments_billing_attempts', 'cycle_key', 'k1', 'k2'), $statement['args']);
    }

    public function test_orphan_deletion_targets_only_new_rows_without_a_legacy_row(): void {
        $store = new WordPressCopyStore();

        self::assertTrue($store->table_delete_orphans('aa', 'ff'));
        self::assertTrue($store->table_delete_orphans('ff', null));

        self::assertSame('DELETE n FROM %i n LEFT JOIN %i l ON l.cycle_key = n.cycle_key WHERE n.cycle_key > %s AND n.cycle_key <= %s AND l.cycle_key IS NULL', $this->db->prepared[0]['query']);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'wp_upayments_billing_attempts', 'aa', 'ff'), $this->db->prepared[0]['args']);
        self::assertSame('DELETE n FROM %i n LEFT JOIN %i l ON l.cycle_key = n.cycle_key WHERE n.cycle_key > %s AND l.cycle_key IS NULL', $this->db->prepared[1]['query']);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'wp_upayments_billing_attempts', 'ff'), $this->db->prepared[1]['args']);
    }

    public function test_checksums_cover_every_column_with_null_flags(): void {
        $this->db->results = array(array('row_key' => 'k1', 'row_sum' => str_repeat('a', 32)));

        $sums = (new WordPressCopyStore())->table_checksums(CopyStore::TABLE_NEW, array('cycle_key', 'payment_id'), '', 'zz');

        self::assertSame(array('k1' => str_repeat('a', 32)), $sums);
        $statement = $this->db->prepared[0];
        self::assertStringContainsString("MD5(CONCAT_WS('|', HEX(%i), ISNULL(%i), HEX(%i), ISNULL(%i)))", $statement['query']);
        self::assertStringEndsWith('AND %i <= %s ORDER BY %i ASC', $statement['query']);
        self::assertSame(array('cycle_key', 'cycle_key', 'cycle_key', 'payment_id', 'payment_id', 'wp_supcheckout_billing_attempts', 'cycle_key', '', 'cycle_key', 'zz', 'cycle_key'), $statement['args']);

        (new WordPressCopyStore())->table_checksums(CopyStore::TABLE_LEGACY, array('cycle_key'), 'k1', null);
        self::assertStringEndsWith('ORDER BY %i ASC LIMIT %d', $this->db->prepared[1]['query'], 'an open range is still bounded');
    }

    public function test_keys_and_counts_read_the_named_role_and_refuse_anything_else(): void {
        $store = new WordPressCopyStore();
        $this->db->var = '42';
        self::assertSame(42, $store->table_count(CopyStore::TABLE_LEGACY));
        self::assertSame(array('wp_upayments_billing_attempts'), $this->db->prepared[0]['args']);

        $store->table_keys_after(CopyStore::TABLE_LEGACY, 'k', 500);
        self::assertSame('SELECT %i FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d', $this->db->prepared[1]['query']);
        self::assertSame(500, end($this->db->prepared[1]['args']));

        $this->expectException(\InvalidArgumentException::class);
        $store->table_count('wp_users');
    }

    public function test_stale_claims_count_only_legacy_claimed_rows_older_than_the_bound(): void {
        $this->db->var = 'wp_upayments_billing_attempts';
        (new WordPressCopyStore())->table_stale_claims('2026-10-17 00:00:00');
        $statement = end($this->db->prepared);
        self::assertSame('SELECT COUNT(*) FROM %i WHERE state = %s AND updated_gmt < %s', $statement['query']);
        self::assertSame(array('wp_upayments_billing_attempts', 'claimed', '2026-10-17 00:00:00'), $statement['args']);
    }

    public function test_rollback_back_sync_replaces_and_deletes_legacy_rows_from_the_new_table(): void {
        $store = new WordPressCopyStore();

        self::assertTrue($store->table_replace_into(CopyStore::TABLE_LEGACY, array('cycle_key', 'state'), array('k1')));
        self::assertTrue($store->table_delete_orphans_from(CopyStore::TABLE_LEGACY, 'aa', null));
        self::assertTrue($store->table_delete_keys(CopyStore::TABLE_NEW, array('k1', 'k2')));
        self::assertTrue($store->table_delete_keys(CopyStore::TABLE_NEW, array()), 'nothing to delete sends nothing');

        self::assertSame('REPLACE INTO %i (%i, %i) SELECT %i, %i FROM %i WHERE %i IN (%s)', $this->db->prepared[0]['query']);
        self::assertSame(array('wp_upayments_billing_attempts', 'cycle_key', 'state', 'cycle_key', 'state', 'wp_supcheckout_billing_attempts', 'cycle_key', 'k1'), $this->db->prepared[0]['args'], 'into legacy, from new');
        self::assertSame('DELETE t FROM %i t LEFT JOIN %i s ON s.cycle_key = t.cycle_key WHERE t.cycle_key > %s AND s.cycle_key IS NULL AND t.state = %s', $this->db->prepared[1]['query']);
        self::assertSame(array('wp_upayments_billing_attempts', 'wp_supcheckout_billing_attempts', 'aa', 'claimed'), $this->db->prepared[1]['args'], 'only a released claim is ever deleted');
        self::assertSame('DELETE FROM %i WHERE %i IN (%s, %s)', $this->db->prepared[2]['query']);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'cycle_key', 'k1', 'k2'), $this->db->prepared[2]['args']);
        self::assertCount(3, $this->db->prepared);
    }

    public function test_rollback_selections_find_objects_holding_only_new_names(): void {
        $store = new WordPressCopyStore();
        $store->rollback_order_ids_after(0, 50);
        $store->rollback_user_ids_after(0, 50);
        $store->new_user_meta_keys(3);
        $store->rollback_product_ids_after(0, 50);
        $this->db->var = 'wp_supcheckout_billing_attempts';
        $store->table_claims_open(CopyStore::TABLE_NEW, '2026-10-17 00:00:00');

        $orders = $this->db->prepared[0]['args'];
        foreach (array_merge(array_keys(Keys::order_meta()), array_values(Keys::order_meta()), array(Keys::TAKEOVER_COPY_MARKER)) as $key) {
            self::assertContains($key, $orders);
        }
        foreach (array(1, 2) as $index) {
            self::assertContains('\\_supcheckout\\_customer\\_token\\_v2\\_b%', $this->db->prepared[$index]['args']);
            self::assertContains('supcheckout_migration_v1', $this->db->prepared[$index]['args']);
            self::assertNotContains('\\_upay\\_customer\\_token\\_v2\\_b%', $this->db->prepared[$index]['args']);
        }
        self::assertSame(array('wp_postmeta', 'wp_posts', 0, '_supcheckout_disable_subscription', Keys::TAKEOVER_COPY_MARKER, 'product', 'product_variation', 50), $this->db->prepared[3]['args']);
        $claims = end($this->db->prepared);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'claimed', 'dispatching', '2026-10-17 00:00:00'), $claims['args'], 'the drain reads the table claims are pinned to');
        $this->db->col = array('cycle_key', 'state', 'track_id');
        $store->table_claims_open(CopyStore::TABLE_NEW, '2026-10-17 00:00:00');
        $claims = end($this->db->prepared);
        self::assertSame(array('wp_supcheckout_billing_attempts', 'claimed', 'dispatching', '2026-10-17 00:00:00', 'dispatching'), $claims['args']);
        self::assertStringContainsString('OR (state = %s AND track_id IS NOT NULL)', $claims['query'], 'a charge UPayments knows is in flight at any age');
        foreach ($this->db->prepared as $statement) {
            self::assertSame(substr_count($statement['query'], '%'), count($statement['args']), 'one argument per placeholder');
        }
    }

    public function test_finalize_selects_orders_and_products_by_legacy_keys_and_markers_alone(): void {
        $this->db->col = array('4', '8');

        self::assertSame(array(4, 8), (new WordPressCopyStore())->finalize_order_ids_after(3, 50));

        $statement = $this->db->prepared[0];
        self::assertStringNotContainsString('_payment_method', $statement['query'], 'a historical payment_method alone never selects an order');
        self::assertStringEndsWith('ORDER BY p.ID ASC LIMIT %d', $statement['query']);
        self::assertSame(array('wp_posts', 3, 'shop_order', 'wp_postmeta'), array_slice($statement['args'], 0, 4));
        self::assertSame(array_merge(array_keys(Keys::order_meta()), Keys::takeover_markers()), array_slice($statement['args'], 4, count(Keys::order_meta()) + 1));
        self::assertSame(substr_count($statement['query'], '%'), count($statement['args']));

        (new WordPressCopyStore())->finalize_product_ids_after(0, 50);
        $products = $this->db->prepared[1];
        $product_keys = array_merge(array_keys(Keys::product_meta()), Keys::takeover_markers());
        self::assertSame($product_keys, array_slice($products['args'], 3, count($product_keys)));
    }

    public function test_option_names_are_listed_by_escaped_prefix_ascending_after_a_cursor(): void {
        $this->db->col = array('upay_pm_v3_a', 'upay_pm_v3_b');

        $names = (new WordPressCopyStore())->option_names_with_prefix('_transient_upay_pm_v3_', 'upay_pm_v3_0', 500);

        self::assertSame(array('upay_pm_v3_a', 'upay_pm_v3_b'), $names);
        $statement = $this->db->prepared[0];
        self::assertSame('SELECT option_name FROM %i WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name ASC LIMIT %d', $statement['query']);
        self::assertSame(array('wp_options', '\_transient\_upay\_pm\_v3\_%', 'upay_pm_v3_0', 500), $statement['args']);
    }

    public function test_only_the_legacy_billing_table_is_ever_dropped_and_newer_rows_are_counted(): void {
        $this->db->var = null;

        self::assertTrue((new WordPressCopyStore())->drop_legacy_table(), 'gone afterwards');

        self::assertSame(array('query' => 'DROP TABLE IF EXISTS %i', 'args' => array('wp_upayments_billing_attempts')), $this->db->prepared[0]);
        self::assertCount(1, array_filter($this->db->prepared, static function ($statement) {
            return strpos($statement['query'], 'DROP') === 0;
        }), 'one drop, of the legacy role only');

        $this->db->prepared = array();
        $this->db->var = 'wp_upayments_billing_attempts';
        self::assertFalse((new WordPressCopyStore())->drop_legacy_table(), 'still there: refused');

        $this->db->prepared = array();
        $this->db->var = 'wp_upayments_billing_attempts';
        self::assertNull((new WordPressCopyStore())->table_rows_updated_after(CopyStore::TABLE_LEGACY, '2026-10-01 00:00:00'));
        self::assertSame(array('query' => 'SELECT COUNT(*) FROM %i WHERE updated_gmt > %s', 'args' => array('wp_upayments_billing_attempts', '2026-10-01 00:00:00')), end($this->db->prepared));
    }

    public function test_a_database_error_on_a_table_read_is_reported_once(): void {
        $store = new WordPressCopyStore();
        $this->db->col = array();
        $store->table_keys_after(CopyStore::TABLE_LEGACY, '', 500);
        self::assertFalse($store->table_read_failed());

        $this->db->last_error = 'Lost connection to MySQL server during query';
        self::assertSame(array(), $store->table_keys_after(CopyStore::TABLE_LEGACY, '', 500));
        $this->db->last_error = '';
        $store->table_count(CopyStore::TABLE_LEGACY);

        self::assertTrue($store->table_read_failed(), 'an error on any read since the last check');
        self::assertFalse($store->table_read_failed(), 'reset by the check');
    }

    public function test_transient_presence_is_read_from_its_rows_never_through_the_expiring_read(): void {
        // get_transient() deletes an expired transient's rows: a dry run must never call it.
        \supcheckout_test_reset_availability();
        $GLOBALS['wpdb'] = $this->db;
        $GLOBALS['supcheckout_test_ext_object_cache'] = false;
        $this->db->var = '2';
        $store = new WordPressCopyStore();

        self::assertTrue($store->transient_exists('upayments_cron_lock'), 'an expired transient still has its rows');

        self::assertSame(array(
            'query' => 'SELECT COUNT(*) FROM %i WHERE option_name IN (%s, %s)',
            'args' => array('wp_options', '_transient_upayments_cron_lock', '_transient_timeout_upayments_cron_lock'),
        ), end($this->db->prepared));
        foreach ($this->db->prepared as $statement) {
            self::assertStringStartsWith('SELECT ', $statement['query'], 'read-only');
        }
        $this->db->var = '0';
        self::assertFalse($store->transient_exists('upayments_cron_lock'));
    }

    public function test_with_an_external_object_cache_transient_presence_is_a_cache_lookup_without_deletion(): void {
        \supcheckout_test_reset_availability();
        $GLOBALS['wpdb'] = $this->db;
        $GLOBALS['supcheckout_test_ext_object_cache'] = true;
        $GLOBALS['supcheckout_test_object_cache'] = array('transient' => array('upayments_cron_lock' => '1'));
        $store = new WordPressCopyStore();

        self::assertTrue($store->transient_exists('upayments_cron_lock'));
        self::assertFalse($store->transient_exists('upay_pm_v3_0123456789abcdef'));
        self::assertSame(array(), $this->db->prepared, 'no options-table read');
        self::assertSame(array('transient' => array('upayments_cron_lock' => '1')), $GLOBALS['supcheckout_test_object_cache'], 'nothing deleted');
        $GLOBALS['supcheckout_test_ext_object_cache'] = false;
    }

    public function test_a_deleted_transient_is_confirmed_gone_from_its_rows(): void {
        \supcheckout_test_reset_availability();
        $GLOBALS['wpdb'] = $this->db;
        $GLOBALS['supcheckout_test_ext_object_cache'] = false;
        set_transient('upayments_cron_lock', '1', 60);
        $this->db->var = '0';

        self::assertTrue((new WordPressCopyStore())->delete_transient('upayments_cron_lock'));
        self::assertFalse(get_transient('upayments_cron_lock'));
        $this->db->var = '1';
        self::assertFalse((new WordPressCopyStore())->delete_transient('upayments_cron_lock'), 'a row left behind is not deleted');
    }

    public function test_an_unsafe_column_name_makes_the_column_list_unreadable(): void {
        $this->db->col = array('cycle_key', 'state`; DROP');

        self::assertSame(array(), (new WordPressCopyStore())->table_columns(CopyStore::TABLE_LEGACY));
    }

    /** A5-02: the in-request object cache, never the persistent one, for any object cache that supports it. */
    private static function define_object_cache(bool $supports_runtime_flush): void {
        $GLOBALS['supcheckout_test_cache_calls'] = array();
        $GLOBALS['supcheckout_test_supports_runtime_flush'] = $supports_runtime_flush;
        eval('function wp_cache_supports($feature) { $GLOBALS["supcheckout_test_cache_calls"][] = "supports:" . $feature; return $feature === "flush_runtime" && $GLOBALS["supcheckout_test_supports_runtime_flush"]; }');
        eval('function wp_cache_flush_runtime() { $GLOBALS["supcheckout_test_cache_calls"][] = "flush_runtime"; return true; }');
        eval('function wp_cache_flush() { $GLOBALS["supcheckout_test_cache_calls"][] = "flush"; return true; }');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a5_02_the_runtime_cache_flush_clears_only_the_in_request_cache(): void {
        self::define_object_cache(true);

        self::assertTrue((new WordPressCopyStore())->flush_runtime_cache());

        self::assertSame(array('supports:flush_runtime', 'flush_runtime'), $GLOBALS['supcheckout_test_cache_calls'], 'wp_cache_flush() (the persistent cache) is never called');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a5_02_an_object_cache_without_runtime_flush_support_is_left_alone(): void {
        self::define_object_cache(false);

        self::assertFalse((new WordPressCopyStore())->flush_runtime_cache());

        self::assertSame(array('supports:flush_runtime'), $GLOBALS['supcheckout_test_cache_calls'], 'no flush of any kind');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a5_02_a_wordpress_without_the_runtime_flush_api_is_left_alone(): void {
        self::assertFalse(function_exists('wp_cache_flush_runtime') || function_exists('wp_cache_supports'), 'precondition: neither API exists here');

        self::assertFalse((new WordPressCopyStore())->flush_runtime_cache());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_new_table_is_created_from_the_cycle_claim_schema(): void {
        $GLOBALS['supcheckout_test_dbdelta'] = array();
        eval('function dbDelta($sql) { $GLOBALS["supcheckout_test_dbdelta"][] = $sql; return array(); }');
        $this->db->var = 'wp_supcheckout_billing_attempts';

        self::assertTrue((new WordPressCopyStore())->create_new_table());

        self::assertSame(array(CycleClaim::schema_sql('wp_supcheckout_billing_attempts', 'DEFAULT CHARSET=utf8mb4')), $GLOBALS['supcheckout_test_dbdelta']);
        self::assertStringContainsString('PRIMARY KEY  (cycle_key)', $GLOBALS['supcheckout_test_dbdelta'][0]);
    }
}
