<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\CachePurger;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\FreshInstall;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\StaleGatewayChoice;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * WordPress.org readiness B3: a store with no legacy footprint starts in the SUPCheckout
 * namespace. Classification happens once per site, is fail-closed toward the legacy names
 * and never touches anything but SUPCheckout's own takeover-state record.
 */
final class FreshInstallTest extends TestCase {
    private const OPTION = 'supcheckout_takeover_state_v1';

    /** @var list<string> */
    private $dirs = array();

    /** @var string An empty, readable plugins directory (review L2: '' is unknown). */
    private static $plugins = '';

    public static function setUpBeforeClass(): void {
        self::$plugins = PreflightFixtures::plugins_dir(array());
    }

    public static function tearDownAfterClass(): void {
        PreflightFixtures::remove_dir(self::$plugins);
    }

    /**
     * SHOW TABLES LIKE handler: the named tables exist (compared after unescaping LIKE).
     *
     * @param list<string> $names
     * @return callable(array<int, mixed>): list<string>
     */
    private static function tables(array $names): callable {
        return static function (array $args) use ($names) {
            $wanted = str_replace(array('\\_', '\\%'), array('_', '%'), (string) $args[0]);
            foreach ($names as $name) {
                if (strtolower($name) === strtolower($wanted)) {
                    return array($name);
                }
            }
            return array();
        };
    }

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    protected function tearDown(): void {
        foreach ($this->dirs as $dir) {
            PreflightFixtures::remove_dir($dir);
        }
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    /**
     * A clean store: every footprint query answers "none".
     *
     * @param array<string, mixed> $handlers Handlers matched before the clean defaults.
     */
    private static function db(array $handlers = array()): PreflightFakeDb {
        return new PreflightFakeDb($handlers + array(
            'SHOW TABLES LIKE' => array(),
            'AS legacy_' => '0',
        ));
    }

    /**
     * @param array<string, mixed> $overrides Environment fields; 'option_values' feeds options.
     */
    private static function env(array $overrides = array()): Environment {
        return PreflightFixtures::env($overrides + array('option_values' => array(), 'db' => self::db(), 'plugins_dir' => self::$plugins));
    }

    /** @return array<string, mixed> */
    private static function stored(): array {
        $decoded = json_decode((string) $GLOBALS['supcheckout_test_options'][self::OPTION], true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    public function test_a_store_without_legacy_footprint_records_a_fresh_finalized_state(): void {
        self::assertSame(FreshInstall::FRESH, FreshInstall::classify(self::env()));

        $stored = self::stored();
        self::assertSame('finalized', $stored['status']);
        self::assertTrue($stored['fresh_install']);
        self::assertSame(0, $stored['cut_over_at'], 'no cutover ever happened');
        self::assertTrue(TakeoverState::is_fresh_install());
        self::assertTrue(TakeoverState::is_cut_over());
    }

    public function test_a_fresh_store_resolves_every_keys_name_to_supcheckout(): void {
        FreshInstall::classify(self::env());

        self::assertSame('supcheckout', Keys::gateway_id());
        self::assertSame('supcheckout', Keys::callback_route());
        self::assertSame(array('woocommerce_supcheckout_settings', 'woocommerce_upayments_settings', 'woocommerce_your_gateway_id_settings'), Keys::settings_option_names());
        self::assertSame(array('_supcheckout_provider_order_id'), Keys::write_keys('UPayments_order_id'));
        self::assertSame(array('supcheckout_token_identity_secret_v2'), Keys::write_keys('upayments_token_identity_secret_v2'));
        self::assertSame(array('supcheckout_order_lock_v1_42'), Keys::ephemeral_names('simplixpay_upay_order_lock_v1_42'));
        self::assertSame('supcheckout_process_subscriptions', Keys::cron_hook('upay_process_subscriptions'));
        // Keys::table() follows the same is_cut_over() switch to supcheckout_billing_attempts.
        self::assertTrue(TakeoverState::is_cut_over());
    }

    public function test_the_fresh_record_has_nothing_pending_for_the_purge_or_the_mirror_grace(): void {
        FreshInstall::classify(self::env());

        $state = TakeoverState::get();
        self::assertFalse(CachePurger::pending($state), 'no transition ran, so no cache purge is owed');
        self::assertFalse(Finalize::pending($state), 'no legacy removal is owed');
        self::assertFalse(Rollback::removal_pending($state));
        self::assertFalse(StaleGatewayChoice::in_grace(time()), 'no stale upayments session to mirror');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function legacy_signals(): array {
        return array(
            'legacy settings option' => array(array('db' => self::db(array('AS legacy_options' => '1')))),
            'legacy token secret' => array(array('db' => self::db(array('AS legacy_options' => static function (array $args) {
                return in_array('upayments_token_identity_secret_v2', $args, true) ? '1' : '0';
            })))),
            'legacy post meta' => array(array('db' => self::db(array('AS legacy_postmeta' => '1')))),
            'legacy HPOS order meta' => array(array('db' => self::db(array(
                'SHOW TABLES LIKE' => self::tables(array('wp_wc_orders_meta')),
                'AS legacy_orders_meta' => '1',
            )))),
            'legacy user meta' => array(array('db' => self::db(array('AS legacy_usermeta' => '1')))),
            'legacy billing table' => array(array('db' => self::db(array('SHOW TABLES LIKE' => self::tables(array('wp_upayments_billing_attempts')))))),
            'official subscriptions table' => array(array('db' => self::db(array('SHOW TABLES LIKE' => self::tables(array('wp_upay_subscriptions')))))),
            // Review L3: an old gateway's saved tokens or orders without any other trace.
            'saved upayments token' => array(array('db' => self::db(array(
                'SHOW TABLES LIKE' => self::tables(array('wp_woocommerce_payment_tokens')),
                'AS legacy_tokens' => '1',
            )))),
            'HPOS order paid with upayments' => array(array('db' => self::db(array(
                'SHOW TABLES LIKE' => self::tables(array('wp_wc_orders')),
                'AS legacy_orders' => '1',
            )))),
            'post-stored order paid with upayments' => array(array('db' => self::db(array('AS legacy_order_payment_method' => '1')))),
            'legacy subscription product type term' => array(array('db' => self::db(array('AS legacy_terms' => '1')))),
            'legacy Action Scheduler hook' => array(array('db' => self::db(array(
                'SHOW TABLES LIKE' => self::tables(array('wp_actionscheduler_actions')),
                'AS legacy_actions' => '1',
            )))),
            'legacy WP-Cron hook' => array(array('option_values' => array('cron' => array(
                1800000000 => array('upay_process_subscriptions' => array()),
                'version' => 2,
            )))),
            'official WP-Cron hook' => array(array('option_values' => array('cron' => array(
                1800000000 => array('upay_hourly_cron_job' => array()),
            )))),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @dataProvider legacy_signals
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('legacy_signals')]
    public function test_any_legacy_signal_keeps_the_legacy_names(array $overrides): void {
        self::assertSame(FreshInstall::LEGACY, FreshInstall::classify(self::env($overrides)));

        self::assertSame('idle', self::stored()['status'], 'classified once, as the idle store it always was');
        self::assertArrayNotHasKey('fresh_install', self::stored());
        self::assertFalse(TakeoverState::is_fresh_install());
        self::assertSame('upayments', Keys::gateway_id());
        self::assertSame(array('UPayments_order_id'), Keys::write_keys('UPayments_order_id'));
    }

    public function test_official_plugin_files_keep_the_legacy_names(): void {
        $dir = PreflightFixtures::plugins_dir(array('upayments' => '3.2.6'));
        $this->dirs[] = $dir;

        self::assertSame(FreshInstall::LEGACY, FreshInstall::classify(self::env(array('plugins_dir' => $dir))));
        self::assertSame('upayments', Keys::gateway_id());
    }

    public function test_the_network_update_checker_keeps_the_legacy_names_on_multisite(): void {
        $db = self::db(array('AS legacy_network' => '1'));
        $db->sitemeta = 'wp_sitemeta';

        self::assertSame(FreshInstall::LEGACY, FreshInstall::classify(self::env(array('db' => $db))));
    }

    /**
     * A fake table of names: every query arg with an unescaped % is a LIKE pattern, every
     * other arg an exact value; the handler answers a COUNT probe ('1'/'0') or, for a
     * `_names` query, the matching names.
     *
     * @param list<string> $names
     * @return callable(array<int, mixed>): (string|list<string>)
     */
    private static function rows(array $names, bool $list = false): callable {
        return static function (array $args) use ($names, $list) {
            $hits = array();
            foreach ($names as $name) {
                foreach (array_slice($args, 1) as $arg) {
                    if (self::sql_like_matches((string) $arg, $name)) {
                        $hits[] = $name;
                        break;
                    }
                }
            }
            return $list ? $hits : ($hits === array() ? '0' : '1');
        };
    }

    /** An arg with an unescaped % or _ is a LIKE pattern (case-insensitive); else exact. */
    private static function sql_like_matches(string $pattern, string $name): bool {
        if (preg_match('/(?<!\\\\)[%_]/', $pattern) !== 1) {
            return $pattern === $name;
        }
        $regex = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $regex .= preg_quote($pattern[++$i], '/');
            } elseif ($char === '%') {
                $regex .= '.*';
            } elseif ($char === '_') {
                $regex .= '.';
            } else {
                $regex .= preg_quote($char, '/');
            }
        }
        return preg_match('/^' . $regex . '$/is', $name) === 1;
    }

    /** @return array<string, array{0: list<string>, 1: string}> */
    public static function update_checker_options(): array {
        return array(
            // Task 1 R1: the bare slug belongs to whoever registered it, so it is no footprint.
            'bare external_updates-upayments' => array(array('external_updates-upayments'), FreshInstall::FRESH),
            'a sibling slug' => array(array('external_updates-upayments-fork'), FreshInstall::FRESH),
            'official versioned name' => array(array('external_updates-upayments-V3.1.2'), FreshInstall::LEGACY),
            'official exact name' => array(array(Keys::OFFICIAL_UPDATE_CHECKER_OPTION), FreshInstall::LEGACY),
        );
    }

    /**
     * Final review F4: FreshInstall matches the official update-checker families exactly,
     * through Keys::is_official_update_checker_name(), like Preflight and Finalize.
     *
     * @param list<string> $names
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('update_checker_options')]
    public function test_only_the_official_update_checker_names_are_a_footprint(array $names, string $expected): void {
        $db = self::db(array(
            'AS legacy_update_checker_names' => self::rows($names, true),
            'AS legacy_update_checker' => self::rows($names),
            'AS legacy_options' => self::rows($names),
        ));

        self::assertSame($expected, FreshInstall::classify(self::env(array('db' => $db))));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function update_checker_cron_hooks(): array {
        return array(
            'bare puc_cron_check_updates-upayments' => array('puc_cron_check_updates-upayments', FreshInstall::FRESH),
            'official versioned hook' => array('puc_cron_check_updates-upayments-V3.2.6', FreshInstall::LEGACY),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('update_checker_cron_hooks')]
    public function test_only_the_official_update_checker_cron_hook_is_a_footprint(string $hook, string $expected): void {
        $env = self::env(array('option_values' => array('cron' => array(1800000000 => array($hook => array())))));

        self::assertSame($expected, FreshInstall::classify($env));
    }

    public function test_a_bare_update_checker_network_option_is_no_footprint_on_multisite(): void {
        $names = array('external_updates-upayments');
        $db = self::db(array(
            'AS legacy_sitemeta_update_checker_names' => self::rows($names, true),
            'AS legacy_sitemeta_update_checker' => self::rows($names),
            'AS legacy_network' => self::rows($names),
        ));
        $db->sitemeta = 'wp_sitemeta';

        self::assertSame(FreshInstall::FRESH, FreshInstall::classify(self::env(array('db' => $db))));
    }

    public function test_an_update_checker_candidate_that_cannot_be_listed_is_unknown(): void {
        $db = self::db(array(
            'AS legacy_update_checker_names' => PreflightFakeDb::FAIL,
            'AS legacy_update_checker' => '1',
        ));

        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::classify(self::env(array('db' => $db))));
    }

    public function test_the_network_is_read_only_on_multisite(): void {
        $db = self::db();
        FreshInstall::classify(self::env(array('db' => $db)));
        self::assertSame(array(), $db->executed_matching('AS legacy_network'), 'a single site has no sitemeta');

        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
        $db = self::db();
        $db->sitemeta = 'wp_sitemeta';
        self::assertSame(FreshInstall::FRESH, FreshInstall::classify(self::env(array('db' => $db))));
        self::assertCount(1, $db->executed_matching('AS legacy_network'));
    }

    /** @return array<string, array{0: string}> */
    public static function failing_queries(): array {
        return array(
            'options' => array('AS legacy_options'),
            'post meta' => array('AS legacy_postmeta'),
            'user meta' => array('AS legacy_usermeta'),
            'terms' => array('AS legacy_terms'),
            'table probe' => array('SHOW TABLES LIKE'),
            'payment method' => array('AS legacy_order_payment_method'),
        );
    }

    /**
     * @dataProvider failing_queries
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_queries')]
    public function test_a_query_that_cannot_answer_records_nothing_and_keeps_the_legacy_names(string $failing): void {
        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::classify(self::env(array('db' => self::db(array($failing => PreflightFakeDb::FAIL))))));

        self::assertArrayNotHasKey(self::OPTION, $GLOBALS['supcheckout_test_options'], 'nothing recorded: the next boot classifies again');
        self::assertSame('upayments', Keys::gateway_id());
    }

    public function test_no_database_records_nothing(): void {
        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::classify(self::env(array('db' => null))));
        self::assertArrayNotHasKey(self::OPTION, $GLOBALS['supcheckout_test_options']);
    }

    public function test_an_unreadable_terms_table_name_is_unknown(): void {
        $db = self::db();
        $db->terms = null;

        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::classify(self::env(array('db' => $db))));
    }

    public function test_a_classified_store_runs_no_query_again(): void {
        FreshInstall::classify(self::env());
        $first = self::stored();

        $db = self::db(array('AS legacy_postmeta' => '1'));
        self::assertSame(FreshInstall::RECORDED, FreshInstall::classify(self::env(array('db' => $db))));
        self::assertSame(array(), $db->executed, 'an existing record is never re-classified');
        self::assertSame($first, self::stored());
    }

    public function test_an_existing_takeover_record_is_never_replaced(): void {
        $GLOBALS['supcheckout_test_options'][self::OPTION] = (string) json_encode(array('status' => 'cut_over', 'cut_over_at' => 1700000000, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();

        self::assertSame(FreshInstall::RECORDED, FreshInstall::classify(self::env()));
        self::assertSame('cut_over', self::stored()['status']);
        self::assertFalse(TakeoverState::is_fresh_install());
    }

    public function test_an_unreadable_record_is_never_replaced(): void {
        $GLOBALS['supcheckout_test_options'][self::OPTION] = '{not json';
        TakeoverState::flush_cache();

        self::assertSame(FreshInstall::RECORDED, FreshInstall::classify(self::env()));
        self::assertSame('{not json', $GLOBALS['supcheckout_test_options'][self::OPTION]);
    }

    public function test_a_concurrent_classification_keeps_the_first_record(): void {
        // Another worker records its classification while this one is still reading.
        $other = (string) json_encode(array('status' => 'idle', 'cut_over_at' => 0, 'cursor' => 0, 'totals' => array()));
        $db = self::db(array('AS legacy_network' => '0', 'AS legacy_actions' => '0', 'AS legacy_terms' => static function () use ($other) {
            $GLOBALS['supcheckout_test_options'][self::OPTION] = $other;
            return '0';
        }));

        self::assertSame(FreshInstall::LOST_RACE, FreshInstall::classify(self::env(array('db' => $db))));
        self::assertSame($other, $GLOBALS['supcheckout_test_options'][self::OPTION]);
        self::assertSame('upayments', Keys::gateway_id());
    }

    public function test_classification_reads_only(): void {
        $db = self::db();
        $db->sitemeta = 'wp_sitemeta';
        FreshInstall::classify(self::env(array('db' => $db, 'option_values' => array('cron' => array()))));

        self::assertNotSame(array(), $db->executed);
        foreach ($db->executed as $statement) {
            self::assertMatchesRegularExpression('/^\s*(SELECT|SHOW TABLES LIKE)\s/', $statement['query']);
            self::assertStringNotContainsString('information_schema', $statement['query'], 'review M2: portable probes only');
        }
    }

    public function test_the_footprint_names_its_findings(): void {
        $db = self::db(array(
            'AS legacy_options' => '1',
            'AS legacy_postmeta' => '1',
            'SHOW TABLES LIKE' => self::tables(array('wp_upayments_billing_attempts')),
        ));
        $found = FreshInstall::legacy_footprint(self::env(array('db' => $db)));

        // Review L7: the first finding is enough; nothing after it runs.
        self::assertSame(array('options'), $found);
        self::assertSame(array(), $db->executed_matching('AS legacy_postmeta'));
        self::assertSame(array(), $db->executed_matching('SHOW TABLES LIKE'));
        self::assertSame(array(), FreshInstall::legacy_footprint(self::env()));
        self::assertNull(FreshInstall::legacy_footprint(self::env(array('db' => self::db(array('AS legacy_postmeta' => 'x'))))));
    }

    public function test_the_meta_query_covers_every_legacy_meta_family(): void {
        $db = self::db();
        FreshInstall::legacy_footprint(self::env(array('db' => $db)));

        $postmeta = $db->executed_matching('AS legacy_postmeta');
        self::assertCount(1, $postmeta);
        $args = $postmeta[0]['args'];
        foreach (array('\\_upay\\_%', 'UPayments\\_%', '\\_simplixpay\\_upayments\\_%', 'simplixpay\\_upayments\\_%', '_upay_disable_subscription', '_simplixpay_upayments_status_track_v1') as $expected) {
            self::assertContains($expected, $args);
        }
        // Review L4: the generic `_custom_field_id` is no legacy signal (the custom_type term is).
        foreach (array('AS legacy_postmeta', 'AS legacy_usermeta') as $alias) {
            self::assertNotContains('_custom_field_id', $db->executed_matching($alias)[0]['args'], $alias);
        }
        $options = $db->executed_matching('AS legacy_options');
        foreach (array('woocommerce_upayments_settings', 'woocommerce_your_gateway_id_settings', 'upayments_token_identity_secret_v2', 'upay_billing_cycle_schema_version', 'your_gateway_version') as $expected) {
            self::assertContains($expected, $options[0]['args']);
        }
    }

    public function test_table_names_compare_case_insensitively(): void {
        // Review L1: with lower_case_table_names the server reports lower-case names.
        $db = self::db(array('SHOW TABLES LIKE' => self::tables(array('wp_upayments_billing_attempts'))));
        $db->prefix = 'WP_';
        self::assertSame(FreshInstall::LEGACY, FreshInstall::classify(self::env(array('db' => $db))));
    }

    /** @return array<string, array{0: string}> */
    public static function unreadable_plugins(): array {
        return array('unnamed' => array(''), 'missing' => array('/no/such/plugins/dir'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadable_plugins')]
    public function test_an_unreadable_plugins_directory_is_unknown(string $dir): void {
        // Review L2: "cannot look" is never "no official plugin".
        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::classify(self::env(array('plugins_dir' => $dir))));
        self::assertArrayNotHasKey(self::OPTION, $GLOBALS['supcheckout_test_options']);
    }

    public function test_an_unknown_result_is_retried_only_after_a_short_wait(): void {
        // Review M2: a probe that keeps failing must not rescan on every request.
        $calls = 0;
        $db = self::db(array('AS legacy_terms' => PreflightFakeDb::FAIL));
        $factory = static function () use (&$calls, &$db) {
            $calls++;
            return self::env(array('db' => $db));
        };
        $now = time();

        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::boot($factory));
        self::assertSame(1, $calls);
        $retry = (int) $GLOBALS['supcheckout_test_options'][FreshInstall::RETRY_OPTION];
        self::assertGreaterThanOrEqual($now + FreshInstall::RETRY_AFTER, $retry);
        self::assertLessThanOrEqual(time() + FreshInstall::RETRY_AFTER, $retry);
        self::assertSame(15 * 60, FreshInstall::RETRY_AFTER);
        self::assertArrayNotHasKey(self::OPTION, $GLOBALS['supcheckout_test_options'], 'the marker is never a decision');

        self::assertSame(FreshInstall::UNKNOWN, FreshInstall::boot($factory));
        self::assertSame(1, $calls, 'no scan inside the wait');

        $GLOBALS['supcheckout_test_options'][FreshInstall::RETRY_OPTION] = time() - 1;
        $db = self::db();
        self::assertSame(FreshInstall::FRESH, FreshInstall::boot($factory));
        self::assertSame(2, $calls);
        self::assertArrayNotHasKey(FreshInstall::RETRY_OPTION, $GLOBALS['supcheckout_test_options'], 'a decision clears the marker');
    }

    public function test_boot_suppresses_database_errors_and_restores_the_setting(): void {
        // Review L6: a failing probe never prints during activation.
        $db = self::db(array('AS legacy_terms' => PreflightFakeDb::FAIL));
        $saved = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = $db;
        try {
            FreshInstall::boot(static function () use ($db) {
                return self::env(array('db' => $db));
            });
        } finally {
            $GLOBALS['wpdb'] = $saved;
        }
        self::assertSame(array(true, false), $db->suppressed, 'suppressed for the scan, then the previous setting restored');
    }

    public function test_rollback_and_abort_have_nothing_to_do_on_a_fresh_store(): void {
        FreshInstall::classify(self::env());
        $before = $GLOBALS['supcheckout_test_options'];
        $system = new FakeCutoverSystem();

        foreach (array('run', 'abort') as $method) {
            $result = (new Rollback(new FakeCopyStore(), $system))->{$method}();
            self::assertTrue($result['ok'], $method);
            self::assertNull($result['error'], $method);
            self::assertSame(array('nothing_to_do'), $result['steps'], $method);
            self::assertSame(0, $result['restored'], $method);
            self::assertSame('fresh_install', $result['report']['nothing_to_do'], $method);
        }
        self::assertSame($before, $GLOBALS['supcheckout_test_options'], 'nothing written');
        self::assertSame('finalized', self::stored()['status']);
    }

    public function test_finalize_has_nothing_to_do_on_a_fresh_store(): void {
        FreshInstall::classify(self::env());
        $before = $GLOBALS['supcheckout_test_options'];
        $finalize = new Finalize(new FakeCopyStore(), new FakeCutoverSystem());

        $result = $finalize->run(false);
        self::assertTrue($result['ok']);
        self::assertNull($result['error']);
        self::assertSame(array('nothing_to_do'), $result['steps']);
        self::assertSame('fresh_install', $result['report']['nothing_to_do']);
        self::assertSame(array(), array_filter($result['removed']));

        $plan = $finalize->plan();
        self::assertTrue($plan['ok']);
        self::assertSame(array(), $plan['would_refuse']);
        self::assertTrue($plan['nothing_to_do']);
        self::assertSame($before, $GLOBALS['supcheckout_test_options'], 'nothing written');
    }

    public function test_a_finalized_takeover_store_still_refuses_a_rollback(): void {
        $GLOBALS['supcheckout_test_options'][self::OPTION] = (string) json_encode(array('status' => 'finalized', 'cut_over_at' => 1700000000, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();

        $result = (new Rollback(new FakeCopyStore(), new FakeCutoverSystem()))->run();
        self::assertSame('not_cut_over', $result['error'], 'only a fresh install has nothing to do');
        self::assertFalse(TakeoverState::is_fresh_install());
    }

    public function test_patch_can_never_mark_or_unmark_a_fresh_install(): void {
        $GLOBALS['supcheckout_test_options'][self::OPTION] = (string) json_encode(array('status' => 'finalized', 'cut_over_at' => 1700000000, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
        self::assertFalse(TakeoverState::patch(array('fresh_install' => true)));
        self::assertFalse(TakeoverState::is_fresh_install());

        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
        FreshInstall::classify(self::env());
        self::assertFalse(TakeoverState::patch(array('fresh_install' => false)));
        self::assertTrue(TakeoverState::is_fresh_install());
    }

    public function test_record_classification_never_replaces_a_record(): void {
        self::assertTrue(TakeoverState::record_classification(false));
        self::assertFalse(TakeoverState::record_classification(true));
        self::assertSame('idle', self::stored()['status']);
    }

    public function test_plugin_boot_classifies_the_site_before_any_registration(): void {
        $boot = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Plugin.php');
        $classify = strpos($boot, 'FreshInstall::boot();');
        self::assertNotFalse($classify, 'Plugin::boot() classifies the site');
        self::assertLessThan(strpos($boot, 'Translations::register('), $classify, 'before the first registration reads a Keys name');
        self::assertSame(1, substr_count($boot, 'FreshInstall::boot('));
    }
}
