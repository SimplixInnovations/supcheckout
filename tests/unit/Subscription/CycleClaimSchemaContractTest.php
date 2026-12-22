<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * T6 CycleClaim schema/migration contract pins.
 * Executable SQL behavior is covered by the lifecycle matrix + H12; this file
 * pins the migration contract and fail-closed dispatchable-snapshot rules.
 */
final class CycleClaimSchemaContractTest extends TestCase
{
    private const LEGACY = 'wp_upayments_billing_attempts';
    private const CURRENT = 'wp_supcheckout_billing_attempts';
    /** The columns schema version 2 declared. */
    private const V2 = array(
        'cycle_key', 'parent_order_id', 'owner_token', 'state', 'cycle_due_gmt', 'created_gmt', 'updated_gmt',
        'dispatched_gmt', 'resolved_gmt', 'renewal_order_id', 'payment_id', 'curl_errno', 'http_status',
        'expected_amount', 'expected_currency',
    );
    private const ADDED_IN_V3 = array('provider_order_id' => null, 'track_id' => null, 'verify_runs' => '0', 'next_verify_gmt' => null, 'period_end_gmt' => null, 'hold_reason' => null, 'noted_gmt' => null);

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_v2_upgrades_to_v3_without_losing_rows(): void
    {
        foreach (array(self::LEGACY => TakeoverState::IDLE, self::CURRENT => TakeoverState::FINALIZED) as $table => $state) {
            $db = self::v2_store($table, $state);
            $before = $db->rows($table);
            self::assertCount(4, $before);

            self::assertTrue(CycleClaim::maybe_install(), $table);

            self::assertSame(array_merge(self::V2, array_keys(self::ADDED_IN_V3)), array_keys($db->tables[$table]['columns']), $table);
            foreach ($before as $key => $row) {
                self::assertEquals($row + self::ADDED_IN_V3, $db->rows($table)[$key], 'every old value is unchanged and the new columns are empty');
            }
            self::assertSame('3', (string) \get_option(self::version_option($table)));
            self::assertSame(array($table), array_keys($db->tables), 'only the table in use');
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_interrupted_upgrade_is_not_ready_and_the_next_run_finishes_it(): void
    {
        $db = self::v2_store(self::LEGACY, TakeoverState::IDLE);
        $before = $db->rows(self::LEGACY);
        $db->interrupt_after = 2;

        try {
            CycleClaim::maybe_install();
            self::fail('the process ends in the upgrade');
        } catch (\RuntimeException $e) {
            self::assertSame('the process ends here', $e->getMessage());
        }

        self::assertFalse(CycleClaim::schema_ready());
        self::assertSame('2', (string) \get_option('upay_billing_cycle_schema_version'));
        $db->interrupt_after = null;
        self::assertTrue(CycleClaim::maybe_install());
        self::assertTrue(CycleClaim::schema_ready());
        self::assertSame(array_keys($before), array_keys($db->rows(self::LEGACY)));
        self::assertSame(2, $db->deltas);
        self::assertTrue(CycleClaim::maybe_install());
        self::assertSame(2, $db->deltas, 'a ready table is not altered again');
    }

    /** An older SUPCheckout reads and writes the new table; coming back upgrades it again. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_downgraded_plugin_can_still_use_the_v3_table(): void
    {
        $db = self::v2_store(self::LEGACY, TakeoverState::IDLE);
        self::assertTrue(CycleClaim::maybe_install());
        \update_option('upay_billing_cycle_schema_version', '2');

        // Version 2 inserts without the new columns.
        $key = str_repeat('9', 64);
        self::assertTrue(CycleClaim::acquire_with_snapshot($key, 900, 'owner', '2026-01-01 00:00:00', '5', 'KWD'));
        self::assertEquals(self::ADDED_IN_V3, array_intersect_key($db->rows(self::LEGACY)[$key], self::ADDED_IN_V3));
        self::assertTrue(CycleClaim::mark_dispatching($key, 'owner'));
        self::assertTrue(CycleClaim::mark_held($key, 'owner', 0, 500));
        $rows = $db->rows(self::LEGACY);

        self::assertTrue(CycleClaim::maybe_install());
        self::assertSame($rows, $db->rows(self::LEGACY));
        self::assertSame('3', (string) \get_option('upay_billing_cycle_schema_version'));
    }

    /** The hourly tick asks for readiness on every store with subscriptions. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_readiness_of_an_installed_table_costs_one_query(): void
    {
        $db = self::v2_store(self::LEGACY, TakeoverState::IDLE);
        self::assertTrue(CycleClaim::maybe_install());
        $db->log = array();

        self::assertTrue(CycleClaim::maybe_install());

        self::assertCount(1, $db->log, implode("\n", $db->log));
        unset($db->tables[self::LEGACY]['columns']['track_id']);
        self::assertFalse(CycleClaim::schema_ready());
        unset($db->tables[self::LEGACY]);
        self::assertFalse(CycleClaim::schema_ready());
    }

    /** @return \SUPCheckout_Test_Billing_WPDB */
    private static function v2_store(string $table, string $state)
    {
        require_once dirname(__DIR__, 2) . '/support/billing-table-wpdb.php';
        \supcheckout_test_reset_wp_options();
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => $state, 'cut_over_at' => 0, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
        \update_option(self::version_option($table), '2');
        $rows = array();
        foreach (array('claimed', 'dispatching', 'held', 'resolved') as $i => $claim_state) {
            $rows[] = array(
                'cycle_key' => str_repeat((string) $i, 64), 'parent_order_id' => (string) (100 + $i), 'owner_token' => 'owner-' . $i, 'state' => $claim_state,
                'cycle_due_gmt' => '2026-01-0' . ($i + 1) . ' 00:00:00', 'created_gmt' => '2026-01-01 00:00:00', 'updated_gmt' => '2026-01-01 00:00:00',
                'payment_id' => $claim_state === 'resolved' ? 'pay-1' : null, 'renewal_order_id' => $claim_state === 'resolved' ? '555' : null,
                'expected_amount' => '10', 'expected_currency' => 'KWD',
            );
        }
        $GLOBALS['wpdb'] = new \SUPCheckout_Test_Billing_WPDB();
        $GLOBALS['wpdb']->add_table($table, array_fill_keys(self::V2, null), $rows);
        return $GLOBALS['wpdb'];
    }

    private static function version_option(string $table): string
    {
        return $table === self::LEGACY ? 'upay_billing_cycle_schema_version' : 'supcheckout_billing_cycle_schema_version';
    }

    public function test_schema_v3_identity_and_snapshot_fields(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Subscription/Cron/CycleClaim.php');
        self::assertIsString($source);
        self::assertStringContainsString("const SCHEMA_VERSION = '3';", $source);
        self::assertStringContainsString('upayments_billing_attempts', $source);
        self::assertStringContainsString('expected_amount', $source);
        self::assertStringContainsString('expected_currency', $source);
        self::assertStringContainsString('function acquire_with_snapshot', $source);
        self::assertStringContainsString('function has_dispatchable_snapshot', $source);
        self::assertStringContainsString('function schema_ready', $source);
        self::assertStringContainsString('function column_exists', $source);
        self::assertStringNotContainsString('FLOAT', $source);
        self::assertStringNotContainsString('DOUBLE', $source);
        self::assertStringNotContainsString('cycle_due_gmt = %s', $source);
    }

    public function test_dispatchable_snapshot_requires_complete_v2_economics(): void
    {
        require_once dirname(__DIR__, 3) . '/src/Subscription/CycleEconomics.php';
        require_once dirname(__DIR__, 3) . '/src/Subscription/Cron/CycleClaim.php';

        $claim = \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::class;
        self::assertFalse($claim::has_dispatchable_snapshot(array()));
        self::assertFalse($claim::has_dispatchable_snapshot(array(
            'expected_amount' => '',
            'expected_currency' => 'KWD',
        )));
        self::assertFalse($claim::has_dispatchable_snapshot(array(
            'expected_amount' => '10.000',
            'expected_currency' => '',
        )));
        // Historical v1 rows without snapshot must not authorize POST.
        self::assertFalse($claim::has_dispatchable_snapshot(array(
            'state' => 'claimed',
            'cycle_key' => 'abc',
        )));
        self::assertFalse($claim::has_dispatchable_snapshot(array(
            'expected_amount' => '10.000',
            'expected_currency' => 'KWD',
            'cycle_key' => 'abc',
            'parent_order_id' => 7,
            'state' => 'claimed',
            'owner_token' => '',
        )));
        self::assertTrue($claim::has_dispatchable_snapshot(array(
            'expected_amount' => '10.000',
            'expected_currency' => 'KWD',
            'cycle_key' => str_repeat('a', 64),
            'parent_order_id' => 7,
            'state' => 'claimed',
            'owner_token' => 'tok',
        )));
    }

    public function test_dispatchable_snapshot_rejects_malformed_economics(): void
    {
        require_once dirname(__DIR__, 3) . '/src/Subscription/Cron/CycleClaim.php';

        $claim = \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::class;
        $base = array(
            'cycle_key' => str_repeat('b', 64),
            'parent_order_id' => 9,
            'state' => 'claimed',
            'owner_token' => 'owner',
            'expected_currency' => 'KWD',
        );

        foreach (array('10.000.0', '1e3', '-1.00', '+1.00', '00.100', ' 10.00', '10.00 ', '10,00', '', '0x10') as $bad) {
            self::assertFalse(
                $claim::has_dispatchable_snapshot($base + array('expected_amount' => $bad)),
                "malformed amount must not authorize POST: {$bad}"
            );
        }

        foreach (array('kwd1', 'K', 'K W D', 'EURO', 'KWD1') as $bad_currency) {
            self::assertFalse(
                $claim::has_dispatchable_snapshot(array_merge($base, array(
                    'expected_amount' => '10.000',
                    'expected_currency' => $bad_currency,
                ))),
                "malformed currency must not authorize POST: {$bad_currency}"
            );
        }

        self::assertTrue($claim::has_dispatchable_snapshot(array_merge($base, array(
            'expected_amount' => '0',
            'expected_currency' => 'KWD',
        ))));
    }

    public function test_journal_validators_match_cycle_economics(): void
    {
        require_once dirname(__DIR__, 3) . '/src/Subscription/CycleEconomics.php';
        require_once dirname(__DIR__, 3) . '/src/Subscription/Cron/CycleClaim.php';

        $claim = \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::class;
        $econ = \Simplixi\SUPCheckout\Subscription\CycleEconomics::class;

        foreach (array('0', '10', '10.000', '10.0', 7, '0.5') as $ok) {
            self::assertSame(
                $econ::canonical_decimal($ok),
                $claim::canonical_snapshot_amount($ok),
                'amount validators stay consistent'
            );
        }
        foreach (array('1e3', -1, 1.5, '00.1', 'abc') as $bad) {
            self::assertSame(
                $econ::canonical_decimal($bad),
                $claim::canonical_snapshot_amount($bad),
                'amount rejectors stay consistent'
            );
        }
        foreach (array('kwd', 'KWD', ' usd ') as $currency) {
            self::assertSame(
                $econ::canonical_currency($currency),
                $claim::canonical_snapshot_currency($currency),
                'currency validators stay consistent'
            );
        }
    }
}
