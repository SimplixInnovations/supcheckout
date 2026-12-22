<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Takeover\ReactivationGuard;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * WordPress.org readiness (B1), retargeted from A5-01: a plugin may never change another
 * plugin's activation status or interfere with an activation the administrator asked for.
 * So the guard no longer filters `active_plugins` (or its network twin), never strips the
 * official plugin's activation hooks and queues no refusal: every activation of the
 * official UPayments plugin goes through, in every takeover state and network-wide.
 *
 * What stays is what SUPCheckout does to itself: an official activation pauses SUPCheckout
 * from the next request (OfficialPluginConflict, which also shows the stranded-payment
 * notice on a switched store), so the guard stops SUPCheckout's own hourly sweep.
 *
 * Each test runs in its own process because WP_PLUGIN_DIR is a constant.
 */
final class ReactivationGuardTest extends TestCase {
    private const OWN = 'supcheckout/supcheckout.php';
    private const OFFICIAL = 'upayments/UPayments.php';

    /** @return array<string, array{0:string}> */
    public static function every_state(): array {
        return array(
            'idle' => array(TakeoverState::IDLE),
            'preflight_ok' => array(TakeoverState::PREFLIGHT_OK),
            'copying' => array(TakeoverState::COPYING),
            'verified' => array(TakeoverState::VERIFIED),
            'cut_over' => array(TakeoverState::CUT_OVER),
            'rolled_back' => array(TakeoverState::ROLLED_BACK),
            'finalized' => array(TakeoverState::FINALIZED),
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_register_adds_only_the_own_sweep_stop_after_an_activation(): void {
        self::boot(TakeoverState::CUT_OVER);

        self::assertSame(
            array(array('action', 'activated_plugin', array(ReactivationGuard::class, 'after_activation'), 10, 2)),
            $GLOBALS['supcheckout_test_hook_calls'],
            'no active_plugins filter, no activate_plugin hook stripping, no refusal notice'
        );
    }

    public function test_the_guard_has_no_way_to_change_another_plugins_activation(): void {
        foreach (array('filter_site_plugins', 'filter_network_plugins', 'before_activation', 'render_notice') as $method) {
            self::assertFalse(method_exists(ReactivationGuard::class, $method), $method . ' is gone');
        }
        self::assertFalse(defined(ReactivationGuard::class . '::NOTICE_TRANSIENT'), 'nothing is refused, so no refusal notice is queued');
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Takeover/ReactivationGuard.php');
        foreach (array('active_plugins', 'active_sitewide_plugins', 'remove_all_actions', 'remove_action', 'deactivate_plugins', 'activate_plugin(', 'update_option', 'update_site_option') as $needle) {
            self::assertStringNotContainsString($needle, $source, $needle);
        }
    }

    /**
     * Batch 3 R1-2 (the rest of batch-2 review M-3): an activation of the official plugin
     * (any state: B1 lets every one through) pauses SUPCheckout, which then
     * registers no sweep callback. Its hourly Action Scheduler action would fail every hour
     * until Action Scheduler gives up, and its 12 h throttle marker would keep a resumed
     * SUPCheckout from re-ensuring it. The same step Rollback takes removes both.
     *
     * @return list<string> The pending "group:hook" actions that are not SUPCheckout's.
     */
    private static function seed_sweep(): array {
        require_once dirname(__DIR__, 2) . '/support/action-scheduler-stubs.php';
        $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'unscheduled' => array(), 'unscheduled_all' => array(), 'did_action' => array());
        $GLOBALS['supcheckout_as_calls']['scheduled'][] = array('timestamp' => time() + 300, 'hook' => ReconciliationSweep::HOOK, 'args' => array(), 'group' => 'supcheckout', 'unique' => false);
        $GLOBALS['supcheckout_as_calls']['scheduled'][] = array('timestamp' => time() + 300, 'hook' => 'woocommerce_cleanup_draft_orders', 'args' => array(), 'group' => 'woocommerce-db-updates', 'unique' => false);
        $GLOBALS['supcheckout_test_options']['supcheckout_sweep_ensured_at'] = time() - 60;
        return array('woocommerce-db-updates:woocommerce_cleanup_draft_orders');
    }

    /** @return list<string> */
    private static function pending_actions(): array {
        return array_map(static function ($row) {
            return $row['group'] . ':' . $row['hook'];
        }, $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('every_state')]
    public function test_an_activation_of_the_official_plugin_stops_the_hourly_sweep(string $status): void {
        self::boot($status);
        $others = self::seed_sweep();

        ReactivationGuard::after_activation(self::OFFICIAL, false);

        self::assertSame($others, self::pending_actions(), "only SUPCheckout's sweep is removed");
        self::assertContains(array(ReconciliationSweep::HOOK, array(), 'supcheckout'), $GLOBALS['supcheckout_as_calls']['unscheduled_all'], 'exact hook, arguments and group: never group-wide');
        self::assertArrayNotHasKey('supcheckout_sweep_ensured_at', $GLOBALS['supcheckout_test_options'], 'a resumed SUPCheckout re-ensures the sweep at once');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_network_activation_of_the_official_plugin_stops_the_hourly_sweep(): void {
        self::boot(TakeoverState::CUT_OVER);
        $GLOBALS['supcheckout_test_multisite'] = true;
        $others = self::seed_sweep();

        ReactivationGuard::after_activation(self::OFFICIAL, true);

        self::assertSame($others, self::pending_actions(), 'a network activation pauses SUPCheckout on every site, this one included');
        self::assertArrayNotHasKey('supcheckout_sweep_ensured_at', $GLOBALS['supcheckout_test_options']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_activation_of_any_other_plugin_leaves_the_sweep_alone(): void {
        self::boot(TakeoverState::IDLE);
        self::seed_sweep();
        $before = self::pending_actions();

        foreach (array('woocommerce/woocommerce.php', 'supcheckout/UPayments.php', self::OWN, 'removed-upayments/UPayments.php') as $plugin) {
            ReactivationGuard::after_activation($plugin, false);
        }
        ReactivationGuard::after_activation(array('not', 'a', 'basename'), false);

        self::assertSame($before, self::pending_actions());
        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['unscheduled_all']);
        self::assertArrayHasKey('supcheckout_sweep_ensured_at', $GLOBALS['supcheckout_test_options']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_failing_sweep_stop_never_blocks_the_activation(): void {
        self::boot(TakeoverState::IDLE);
        self::seed_sweep();
        $GLOBALS['supcheckout_test_as_unschedule_throws'] = true;

        ReactivationGuard::after_activation(self::OFFICIAL, false);

        self::assertArrayNotHasKey('supcheckout_sweep_ensured_at', $GLOBALS['supcheckout_test_options'], 'the marker is deleted even when Action Scheduler throws');
    }

    private static function boot(string $status): void {
        $plugins = sys_get_temp_dir() . '/supcheckout-reactivation-guard-' . getmypid();
        foreach (array('upayments', 'supcheckout', 'woocommerce') as $dir) {
            @mkdir($plugins . '/' . $dir, 0777, true);
        }
        file_put_contents($plugins . '/upayments/UPayments.php', "<?php\n");
        file_put_contents($plugins . '/supcheckout/UPayments.php', "<?php\n");
        file_put_contents($plugins . '/woocommerce/woocommerce.php', "<?php\n");
        define('WP_PLUGIN_DIR', $plugins);
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_availability();
        \supcheckout_test_reset_migration_bootstrap();
        \supcheckout_test_reset_migration_admin();
        \supcheckout_test_reset_plugin_registry($plugins);
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => $status, 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
        ReactivationGuard::register($plugins . '/' . self::OWN);
    }
}
