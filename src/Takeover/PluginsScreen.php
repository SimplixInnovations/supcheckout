<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * Where the administrator changes the official UPayments plugin's activation (WordPress.org
 * readiness B1).
 *
 * SUPCheckout never activates or deactivates another plugin. When a switch, rollback or
 * finalize needs the official plugin inactive, or a rolled-back store wants it back, the
 * takeover stops and sends the administrator to the Plugins screen, filtered to UPayments.
 * Rerunning the same step continues from the saved state.
 */
final class PluginsScreen {
    /** The Plugins screen search term: the official plugin's name ("UPayments"). */
    public const SEARCH = 'UPayments';

    /**
     * @param string $plugin_status `active` to find it for deactivation, `inactive` to activate it.
     * @param bool   $network       The Network Admin Plugins screen (a network-activated plugin).
     * @return string The filtered Plugins screen URL, or '' outside an admin-capable request.
     */
    public static function url($plugin_status = 'active', $network = false) {
        $path = 'plugins.php?plugin_status=' . ($plugin_status === 'inactive' ? 'inactive' : 'active') . '&s=' . rawurlencode(self::SEARCH);
        if ($network) {
            return function_exists('network_admin_url') ? (string) network_admin_url($path) : '';
        }
        return function_exists('admin_url') ? (string) admin_url($path) : '';
    }

    /** @return string What to do when the official plugin must be inactive. */
    public static function deactivate_message() {
        return __('Deactivate UPayments on the Plugins screen, then select Continue.', 'supcheckout');
    }

    /** @return string What to do after a rollback or abort to let UPayments take payments again. */
    public static function activate_message() {
        return __('To let UPayments process payments again, activate it on the Plugins screen.', 'supcheckout');
    }

    private function __construct() {}
}
