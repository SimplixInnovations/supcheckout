<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * Where the administrator changes the official UPayments plugin's activation (WordPress.org
 * readiness B1).
 *
 * SUPCheckout never activates or deactivates another plugin. When a switch, rollback, abort
 * or finalize needs the official plugin inactive, or a rolled-back store may want it back,
 * the takeover stops and sends the administrator to the Plugins screen, filtered to the
 * official plugin. Running the same step again continues from the saved state. No
 * "Continue" control exists yet, so every message names the step and its WP-CLI command.
 */
final class PluginsScreen {
    /**
     * The Plugins screen search term. WordPress matches it case-insensitively against every
     * raw header value of every plugin (WP_Plugins_List_Table::_search_callback()). The bare
     * word "UPayments" also matched SUPCheckout's own name ("SUPCheckout for UPayments"), so
     * the term is the phrase that opens the Description of every official release (2.0.5
     * through 3.2.6) and appears nowhere in SUPCheckout's header (PluginsScreenTest). Its
     * Author, "UPayments Company", cannot be used: 2.x and 3.0.0 wrap it in a link with an
     * unclosed quote, which strip_tags() empties.
     */
    public const SEARCH = 'UPayments Plugin';

    /** Operation => the WP-CLI command that runs it again. */
    private const COMMANDS = array(
        'switch' => 'wp supcheckout takeover run',
        'rollback' => 'wp supcheckout takeover rollback',
        'abort' => 'wp supcheckout takeover abort',
        'finalize' => 'wp supcheckout takeover finalize',
    );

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

    /**
     * What to do when the official plugin must be inactive. The engine, the driver and WP-CLI
     * use the administrator's wording; the REST layer rewords it for a viewer without
     * `activate_plugins` (a Shop Manager may start a switch but cannot deactivate a plugin).
     *
     * @param string $operation            switch, rollback, abort or finalize (anything else: switch).
     * @param bool   $can_activate_plugins The reader can deactivate plugins.
     * @return string
     */
    public static function deactivate_message($operation = 'switch', $can_activate_plugins = true) {
        $operation = isset(self::COMMANDS[$operation]) ? $operation : 'switch';
        $who = $can_activate_plugins
            ? __('Deactivate the plugin named "UPayments" (by UPayments Company) on the Plugins screen, not "SUPCheckout for UPayments".', 'supcheckout')
            : __('Ask an administrator to deactivate the plugin named "UPayments" (by UPayments Company) on the Plugins screen, not "SUPCheckout for UPayments".', 'supcheckout');
        switch ($operation) {
            case 'rollback':
                /* translators: %s: the WP-CLI command that runs the rollback. */
                $then = __('Then run the rollback again (%s).', 'supcheckout');
                break;
            case 'abort':
                /* translators: %s: the WP-CLI command that runs the abort. */
                $then = __('Then run the abort again (%s).', 'supcheckout');
                break;
            case 'finalize':
                /* translators: %s: the WP-CLI command that runs Finalize. */
                $then = __('Then run Finalize again (%s).', 'supcheckout');
                break;
            default:
                /* translators: %s: the WP-CLI command that runs the switch. */
                $then = __('Then run the switch again (%s).', 'supcheckout');
        }
        return $who . ' ' . sprintf($then, self::COMMANDS[$operation]);
    }

    /**
     * After a rollback or abort that left the official plugin inactive: SUPCheckout keeps
     * taking payments under the UPayments identities, and activating UPayments (which pauses
     * SUPCheckout) is the merchant's optional choice.
     *
     * @return string
     */
    public static function activate_message() {
        return __('The store is back on the UPayments gateway settings and SUPCheckout keeps taking payments. Activating the plugin named "UPayments" (by UPayments Company) is optional: an administrator can activate it on the Plugins screen if it should take payments instead. SUPCheckout then pauses, so do it only after the payments started before the rollback have completed.', 'supcheckout');
    }

    private function __construct() {}
}
