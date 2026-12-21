<?php

namespace Simplixi\SUPCheckout\Tests\Gateway;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Gateway\OfficialPluginConflict;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * A5-01: the paused notice depends on the takeover state. Before the switch the official
 * plugin really keeps processing payments and the gateway settings really stay in place.
 * On a cut-over or finalized store both claims are false: payments started after the switch
 * call back on the `supcheckout` route, which a paused SUPCheckout does not answer, and
 * settings edited after the switch live only under the SUPCheckout name.
 */
final class OfficialPluginConflictTest extends TestCase {
    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_migration_admin();
        TakeoverState::flush_cache();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    /** @return array<string, array{0:string}> */
    public static function switched_states(): array {
        return array(
            'cut_over' => array(TakeoverState::CUT_OVER),
            'finalized' => array(TakeoverState::FINALIZED),
        );
    }

    /** @return array<string, array{0:string|null}> */
    public static function pre_switch_states(): array {
        return array(
            'no record' => array(null),
            'idle' => array(TakeoverState::IDLE),
            'copying' => array(TakeoverState::COPYING),
            'verified' => array(TakeoverState::VERIFIED),
            'rolled_back' => array(TakeoverState::ROLLED_BACK),
        );
    }

    #[DataProvider('pre_switch_states')]
    public function test_a_pre_switch_pause_keeps_the_current_copy(?string $status): void {
        self::state($status);

        $html = self::render();

        self::assertStringContainsString('notice notice-warning', $html);
        self::assertStringContainsString('SUPCheckout is paused.', $html);
        self::assertStringContainsString('UPayments keeps processing payments until you switch.', $html);
        self::assertStringContainsString('your gateway settings stay in place', $html);
        self::assertStringContainsString('Deactivate the plugin named &quot;UPayments&quot; (by UPayments Company), not &quot;SUPCheckout for UPayments&quot;, to switch', $html);
    }

    #[DataProvider('switched_states')]
    public function test_a_switched_store_says_it_has_switched_and_that_payments_are_stranded(string $status): void {
        self::state($status);

        $html = self::render();

        self::assertStringContainsString('notice notice-error', $html);
        self::assertStringContainsString('SUPCheckout is paused.', $html);
        self::assertStringContainsString('This store has already switched to SUPCheckout', $html);
        self::assertStringContainsString('Payments started after the switch cannot complete', $html);
        // Review M-1: the official plugin is named exactly, never confused with SUPCheckout.
        self::assertStringContainsString('Deactivate the plugin named &quot;UPayments&quot; (by UPayments Company), not &quot;SUPCheckout for UPayments&quot;, now', $html);
        self::assertStringNotContainsString('keeps processing payments', $html);
        self::assertStringNotContainsString('settings stay in place', $html);
    }

    /**
     * Review L5: a fresh install never switched from anything, so the notice must not say it did.
     */
    public function test_a_fresh_store_never_says_it_switched(): void {
        self::assertTrue(TakeoverState::record_classification(true));

        $html = self::render();

        self::assertStringContainsString('notice notice-error', $html);
        self::assertStringContainsString('SUPCheckout is paused.', $html);
        self::assertStringContainsString('This store has used SUPCheckout from the start, and the UPayments plugin is now active.', $html);
        self::assertStringContainsString('Payments started with SUPCheckout cannot complete while SUPCheckout is paused', $html);
        self::assertStringContainsString('Deactivate the plugin named &quot;UPayments&quot; (by UPayments Company), not &quot;SUPCheckout for UPayments&quot;, now', $html);
        self::assertStringContainsString('Go to the Plugins screen', $html);
        self::assertDoesNotMatchRegularExpression('/switch/i', $html);
        self::assertStringNotContainsString('roll back', $html);
    }

    public function test_a_cut_over_store_points_to_rollback_and_a_finalized_one_does_not(): void {
        self::state(TakeoverState::CUT_OVER);
        self::assertStringContainsString('roll back the switch in SUPCheckout', self::render());

        TakeoverState::flush_cache();
        self::state(TakeoverState::FINALIZED);
        $finalized = self::render();
        self::assertStringNotContainsString('roll back', $finalized, 'a finalized switch cannot be rolled back');
        self::assertStringContainsString('The switch is final', $finalized);
    }

    /**
     * B1: SUPCheckout never deactivates UPayments itself. The notice sends the administrator
     * to the Plugins screen, filtered to the active UPayments plugin, to do it there.
     */
    #[DataProvider('switched_states')]
    public function test_the_notice_links_to_the_plugins_screen_filtered_to_upayments(string $status): void {
        self::state($status);

        $html = self::render();

        self::assertStringContainsString('href="https://example.test/wp-admin/plugins.php?plugin_status=active&amp;s=UPayments%20Plugin"', $html);
        self::assertStringContainsString('Go to the Plugins screen', $html);
    }

    public function test_a_pre_switch_notice_links_to_the_plugins_screen_too(): void {
        self::state(TakeoverState::IDLE);

        self::assertStringContainsString('href="https://example.test/wp-admin/plugins.php?plugin_status=active&amp;s=UPayments%20Plugin"', self::render());
    }

    /**
     * Network activation is never refused any more (B1). A network-activated UPayments
     * pauses SUPCheckout on every site, and only the network admin can deactivate it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_network_activated_official_plugin_points_to_the_network_plugins_screen(): void {
        $plugins = sys_get_temp_dir() . '/supcheckout-conflict-network-' . getmypid();
        @mkdir($plugins . '/upayments', 0777, true);
        @mkdir($plugins . '/supcheckout', 0777, true);
        file_put_contents($plugins . '/upayments/UPayments.php', "<?php\n");
        define('WP_PLUGIN_DIR', $plugins);
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_migration_admin();
        \supcheckout_test_reset_plugin_registry($plugins);
        $GLOBALS['supcheckout_test_multisite'] = true;
        $GLOBALS['supcheckout_test_site_options']['active_sitewide_plugins'] = array('upayments/UPayments.php' => 1);
        self::state(TakeoverState::CUT_OVER);
        TakeoverState::flush_cache();
        self::assertTrue(OfficialPluginConflict::pause_if_active($plugins . '/supcheckout/supcheckout.php'));

        $html = self::render();

        self::assertStringContainsString('network-activated', $html);
        self::assertStringContainsString('href="https://example.test/wp-admin/network/plugins.php?plugin_status=active&amp;s=UPayments%20Plugin"', $html);
        self::assertStringContainsString('Payments started after the switch cannot complete', $html);
    }

    public function test_users_who_cannot_activate_plugins_see_nothing(): void {
        self::state(TakeoverState::CUT_OVER);
        $GLOBALS['supcheckout_test_migration_admin']['denied_capabilities'] = array('activate_plugins');

        self::assertSame('', self::render());
    }

    private static function state(?string $status): void {
        if ($status === null) {
            unset($GLOBALS['supcheckout_test_options'][TakeoverState::OPTION]);
            return;
        }
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => $status, 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
    }

    private static function render(): string {
        ob_start();
        OfficialPluginConflict::render_notice();
        return (string) ob_get_clean();
    }
}
