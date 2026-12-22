<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\CachePurger;
use Simplixi\SUPCheckout\Takeover\CliCommands;
use Simplixi\SUPCheckout\Takeover\CopyRunner;
use Simplixi\SUPCheckout\Takeover\Journal;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Preflight;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * 0b Task 9: `wp supcheckout takeover` orchestration and exit codes, on the real
 * TakeoverState, CopyRunner, Cutover, Journal and Quiesce with an in-memory CopyStore,
 * CutoverSystem and stale-claim table, and a faked Preflight report.
 *
 * WordPress.org B1: the commands never deactivate or activate the official plugin. Unless a
 * test says otherwise the administrator already deactivated it on the Plugins screen; a
 * test that plays them changing it sets `$this->system->official` itself.
 */
final class CliCommandsTest extends TestCase {
    /** @var FakeCopyStore */
    private $store;
    /** @var FakeCutoverSystem */
    private $system;
    /** @var FakeStaleClaimStore */
    private $claims;
    /** @var array{blocking:list<array<string,mixed>>, warnings:list<array<string,mixed>>, facts:list<array<string,mixed>>} */
    private $report;
    /** @var int */
    private $preflights = 0;
    /** @var list<string> */
    private $out = array();
    /** @var list<string> */
    private $questions = array();
    /** @var bool */
    private $answer = true;
    /** @var list<string> Cutover steps reached. */
    private $steps = array();
    /** @var callable|null Copy step override (function (): string, a CopyRunner status). */
    private $copy_step = null;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        Journal::flush_cache();
        TakeoverState::flush_cache();
        $this->store = new FakeCopyStore();
        $this->system = new FakeCutoverSystem();
        $this->claims = new FakeStaleClaimStore();
        // The administrator deactivated UPayments on the Plugins screen before the run.
        $this->system->official = null;
        $this->report = array('blocking' => array(), 'warnings' => array(), 'facts' => array(
            array('code' => 'official_plugin_active', 'message' => 'Official plugin active.', 'data' => array('version' => '3.1.1')),
        ));
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        TakeoverState::flush_cache();
        Journal::flush_cache();
    }

    private function cli(): CliCommands {
        return new CliCommands(
            function () {
                ++$this->preflights;
                return $this->report;
            },
            $this->store,
            $this->system,
            $this->claims,
            function ($line) {
                $this->out[] = (string) $line;
            },
            function ($question) {
                $this->questions[] = (string) $question;
                return $this->answer;
            },
            $this->copy_step
        );
    }

    /** @return list<FakeCrudObject> */
    private function seed(int $orders = 2): array {
        $GLOBALS['supcheckout_test_options']['woocommerce_upayments_settings'] = array('enabled' => 'yes', 'api_key' => 'test-api-key-123');
        $seeded = array();
        for ($id = 1; $id <= $orders; $id++) {
            $order = new FakeCrudObject($id, 'upayments', array('UPayments_PaymentID' => array('pay-' . $id)));
            $GLOBALS['supcheckout_test_status_orders'][$id] = $order;
            $seeded[] = $order;
        }
        return $seeded;
    }

    private function blocking(): void {
        $this->report['blocking'][] = array('code' => 'callback_unreachable', 'message' => 'The new callback URL is not reachable.', 'data' => array());
    }

    private function printed(): string {
        return implode("\n", $this->out);
    }

    // --- preflight. ---

    public function test_preflight_prints_findings_and_exits_0_without_blocking_findings(): void {
        self::assertSame(CliCommands::OK, $this->cli()->preflight(false));
        self::assertStringContainsString('official_plugin_active', $this->printed());
        self::assertSame(TakeoverState::IDLE, TakeoverState::get()['status'], 'read-only');
    }

    public function test_preflight_with_a_blocking_finding_exits_2_and_json_is_the_report(): void {
        $this->blocking();

        self::assertSame(CliCommands::BLOCKED, $this->cli()->preflight(true));

        self::assertCount(1, $this->out, 'json mode prints exactly one document');
        self::assertSame($this->report, json_decode($this->out[0], true));
    }

    public function test_preflight_text_reports_a_provider_outage_instead_of_blaming_the_key(): void {
        \supcheckout_test_reset_availability();
        $this->report = Preflight::run_with(PreflightFixtures::env(array(
            'availability' => PreflightFixtures::probing(array('transport_ok' => false, 'http_status' => 502, 'curl_errno' => 0, 'body' => '<html>Bad gateway</html>')),
        )));

        self::assertSame(CliCommands::BLOCKED, $this->cli()->preflight(false), 'an outage still blocks');

        self::assertStringContainsString(
            'credential_unverified: UPayments did not answer (HTTP 502). The UPayments service looks unavailable right now; your key and settings were not judged. Run the preflight again later.',
            $this->printed()
        );
        self::assertStringNotContainsString('Check the key', $this->printed());
        self::assertStringNotContainsString('Bad gateway', $this->printed());
    }

    // --- run. ---

    public function test_run_blocked_by_preflight_exits_2_and_changes_nothing(): void {
        $orders = $this->seed();
        $this->blocking();

        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true));

        self::assertSame(TakeoverState::IDLE, TakeoverState::get()['status']);
        self::assertSame(0, $orders[0]->saves);
        self::assertStringContainsString('callback_unreachable', $this->printed());
    }

    public function test_run_asks_for_confirmation_unless_yes_and_a_no_changes_nothing(): void {
        $this->seed();
        $this->answer = false;

        self::assertSame(CliCommands::ERROR, $this->cli()->run(false));

        self::assertCount(1, $this->questions);
        self::assertSame(TakeoverState::IDLE, TakeoverState::get()['status']);
        self::assertSame('Copy every UPayments record and switch the store to SUPCheckout?', $this->questions[0]);
    }

    public function test_run_yes_copies_verifies_and_cuts_over(): void {
        $orders = $this->seed();

        $code = $this->cli()->run(true);

        self::assertSame(CliCommands::OK, $code, $this->printed());
        self::assertSame(array(), $this->questions, '--yes asks nothing');
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        foreach ($orders as $i => $order) {
            self::assertSame(array('pay-' . ($i + 1)), $order->persisted_values('_supcheckout_payment_id'), 'new key present');
            self::assertSame(array('pay-' . ($i + 1)), $order->persisted_values('UPayments_PaymentID'), 'legacy key intact');
            self::assertSame('upayments', $order->get_payment_method());
        }
        self::assertSame(get_option('woocommerce_upayments_settings'), get_option(Keys::SETTINGS_OPTION));
        self::assertStringContainsString('phase=', $this->printed(), 'copy progress is shown');
        self::assertStringNotContainsString('official plugin deactivated', $this->printed());
    }

    /**
     * WordPress.org B1: with the official plugin active the run copies and verifies, then
     * stops before Cutover takes the lease with exit 2 and the Plugins-screen instruction;
     * nothing deactivates it. The administrator deactivates it, reruns, and the rerun
     * continues from `verified` and cuts over with the official plugin inactive throughout.
     */
    public function test_run_with_the_official_plugin_active_stops_before_cutover_and_the_rerun_continues(): void {
        $orders = $this->seed();
        $this->system->official = 'upayments/UPayments.php';

        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true));

        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status'], 'copying may proceed; cutover never happens');
        self::assertSame(array('pay-1'), $orders[0]->persisted_values('_supcheckout_payment_id'));
        self::assertFalse(get_option(Keys::SETTINGS_OPTION, false), 'Cutover never ran');
        self::assertSame('upayments/UPayments.php', $this->system->official, 'never deactivated');
        self::assertStringContainsString('Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen (or run `wp plugin deactivate upayments/UPayments.php`), then rerun', $this->printed());
        self::assertStringNotContainsString('--deactivate-official', $this->printed());
        self::assertFalse(Quiesce::is_active($this->system->now), 'before Cutover takes the lease');

        $official_during = array();
        $this->system->on_step = function ($step) use (&$official_during) {
            $this->steps[] = $step;
            $official_during[$step] = $this->system->official;
        };
        $this->system->official = null;
        $this->out = array();

        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());

        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertNull($official_during['quiesced'], 'the final verify runs with the official plugin inactive');
        self::assertNull($official_during['verified_objects']);
    }

    public function test_the_cutover_path_triggers_no_hook_and_runs_no_claim_or_cron_in_process(): void {
        // Every write the cutover path makes goes through the CopyStore, options and the
        // CutoverSystem; none of them may fire another plugin's hook, and no billing claim
        // or cron callback may run here.
        $this->seed();
        $events_before = count($this->system->events);

        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());

        self::assertFalse(class_exists('Simplixi\\SUPCheckout\\Subscription\\Cron\\CycleClaim', false) && $this->claims->released !== array(), 'no claim is taken or released in process');
        self::assertSame(array(), $this->claims->released);
        foreach (array_slice($this->system->events, $events_before) as $event) {
            self::assertStringStartsWith('supcheckout_', $event['hook'], 'only new-name cron twins are scheduled, nothing runs in process');
        }
        self::assertSame(0, $this->system->sleeps, 'no wait on any in-process worker');
    }

    public function test_a_copy_verification_mismatch_exits_3_and_leaves_the_store_uncut(): void {
        $this->seed();
        $this->store->user_meta[3] = array(
            '_upay_customer_token_v2_b1_' . str_repeat('a', 32) => array('provenance-record'),
            '_supcheckout_customer_token_v2_b1_' . str_repeat('a', 32) => array('foreign'),
        );

        self::assertSame(CliCommands::MISMATCH, $this->cli()->run(true));

        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status']);
        self::assertStringContainsString('users', $this->printed());
    }

    public function test_a_run_killed_mid_copy_resumes_at_the_cursor_on_rerun(): void {
        $orders = $this->seed(5);
        $killed = false;
        $this->store->on_load_order = static function ($order_id) use (&$killed) {
            if ($order_id === 3 && !$killed) {
                $killed = true;
                throw new \RuntimeException('process killed');
            }
        };

        try {
            $this->cli()->run(true);
            self::fail('the run must die at order 3');
        } catch (\RuntimeException $e) {
            self::assertSame('process killed', $e->getMessage());
        }
        self::assertSame(TakeoverState::COPYING, TakeoverState::get()['status']);
        self::assertSame(2, TakeoverState::get()['cursor']);
        // The dead process's runner lock expires after LOCK_TTL.
        $this->system->now += CopyRunner::LOCK_TTL + 1;

        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());

        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        foreach ($orders as $i => $order) {
            self::assertSame(1, $order->saves, 'order ' . ($i + 1) . ' is copied exactly once');
            self::assertSame(array('pay-' . ($i + 1)), $order->persisted_values('_supcheckout_payment_id'));
        }
    }

    public function test_a_cutover_that_fails_before_the_switch_is_rerun_from_verified(): void {
        $this->seed();
        $this->system->on_step = static function ($step) {
            if ($step === 'settings_copied') {
                throw new \RuntimeException('killed in cutover');
            }
        };
        self::assertSame(CliCommands::ERROR, $this->cli()->run(true));
        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status']);
        self::assertFalse(Quiesce::is_active($this->system->now), 'the lease is released');

        $this->system->on_step = null;
        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_a_store_already_cut_over_has_nothing_to_do(): void {
        $this->seed();
        CutoverTest::state('cut_over');
        TakeoverState::patch(array(CachePurger::MARKER => 'cut_over@1'));

        self::assertSame(CliCommands::OK, $this->cli()->run(true));

        self::assertSame(0, $this->preflights, 'no preflight after cutover');
        self::assertStringContainsString('already cut over; nothing to do', $this->printed());
    }

    /** Review L-2: a crash between the transition and its purge is finished by the next run, once. */
    public function test_a_run_after_a_crash_between_the_transition_and_the_purge_finishes_the_purge_once(): void {
        $this->seed();
        CutoverTest::state('cut_over');

        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());

        self::assertSame(1, $this->system->purges, 'the skipped purge ran');
        self::assertStringContainsString('caches_flushed', $this->printed());
        self::assertSame('cut_over@1', TakeoverState::get()[CachePurger::MARKER]);
        self::assertSame(0, $this->preflights, 'no preflight or copy on a cut-over store');
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);

        $this->out = array();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        self::assertSame(1, $this->system->purges, 'never twice for the same transition');
        self::assertStringContainsString('already cut over; nothing to do', $this->printed());
    }

    public function test_an_official_plugin_reactivated_during_cutover_refuses_the_switch_with_exit_2(): void {
        $this->seed();
        // Someone activates it on the Plugins screen during the cutover: Cutover refuses to
        // switch (official_active) and the store stays verified for a rerun.
        $system = $this->system;
        $this->system->on_step = static function ($step) use ($system) {
            if ($step === 'quiesced') {
                $system->official = 'upayments/UPayments.php';
            }
        };

        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true));

        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status']);
        self::assertStringContainsString('official_active', $this->printed());
        self::assertSame('upayments/UPayments.php', $this->system->official, 'never deactivated');

        $this->system->on_step = null;
        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true), 'still active: the rerun stops before Cutover');
        $this->system->official = null;
        self::assertSame(CliCommands::OK, $this->cli()->run(true), 'deactivated on the Plugins screen: the rerun switches');
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_a_stale_claim_exits_5_and_a_held_lease_exits_4(): void {
        $this->seed();
        $this->store->add_legacy_row(array('cycle_key' => str_repeat('6', 64), 'parent_order_id' => 1, 'owner_token' => 'o', 'state' => 'claimed', 'payment_id' => null, 'updated_gmt' => gmdate('Y-m-d H:i:s', 1800000000 - 3600)));
        self::assertSame(CliCommands::STALE_CLAIMS, $this->cli()->run(true));
        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status']);
        self::assertStringContainsString('release-stale-claims', $this->printed());

        unset($this->store->tables['legacy'][str_repeat('6', 64)]);
        $held = Quiesce::acquire($this->system->now);
        self::assertSame(CliCommands::BUSY, $this->cli()->run(true));
        Quiesce::release($held);
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
    }

    public function test_a_copy_runner_held_by_another_process_waits_bounded_then_exits_4(): void {
        $this->seed();
        CutoverTest::state('copying');
        $GLOBALS['supcheckout_test_options'][CopyRunner::LOCK_OPTION] = ($this->system->now + 100000) . ':' . str_repeat('a', 32);

        self::assertSame(CliCommands::BUSY, $this->cli()->run(true));

        self::assertGreaterThan(0, $this->system->sleeps);
        self::assertLessThanOrEqual(1800000000 + CliCommands::MAX_WAIT + CliCommands::WAIT_POLL, $this->system->now, 'the wait is bounded');
        self::assertSame(TakeoverState::COPYING, TakeoverState::get()['status'], 'resumable');
    }

    public function test_a_runner_that_keeps_stopping_without_progress_backs_off_then_exits_1(): void {
        $this->seed();
        CutoverTest::state('copying');
        $calls = 0;
        $this->copy_step = static function () use (&$calls) {
            ++$calls;
            if ($calls > 50) {
                throw new \RuntimeException('hot loop');
            }
            return CopyRunner::STOPPED;
        };

        self::assertSame(CliCommands::ERROR, $this->cli()->run(true));

        self::assertSame(CliCommands::MAX_STOPPED, $calls, 'capped at consecutive stops without progress');
        self::assertSame(CliCommands::MAX_STOPPED - 1, $this->system->sleeps, 'it backs off between stops');
        self::assertSame(TakeoverState::COPYING, TakeoverState::get()['status'], 'resumable');
        self::assertStringContainsString('stopped', $this->printed());
    }

    public function test_the_busy_wait_budget_resets_whenever_the_copy_makes_progress(): void {
        $this->seed();
        CutoverTest::state('copying');
        $stall = (int) (CliCommands::MAX_WAIT / CliCommands::WAIT_POLL);
        $script = array_merge(
            array_fill(0, $stall, CopyRunner::BUSY),
            array(CopyRunner::CONTINUE_RUN),
            array_fill(0, $stall, CopyRunner::RETRY),
            array(CopyRunner::CONTINUE_RUN, CopyRunner::STOPPED, CopyRunner::CONTINUE_RUN, CopyRunner::STOPPED, CopyRunner::STOPPED),
            array('verify')
        );
        $this->copy_step = static function () use (&$script) {
            $next = array_shift($script);
            if ($next === 'verify' || $next === null) {
                CutoverTest::state('verified', false);
                return CopyRunner::VERIFIED;
            }
            return $next;
        };

        self::assertSame(CliCommands::OK, $this->cli()->run(true), $this->printed());
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_a_cut_over_store_with_the_official_plugin_active_again_exits_7(): void {
        $this->seed();
        CutoverTest::state('cut_over');
        $this->system->official = 'upayments/UPayments.php';

        self::assertSame(CliCommands::OFFICIAL_STILL_ACTIVE, $this->cli()->run(true));

        self::assertSame('upayments/UPayments.php', $this->system->official, 'never deactivated');
        self::assertStringContainsString('Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen', $this->printed());
        self::assertStringNotContainsString('--deactivate-official', $this->printed());
        self::assertStringNotContainsString('Success', $this->printed());

        $this->system->official = null;
        $this->out = array();
        self::assertSame(CliCommands::OK, $this->cli()->run(true), 'nothing to do once it is inactive');
    }

    public function test_states_run_cannot_continue_from_exit_6(): void {
        foreach (array('rolled_back', 'finalized') as $status) {
            CutoverTest::state($status);
            self::assertSame(CliCommands::STATE, $this->cli()->run(true), $status);
        }
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = 'not json';
        TakeoverState::flush_cache();
        self::assertSame(CliCommands::STATE, $this->cli()->run(true), 'invalid');
    }

    // --- status. ---

    public function test_status_reports_state_progress_journal_warnings_and_stale_claims(): void {
        $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $this->system->official = 'upayments/UPayments.php';
        $this->claims->add(str_repeat('a', 64), 'claimed', 'owner-a', $this->system->now - 3600);
        $this->claims->add(str_repeat('b', 64), 'dispatching', 'owner-b', $this->system->now - 3600);
        $this->out = array();

        self::assertSame(CliCommands::OK, $this->cli()->status(true));

        self::assertCount(1, $this->out);
        $status = json_decode($this->out[0], true);
        self::assertSame('cut_over', $status['status']);
        self::assertSame(2, $status['totals']['orders']);
        self::assertGreaterThan(0, $status['journal']['entries']);
        self::assertArrayHasKey('option', $status['journal']['by_target']);
        self::assertSame(array(array('cycle_key' => str_repeat('a', 64), 'age_seconds' => 3600)), $status['stale_claims']);
        self::assertContains('official_still_active', $status['warnings'], 'cut over while the official plugin is still active');
        self::assertContains('stale_claims', $status['warnings']);
        self::assertStringNotContainsString('owner-a', $this->out[0]);
        self::assertStringNotContainsString('test-api-key-123', $this->out[0]);
    }

    public function test_status_in_text_mode_on_an_idle_store(): void {
        self::assertSame(CliCommands::OK, $this->cli()->status(false));
        self::assertStringContainsString('idle', $this->printed());
    }

    // --- rollback and abort (Task 10). ---

    public function test_rollback_after_run_restores_the_store_and_points_to_the_plugins_screen(): void {
        $orders = $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $this->out = array();

        self::assertSame(CliCommands::OK, $this->cli()->rollback(true), $this->printed());

        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status']);
        self::assertNull($this->system->official, 'WordPress.org B1: never activated');
        self::assertSame(array(), $orders[0]->persisted_values('_supcheckout_payment_id'));
        self::assertSame(array('pay-1'), $orders[0]->persisted_values('UPayments_PaymentID'));
        self::assertFalse(get_option(Keys::SETTINGS_OPTION, false));
        self::assertStringContainsString('Success: rolled back', $this->printed());
        self::assertStringContainsString('next: The store is back on the UPayments gateway settings and SUPCheckout keeps taking payments. Activating the plugin named "UPayments" (by UPayments Company) is optional: an administrator can activate it on the Plugins screen if it should take payments instead. SUPCheckout then pauses, so do it only after the payments started before the rollback have completed. (https://example.test/wp-admin/plugins.php?plugin_status=inactive&s=UPayments%20Plugin)', $this->printed());
        self::assertStringNotContainsString('official_reactivated', $this->printed());
    }

    public function test_rollback_asks_for_confirmation_and_a_no_changes_nothing(): void {
        $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $this->answer = false;

        self::assertSame(CliCommands::ERROR, $this->cli()->rollback(false));

        self::assertCount(1, $this->questions);
        self::assertStringNotContainsString('reactivate', $this->questions[0]);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_rollback_with_a_later_edit_exits_8_and_prints_the_conflict(): void {
        $this->seed();
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('bacs' => 0, 'upayments' => 1);
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('supcheckout' => 0, 'bacs' => 1, 'upayments' => 2);
        $this->out = array();

        self::assertSame(CliCommands::CONFLICTS, $this->cli()->rollback(true));

        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status'], 'rolled back regardless');
        self::assertMatchesRegularExpression('/conflict: seq [0-9]+ option woocommerce_gateway_order/', $this->printed());
    }

    public function test_rollback_exit_codes_for_state_and_busy(): void {
        self::assertSame(CliCommands::STATE, $this->cli()->rollback(true), 'idle');
        $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $lease = Quiesce::acquire($this->system->now);
        self::assertSame(CliCommands::BUSY, $this->cli()->rollback(true));
        Quiesce::release($lease);
        self::assertSame(CliCommands::STATE, $this->cli()->abort(true), 'abort needs verified');
        $this->system->installed = array();
        self::assertSame(CliCommands::OK, $this->cli()->rollback(true), 'exit 9 is retired: nothing is ever reactivated');
        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status']);
        self::assertStringNotContainsString('next: ', $this->printed(), 'no official install: no Plugins-screen pointer');
    }

    public function test_rollback_refuses_an_active_official_plugin_and_the_rerun_continues_once_it_is_deactivated(): void {
        $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $this->system->official = 'upayments/UPayments.php';

        self::assertSame(CliCommands::BLOCKED, $this->cli()->rollback(true));
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertSame('upayments/UPayments.php', $this->system->official, 'never deactivated');
        self::assertStringContainsString('nothing was rolled back. Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen', $this->printed());
        self::assertStringNotContainsString('--deactivate-official', $this->printed());

        $this->system->official = null;
        $this->out = array();
        self::assertSame(CliCommands::OK, $this->cli()->rollback(true), $this->printed());
        self::assertNull($this->system->official, 'and never activated afterwards');
        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status']);
    }

    public function test_run_records_no_official_deactivation(): void {
        $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        self::assertArrayNotHasKey('official_deactivated', array_filter(TakeoverState::get()));
    }

    public function test_a_conflict_still_prints_the_plugins_screen_pointer_before_exit_8(): void {
        $this->seed();
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('bacs' => 0, 'upayments' => 1);
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('supcheckout' => 0);
        $this->out = array();

        self::assertSame(CliCommands::CONFLICTS, $this->cli()->rollback(true));

        self::assertStringContainsString('next: The store is back on the UPayments gateway settings and SUPCheckout keeps taking payments. Activating the plugin named "UPayments" (by UPayments Company) is optional: an administrator can activate it on the Plugins screen if it should take payments instead. SUPCheckout then pauses, so do it only after the payments started before the rollback have completed.', $this->printed());
    }

    public function test_abort_moves_a_verified_store_back_to_preflight_ok(): void {
        $orders = $this->seed();
        $this->system->official = 'upayments/UPayments.php';
        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true), 'official active: verified');
        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status']);
        $this->out = array();

        self::assertSame(CliCommands::OK, $this->cli()->abort(true), $this->printed());

        self::assertSame(TakeoverState::PREFLIGHT_OK, TakeoverState::get()['status']);
        self::assertSame(array(), $orders[0]->persisted_values('_supcheckout_payment_id'), 'copies removed');
        self::assertSame('upayments/UPayments.php', $this->system->official, 'still active: untouched');
        self::assertStringContainsString('Success: aborted', $this->printed());
        $this->system->official = null;
        self::assertSame(CliCommands::OK, $this->cli()->run(true), 'a later run starts clean');
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_run_refuses_while_an_abort_is_still_removing_copies(): void {
        $this->seed();
        $this->system->official = 'upayments/UPayments.php';
        self::assertSame(CliCommands::BLOCKED, $this->cli()->run(true));
        $this->system->on_step = static function ($step) {
            if ($step === 'aborted') {
                throw new \RuntimeException('killed');
            }
        };
        self::assertSame(CliCommands::ERROR, $this->cli()->abort(true));
        $this->system->on_step = null;
        $this->out = array();

        self::assertSame(CliCommands::STATE, $this->cli()->run(true));
        self::assertStringContainsString('wp supcheckout takeover abort', $this->printed());
        self::assertSame(CliCommands::OK, $this->cli()->abort(true));
        $this->system->official = null;
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
    }

    public function test_status_reports_the_rollback(): void {
        $this->seed();
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('bacs' => 0, 'upayments' => 1);
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $GLOBALS['supcheckout_test_options']['woocommerce_gateway_order'] = array('supcheckout' => 0);
        self::assertSame(CliCommands::CONFLICTS, $this->cli()->rollback(true));
        $this->out = array();

        self::assertSame(CliCommands::OK, $this->cli()->status(true));

        $status = json_decode($this->out[0], true);
        self::assertSame('preflight_ok', $status['status']);
        self::assertGreaterThan(0, $status['rolled_back_at']);
        self::assertSame('rollback', $status['rollback']['mode']);
        self::assertFalse($status['rollback']['removal_pending']);
        self::assertSame(array('woocommerce_gateway_order'), array_column($status['rollback']['conflicts'], 'path'));
        self::assertContains('rollback_conflicts', $status['warnings']);
    }

    // --- release-stale-claims. ---

    public function test_release_stale_claims_confirms_releases_and_reports(): void {
        $this->claims->add(str_repeat('a', 64), 'claimed', 'owner-a', $this->system->now - 3600);
        $this->claims->add(str_repeat('b', 64), 'dispatching', 'owner-b', $this->system->now - 3600);

        $this->answer = false;
        self::assertSame(CliCommands::ERROR, $this->cli()->release_stale_claims(false));
        self::assertCount(2, $this->claims->rows, 'declined: nothing released');

        self::assertSame(CliCommands::OK, $this->cli()->release_stale_claims(true));
        self::assertSame(array(str_repeat('b', 64)), array_keys($this->claims->rows));
        self::assertStringContainsString('released 1', $this->printed());
    }

    public function test_release_stale_claims_exits_4_while_the_lease_is_held(): void {
        $this->claims->add(str_repeat('a', 64), 'claimed', 'owner-a', $this->system->now - 3600);
        Quiesce::acquire($this->system->now);
        self::assertSame(CliCommands::BUSY, $this->cli()->release_stale_claims(true));
        self::assertCount(1, $this->claims->rows);
    }

    // --- finalize (Task 11). ---

    /** @return list<FakeCrudObject> A store cut over through `run`. */
    private function cut_over(): array {
        $orders = $this->seed();
        self::assertSame(CliCommands::OK, $this->cli()->run(true));
        $this->out = array();
        $this->questions = array();
        return $orders;
    }

    private static function age(int $days): void {
        $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
        $state['cut_over_at'] = time() - $days * 86400;
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
        TakeoverState::flush_cache();
    }

    public function test_finalize_before_30_days_exits_6_with_the_days_left_and_changes_nothing(): void {
        $orders = $this->cut_over();
        self::age(12);

        self::assertSame(CliCommands::STATE, $this->cli()->finalize(true, false, false));

        self::assertStringContainsString('18 day(s)', $this->printed());
        self::assertStringContainsString('--force-after-review', $this->printed());
        self::assertSame(array(), $this->questions);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertSame(array('pay-1'), $orders[0]->persisted_values('UPayments_PaymentID'));
    }

    public function test_finalize_warns_that_it_is_irreversible_and_a_no_changes_nothing(): void {
        $orders = $this->cut_over();
        $this->answer = false;

        self::assertSame(CliCommands::ERROR, $this->cli()->finalize(false, true, false));

        self::assertCount(1, $this->questions);
        self::assertStringContainsString('IRREVERSIBLE', $this->questions[0]);
        self::assertStringContainsString('rollback', $this->questions[0]);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertSame(array('pay-1'), $orders[0]->persisted_values('UPayments_PaymentID'));
    }

    public function test_finalize_yes_after_review_finalizes_and_rollback_then_exits_6(): void {
        $orders = $this->cut_over();

        self::assertSame(CliCommands::OK, $this->cli()->finalize(true, true, false), $this->printed());

        self::assertSame(array(), $this->questions, '--yes asks nothing');
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        self::assertSame(array(), $orders[0]->persisted_values('UPayments_PaymentID'));
        self::assertSame(array('pay-1'), $orders[0]->persisted_values('_supcheckout_payment_id'));
        self::assertStringContainsString('takeover finalize steps:', $this->printed());
        self::assertStringContainsString('Success: finalized', $this->printed());
        self::assertSame(CliCommands::STATE, $this->cli()->rollback(true), 'irreversible');
        self::assertSame(CliCommands::STATE, $this->cli()->run(true), 'run cannot continue from finalized');
    }

    public function test_finalize_exit_codes_for_official_busy_and_kept_values(): void {
        self::assertSame(CliCommands::STATE, $this->cli()->finalize(true, true, false), 'idle');
        $orders = $this->cut_over();

        $this->system->official = 'upayments/UPayments.php';
        self::assertSame(CliCommands::BLOCKED, $this->cli()->finalize(true, true, false));
        $this->system->official = null;

        $lease = Quiesce::acquire($this->system->now);
        self::assertSame(CliCommands::BUSY, $this->cli()->finalize(true, true, false));
        Quiesce::release($lease);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);

        $orders[1]->external_write('UPayments_PaymentID', array('pay-2-newer'));
        $this->out = array();
        self::assertSame(CliCommands::CONFLICTS, $this->cli()->finalize(true, true, false));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status'], 'finalized regardless');
        self::assertStringContainsString('kept: order_meta UPayments_PaymentID unequal', $this->printed());
        self::assertStringNotContainsString('pay-2-newer', $this->printed(), 'never a value');
    }

    public function test_finalize_settles_with_progress_lines_and_a_writer_that_never_stops_exits_4(): void {
        $orders = $this->cut_over();
        $writes = 0;
        $this->system->on_step = static function ($step) use ($orders, &$writes) {
            if ($step === 'legacy_swept' || $step === 'rescanned') {
                ++$writes;
                $orders[0]->external_write('UPayments_TrackID', array('t-' . $writes));
                $orders[0]->external_write('_supcheckout_track_id', array('t-' . $writes));
            }
        };

        self::assertSame(CliCommands::BUSY, $this->cli()->finalize(true, true, false));

        self::assertStringContainsString('removal_unsettled', $this->printed());
        self::assertStringContainsString('settling', $this->printed(), 'the settle wait is visible');
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
        $this->system->on_step = null;
        self::assertSame(CliCommands::OK, $this->cli()->finalize(true, false, false), 'a rerun completes');
    }

    public function test_finalize_on_a_finalized_store_refuses_an_active_official_plugin_before_asking(): void {
        $orders = $this->cut_over();
        self::assertSame(CliCommands::OK, $this->cli()->finalize(true, true, false));
        $this->system->official = 'upayments/UPayments.php';
        $this->questions = array();
        $this->out = array();
        $orders[0]->external_write('UPayments_TrackID', array('t-official'));
        $orders[0]->external_write('_supcheckout_track_id', array('t-official'));
        $GLOBALS['supcheckout_test_options']['_transient_upayments_cron_lock'] = '1';
        $options = $GLOBALS['supcheckout_test_options'];
        $GLOBALS['supcheckout_test_option_calls'] = array();

        self::assertSame(CliCommands::BLOCKED, $this->cli()->finalize(true, false, false), '--yes changes nothing either');
        self::assertSame(CliCommands::BLOCKED, $this->cli()->finalize(false, false, false));

        self::assertSame(array(), $this->questions, 'refused before the confirmation');
        self::assertStringContainsString('official UPayments plugin', $this->printed());
        self::assertSame($options, $GLOBALS['supcheckout_test_options'], 'nothing written: no lease, state, journal or option');
        self::assertSame(array(), $GLOBALS['supcheckout_test_option_calls']);
        self::assertSame(array('t-official'), $orders[0]->persisted_values('UPayments_TrackID'));
        self::assertSame(TakeoverState::FINALIZED, TakeoverState::get()['status']);
    }

    public function test_finalize_with_a_missing_cut_over_time_exits_3_even_when_forced(): void {
        $this->cut_over();
        $state = json_decode((string) $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION], true);
        $state['cut_over_at'] = 0;
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode($state);
        TakeoverState::flush_cache();

        self::assertSame(CliCommands::MISMATCH, $this->cli()->finalize(true, true, false));

        self::assertStringContainsString('--force-after-review never overrides it', $this->printed());
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
    }

    public function test_finalize_dry_run_writes_nothing_and_prints_the_plan(): void {
        $this->cut_over();
        self::age(3);
        $options = $GLOBALS['supcheckout_test_options'];
        $GLOBALS['supcheckout_test_option_calls'] = array();

        self::assertSame(CliCommands::OK, $this->cli()->finalize(false, false, true));

        self::assertSame(array(), $this->questions, 'a dry run asks nothing');
        self::assertSame($options, $GLOBALS['supcheckout_test_options']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_option_calls']);
        self::assertSame(TakeoverState::CUT_OVER, TakeoverState::get()['status']);
        self::assertStringContainsString('would refuse: too_early', $this->printed());
        self::assertStringContainsString('finalize allowed in 27 day(s)', $this->printed());
        self::assertStringContainsString('would remove: ', $this->printed());
        self::assertStringContainsString('order_meta=2', $this->printed());

        $this->out = array();
        self::assertSame(CliCommands::OK, $this->cli()->finalize(false, false, true, true));
        self::assertCount(1, $this->out, 'json mode prints exactly one document');
        $plan = json_decode($this->out[0], true);
        self::assertSame(array('too_early'), $plan['would_refuse']);
        self::assertSame(2, $plan['removed']['order_meta']);
    }

    public function test_status_shows_the_days_until_finalize_and_a_dry_run_hint_without_scanning(): void {
        $this->cut_over();
        self::age(25);
        $this->store->selections = array();

        self::assertSame(CliCommands::OK, $this->cli()->status(true));

        self::assertSame(array(), $this->store->selections, 'status scans no order, user, product or table rows');
        $status = json_decode($this->out[0], true);
        self::assertSame(5, $status['finalize']['days_left']);
        self::assertFalse($status['finalize']['allowed']);
        self::assertNull($status['finalize']['planned'], 'the plan is the dry run, not status');
        self::assertStringContainsString('finalize --dry-run', $status['finalize']['hint']);

        $this->out = array();
        self::assertSame(CliCommands::OK, $this->cli()->status(false));
        self::assertStringContainsString('finalize: ', $this->printed());
        self::assertSame(array(), $this->store->selections);
    }
}
