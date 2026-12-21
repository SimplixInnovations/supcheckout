<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\WordPressCutoverSystem;

/**
 * 0b Task 9 review, retargeted by WordPress.org B1: the takeover only READS the official
 * plugin's activation (site and network) and its installs; it never deactivates or
 * activates it, so WordPress's deactivate_plugins() / activate_plugin() are never called
 * and the active-plugin options are never written. Separate processes: WP_PLUGIN_DIR and
 * the spies are defined per test.
 */
final class WordPressCutoverSystemTest extends TestCase {
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_site_activation_is_read_and_never_changed(): void {
        self::boot(false);

        $system = new WordPressCutoverSystem();
        self::assertSame('upayments/UPayments.php', $system->official_plugin());

        self::assertFalse(method_exists($system, 'deactivate_plugin'));
        self::assertSame(array(), $GLOBALS['cutover_system_deactivations']);
        self::assertSame(array('upayments/UPayments.php'), $GLOBALS['supcheckout_test_options']['active_plugins'], 'never written');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_network_activation_is_read_and_never_changed(): void {
        self::boot(true);

        $system = new WordPressCutoverSystem();
        self::assertSame('upayments/UPayments.php', $system->official_plugin());

        self::assertSame(array(), $GLOBALS['cutover_system_deactivations']);
        self::assertArrayHasKey('upayments/UPayments.php', $GLOBALS['supcheckout_test_site_options']['active_sitewide_plugins'], 'every site keeps the plugin');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_second_active_install_is_still_found(): void {
        self::boot(false);
        $GLOBALS['supcheckout_test_multisite'] = true;
        $GLOBALS['supcheckout_test_options']['active_plugins'] = array();
        $GLOBALS['supcheckout_test_site_options']['active_sitewide_plugins'] = array('upayments-old/UPayments.php' => 1);

        $system = new WordPressCutoverSystem();
        self::assertSame('upayments-old/UPayments.php', $system->official_plugin());
    }

    /**
     * 0b Task 10, retargeted: a rollback lists the installed official plugins (only one
     * outside SUPCheckout's own directory counts) so the administrator can activate it on
     * the Plugins screen; nothing activates it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_installed_official_plugins_are_listed_and_never_activated(): void {
        self::boot(false);
        $root = dirname(__DIR__, 3);
        \supcheckout_test_reset_plugin_registry(dirname($root));
        $own = basename($root);
        $GLOBALS['supcheckout_test_options']['active_plugins'] = array();
        $GLOBALS['cutover_system_installed'] = array(
            'upayments/UPayments.php' => array(),
            $own . '/UPayments.php' => array(),
            $own . '/supcheckout.php' => array(),
            'hello.php' => array(),
        );
        $GLOBALS['cutover_system_installed']['upayments-old/UPayments.php'] = array();
        $GLOBALS['cutover_system_activations'] = array();
        eval('function get_plugins($folder = "") { return $GLOBALS["cutover_system_installed"]; }
        function activate_plugin($plugin, $redirect = "", $network_wide = false, $silent = false) {
            $GLOBALS["cutover_system_activations"][] = $plugin;
            return null;
        }');

        $system = new WordPressCutoverSystem();
        self::assertSame(array('upayments-old/UPayments.php', 'upayments/UPayments.php'), $system->installed_official_plugins(), 'the own-directory shim is never the official plugin');

        self::assertFalse(method_exists($system, 'activate_plugin'));
        self::assertSame(array(), $GLOBALS['cutover_system_activations']);
        self::assertSame(array(), $GLOBALS['supcheckout_test_options']['active_plugins'], 'never written');
        self::assertArrayNotHasKey('active_sitewide_plugins', $GLOBALS['supcheckout_test_site_options']);
        self::assertNull($system->official_plugin());
    }

    private static function boot(bool $network): void {
        $plugins = sys_get_temp_dir() . '/supcheckout-cutover-system-' . getmypid();
        @mkdir($plugins . '/upayments', 0777, true);
        @mkdir($plugins . '/upayments-old', 0777, true);
        file_put_contents($plugins . '/upayments/UPayments.php', "<?php\n");
        file_put_contents($plugins . '/upayments-old/UPayments.php', "<?php\n");
        define('WP_PLUGIN_DIR', $plugins);
        \supcheckout_test_reset_wp_options();
        \supcheckout_test_reset_plugin_registry(dirname(__DIR__, 3) . '/..');
        $GLOBALS['supcheckout_test_multisite'] = $network;
        $GLOBALS['cutover_system_deactivations'] = array();
        if ($network) {
            $GLOBALS['supcheckout_test_site_options']['active_sitewide_plugins'] = array('upayments/UPayments.php' => 1);
        } else {
            $GLOBALS['supcheckout_test_options']['active_plugins'] = array('upayments/UPayments.php');
        }
        // A spy: nothing in the takeover may call it.
        eval('function deactivate_plugins($plugins, $silent = false, $network_wide = null) {
            $GLOBALS["cutover_system_deactivations"][] = array((array) $plugins, $silent, $network_wide);
        }');
    }
}
