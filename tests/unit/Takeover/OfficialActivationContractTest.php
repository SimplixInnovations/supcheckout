<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\CliCommands;
use Simplixi\SUPCheckout\Takeover\Cutover;
use Simplixi\SUPCheckout\Takeover\CutoverSystem;
use Simplixi\SUPCheckout\Takeover\Journal;
use Simplixi\SUPCheckout\Takeover\Onboarding\Onboarding;
use Simplixi\SUPCheckout\Takeover\Onboarding\Operation;
use Simplixi\SUPCheckout\Takeover\Onboarding\Outcome;
use Simplixi\SUPCheckout\Takeover\PluginsScreen;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\RollbackSystem;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Takeover\WordPressCutoverSystem;

/**
 * WordPress.org readiness B1: "It is not allowed for plugins to change the activation status
 * of other plugins." The takeover never deactivates or activates the official UPayments
 * plugin. Where a step needs it inactive (the switch's cutover, a rollback from cut_over,
 * finalize), the step stops with `official_active` and points the administrator to the
 * Plugins screen, filtered to UPayments; rerunning the step continues. After a rollback or
 * abort, an installed but inactive UPayments is reported (`official_inactive`) with the same
 * kind of pointer, and never activated.
 */
final class OfficialActivationContractTest extends TestCase {
    private const OFFICIAL = 'upayments/UPayments.php';

    /** @var FakeCopyStore */
    private $store;
    /** @var FakeCutoverSystem */
    private $system;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        Journal::flush_cache();
        TakeoverState::flush_cache();
        $this->store = new FakeCopyStore();
        $this->system = new FakeCutoverSystem();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_public_order_status();
        TakeoverState::flush_cache();
        Journal::flush_cache();
    }

    private function onboarding(): Onboarding {
        return new Onboarding(static function () {
            return array();
        }, $this->store, $this->system, new FakeStaleClaimStore());
    }

    private function seed_state(string $status): void {
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array(
            'status' => $status,
            'cut_over_at' => in_array($status, array('cut_over', 'finalized'), true) ? time() : 0,
            'cursor' => 0,
            'totals' => array(),
        ));
        TakeoverState::flush_cache();
    }

    public function test_no_takeover_system_can_change_a_plugins_activation(): void {
        foreach (array(CutoverSystem::class, RollbackSystem::class, WordPressCutoverSystem::class) as $type) {
            self::assertFalse(method_exists($type, 'deactivate_plugin'), $type . '::deactivate_plugin');
            self::assertFalse(method_exists($type, 'activate_plugin'), $type . '::activate_plugin');
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            // BasenameMigration moves SUPCheckout's OWN active entry across its main-file
            // rename (Sub-project 0a); it never touches another plugin's entry.
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'BasenameMigration.php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach (array('deactivate_plugins(', 'activate_plugin(', 'activate_plugins(', "update_option('active_plugins'", "update_site_option('active_sitewide_plugins'",
                'pre_update_option_active_plugins', 'pre_update_site_option_active_sitewide_plugins', 'remove_all_actions(') as $needle) {
                self::assertStringNotContainsString($needle, $source, $file->getPathname() . ' uses ' . $needle);
            }
        }
    }

    public function test_the_switch_stops_with_official_active_and_points_to_the_plugins_screen(): void {
        $outcome = $this->onboarding()->require_official_inactive('switch');

        self::assertSame(array(Outcome::BLOCKED, 'official_active'), array($outcome->code(), $outcome->reason()));
        self::assertSame(self::OFFICIAL, $this->system->official, 'still active: only the administrator deactivates it');
        self::assertSame(self::OFFICIAL, $outcome->data()['official_plugin']);
        self::assertSame(PluginsScreen::url('active'), $outcome->data()['plugins_url']);
        self::assertSame('https://example.test/wp-admin/plugins.php?plugin_status=active&s=UPayments', $outcome->data()['plugins_url']);
        self::assertSame('Deactivate UPayments on the Plugins screen, then select Continue.', $outcome->data()['hint']);
        self::assertStringContainsString('the store was not switched', $outcome->message());
        self::assertStringContainsString('Plugins screen', $outcome->message());
        self::assertStringNotContainsString('--deactivate-official', $outcome->message());
    }

    public function test_a_rollback_from_cut_over_stops_with_official_active_the_same_way(): void {
        $outcome = $this->onboarding()->require_official_inactive('rollback');

        self::assertSame(array(Outcome::BLOCKED, 'official_active'), array($outcome->code(), $outcome->reason()));
        self::assertSame(self::OFFICIAL, $this->system->official);
        self::assertStringContainsString('nothing was rolled back', $outcome->message());
        self::assertSame(PluginsScreen::url('active'), $outcome->data()['plugins_url']);
    }

    public function test_rerunning_after_the_administrator_deactivated_it_continues(): void {
        $this->system->official = null;

        $outcome = $this->onboarding()->require_official_inactive('switch');

        self::assertSame(Outcome::OK, $outcome->code());
    }

    public function test_a_cut_over_store_whose_official_plugin_is_active_again_is_pointed_to_the_plugins_screen(): void {
        $this->seed_state(TakeoverState::CUT_OVER);

        // An old caller's consent flag is ignored: nothing is ever deactivated.
        $outcome = $this->onboarding()->plan_run(true);

        self::assertSame(array(Outcome::OFFICIAL_STILL_ACTIVE, 'official_still_active'), array($outcome->code(), $outcome->reason()));
        self::assertSame(self::OFFICIAL, $this->system->official);
        self::assertSame(PluginsScreen::url('active'), $outcome->data()['plugins_url']);
        self::assertStringNotContainsString('--deactivate-official', $outcome->message());
    }

    public function test_cutover_on_a_cut_over_store_never_deactivates_and_warns(): void {
        $this->seed_state(TakeoverState::CUT_OVER);

        $result = (new Cutover($this->store, $this->system))->run(true);

        self::assertSame(self::OFFICIAL, $this->system->official);
        self::assertSame(array('official_still_active'), $result['warnings']);
        self::assertNotContains('official_deactivated', $result['steps']);
    }

    public function test_a_completed_rewind_reports_an_inactive_official_plugin_and_never_activates_it(): void {
        $result = array('ok' => true, 'restored' => 0, 'conflicts' => array(), 'error' => null, 'steps' => array('preflight_ok'), 'warnings' => array(),
            'report' => array('official_inactive' => array(self::OFFICIAL)));

        $outcome = Onboarding::rewind_outcome(Rollback::MODE_ROLLBACK, $result);

        self::assertSame(Outcome::OK, $outcome->code(), 'the rollback itself completed');
        self::assertSame(array(self::OFFICIAL), $outcome->data()['official_inactive']);
        self::assertSame(PluginsScreen::url('inactive'), $outcome->data()['plugins_url']);
        self::assertSame(PluginsScreen::activate_message(), $outcome->data()['hint']);
        self::assertContains('next: ' . PluginsScreen::activate_message() . ' (' . PluginsScreen::url('inactive') . ')', $outcome->lines());
    }

    public function test_the_rollback_engine_reports_the_inactive_install_and_leaves_it_inactive(): void {
        $this->system->official = null;
        $this->seed_state(TakeoverState::ROLLED_BACK);

        $result = (new Rollback($this->store, $this->system))->run(true);

        self::assertNull($result['error'], (string) json_encode($result));
        self::assertNull($this->system->official, 'never activated');
        self::assertSame(array(self::OFFICIAL), $result['report']['official_inactive']);
        self::assertNotContains('official_reactivated', $result['steps']);
        self::assertSame(array(), $result['warnings']);
    }

    public function test_operations_record_no_plugin_activation_consent(): void {
        $op = Operation::start(Operation::KIND_ROLLBACK, array('deactivate_official' => true, 'reactivate_official' => true, 'force_after_review' => false), 1, 1800000000);

        self::assertSame(array('force_after_review' => false), $op['consent']);
    }

    public function test_the_cli_switch_stops_before_cutover_with_the_plugins_screen_pointer(): void {
        $this->seed_state(TakeoverState::VERIFIED);
        $lines = array();
        $cli = new CliCommands(static function () {
            return array();
        }, $this->store, $this->system, new FakeStaleClaimStore(), static function ($line) use (&$lines) {
            $lines[] = $line;
        }, static function () {
            return true;
        }, static function () {
            return 'done';
        });

        $code = $cli->run(true, true);

        self::assertSame(CliCommands::BLOCKED, $code);
        self::assertSame(self::OFFICIAL, $this->system->official);
        self::assertSame(TakeoverState::VERIFIED, TakeoverState::get()['status'], 'not switched');
        self::assertStringContainsString('Plugins screen', implode("\n", $lines));
    }
}
