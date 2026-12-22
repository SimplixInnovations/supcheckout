<?php

use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;

/**
 * Days of hourly sweeps on a store where $rate payment pages an hour are abandoned and every
 * session lookup finds no payment. Load payment-clock.php, reconciliation-sweep-stubs.php and
 * lost-callback-fixture.php first.
 *
 * @param int  $rate       Charges an hour, all accepted just before that hour's sweep.
 * @param int  $days       Simulated days.
 * @param bool $follow_ups Whether Action Scheduler runs the short follow-up batches.
 * @return array{last_day_lookups:int,last_day_first_lookups:int,most_waiting:int,oldest_id_seconds:int,latest_note_seconds:int,never_noted:int,most_requests_per_minute:int}
 */
function supcheckout_test_simulate_abandoned_charges($rate, $days, $follow_ups = true) {
    supcheckout_test_reset_lost_callback();
    supcheckout_sweep_test_reset();
    $orders = &SUPCheckout_Test_Lost_Callback_Order::$saved;
    $start = 1800000000;
    $id = 0;
    $seen = array();
    $minutes = array();
    $charged = array();
    $stats = array('last_day_lookups' => 0, 'last_day_first_lookups' => 0, 'most_waiting' => 0, 'oldest_id_seconds' => 0, 'latest_note_seconds' => 0, 'never_noted' => 0, 'most_requests_per_minute' => 0);
    $GLOBALS['supcheckout_test_http_response'] = static function ($url) use (&$stats, &$seen, &$minutes, $start, $days) {
        $minute = intdiv($GLOBALS['supcheckout_test_now'], 60);
        $minutes[$minute] = ($minutes[$minute] ?? 0) + 1;
        if ($GLOBALS['supcheckout_test_now'] >= $start + ($days - 1) * 86400) {
            ++$stats['last_day_lookups'];
            $stats['last_day_first_lookups'] += isset($seen[$url]) ? 0 : 1;
        }
        $seen[$url] = true;
        return array('response' => array('code' => 404), 'body' => '{}');
    };
    $run = static function ($only) use (&$orders, &$stats, &$charged) {
        ReconciliationSweep::run($only);
        $GLOBALS['supcheckout_test_http_calls'] = array();
        $GLOBALS['supcheckout_test_order_queries'] = array();
        $now = $GLOBALS['supcheckout_test_now'];
        $waiting = 0;
        foreach ($orders as $order_id => $order) {
            if ($order['notes'] !== array() && isset($charged[$order_id])) {
                $stats['latest_note_seconds'] = max($stats['latest_note_seconds'], $now - $charged[$order_id]);
                unset($charged[$order_id]);
            }
            if (!isset($order['meta'][ChargeLookup::ENTRIES_META])) {
                unset($orders[$order_id]);
                continue;
            }
            ++$waiting;
            $stats['oldest_id_seconds'] = max($stats['oldest_id_seconds'], $now - $order['meta'][ChargeLookup::ENTRIES_META][0]['charged_at']);
        }
        $stats['most_waiting'] = max($stats['most_waiting'], $waiting);
    };
    for ($hour = 0; $hour < 24 * $days; $hour++) {
        $now = $start + 3600 * $hour;
        $GLOBALS['supcheckout_test_now'] = $now;
        supcheckout_test_reset_wp_options();
        for ($i = 0; $i < $rate; $i++) {
            SUPCheckout_Test_Lost_Callback_Order::create(++$id, 'attempt-' . $id, array('created' => $now));
            $order = new SUPCheckout_Test_Lost_Callback_Order($id);
            ChargeLookup::remember($order, 'attempt-' . $id, array('session' => sprintf('session-%06d', $id), 'track' => null), $now);
            $order->save();
            $charged[$id] = $now;
        }
        $run('');
        while ($follow_ups && $GLOBALS['supcheckout_sweep_test']['follow_ups'] !== array() && $GLOBALS['supcheckout_sweep_test']['follow_ups'][0] < $now + 3600) {
            $GLOBALS['supcheckout_test_now'] = array_shift($GLOBALS['supcheckout_sweep_test']['follow_ups']);
            $run('lookups');
        }
    }
    foreach ($charged as $at) {
        $stats['never_noted'] += $at < $start + 3600 * 24 * $days - 7200 ? 1 : 0;
    }
    $stats['most_requests_per_minute'] = $minutes === array() ? 0 : max($minutes);
    unset($GLOBALS['supcheckout_test_now']);
    return $stats;
}
