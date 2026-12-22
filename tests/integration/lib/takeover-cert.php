<?php
/**
 * Helpers shared by the takeover certifications on real WordPress/WooCommerce
 * (tests/integration/TakeoverCliTest.php and TakeoverRestTest.php). Never shipped.
 */

if (!defined('ABSPATH')) {
    throw new RuntimeException('Takeover certification helpers must run inside WordPress.');
}

/** The official-plugin stand-in the compatibility workflow installs. */
const SUPCHECKOUT_TAKEOVER_CERT_OFFICIAL = 'upayments/UPayments.php';

/**
 * Run `wp <command>` in a fresh process, so it boots exactly as an operator's would.
 *
 * @param string $command Command after `wp`.
 * @return object{stdout:string, stderr:string, return_code:int}
 */
function supcheckout_takeover_cert_wp($command) {
    return WP_CLI::runcommand($command, array('return' => 'all', 'launch' => true, 'exit_error' => false));
}

/**
 * The administrator's own `wp plugin activate|deactivate upayments`, as a separate WP-CLI
 * command in a fresh process. WordPress.org readiness B1: SUPCheckout never changes another
 * plugin's activation, so the certification does it as the administrator would.
 *
 * WordPress's activate_plugin() includes the main file in the activating process, where
 * SUPCheckout is booted. The global-symbols stand-in fatals there by design (it stands for
 * the field fatal of 0b Task 10); the real official plugin coexists with a booted SUPCheckout
 * (official-plugin-coexistence harness, `ours_first`). So an activation swaps the plain
 * stand-in in for the command and puts the installed variant back for the next process.
 *
 * @param string $action `activate` or `deactivate`.
 * @return object{stdout:string, stderr:string, return_code:int}
 */
function supcheckout_takeover_cert_admin_official($action) {
    $main_file = WP_PLUGIN_DIR . '/' . SUPCHECKOUT_TAKEOVER_CERT_OFFICIAL;
    $installed = (string) file_get_contents($main_file);
    $swap = $action === 'activate' && strpos($installed, 'function woocommerceUpaymentsInit') !== false;
    if ($swap) {
        copy(__DIR__ . '/../fixtures/official-upayments-stub.php', $main_file);
    }
    try {
        $result = supcheckout_takeover_cert_wp('plugin ' . $action . ' upayments');
    } finally {
        if ($swap) {
            file_put_contents($main_file, $installed);
        }
    }
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('active_plugins', 'options');
    // delete_option() marks the name as absent in this process; the other process may have written it.
    wp_cache_delete('notoptions', 'options');
    return $result;
}
