<?php
/**
 * A renewal that was charged, and what UPayments answers when it is asked about it. On top of
 * renewal-engine-fixture.php; load it from a test that runs in a separate process.
 */

require_once __DIR__ . '/renewal-engine-fixture.php';

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;

/** The parent, due on 2026-02-01. */
function supcheckout_test_reset_settlement(int $parent_id): void {
    supcheckout_test_reset_renewal_engine();
    CycleClaim::maybe_install();
    $GLOBALS['supcheckout_test_cron'] = array();
    $GLOBALS['supcheckout_test_auto_deduct_answer'] = array('response' => array('code' => 200), 'body' => '{"status":true,"data":{"trackId":"track-1"}}');
    $GLOBALS['supcheckout_test_status_answer'] = new SUPCheckout_Test_WP_Error();
    $GLOBALS['supcheckout_test_http_response'] = static function ($url) {
        $answer = $GLOBALS[strpos((string) $url, 'auto-deduct') !== false ? 'supcheckout_test_auto_deduct_answer' : 'supcheckout_test_status_answer'];
        return $answer instanceof Closure ? $answer($url) : $answer;
    };
    WC_Order::create($parent_id, array(
        'UPayments_AutoDeduction' => 'no',
        '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
        '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
    ));
    $GLOBALS['supcheckout_test_engine_now'] = '2026-02-01 06:00:00';
}

/** @return array<string, mixed>|null The parent's newest claim. */
function supcheckout_test_claim(): ?array {
    $rows = array_values($GLOBALS['wpdb']->rows(CycleClaim::table_name()));
    return $rows === array() ? null : end($rows);
}

/** @param array<string, mixed> $values Columns of the newest claim. */
function supcheckout_test_change_claim(array $values): void {
    $key = supcheckout_test_claim()['cycle_key'];
    $table = CycleClaim::table_name();
    $GLOBALS['wpdb']->tables[$table]['rows'][$key] = $values + $GLOBALS['wpdb']->tables[$table]['rows'][$key];
}

/**
 * What Get Payment Status says about the charge of the newest claim.
 *
 * @param string|null          $result Its result.
 * @param mixed                $final  isTerminalStatus.
 * @param array<string, mixed> $change Fields that differ.
 */
function supcheckout_test_status(?string $result, $final, array $change = array()): void {
    $claim = supcheckout_test_claim();
    $GLOBALS['supcheckout_test_status_answer'] = array('response' => array('code' => 201), 'body' => json_encode(array(
        'status' => true,
        'data' => array('transaction' => array_diff_key($change + array(
            'result' => $result,
            'track_id' => $claim['track_id'],
            'merchant_requested_order_id' => $claim['provider_order_id'],
            'reference' => $claim['renewal_order_id'],
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'payment_id' => 'pay-1',
            'payment_type' => 'cc',
            'isTerminalStatus' => $final,
        ), array_filter($change, 'is_null'))),
    )));
}

/**
 * The process ends right before or right after the write that closes the claim.
 *
 * @param string $moment 'before' or 'after'.
 */
function supcheckout_test_end_at_closing(string $moment): void {
    $GLOBALS['wpdb']->{$moment . '_write'} = static function ($sql) {
        if (strpos($sql, 'resolved_gmt = ') !== false) {
            $GLOBALS['wpdb']->before_write = null;
            $GLOBALS['wpdb']->after_write = null;
            // Nothing runs any more in this process: no order and no note is saved.
            WC_Order::$refuse_notes = true;
            WC_Order::$before_save = static function () { throw new Error('the process has ended'); };
            throw new Error('the process ends here');
        }
    };
}

/** The next process. */
function supcheckout_test_start_again(): void {
    $GLOBALS['wpdb']->before_write = null;
    $GLOBALS['wpdb']->after_write = null;
    WC_Order::$refuse_notes = false;
    WC_Order::$before_save = null;
}

/** The time of the next status check has come. */
function supcheckout_test_settle(): void {
    $claim = supcheckout_test_claim();
    if ($claim['next_verify_gmt'] !== null) {
        supcheckout_test_change_claim(array('next_verify_gmt' => gmdate('Y-m-d H:i:s', time() - 1)));
    }
    RenewalSettlement::run($claim['cycle_key']);
}

/** @return list<string> The Get Payment Status requests sent. */
function supcheckout_test_status_requests(): array {
    return array_values(array_filter(array_column($GLOBALS['supcheckout_test_http_calls'], 'url'), static function ($url) {
        return strpos((string) $url, 'get-payment-status') !== false;
    }));
}

/** Other re-checks used up what this plugin allows itself to ask UPayments in this minute. */
function supcheckout_test_use_up_status_requests($gateway): void {
    $minute = gmdate('YmdHi');
    while (Simplixi\SUPCheckout\Payment\StatusRateGate::acquire($gateway, 'reconcile')) {
        continue;
    }
    // And in the next minute, which may begin during the test.
    foreach ($GLOBALS['supcheckout_test_options'] as $name => $value) {
        if (strpos((string) $name, '_' . $minute . '_') !== false) {
            $GLOBALS['supcheckout_test_options'][str_replace('_' . $minute . '_', '_' . gmdate('YmdHi', time() + 60) . '_', $name)] = $value;
        }
    }
}

/** That minute is over. */
function supcheckout_test_free_status_requests(): void {
    foreach (array_keys($GLOBALS['supcheckout_test_options']) as $name) {
        if (strpos((string) $name, 'upay_status_v1_') !== false) {
            unset($GLOBALS['supcheckout_test_options'][$name]);
        }
    }
}

/** @return list<string> The notes of an order. */
function supcheckout_test_notes(int $order_id): array {
    return isset(WC_Order::$saved[$order_id]['notes']) ? WC_Order::$saved[$order_id]['notes'] : array();
}

/** @return list<int> Seconds from now to each queued settlement job of the newest claim. */
function supcheckout_test_settlement_jobs(): array {
    $jobs = array_filter($GLOBALS['supcheckout_as_calls']['scheduled'], static function ($job) {
        return $job['hook'] === RenewalSettlement::JOB && $job['args'] === array('cycle_key' => supcheckout_test_claim()['cycle_key']);
    });
    return array_values(array_map(static function ($job) { return $job['timestamp'] - time(); }, $jobs));
}

// WP-Cron, as PaymentLifecycle uses it for its own checks.
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = array()) {
        $key = $hook . json_encode($args);
        return isset($GLOBALS['supcheckout_test_cron'][$key]) ? $GLOBALS['supcheckout_test_cron'][$key] : false;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = array()) {
        $GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)] = $timestamp;
        return true;
    }
}
if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event($timestamp, $hook, $args = array()) {
        unset($GLOBALS['supcheckout_test_cron'][$hook . json_encode($args)]);
        return true;
    }
}
if (!function_exists('wp_date')) {
    function wp_date($format, $timestamp = null) {
        return (new DateTime('@' . $timestamp))->setTimezone(wp_timezone())->format($format);
    }
}
