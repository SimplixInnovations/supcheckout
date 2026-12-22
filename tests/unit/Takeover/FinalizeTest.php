<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\CopyRemoval;
use Simplixi\SUPCheckout\Takeover\Cutover;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\Journal;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Takeover\ThirdPartyTranslator;

/**
 * 0b Task 11: guarded, irreversible finalize (cut_over → finalized), on the real
 * TakeoverState, Journal, Quiesce, OrderLock and Cutover, with an in-memory store and system.
 *
 * Legacy names are removed only where the new name verifies equal (the full value list for
 * multi-valued keys); everything else is kept and reported. The legacy callback route,
 * other plugins' data and the official 3.0.0 "Checkout (Block)" page are never touched.
 */
final class FinalizeTest extends TestCase {
    private const T0 = 1800000000;
    private const DAY = 86400;
    private const SCOPE_KEY = '_upay_customer_token_v2_b1_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NEW_SCOPE_KEY = '_supcheckout_customer_token_v2_b1_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PAGE_ID = 55;

    /** @var FakeCopyStore */
    private $store;
    /** @var FakeCutoverSystem */
    private $system;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        Journal::flush_cache();
        CutoverTest::state('verified');
        $this->store = new FakeCopyStore();
        $this->system = new FakeCutoverSystem();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        TakeoverState::flush_cache();
        Journal::flush_cache();
    }

    private static function key(string $digit): string {
        return str_repeat($digit, 64);
    }

    /** A store cut over through the real Cutover (official plugin already deactivated by `run`). */
    private function seed_cut_over(): FakeCrudObject {
        $GLOBALS['supcheckout_test_options']['woocommerce_upayments_settings'] = array('enabled' => 'yes', 'api_key' => 'test-api-key-123');
        $GLOBALS['supcheckout_test_options']['upayments_token_identity_secret_v2'] = hash('sha256', 'secret');
        $GLOBALS['supcheckout_test_options']['upay_subscription_enrollment_cursor'] = 10;
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('bacs' => 0, 'upayments' => 1);
        $order = new FakeCrudObject(7, 'upayments', array('UPayments_PaymentID' => array('pay-7'), 'UPayments_WHS' => array('failed', 'completed')), 'completed');
        $GLOBALS['supcheckout_test_status_orders'][7] = $order;
        $this->store->user_meta[3] = array(self::SCOPE_KEY => array('provenance-record'), 'simplixpay_upayments_migration_v1' => array('done'));
        $this->store->products[40] = new FakeCrudObject(40, '', array('_upay_disable_subscription' => array('yes')));
        $this->store->new_table_exists = true;
        $this->store->add_legacy_row(array('cycle_key' => self::key('1'), 'parent_order_id' => 7, 'owner_token' => 'o', 'state' => 'resolved', 'payment_id' => 'pay-r'));
        $this->system->events[] = array('timestamp' => self::T0 + 600, 'hook' => 'simplixpay_upayments_reconcile_order', 'args' => array(7), 'schedule' => false);
        $this->system->events[] = array('timestamp' => self::T0 + 3600, 'hook' => 'upay_process_subscriptions', 'args' => array(), 'schedule' => 'hourly');
        $this->system->official = null;
        $cutover = (new Cutover($this->store, $this->system))->run(false);
        self::assertTrue($cutover['ok'], (string) json_encode($cutover));
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        return $order;
    }

    /** The official plugin's leftovers and SUPCheckout's legacy-named ephemeral rows. */
    private function seed_leftovers(): void {
        $options = &$GLOBALS['supcheckout_test_options'];
        $options['your_gateway_version'] = '3.0.0';
        $options['upayments_block_checkout_page_id'] = self::PAGE_ID;
        $options['upay_subscription_settings'] = array('x' => 1);
        $options['external_updates-upayments-V2.2.1'] = array('checked' => 2);
        // R1: the bare slug `upayments` was never an official update-checker slug.
        $options['external_updates-upayments'] = array('checked' => 1);
        // Official 3.1.2 and later: update-checker slug woocommerce-upayments.
        $options['external_updates-woocommerce-upayments'] = array('checked' => 4);
        // Sibling slugs (another update-checker plugin, such as a UPayments add-on): never touched.
        $options['external_updates-woocommerce-upayments-kfast'] = array('checked' => 5);
        $options['external_updates-upayments-kfast'] = array('checked' => 6);
        $options['_transient_upayments_cron_lock'] = '1';
        $options['_transient_timeout_upayments_cron_lock'] = self::T0 + 60;
        $options['simplixpay_upay_order_lock_v1_99'] = '1800000999:' . str_repeat('a', 32);
        $options['simplixpay_upay_status_v1_0123456789abcdef_bucket'] = '202610171200';
        $options['upayments_payment_methods_rate_gate_live'] = self::T0;
        $options['_transient_upay_pm_v3_0123456789abcdef'] = array('methods' => array());
        $options['_transient_timeout_upay_pm_v3_0123456789abcdef'] = self::T0 + 60;
        $options['_transient_timeout_upay_pm_v3_fedcba9876543210'] = self::T0 + 60;
        // New names and other plugins' data: never touched.
        $options['supcheckout_order_lock_v1_99'] = '1800000999:' . str_repeat('b', 32);
        $options['external_updates-other-plugin'] = array('checked' => 3);
        $options['some_other_plugin_option'] = 'kept';
        $this->store->post_statuses[self::PAGE_ID] = 'publish';
        $this->store->named_tables['upay_subscriptions'] = true;
        $this->system->events[] = array('timestamp' => self::T0 + 60, 'hook' => 'upay_hourly_cron_job', 'args' => array(), 'schedule' => 'hourly');
        $this->system->events[] = array('timestamp' => self::T0 + 120, 'hook' => 'puc_cron_check_updates-upayments-V2.2.1', 'args' => array(), 'schedule' => 'daily');
        $this->system->events[] = array('timestamp' => self::T0 + 125, 'hook' => 'puc_cron_check_updates-upayments', 'args' => array(), 'schedule' => 'daily');
        $this->system->events[] = array('timestamp' => self::T0 + 150, 'hook' => 'puc_cron_check_updates-woocommerce-upayments', 'args' => array(), 'schedule' => 'daily');
        // Official 3.2 customer data: a phone-derived KFAST token on two customers.
        $this->store->user_meta[41]['customer_unique_token'] = array('12345678');
        $this->store->user_meta[42]['customer_unique_token'] = array('87654321');
        $this->system->events[] = array('timestamp' => self::T0 + 180, 'hook' => 'other_plugin_cron', 'args' => array(), 'schedule' => 'daily');
        $this->system->events[] = array('timestamp' => self::T0 + 190, 'hook' => 'puc_cron_check_updates-woocommerce-upayments-kfast', 'args' => array(), 'schedule' => 'daily');
        $this->system->events[] = array('timestamp' => self::T0 + 195, 'hook' => 'puc_cron_check_updates-upayments-kfast', 'args' => array(), 'schedule' => 'daily');
    }

    /** Move cut_over_at back by $days, as if the store had been cut over that long ago. */
    private static function age(int $days): void {
        $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
        $state['cut_over_at'] = time() - $days * self::DAY;
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
        TakeoverState::flush_cache();
    }

    private function finalize(): Finalize {
        return new Finalize($this->store, $this->system);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, array<string, mixed>> kind:name:reason => kept group.
     */
    private static function kept(array $result): array {
        $kept = array();
        foreach ($result['kept'] as $group) {
            $kept[$group['kind'] . ':' . $group['name'] . ':' . $group['reason']] = $group;
        }
        return $kept;
    }

    /** @return list<string> */
    private function hooks(): array {
        return array_column($this->system->events, 'hook');
    }

    public function test_finalize_is_refused_before_30_days_and_changes_nothing(): void {
        $order = $this->seed_cut_over();
        self::age(29);

        $result = $this->finalize()->run(false);

        self::assertFalse($result['ok']);
        self::assertSame('too_early', $result['error']);
        self::assertSame(1, $result['report']['days_left']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'));
        self::assertContains('upay_process_subscriptions', $this->hooks());
        self::assertFalse(Quiesce::is_active(self::T0), 'no lease was taken');
    }

    public function test_the_generic_subscription_note_meta_is_never_copied_removed_or_reported(): void {
        // WordPress.org readiness B3 (review H1): `_custom_field_id` is a generic name other
        // plugins use, so the takeover never copies or removes it, on any product.
        $this->store->products[41] = new FakeCrudObject(41, '', array('_custom_field_id' => array('third-party')));
        $this->seed_cut_over();
        $this->store->products[40]->update_meta_data('_custom_field_id', 'Gold');
        $this->store->products[40]->save();
        self::age(31);

        $result = $this->finalize()->run(false);

        self::assertNull($result['error'], (string) json_encode($result));
        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array('Gold'), $this->store->products[40]->persisted_values('_custom_field_id'));
        self::assertSame(array(), $this->store->products[40]->persisted_values('_supcheckout_subscription_note'));
        self::assertSame(array('third-party'), $this->store->products[41]->persisted_values('_custom_field_id'));
        self::assertSame(array(), $this->store->products[41]->persisted_values('_supcheckout_subscription_note'));
        foreach (array_keys(self::kept($result)) as $kept) {
            self::assertStringNotContainsString('_custom_field_id', $kept);
        }
    }

    public function test_after_30_days_verified_equal_legacy_names_are_removed_and_unequal_ones_kept_and_reported(): void {
        $order = $this->seed_cut_over();
        // The official plugin (active again for a while) wrote a newer legacy value on order 9.
        $other = new FakeCrudObject(9, 'upayments', array('UPayments_PaymentID' => array('pay-9b'), '_supcheckout_payment_id' => array('pay-9'), 'UPayments_Result' => array('CAPTURED')));
        $GLOBALS['supcheckout_test_status_orders'][9] = $other;
        self::age(31);
        $steps = array();
        $this->system->on_step = static function ($step) use (&$steps) {
            $steps[$step] = Quiesce::is_active(self::T0);
        };

        $result = $this->finalize()->run(false);

        self::assertNull($result['error'], (string) json_encode($result));
        self::assertFalse($result['ok'], 'kept values make the result not ok');
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertFalse(TakeoverState::get()['finalize_forced']);
        self::assertTrue($steps['verified'], 'verification runs under the lease');
        self::assertTrue($steps['finalized'], 'the transition happens under the lease');
        self::assertFalse($steps['orders_removed'], 'the removal runs after the lease is released');
        self::assertLessThan(array_search('orders_removed', $result['steps'], true), array_search('finalized', $result['steps'], true), 'transition first, then removal');
        self::assertFalse(Quiesce::is_active(self::T0), 'every lease is released');

        // Verified equal: the legacy names are gone, the new names stay.
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
        self::assertSame(array(), $order->persisted_values('UPayments_WHS'));
        self::assertSame(array('pay-7'), $order->persisted_values('_supcheckout_payment_id'));
        self::assertSame(array('failed', 'completed'), $order->persisted_values('_supcheckout_public_status'));
        self::assertSame(array(), $order->persisted_values(Keys::TAKEOVER_COPY_MARKER), 'takeover marker removed');
        self::assertSame('pay-7', Keys::read_order_meta($order, 'UPayments_PaymentID'), 'the runtime still reads the value');
        self::assertSame('upayments', $order->get_payment_method(), 'historical payment_method is never rewritten');

        // Unequal: kept and reported (key name and object ID, never a value).
        self::assertSame(array('pay-9b'), $other->persisted_values('UPayments_PaymentID'));
        $kept = self::kept($result);
        self::assertSame(1, $kept['order_meta:UPayments_PaymentID:unequal']['count']);
        self::assertSame(array(9), $kept['order_meta:UPayments_PaymentID:unequal']['ids']);
        self::assertSame(array('CAPTURED'), $other->persisted_values('UPayments_Result'), 'a legacy name with no new copy is kept');
        self::assertSame(1, $kept['order_meta:UPayments_Result:new_missing']['count']);

        // Users (H12 provenance, ledgers), products and options.
        self::assertSame(array(self::NEW_SCOPE_KEY => array('provenance-record'), 'supcheckout_migration_v1' => array('done')), $this->store->user_meta[3]);
        self::assertSame(array(), $this->store->products[40]->persisted_values('_upay_disable_subscription'));
        self::assertSame(array('yes'), $this->store->products[40]->persisted_values('_supcheckout_disable_subscription'));
        self::assertSame(array(), $this->store->products[40]->persisted_values(Keys::TAKEOVER_COPY_MARKER));
        self::assertFalse(get_option('upayments_token_identity_secret_v2', false));
        self::assertSame(hash('sha256', 'secret'), get_option('supcheckout_token_identity_secret_v2'));
        self::assertFalse(get_option('upay_subscription_enrollment_cursor', false));
        self::assertSame(10, get_option('supcheckout_subscription_enrollment_cursor'));
        self::assertSame(array('enabled' => 'yes', 'api_key' => 'test-api-key-123'), get_option('woocommerce_upayments_settings'), 'settings sources are not removed');

        // Cron: the legacy aliases are gone once their new twins exist.
        self::assertSame(array('supcheckout_reconcile_order', 'supcheckout_process_subscriptions'), $this->hooks());
        // Table: equal count and checksums, so the legacy table is dropped.
        self::assertFalse($this->store->table_exists('legacy'));
        self::assertTrue($this->store->table_exists('new'));
        self::assertSame(1, $result['removed']['billing_table']);

        self::assertSame(2, $result['removed']['legacy_cron']);
        self::assertSame(2, $result['removed']['order_meta'], 'UPayments_PaymentID and UPayments_WHS of order 7');
        self::assertStringNotContainsString('test-api-key-123', (string) json_encode(array($result, Journal::entries())));
        self::assertStringNotContainsString('pay-9b', (string) json_encode(array($result, Journal::entries())), 'values are never reported or journaled');
        self::assertStringNotContainsString('aaaaaaaa', (string) json_encode(array($result, Journal::entries())), 'no H12 scope in the report or journal');
        self::assertFalse(Finalize::pending(TakeoverState::get()));
    }

    public function test_a_forced_finalize_before_30_days_completes_and_records_the_force(): void {
        $order = $this->seed_cut_over();

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertTrue(TakeoverState::get()['finalize_forced']);
        self::assertTrue($result['forced']);
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
    }

    public function test_finalize_purges_once_after_finalized(): void {
        $this->seed_cut_over();
        $before = $this->system->purges;

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(1, $this->system->purges - $before);
        $log = $this->system->log;
        self::assertSame(array('finalized', 'purge', 'caches_flushed'), array_slice($log, array_search('finalized', $log, true), 3));
        self::assertSame(array('ran' => array('object_cache'), 'manual' => array(), 'failed' => array()), $result['report']['cache_purge']);
    }

    public function test_a_finalize_killed_after_the_transition_purges_once_on_the_rerun_and_never_again(): void {
        $this->seed_cut_over();
        $before = $this->system->purges;
        $this->system->on_step = static function ($step) {
            if ($step === 'finalized') {
                throw new \RuntimeException('killed between the transition and the purge');
            }
        };
        $crashed = $this->finalize()->run(true);
        self::assertSame('error', $crashed['error']);
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertSame(0, $this->system->purges - $before);
        $this->system->on_step = null;

        $rerun = $this->finalize()->run(true);

        self::assertTrue($rerun['ok'], (string) json_encode($rerun));
        self::assertSame(1, $this->system->purges - $before);
        self::assertContains('caches_flushed', $rerun['steps']);
        self::assertArrayHasKey('cache_purge', $rerun['report']);

        $again = $this->finalize()->run(true);

        self::assertSame(1, $this->system->purges - $before, 'the recorded purge is not repeated');
        self::assertNotContains('caches_flushed', $again['steps']);
        self::assertArrayNotHasKey('cache_purge', $again['report']);
    }

    public function test_a_throwing_purge_never_fails_a_finalize_that_already_happened(): void {
        $this->seed_cut_over();
        $this->system->purge_throws = true;

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertSame(array('ran' => array(), 'manual' => array(), 'failed' => array('system')), $result['report']['cache_purge']);
    }

    public function test_an_active_official_plugin_refuses_finalize(): void {
        $order = $this->seed_cut_over();
        self::age(31);
        $this->system->official = 'upayments/UPayments.php';

        $result = $this->finalize()->run(false);

        self::assertSame('official_active', $result['error']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'));
        self::assertFalse(Quiesce::is_active(self::T0), 'the lease is released');
    }

    public function test_a_held_lease_makes_finalize_busy_and_a_lost_lease_stops_before_the_transition(): void {
        $order = $this->seed_cut_over();
        self::age(31);
        $holder = Quiesce::acquire(self::T0);
        self::assertNotNull($holder);

        self::assertSame('busy', $this->finalize()->run(false)['error']);

        Quiesce::release($holder);
        $this->system->on_step = static function ($step) {
            if ($step === 'verified') {
                // Another holder took the lease after ours expired.
                $GLOBALS['supcheckout_test_options'][Quiesce::OPTION] = (self::T0 + 900) . ':' . str_repeat('f', 32);
            }
        };
        $result = $this->finalize()->run(false);

        self::assertSame('lease_lost', $result['error']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status'], 'no transition without the lease');
        self::assertFalse(Finalize::pending(TakeoverState::get()));
        self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'));
    }

    public function test_a_crash_at_any_step_is_resumed_by_running_finalize_again(): void {
        $steps = array('quiesced', 'verified', 'finalized', 'caches_flushed', 'cron_removed', 'orders_removed', 'users_removed',
            'products_removed', 'options_removed', 'backups_removed', 'official_reported', 'ephemeral_removed', 'legacy_swept', 'settling', 'rescanned', 'table_retired');
        foreach ($steps as $index => $crash_at) {
            $this->setUp();
            $order = $this->seed_cut_over();
            $this->seed_leftovers();
            self::age(31);
            $this->system->on_step = static function ($step) use ($crash_at) {
                if ($step === $crash_at) {
                    throw new \RuntimeException('killed');
                }
            };

            $crashed = $this->finalize()->run(false);

            self::assertSame('error', $crashed['error'], $crash_at);
            $expected = $index < 2 ? TakeoverState::CUT_OVER : TakeoverState::FINALIZED;
            self::assertSame($expected, TakeoverState::get()['status'], $crash_at);
            // Whatever was removed so far, the runtime still reads every value.
            self::assertSame('pay-7', Keys::read_order_meta($order, 'UPayments_PaymentID'), $crash_at);
            self::assertFalse(Quiesce::is_active(self::T0), $crash_at . ': the lease is released');

            $this->system->on_step = null;
            $result = $this->finalize()->run(false);

            self::assertTrue($result['ok'], $crash_at . ': ' . json_encode($result));
            self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status'], $crash_at);
            self::assertFalse(Finalize::pending(TakeoverState::get()), $crash_at);
            self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'), $crash_at);
            self::assertSame(array('pay-7'), $order->persisted_values('_supcheckout_payment_id'), $crash_at);
            self::assertFalse($this->store->table_exists('legacy'), $crash_at);
            self::assertFalse(get_option('simplixpay_upay_order_lock_v1_99', false), $crash_at);
            self::assertNotContains('upay_process_subscriptions', $this->hooks(), $crash_at);
            self::assertContains('supcheckout_process_subscriptions', $this->hooks(), $crash_at);
        }
    }

    public function test_an_order_that_cannot_be_saved_leaves_the_removal_open_and_a_rerun_completes_it(): void {
        $order = $this->seed_cut_over();
        self::age(31);
        $order->error_saves = 1000;

        $failed = $this->finalize()->run(false);

        self::assertSame('removal_incomplete', $failed['error']);
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertTrue(Finalize::pending(TakeoverState::get()));
        self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'), 'the failed save left the order as it was');

        $order->error_saves = 0;

        $result = $this->finalize()->run(false);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
    }

    public function test_the_removal_settles_before_its_final_rescan_and_holds_no_lease_meanwhile(): void {
        $this->seed_cut_over();
        $at = array();
        $leased = array();
        $system = $this->system;
        $this->system->on_step = static function ($step) use (&$at, &$leased, $system) {
            $at[$step] = $system->now;
            if ($step === 'settling') {
                $leased[] = Quiesce::is_active($system->now);
            }
        };

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertGreaterThanOrEqual(CopyRemoval::SETTLE_SECONDS, $at['rescanned'] - $at['finalized'], 'the final rescan starts only after the settle time');
        self::assertSame(CopyRemoval::SETTLE_SECONDS / CopyRemoval::SETTLE_POLL, count(array_keys($result['steps'], 'settling', true)), 'one progress line per poll');
        self::assertSame(array(false), array_values(array_unique($leased)), 'the settle holds no lease (renewals are not paused)');
        $order = array_flip($result['steps']);
        self::assertLessThan($order['legacy_swept'], $order['ephemeral_removed']);
        self::assertLessThan($order['table_retired'], $order['rescanned'], 'the table is retired after a clean rescan');
    }

    public function test_legacy_names_a_cut_over_request_writes_after_the_sweep_are_removed_by_the_rescan(): void {
        $order = $this->seed_cut_over();
        $other = new FakeCrudObject(9, 'upayments', array('UPayments_PaymentID' => array('pay-9b'), '_supcheckout_payment_id' => array('pay-9')));
        $GLOBALS['supcheckout_test_status_orders'][9] = $other;
        $injected = false;
        $this->system->on_step = static function ($step) use ($order, &$injected) {
            if ($step === 'settling' && !$injected) {
                // A request that read the state as cut_over before the switch still writes both names.
                $injected = true;
                $order->external_write('UPayments_TrackID', array('t-1'));
                $order->external_write('_supcheckout_track_id', array('t-1'));
                $GLOBALS['supcheckout_test_options']['upay_subscription_enrollment_cursor'] = 11;
                $GLOBALS['supcheckout_test_options']['supcheckout_subscription_enrollment_cursor'] = 11;
            }
        };

        $result = $this->finalize()->run(true);

        self::assertTrue($injected);
        self::assertSame(2, count(array_keys($result['steps'], 'rescanned', true)), 'a dirty rescan, then a clean one');
        self::assertSame(2, $result['report']['late_legacy_removed']);
        self::assertSame(array(), $order->persisted_values('UPayments_TrackID'), 'the straggler legacy twin is removed');
        self::assertSame(array('t-1'), $order->persisted_values('_supcheckout_track_id'));
        self::assertFalse(get_option('upay_subscription_enrollment_cursor', false));
        self::assertSame(11, get_option('supcheckout_subscription_enrollment_cursor'));
        self::assertSame(1, self::kept($result)['order_meta:UPayments_PaymentID:unequal']['count'], 'a rescan never double-counts a kept value');
        self::assertFalse(Finalize::pending(TakeoverState::get()));
    }

    public function test_a_writer_that_keeps_writing_legacy_names_leaves_the_removal_unsettled_until_a_rerun(): void {
        $order = $this->seed_cut_over();
        $writes = 0;
        $this->system->on_step = static function ($step) use ($order, &$writes) {
            if ($step === 'legacy_swept' || $step === 'rescanned') {
                ++$writes;
                $order->external_write('UPayments_TrackID', array('t-' . $writes));
                $order->external_write('_supcheckout_track_id', array('t-' . $writes));
            }
        };

        $unsettled = $this->finalize()->run(true);

        self::assertSame('removal_unsettled', $unsettled['error']);
        self::assertSame(CopyRemoval::MAX_RESCANS, count(array_keys($unsettled['steps'], 'rescanned', true)));
        self::assertTrue(Finalize::pending(TakeoverState::get()), 'not recorded complete');
        self::assertSame(0, $this->store->drops, 'the table waits for a clean rescan');

        $this->system->on_step = null;
        $result = $this->finalize()->run(false);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array(), $order->persisted_values('UPayments_TrackID'));
        self::assertSame(array('t-' . $writes), $order->persisted_values('_supcheckout_track_id'));
        self::assertNotContains('settling', $result['steps'], 'the rerun does not wait again');
        self::assertFalse(Finalize::pending(TakeoverState::get()));
    }

    public function test_an_order_a_payment_request_holds_is_retried_then_left_for_a_rerun(): void {
        $order = $this->seed_cut_over();
        // After finalized the order lock is the new name only (Keys::ephemeral_names()).
        $GLOBALS['supcheckout_test_options']['supcheckout_order_lock_v1_7'] = (time() + 300) . ':' . str_repeat('c', 32);

        $busy = $this->finalize()->run(true);

        self::assertSame('removal_busy', $busy['error']);
        self::assertSame(2, $this->system->sleeps, 'three bounded attempts');
        self::assertTrue(Finalize::pending(TakeoverState::get()));
        self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'), 'never touched without its lock');

        unset($GLOBALS['supcheckout_test_options']['supcheckout_order_lock_v1_7']);
        $result = $this->finalize()->run(false);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
    }

    public function test_multi_valued_keys_are_removed_only_when_the_full_value_list_is_equal(): void {
        $this->seed_cut_over();
        $short = new FakeCrudObject(11, 'upayments', array('UPayments_WHS' => array('failed', 'completed'), '_supcheckout_public_status' => array('failed')));
        $reordered = new FakeCrudObject(12, 'upayments', array('UPayments_WHS' => array('failed', 'completed'), '_supcheckout_public_status' => array('completed', 'failed')));
        $equal = new FakeCrudObject(13, 'upayments', array('UPayments_WHS' => array('failed', 'completed'), '_supcheckout_public_status' => array('failed', 'completed')));
        foreach (array($short, $reordered, $equal) as $order) {
            $GLOBALS['supcheckout_test_status_orders'][$order->get_id()] = $order;
        }

        $result = $this->finalize()->run(true);

        self::assertSame(array('failed', 'completed'), $short->persisted_values('UPayments_WHS'));
        self::assertSame(array('failed', 'completed'), $reordered->persisted_values('UPayments_WHS'));
        self::assertSame(array(), $equal->persisted_values('UPayments_WHS'));
        self::assertSame(array(11, 12), self::kept($result)['order_meta:UPayments_WHS:unequal']['ids']);
    }

    public function test_multi_row_user_anomalies_and_unequal_user_rows_are_kept(): void {
        $this->seed_cut_over();
        // Never copied by the copy runner (users_multi_row), so never verified equal.
        $this->store->user_meta[4] = array(self::SCOPE_KEY => array('row-1', 'row-2'), self::NEW_SCOPE_KEY => array('row-1', 'row-2'));
        $this->store->user_meta[6] = array('simplixpay_upayments_migration_v1' => array('legacy'), 'supcheckout_migration_v1' => array('other'));

        $result = $this->finalize()->run(true);

        self::assertSame(array('row-1', 'row-2'), $this->store->user_meta[4][self::SCOPE_KEY]);
        self::assertSame(array('legacy'), $this->store->user_meta[6]['simplixpay_upayments_migration_v1']);
        $kept = self::kept($result);
        self::assertSame(array(4), $kept['user_meta:_upay_customer_token_v2_b:multi_row_anomaly']['ids'], 'reported by prefix, never by scope');
        self::assertSame(array(6), $kept['user_meta:simplixpay_upayments_migration_v1:unequal']['ids']);
    }

    public function test_a_store_with_post_cutover_renewals_drops_its_stale_legacy_table(): void {
        $this->seed_cut_over();
        // While cut over only the new table is written: a held cycle resolved, and new cycles.
        $this->store->tables['legacy'][self::key('1')]['state'] = 'held';
        $this->store->tables['new'][self::key('1')]['state'] = 'resolved';
        $this->store->tables['new'][self::key('2')] = array('cycle_key' => self::key('2'), 'parent_order_id' => 7, 'owner_token' => 'p', 'state' => 'resolved', 'payment_id' => 'pay-r2');
        $this->store->tables['new'][self::key('3')] = array('cycle_key' => self::key('3'), 'parent_order_id' => 7, 'owner_token' => 'q', 'state' => 'claimed', 'payment_id' => null);

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertFalse($this->store->table_exists('legacy'), 'a stale subset of the new table is dropped');
        self::assertSame(1, $result['removed']['billing_table']);
        self::assertSame(3, $result['reported']['billing_table_checksums']['differing_rows'], 'the checksum comparison is reported for information only');
        self::assertCount(3, $this->store->tables['new'], 'the table in use is untouched');
    }

    public function test_a_regressive_missing_or_unknown_legacy_row_keeps_the_table(): void {
        foreach (array('regressive' => 'legacy_rows_behind_in_new', 'missing' => 'legacy_rows_missing_in_new', 'unknown' => 'legacy_rows_behind_in_new') as $case => $reason) {
            $this->setUp();
            $this->seed_cut_over();
            $this->store->tables['new'][self::key('2')] = array('cycle_key' => self::key('2'), 'parent_order_id' => 7, 'owner_token' => 'p', 'state' => 'resolved', 'payment_id' => 'pay-r2');
            if ($case === 'regressive') {
                $this->store->tables['new'][self::key('1')]['state'] = 'held';
            } elseif ($case === 'missing') {
                unset($this->store->tables['new'][self::key('1')]);
            } else {
                $this->store->tables['legacy'][self::key('1')]['state'] = 'archived';
            }

            $result = $this->finalize()->run(true);

            self::assertNull($result['error'], $case . ': ' . json_encode($result));
            self::assertTrue($this->store->table_exists('legacy'), $case . ': kept');
            self::assertSame(0, $this->store->drops, $case);
            $kept = self::kept($result);
            self::assertArrayHasKey('billing_table:' . $this->legacy_table() . ':' . $reason, $kept, $case . ': ' . json_encode($result['kept']));
            self::assertSame(1, $kept['billing_table:' . $this->legacy_table() . ':' . $reason]['count'], $case . ': reported by count');
            self::assertArrayNotHasKey('billing_table_checksums', $result['reported'], $case . ': no informational checksum pass once the table is kept');
            self::assertStringNotContainsString(self::key('1'), (string) json_encode($result), $case . ': never a cycle key or value');
        }
    }

    public function test_a_legacy_table_with_claims_or_rows_newer_than_the_last_sync_is_kept(): void {
        foreach (array('legacy_claims_open', 'legacy_newer_than_sync') as $case) {
            $this->setUp();
            $this->seed_cut_over();
            $this->store->columns[] = 'updated_gmt';
            $this->store->new_columns[] = 'updated_gmt';
            $row = array('cycle_key' => self::key('5'), 'parent_order_id' => 7, 'owner_token' => 'w', 'payment_id' => null);
            if ($case === 'legacy_claims_open') {
                // A worker pinned to the legacy table before cutover, silent ever since.
                $row += array('state' => 'dispatching', 'updated_gmt' => gmdate('Y-m-d H:i:s', time() - 3 * self::DAY));
            } else {
                $row += array('state' => 'resolved', 'updated_gmt' => gmdate('Y-m-d H:i:s', time() + 60));
            }
            $this->store->add_legacy_row($row);
            $this->store->tables['new'][self::key('5')] = $row;

            $result = $this->finalize()->run(true);

            self::assertNull($result['error'], $case . ': ' . json_encode($result));
            self::assertTrue($this->store->table_exists('legacy'), $case);
            self::assertArrayHasKey('billing_table:' . $this->legacy_table() . ':' . $case, self::kept($result), $case . ': ' . json_encode($result['kept']));
        }
    }

    public function test_a_recent_legacy_claim_is_drained_before_the_table_is_retired(): void {
        $this->seed_cut_over();
        $this->store->columns[] = 'updated_gmt';
        $this->store->new_columns[] = 'updated_gmt';
        $cut_over_at = TakeoverState::get()['cut_over_at'];
        $row = array('cycle_key' => self::key('6'), 'parent_order_id' => 7, 'owner_token' => 'w', 'state' => 'claimed', 'payment_id' => null, 'updated_gmt' => gmdate('Y-m-d H:i:s', self::T0));
        $this->store->add_legacy_row($row);
        $store = $this->store;
        $draining = false;
        $this->system->on_step = static function ($step) use (&$draining) {
            $draining = $draining || $step === 'rescanned';
        };
        $this->system->on_sleep = static function () use ($store, &$draining) {
            if ($draining) {
                // The pinned worker gives its claim up (CycleClaim::won() releases a claim whose table switched).
                unset($store->tables['legacy'][self::key('6')]);
            }
        };

        $result = $this->finalize()->run(true);

        self::assertSame(1, $result['report']['legacy_claims_in_flight'], 'the drain waited for the pinned claim');
        self::assertFalse($this->store->table_exists('legacy'), (string) json_encode($result));
        self::assertGreaterThan(0, $cut_over_at);
    }

    public function test_a_sweep_or_resume_with_the_official_plugin_active_is_refused_and_writes_nothing(): void {
        foreach (array('sweep', 'resume') as $case) {
            $this->setUp();
            $order = $this->seed_cut_over();
            if ($case === 'sweep') {
                self::assertTrue($this->finalize()->run(true)['ok'], $case);
            } else {
                $this->system->on_step = static function ($step) {
                    if ($step === 'caches_flushed') {
                        throw new \RuntimeException('killed');
                    }
                };
                self::assertSame('error', $this->finalize()->run(true)['error'], $case);
                $this->system->on_step = null;
                self::assertTrue(Finalize::pending(TakeoverState::get()), $case);
            }
            // The official plugin was reactivated meanwhile: it holds its cron mutex and writes legacy names.
            $this->system->official = 'upayments/UPayments.php';
            $order->external_write('UPayments_TrackID', array('t-1'));
            $order->external_write('_supcheckout_track_id', array('t-1'));
            $GLOBALS['supcheckout_test_options']['_transient_upayments_cron_lock'] = '1';
            $this->system->events[] = array('timestamp' => self::T0 + 60, 'hook' => 'upay_hourly_cron_job', 'args' => array(), 'schedule' => 'hourly');
            $options = $GLOBALS['supcheckout_test_options'];
            $events = $this->system->events;
            $journal = count(Journal::entries());

            $result = $this->finalize()->run(false);

            self::assertSame('official_active', $result['error'], $case);
            self::assertSame($options, $GLOBALS['supcheckout_test_options'], $case . ': no option, state, journal or lock write');
            self::assertSame($events, $this->system->events, $case . ': its cron events stay');
            self::assertSame($journal, count(Journal::entries()), $case);
            self::assertSame(array('t-1'), $order->persisted_values('UPayments_TrackID'), $case);
        }
    }

    public function test_an_official_plugin_reactivated_during_the_settle_stops_the_rescan_before_any_deletion(): void {
        $order = $this->seed_cut_over();
        $system = $this->system;
        $journal = null;
        $this->system->on_sleep = static function () use ($system, $order, &$journal) {
            if ($journal === null) {
                // Reactivated during the settle: it runs again and writes its legacy names.
                $system->official = 'upayments/UPayments.php';
                $order->external_write('UPayments_TrackID', array('t-official'));
                $order->external_write('_supcheckout_track_id', array('t-official'));
                $journal = count(Journal::entries());
            }
        };

        $result = $this->finalize()->run(true);

        self::assertSame('official_active', $result['error'], (string) json_encode($result));
        self::assertNotNull($journal, 'the settle slept');
        self::assertSame($journal, count(Journal::entries()), 'nothing deleted (or journaled) after the reactivation');
        self::assertSame(array('t-official'), $order->persisted_values('UPayments_TrackID'));
        self::assertNotContains('rescanned', $result['steps']);
        self::assertTrue($this->store->table_exists('legacy'), 'the table is not retired');
        self::assertSame(0, $this->store->drops);
        self::assertTrue(Finalize::pending(TakeoverState::get()));
    }

    public function test_an_official_plugin_reactivated_while_the_table_lease_was_awaited_keeps_the_table(): void {
        $this->seed_cut_over();
        $system = $this->system;
        $armed = false;
        $this->system->on_step = static function ($step) use (&$armed) {
            $armed = $armed || $step === 'rescanned';
        };
        $this->system->on_now = static function () use ($system, &$armed) {
            if ($armed) {
                $armed = false;
                $system->official = 'upayments/UPayments.php';
            }
        };

        $result = $this->finalize()->run(true);

        self::assertSame('official_active', $result['error'], (string) json_encode($result));
        self::assertTrue($this->store->table_exists('legacy'));
        self::assertSame(0, $this->store->drops);
        self::assertFalse(Quiesce::is_active($this->system->now), 'the lease is released');
    }

    public function test_an_active_official_plugin_is_refused_before_the_lease_is_taken(): void {
        $this->seed_cut_over();
        self::age(31);
        $this->system->official = 'upayments/UPayments.php';
        $options = $GLOBALS['supcheckout_test_options'];
        $GLOBALS['supcheckout_test_option_calls'] = array();

        $result = $this->finalize()->run(false);

        self::assertSame('official_active', $result['error']);
        self::assertSame($options, $GLOBALS['supcheckout_test_options'], 'no lease, state or journal write');
        self::assertSame(array(), $GLOBALS['supcheckout_test_option_calls']);
        self::assertNotContains('quiesced', $result['steps']);
    }

    public function test_an_official_plugin_activated_mid_pass_keeps_its_cron_and_mutex(): void {
        $this->seed_cut_over();
        $this->seed_leftovers();
        $system = $this->system;
        $this->store->on_load_order = static function () use ($system) {
            // Activated while the order phase runs, before the official phase of the same pass.
            $system->official = 'upayments/UPayments.php';
        };

        $result = $this->finalize()->run(true);

        self::assertSame('official_active', $result['error'], (string) json_encode($result));
        self::assertContains('upay_hourly_cron_job', $this->hooks(), 'its cron event survives');
        self::assertContains('puc_cron_check_updates-upayments-V2.2.1', $this->hooks());
        self::assertSame('1', get_option('_transient_upayments_cron_lock'), 'its cron mutex survives');
        self::assertSame(array('checked' => 2), get_option('external_updates-upayments-V2.2.1'), 'its options survive');
        self::assertArrayNotHasKey('official_cron', $result['removed'], 'S1: Finalize has no official removal counter');
    }

    public function test_a_missing_or_future_cut_over_time_refuses_finalize_even_when_forced(): void {
        foreach (array('missing' => 0, 'future' => time() + self::DAY) as $case => $cut_over_at) {
            $this->setUp();
            $order = $this->seed_cut_over();
            $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
            $state['cut_over_at'] = $cut_over_at;
            $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
            TakeoverState::flush_cache();
            $options = $GLOBALS['supcheckout_test_options'];

            $result = $this->finalize()->run(true);

            self::assertSame('cut_over_time_invalid', $result['error'], $case);
            self::assertSame($options, $GLOBALS['supcheckout_test_options'], $case . ': no lease, state or journal write');
            self::assertSame(array('pay-7'), $order->persisted_values('UPayments_PaymentID'), $case);
            self::assertContains('cut_over_time_invalid', $this->finalize()->plan()['would_refuse'], $case . ': the dry run says so');
        }
    }

    public function test_a_legacy_table_read_error_keeps_the_table(): void {
        foreach (array('keys_unreadable', 'read_error') as $case) {
            $this->setUp();
            $this->seed_cut_over();
            if ($case === 'keys_unreadable') {
                // table_keys_after() returns no key on a database error.
                $this->store->fail_legacy_keys = true;
            } else {
                $this->store->read_error = true;
            }

            $result = $this->finalize()->run(true);

            self::assertNull($result['error'], $case . ': ' . json_encode($result));
            self::assertTrue($this->store->table_exists('legacy'), $case . ': kept');
            self::assertSame(0, $this->store->drops, $case);
            self::assertArrayHasKey('billing_table:' . $this->legacy_table() . ':table_unreadable', self::kept($result), $case . ': ' . json_encode($result['kept']));
        }
    }

    public function test_a_legacy_table_another_run_retired_during_the_lease_wait_is_not_counted_twice(): void {
        $this->seed_cut_over();
        $store = $this->store;
        $armed = false;
        $this->system->on_step = static function ($step) use (&$armed) {
            $armed = $armed || $step === 'rescanned';
        };
        $this->system->on_now = static function () use ($store, &$armed) {
            if ($armed) {
                // A concurrent finalize retired the table while this one waited for the lease.
                $armed = false;
                $store->legacy_table_exists = false;
                $store->tables['legacy'] = array();
            }
        };

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(0, $result['removed']['billing_table'], 'not counted as this run\'s drop');
        self::assertSame(0, $this->store->drops);
        self::assertContains('table_absent', $result['steps']);
        self::assertSame(array(), array_values(array_filter(Journal::entries(), static function ($entry) {
            return $entry['path'] === 'billing_attempts:drop';
        })), 'no spurious drop is journaled');
    }

    public function test_official_data_is_reported_and_kept_while_legacy_ephemeral_rows_are_removed_by_storage_type(): void {
        $this->seed_cut_over();
        $this->seed_leftovers();
        $translated = get_option('woocommerce_gateway_order');
        $official_rows = array();
        foreach (array('upayments_block_checkout_page_id', 'upay_subscription_settings', 'external_updates-upayments-V2.2.1',
            'external_updates-woocommerce-upayments', '_transient_upayments_cron_lock', '_transient_timeout_upayments_cron_lock') as $name) {
            $official_rows[$name] = $GLOBALS['supcheckout_test_options'][$name];
        }

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        // S1 (WordPress.org readiness): Finalize never deletes the official plugin's own data.
        // It lists what remains, for the merchant to remove with that plugin's own tools or leave.
        foreach ($official_rows as $name => $value) {
            self::assertSame($value, $GLOBALS['supcheckout_test_options'][$name] ?? null, $name . ' kept');
        }
        self::assertContains('upay_hourly_cron_job', $this->hooks(), 'the official hourly cron is kept');
        self::assertContains('puc_cron_check_updates-upayments-V2.2.1', $this->hooks(), 'the official update-checker cron is kept');
        self::assertContains('puc_cron_check_updates-woocommerce-upayments', $this->hooks(), 'the official 3.1.2+ update-checker cron is kept');
        self::assertSame(array(
            'options' => array('external_updates-upayments-V2.2.1', 'external_updates-woocommerce-upayments', 'upay_subscription_settings', 'upayments_block_checkout_page_id'),
            'transients' => array('upayments_cron_lock'),
            'cron_hooks' => array('puc_cron_check_updates-upayments-V2.2.1', 'puc_cron_check_updates-woocommerce-upayments', 'upay_hourly_cron_job'),
            'network_options' => array(),
        ), $result['reported']['official_data']);
        foreach (array('official_cron', 'official_options', 'official_transients') as $counter) {
            self::assertArrayNotHasKey($counter, $result['removed'], $counter . ': nothing official is ever counted as removed');
        }
        self::assertContains('official_reported', $result['steps']);
        self::assertNotContains('official_removed', $result['steps']);
        // SUPCheckout's own legacy-named ephemeral rows are still removed.
        foreach (array('simplixpay_upay_order_lock_v1_99', 'simplixpay_upay_status_v1_0123456789abcdef_bucket', 'upayments_payment_methods_rate_gate_live',
            '_transient_upay_pm_v3_0123456789abcdef', '_transient_timeout_upay_pm_v3_0123456789abcdef', '_transient_timeout_upay_pm_v3_fedcba9876543210') as $name) {
            self::assertArrayNotHasKey($name, $GLOBALS['supcheckout_test_options'], $name . ' removed');
        }
        self::assertSame('1800000999:' . str_repeat('b', 32), get_option('supcheckout_order_lock_v1_99'), 'new-name lock kept');
        self::assertSame(array('checked' => 3), get_option('external_updates-other-plugin'), 'another plugin\'s update checker kept');
        self::assertSame(array('checked' => 5), get_option('external_updates-woocommerce-upayments-kfast'), 'a sibling slug\'s update checker kept');
        self::assertSame(array('checked' => 6), get_option('external_updates-upayments-kfast'), 'a sibling slug\'s update checker kept');
        self::assertSame(array('checked' => 1), get_option('external_updates-upayments'), 'R1: the bare slug is never official: kept');
        self::assertContains('puc_cron_check_updates-upayments', $this->hooks(), 'R1: the bare slug\'s cron event kept');
        self::assertContains('puc_cron_check_updates-woocommerce-upayments-kfast', $this->hooks(), 'a sibling slug\'s cron event kept');
        self::assertContains('puc_cron_check_updates-upayments-kfast', $this->hooks(), 'a sibling slug\'s cron event kept');
        self::assertSame('kept', get_option('some_other_plugin_option'));
        self::assertSame($translated, get_option('woocommerce_gateway_order'), 'the translated third-party value is kept');
        self::assertContains('other_plugin_cron', $this->hooks());
        self::assertSame('3.0.0', get_option('your_gateway_version'), 'a generic gateway-template option name another plugin may own: never deleted');
        self::assertSame(array('your_gateway_version'), $result['reported']['shared_options']);
        self::assertSame(3, $result['removed']['ephemeral_options']);
        self::assertSame(2, $result['removed']['ephemeral_transients']);
        // Reported, never removed.
        self::assertSame(array('page_id' => self::PAGE_ID, 'status' => 'publish'), $result['reported']['block_checkout_page']);
        self::assertSame(array('upay_subscriptions'), $result['reported']['official_tables']);
        self::assertSame(Keys::CALLBACK_ROUTE_LEGACY, $result['reported']['callback_route']);
        // Customer data the official plugin wrote: never copied, never removed, reported by user count.
        self::assertSame(array('customer_unique_token' => 2), $result['reported']['official_user_meta']);
        self::assertSame(array('12345678'), $this->store->user_meta[41]['customer_unique_token']);
        self::assertSame(array('87654321'), $this->store->user_meta[42]['customer_unique_token']);
        // Only user 3's two copied legacy keys are removed (seed_cut_over()).
        self::assertSame(2, $result['removed']['user_meta']);
    }

    public function test_on_multisite_the_official_update_checker_state_in_sitemeta_is_reported_and_kept(): void {
        // R3: on a network the official update checker keeps its state as a network option.
        $this->seed_cut_over();
        $this->store->network_options = array(
            'external_updates-woocommerce-upayments' => array('checked' => 7),
            'external_updates-upayments-V2.2.1' => array('checked' => 8),
            // R1 and sibling slugs: never official.
            'external_updates-upayments' => array('checked' => 9),
            'external_updates-woocommerce-upayments-kfast' => array('checked' => 10),
        );
        $network_before = $this->store->network_options;
        self::age(31);

        $plan = $this->finalize()->plan();
        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        $expected = array('external_updates-upayments-V2.2.1', 'external_updates-woocommerce-upayments');
        self::assertSame($expected, $plan['reported']['official_data']['network_options'], 'the dry run reports them');
        self::assertSame($expected, $result['reported']['official_data']['network_options']);
        self::assertSame($network_before, $this->store->network_options, 'report-only: nothing in sitemeta is touched');
    }

    public function test_the_customer_token_user_meta_is_reported_only_with_other_official_evidence(): void {
        // customer_unique_token is not a namespaced key: on a store with no other trace of
        // the official plugin it may belong to another plugin, so Finalize does not report it.
        $this->seed_cut_over();
        $GLOBALS['supcheckout_test_options']['your_gateway_version'] = '3.0.0';
        $GLOBALS['supcheckout_test_options']['external_updates-woocommerce-upayments-kfast'] = array('checked' => 5);
        $this->store->user_meta[41]['customer_unique_token'] = array('12345678');
        self::age(31);

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array(), $result['reported']['official_user_meta']);
        self::assertSame(array('12345678'), $this->store->user_meta[41]['customer_unique_token'], 'never removed either way');
    }

    public function test_an_official_deactivation_recorded_by_the_takeover_is_evidence(): void {
        $this->seed_cut_over();
        $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
        $state[Rollback::OFFICIAL_RECORD] = 'upayments/UPayments.php';
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
        TakeoverState::flush_cache();
        $this->store->user_meta[41]['customer_unique_token'] = array('12345678');
        self::age(31);

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame(array('customer_unique_token' => 1), $result['reported']['official_user_meta']);
        self::assertSame(array('12345678'), $this->store->user_meta[41]['customer_unique_token']);
    }

    public function test_the_takeover_backups_are_removed_but_the_legacy_settings_stay(): void {
        $this->seed_cut_over();
        $backups = array_values(array_filter(array_keys($GLOBALS['supcheckout_test_options']), static function ($name) {
            return strpos((string) $name, ThirdPartyTranslator::BACKUP_PREFIX) === 0;
        }));
        self::assertCount(1, $backups, 'the cutover backed up the original gateway order');
        $GLOBALS['supcheckout_test_options'][ThirdPartyTranslator::BACKUP_PREFIX . 'not-a-fingerprint'] = 'someone else';

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertArrayNotHasKey($backups[0], $GLOBALS['supcheckout_test_options'], 'content-addressed backup removed');
        self::assertSame('someone else', get_option(ThirdPartyTranslator::BACKUP_PREFIX . 'not-a-fingerprint'), 'only the exact backup format');
        self::assertSame(1, $result['removed']['takeover_backups']);
        self::assertSame(array('enabled' => 'yes', 'api_key' => 'test-api-key-123'), get_option('woocommerce_upayments_settings'), 'the protected legacy settings option stays');
    }

    public function test_a_legacy_cron_event_without_its_new_twin_is_kept_and_reported(): void {
        $this->seed_cut_over();
        $this->system->events = array_values(array_filter($this->system->events, static function ($event) {
            return $event['hook'] !== 'supcheckout_reconcile_order';
        }));

        $result = $this->finalize()->run(true);

        self::assertContains('simplixpay_upayments_reconcile_order', $this->hooks(), 'kept: nothing scheduled is lost');
        self::assertSame(1, self::kept($result)['cron:simplixpay_upayments_reconcile_order:new_event_missing']['count']);
    }

    public function test_finalize_is_irreversible_and_a_rerun_only_sweeps_again(): void {
        $order = $this->seed_cut_over();
        self::assertTrue($this->finalize()->run(true)['ok']);

        self::assertSame('not_cut_over', (new Rollback($this->store, $this->system))->run(false)['error']);
        self::assertFalse(TakeoverState::transition(TakeoverState::ROLLED_BACK));
        self::assertFalse(TakeoverState::transition(TakeoverState::CUT_OVER));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);

        // A straggler wrote a legacy twin after the sweep: a rerun removes it when equal.
        $order->external_write('UPayments_TrackID', array('t-1'));
        $order->external_write('_supcheckout_track_id', array('t-1'));
        $again = $this->finalize()->run(false);

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertSame(array(), $order->persisted_values('UPayments_TrackID'));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
    }

    public function test_finalize_requires_a_cut_over_store(): void {
        foreach (array('idle', 'preflight_ok', 'copying', 'verified', 'rolled_back') as $status) {
            CutoverTest::state($status);
            $result = $this->finalize()->run(true);
            self::assertSame('not_cut_over', $result['error'], $status);
            self::assertSame($status, TakeoverState::get()['status'], $status);
        }
    }

    public function test_a_disagreeing_token_secret_or_unreadable_journal_refuses_before_the_transition(): void {
        $this->seed_cut_over();
        $GLOBALS['supcheckout_test_options']['supcheckout_token_identity_secret_v2'] = hash('sha256', 'other');
        self::assertSame('options_mismatch', $this->finalize()->run(true)['error']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);

        $GLOBALS['supcheckout_test_options']['supcheckout_token_identity_secret_v2'] = hash('sha256', 'secret');
        $GLOBALS['supcheckout_test_options'][Journal::OPTION] = '[{}]';
        Journal::flush_cache();
        self::assertSame('journal_unreadable', $this->finalize()->run(true)['error']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_a5_02_the_dry_run_flushes_the_runtime_cache_once_per_batch(): void {
        // 119 more legacy orders before the switch: with order 7, the dry run walks 120 orders
        // in three batches (50, 50, 20), then user 3 and product 40 in one batch each.
        for ($id = 100; $id < 219; $id++) {
            $GLOBALS['supcheckout_test_status_orders'][$id] = new FakeCrudObject($id, 'upayments', array('UPayments_PaymentID' => array('pay-' . $id)), 'completed');
        }
        $this->seed_cut_over();
        $options = $GLOBALS['supcheckout_test_options'];
        $before = $this->store->runtime_flushes;

        $plan = $this->finalize()->plan();

        self::assertSame(3 + 1 + 1, $this->store->runtime_flushes - $before, 'one runtime-cache flush after each order, user and product batch');
        self::assertSame(119 + 2, $plan['removed']['order_meta'], 'every order is still counted: one key on each added order, two on order 7');
        self::assertSame(array('pay-218'), $GLOBALS['supcheckout_test_status_orders'][218]->persisted_values('UPayments_PaymentID'), 'and nothing is removed');
        self::assertSame($options, $GLOBALS['supcheckout_test_options'], 'still read-only');
    }

    public function test_a5_02_the_removal_flushes_the_runtime_cache_once_per_order_batch(): void {
        for ($id = 100; $id < 219; $id++) {
            $GLOBALS['supcheckout_test_status_orders'][$id] = new FakeCrudObject($id, 'upayments', array('UPayments_PaymentID' => array('pay-' . $id)), 'completed');
        }
        $this->seed_cut_over();
        $at = array();
        $this->system->on_step = function ($step) use (&$at) {
            $at[$step] = $this->store->runtime_flushes;
        };

        $result = $this->finalize()->run(true);

        self::assertTrue($result['ok'], (string) json_encode($result));
        // The cursor pass over 120 orders: three batches (50, 50, 20) between the cron and order units.
        self::assertSame(3, $at['orders_removed'] - $at['cron_removed'], 'one runtime-cache flush after each order batch of the removal');
        self::assertSame(array(), $GLOBALS['supcheckout_test_status_orders'][218]->persisted_values('UPayments_PaymentID'), 'the same removal as without the flush');
        self::assertSame(array('pay-218'), $GLOBALS['supcheckout_test_status_orders'][218]->persisted_values('_supcheckout_payment_id'));
    }

    public function test_the_dry_run_writes_nothing_and_predicts_the_removal(): void {
        $order = $this->seed_cut_over();
        $this->seed_leftovers();
        $other = new FakeCrudObject(9, 'upayments', array('UPayments_PaymentID' => array('pay-9b'), '_supcheckout_payment_id' => array('pay-9')));
        $GLOBALS['supcheckout_test_status_orders'][9] = $other;
        self::age(10);
        $options = $GLOBALS['supcheckout_test_options'];
        $events = $this->system->events;
        $tables = $this->store->tables;
        $users = $this->store->user_meta;
        $GLOBALS['supcheckout_test_option_calls'] = array();
        $entries = count(Journal::entries());
        $objects = array($order, $other, $this->store->products[40]);
        $saves = array_map(static function ($object) {
            return $object->saves;
        }, $objects);
        foreach ($objects as $object) {
            $object->writes = array();
        }

        $plan = $this->finalize()->plan();

        self::assertSame(array(), $GLOBALS['supcheckout_test_option_calls'], 'no option write');
        self::assertSame($options, $GLOBALS['supcheckout_test_options'], 'options unchanged (no lease, lock, journal or state write)');
        self::assertSame($events, $this->system->events);
        self::assertSame($tables, $this->store->tables);
        self::assertSame($users, $this->store->user_meta);
        self::assertSame(0, $this->store->drops);
        foreach ($objects as $index => $object) {
            self::assertSame(array(), $object->writes, 'no meta mutation');
            self::assertSame($saves[$index], $object->saves, 'no save');
        }
        self::assertSame($entries, count(Journal::entries()));
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);

        self::assertSame(array('too_early'), $plan['would_refuse']);
        self::assertSame(20, $plan['days_left']);
        self::assertSame('drop', $plan['table']);
        self::assertSame(array(9), self::kept($plan)['order_meta:UPayments_PaymentID:unequal']['ids']);
        self::assertSame(array('page_id' => self::PAGE_ID, 'status' => 'publish'), $plan['reported']['block_checkout_page']);

        $result = $this->finalize()->run(true);
        foreach ($plan['removed'] as $what => $count) {
            self::assertSame($count, $result['removed'][$what], $what . ': the dry run predicted the removal');
        }
        self::assertSame(array_keys($plan['removed']), array_keys($result['removed']));
    }

    public function test_finalize_never_touches_hooks_pages_or_other_plugins_by_construction(): void {
        $forbidden = array('remove_action', 'remove_filter', 'remove_all_actions', 'remove_all_filters', 'wp_delete_post', 'wp_trash_post',
            'deactivate_plugins', 'activate_plugin', 'delete_plugins', 'wp_clear_scheduled_hook', 'wp_unschedule_hook');
        $root = dirname(__DIR__, 3);
        foreach (array('src/Takeover/Finalize.php', 'src/Takeover/FinalizeRemoval.php') as $file) {
            self::assertFileExists($root . '/' . $file);
            $tokens = token_get_all((string) file_get_contents($root . '/' . $file));
            foreach ($tokens as $token) {
                if (is_array($token) && $token[0] === T_STRING) {
                    self::assertNotContains(strtolower($token[1]), $forbidden, $file . ':' . $token[2]);
                }
            }
        }
    }

    private function legacy_table(): string {
        return (string) array_keys(Keys::tables())[0];
    }

    // --- 0c Task 3: a budgeted (asynchronous) run yields instead of sleeping. ---

    private function budgeted(int $now): FakeBudgetedSystem {
        $system = new FakeBudgetedSystem();
        $system->now = $now;
        $this->system = $system;
        return $system;
    }

    public function test_a_budgeted_finalize_yields_at_the_settle_barrier_and_resumes_to_legacy_removed(): void {
        $system = $this->budgeted(5000);
        $order = $this->seed_cut_over();
        self::age(31);

        $first = $this->finalize()->run(false);

        self::assertSame('yielded', $first['error'], (string) json_encode($first));
        self::assertSame(5120, $first['report']['resume_at'], 'transitioned_at + CopyRemoval::SETTLE_SECONDS');
        self::assertSame(array('legacy_swept', 'yielded'), array_slice($first['steps'], -2));
        self::assertNotContains('settling', $first['steps']);
        self::assertSame(0, $system->sleeps);
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertTrue(Finalize::pending(TakeoverState::get()));
        $progress = Finalize::progress_of(TakeoverState::get());
        self::assertSame(1, $progress['pass'], 'still the cursor pass: a rerun settles before any rescan');
        self::assertSame(5000, $progress['transitioned_at']);
        self::assertTrue($this->store->table_exists('legacy'), 'the table is never retired before the settle');
        self::assertFalse(Quiesce::is_active(5000), 'no lease is held across the yield');

        $system->now = 5119;
        self::assertSame('yielded', $this->finalize()->run(false)['error'], 'before the deadline it yields again');

        $system->now = 5120;
        $result = $this->finalize()->run(false);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertSame('legacy_removed', $result['steps'][count($result['steps']) - 1]);
        self::assertContains('rescanned', $result['steps']);
        self::assertNotContains('settling', $result['steps'], 'no second wait');
        self::assertSame(0, $system->sleeps);
        self::assertFalse(Finalize::pending(TakeoverState::get()));
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
        self::assertFalse($this->store->table_exists('legacy'));
    }

    public function test_a_budget_spent_mid_finalize_removal_yields_after_one_saved_unit(): void {
        $system = $this->budgeted(5000);
        $order = $this->seed_cut_over();
        self::age(31);
        $system->spent = true;

        $first = $this->finalize()->run(false);

        self::assertSame('yielded', $first['error'], (string) json_encode($first));
        self::assertSame(5000, $first['report']['resume_at'], 'resume at once: only the budget ran out');
        self::assertSame(1, $system->budget_checks, 'asked once, after the first saved unit');
        self::assertSame(array('cron_removed', 'yielded'), array_slice($first['steps'], -2));
        $progress = Finalize::progress_of(TakeoverState::get());
        self::assertSame(array('phase' => 'orders', 'cursor' => 0), $progress['removal'], 'the persisted cursor advanced by exactly one unit');
        self::assertTrue(Finalize::pending(TakeoverState::get()));

        $system->spent = false;
        $system->now = 5120;
        $result = $this->finalize()->run(false);

        self::assertTrue($result['ok'], (string) json_encode($result));
        self::assertNotContains('cron_removed', $result['steps'], 'the cron unit is not repeated');
        self::assertSame('legacy_removed', $result['steps'][count($result['steps']) - 1]);
        self::assertSame(array(), $order->persisted_values('UPayments_PaymentID'));
    }
    // --- 0c Task 6 carry-in: the table drain under a budget never polls in a loop. ---

    /** Cut over, aged, a pinned legacy claim, and the removal settled up to the table drain. */
    private function seed_table_drain(FakeBudgetedSystem $system, bool &$draining): void {
        $this->seed_cut_over();
        self::age(31);
        $this->store->columns[] = 'updated_gmt';
        $this->store->new_columns[] = 'updated_gmt';
        $this->store->add_legacy_row(array('cycle_key' => self::key('6'), 'parent_order_id' => 7, 'owner_token' => 'w', 'state' => 'claimed', 'payment_id' => null, 'updated_gmt' => gmdate('Y-m-d H:i:s', self::T0)));
        $system->on_step = static function ($step) use (&$draining) {
            $draining = $draining || $step === 'rescanned';
        };
        $system->spent = static function () use (&$draining) {
            return $draining;
        };
        self::assertSame('yielded', $this->finalize()->run(false)['error'], 'the settle barrier first');
        $system->now = self::T0 + CopyRemoval::SETTLE_SECONDS;
    }

    public function test_a_budgeted_table_drain_yields_and_releases_the_lease_instead_of_polling(): void {
        $system = $this->budgeted(self::T0);
        $draining = false;
        $this->seed_table_drain($system, $draining);
        $now = $system->now;

        $result = $this->finalize()->run(false);

        self::assertSame('yielded', $result['error'], (string) json_encode($result));
        self::assertSame($now + Cutover::DRAIN_POLL, $result['report']['resume_at']);
        self::assertSame(1, $result['report']['legacy_claims_in_flight']);
        self::assertSame('yielded', $result['steps'][count($result['steps']) - 1]);
        self::assertSame(0, $system->sleeps, 'no wait past the budget');
        self::assertTrue($this->store->table_exists('legacy'));
        self::assertFalse(Quiesce::is_active($now), 'the table lease is released across the yield');
        $progress = Finalize::progress_of(TakeoverState::get());
        self::assertSame(array('phase' => 'table', 'cursor' => 0, 'drain_since' => $now), $progress['removal']);
        self::assertTrue(Finalize::pending(TakeoverState::get()));

        // The pinned worker gives its claim up; the rerun retires the table.
        unset($this->store->tables['legacy'][self::key('6')]);
        $draining = false;
        $system->now = $now + Cutover::DRAIN_POLL;
        $again = $this->finalize()->run(false);

        self::assertTrue($again['ok'], (string) json_encode($again));
        self::assertFalse($this->store->table_exists('legacy'));
        self::assertNotContains('cron_removed', $again['steps'], 'only the table retirement is resumed');
    }

    public function test_a_budgeted_table_drain_stops_waiting_after_the_drain_timeout_and_keeps_the_table(): void {
        $system = $this->budgeted(self::T0);
        $draining = false;
        $this->seed_table_drain($system, $draining);
        $since = $system->now;
        self::assertSame('yielded', $this->finalize()->run(false)['error']);

        $system->now = $since + Cutover::DRAIN_TIMEOUT;
        $result = $this->finalize()->run(false);

        self::assertNull($result['error'], 'the persisted drain start bounds the re-entered waits: ' . json_encode($result));
        self::assertArrayHasKey('billing_table:' . $this->legacy_table() . ':legacy_claims_open', self::kept($result));
        self::assertTrue($this->store->table_exists('legacy'), 'fail closed: a claimed legacy row keeps the table');
        self::assertSame(0, $system->sleeps);
    }
}
