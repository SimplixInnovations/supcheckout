<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * What Rollback (Sub-project 0b Task 10) needs beyond CutoverSystem: removing a WP-Cron
 * event and listing the installed official plugins, so a completed rollback can tell the
 * administrator to activate UPayments on the Plugins screen (it never activates it itself,
 * WordPress.org B1). WordPressCutoverSystem binds it to WordPress.
 */
interface RollbackSystem extends CutoverSystem {
    /**
     * @param int          $timestamp Event time.
     * @param string       $hook      Hook.
     * @param array<mixed> $args      Arguments.
     * @return bool True when the event is gone afterwards.
     */
    public function unschedule_event($timestamp, $hook, array $args);

    /**
     * @return list<string> Basenames of every installed official plugin (another plugin
     *                      directory's `UPayments.php`), active or not.
     */
    public function installed_official_plugins();
}
