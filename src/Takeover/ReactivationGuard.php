<?php

namespace Simplixi\SUPCheckout\Takeover;

use Simplixi\SUPCheckout\Gateway\OfficialPluginConflict;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;

defined('ABSPATH') || exit;

/**
 * What SUPCheckout does to itself when the official UPayments plugin is activated (A5-01,
 * retargeted for WordPress.org readiness B1).
 *
 * A plugin may never change another plugin's activation status or interfere with an
 * activation the administrator asked for. So SUPCheckout never filters the active-plugin
 * lists, never removes the official plugin's activation hooks and never refuses its
 * activation, in any takeover state or network-wide.
 *
 * An activated official plugin pauses SUPCheckout from the next request
 * (OfficialPluginConflict). A paused SUPCheckout registers no sweep callback, so its hourly
 * Action Scheduler action would fail every hour until Action Scheduler gives up, and its
 * 12 h throttle marker would keep a resumed SUPCheckout from re-ensuring it. after_activation()
 * (on `activated_plugin`) removes both: SUPCheckout's own action and marker only, the same
 * step Rollback takes (batch 2 final review M-3, batch 3 R1-2).
 *
 * On a store that has switched (cut_over or finalized), payments started after the switch
 * call back on the `supcheckout` route, which a paused SUPCheckout does not answer. The paused
 * notice (OfficialPluginConflict::render_notice()) explains that risk and how to fix it:
 * deactivate UPayments on the Plugins screen, which resumes SUPCheckout.
 *
 * It acts only in a request where SUPCheckout itself is loaded and booted (it is registered by
 * Plugin::boot()).
 */
final class ReactivationGuard {
    /** @var string|null Absolute path of the SUPCheckout main file. */
    private static $main_file = null;

    /**
     * @param string $main_file Absolute path of the SUPCheckout main file.
     * @return void
     */
    public static function register($main_file) {
        self::$main_file = (string) $main_file;
        add_action('activated_plugin', array(self::class, 'after_activation'), 10, 2);
    }

    /**
     * `activated_plugin`: an official-plugin activation (site or network) pauses SUPCheckout
     * from the next request, so stop SUPCheckout's own hourly sweep and its throttle marker.
     *
     * A failure is isolated: the activation has already happened and is never blocked.
     *
     * @param mixed $plugin       Plugin basename.
     * @param mixed $network_wide Whether this is a network activation (both pause SUPCheckout).
     * @return void
     */
    public static function after_activation($plugin, $network_wide = false) {
        unset($network_wide);
        if (!is_string($plugin) || !OfficialPluginConflict::is_conflicting_entry($plugin, (string) self::$main_file)) {
            return;
        }
        try {
            ReconciliationSweep::unschedule();
        } catch (\Throwable $e) {
            // Isolated: the marker is already deleted (unschedule() does it in a finally), and
            // the activation must not be blocked or noisy over a housekeeping step.
            unset($e);
        }
    }

    private function __construct() {}
}
