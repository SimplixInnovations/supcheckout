<?php
/** Recurring WP-Cron events, in the same store as renewal-settlement-fixture.php. */

if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = array()) {
        $GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)] = $timestamp;
        return true;
    }
}
if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook, $args = array()) {
        unset($GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)]);
        return 1;
    }
}
