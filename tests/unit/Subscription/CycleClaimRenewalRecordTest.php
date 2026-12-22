<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/** What a claim records about its renewal: the order before the charge, the track after it. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CycleClaimRenewalRecordTest extends TestCase {
    private const TABLE = 'wp_upayments_billing_attempts';
    private const PROVIDER_ID = '0123456789abcdef0123456789abcdef';

    /** @var string */
    private $key;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/billing-table-wpdb.php';
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
        $GLOBALS['wpdb'] = new \SUPCheckout_Test_Billing_WPDB();
        self::assertTrue(CycleClaim::maybe_install());
        $this->key = str_repeat('a', 64);
        self::assertTrue(CycleClaim::acquire_with_snapshot($this->key, 70, 'owner', '2026-01-01 00:00:00', '10', 'KWD'));
    }

    public function test_the_provider_order_id_is_reserved_first_and_the_order_added_after(): void {
        self::assertTrue(CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, null));
        self::assertSame(array(self::PROVIDER_ID, null), $this->recorded());

        self::assertTrue(CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, 501));
        self::assertSame(array(self::PROVIDER_ID, '501'), $this->recorded());

        self::assertTrue(CycleClaim::record_renewal($this->key, 'owner', str_repeat('b', 32), null), 'a new attempt of the same claim');
        self::assertSame(array(str_repeat('b', 32), null), $this->recorded(), 'no order of the earlier attempt is left');
    }

    public function test_only_the_owner_of_a_claimed_cycle_records_a_renewal(): void {
        self::assertFalse(CycleClaim::record_renewal($this->key, 'other', self::PROVIDER_ID, 501));
        self::assertSame(array(null, null), $this->recorded());

        CycleClaim::mark_dispatching($this->key, 'owner');
        self::assertFalse(CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, 501), 'the request may already carry another order');
        self::assertSame(array(null, null), $this->recorded());
    }

    public function test_an_order_id_the_column_would_cut_is_refused(): void {
        foreach (array('', str_repeat('a', 51)) as $id) {
            self::assertFalse(CycleClaim::record_renewal($this->key, 'owner', $id, 501));
        }
        self::assertFalse(CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, 0));
        self::assertSame(array(null, null), $this->recorded());
    }

    public function test_the_track_is_recorded_once_and_only_while_dispatching(): void {
        self::assertFalse(CycleClaim::record_track($this->key, 'owner', 'track-1', '2026-01-01 00:05:00'), 'nothing was sent yet');
        CycleClaim::mark_dispatching($this->key, 'owner');
        self::assertFalse(CycleClaim::record_track($this->key, 'other', 'track-1', '2026-01-01 00:05:00'));
        self::assertFalse(CycleClaim::record_track($this->key, 'owner', '', '2026-01-01 00:05:00'));

        self::assertTrue(CycleClaim::record_track($this->key, 'owner', 'track-1', '2026-01-01 00:05:00'));
        self::assertFalse(CycleClaim::record_track($this->key, 'owner', 'track-2', '2026-01-01 00:09:00'), 'the first track stays');

        $row = CycleClaim::get($this->key);
        self::assertSame(array('track-1', '2026-01-01 00:05:00', '0', 'dispatching'), array($row['track_id'], $row['next_verify_gmt'], $row['verify_runs'], $row['state']));
    }

    public function test_a_held_cycle_keeps_its_renewal_and_track(): void {
        CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, null);
        CycleClaim::record_renewal($this->key, 'owner', self::PROVIDER_ID, 501);
        CycleClaim::mark_dispatching($this->key, 'owner');
        CycleClaim::record_track($this->key, 'owner', 'track-1', '2026-01-01 00:05:00');

        self::assertTrue(CycleClaim::mark_held($this->key, 'owner', 0, 201));

        self::assertSame(array(self::PROVIDER_ID, '501'), $this->recorded());
        self::assertSame('track-1', CycleClaim::get($this->key)['track_id']);
    }

    /** The worker waits for UPayments longer than the takeover waits for the worker. */
    public function test_the_answer_reaches_the_table_in_use_after_a_takeover(): void {
        foreach (array('held' => 'mark_held', 'resolved' => 'mark_resolved') as $state => $step) {
            $this->setUp();
            CycleClaim::mark_dispatching($this->key, 'owner');
            $db = $GLOBALS['wpdb'];
            $row = $db->rows(self::TABLE)[$this->key];
            $db->add_table('wp_supcheckout_billing_attempts', $db->tables[self::TABLE]['columns'], array($row, array('cycle_key' => str_repeat('b', 64)) + $row));
            // In another process: this worker's own copy of the state is old.
            $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => 'cut_over', 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));

            self::assertTrue(CycleClaim::record_track($this->key, 'owner', 'track-1', '2026-01-01 00:05:00'));
            self::assertTrue($step === 'mark_held' ? CycleClaim::mark_held($this->key, 'owner', 0, 201) : CycleClaim::mark_resolved($this->key, 'owner', 501, 'pay-1'));

            foreach (array(self::TABLE, 'wp_supcheckout_billing_attempts') as $table) {
                self::assertSame(array('track-1', $state), array($db->rows($table)[$this->key]['track_id'], $db->rows($table)[$this->key]['state']), $table);
            }
            self::assertSame('dispatching', $db->rows('wp_supcheckout_billing_attempts')[str_repeat('b', 64)]['state'], 'no other claim');
        }
    }

    /** @return array{0:string|null, 1:string|null} */
    private function recorded(): array {
        $row = $GLOBALS['wpdb']->rows(self::TABLE)[$this->key];
        return array($row['provider_order_id'], $row['renewal_order_id']);
    }
}
