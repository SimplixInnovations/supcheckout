<?php
/**
 * Helpers for tests/integration/TakeoverMatrixTest.php (Sub-project 0b Task 12): launched
 * WP-CLI commands, raw-storage snapshots for byte-for-byte comparisons, provider fixtures
 * for the matrix must-use plugin, and order-meta equality. Never shipped.
 *
 * Works in a pre-0b SUPCheckout runtime too (the pre-0b lane seeds before the 0b package is
 * installed): Keys is loaded from this checkout when the active plugin does not provide it.
 * Keys' maps are pure static data.
 */

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\Keys;

if (!class_exists(Keys::class)) {
    require_once dirname(__DIR__, 3) . '/src/Takeover/Keys.php';
}

const SUPCHECKOUT_MATRIX_FIXTURES = 'supcheckout_matrix_provider_fixtures';
const SUPCHECKOUT_MATRIX_CALLS = 'supcheckout_matrix_provider_calls';
const SUPCHECKOUT_MATRIX_DENIED = 'supcheckout_matrix_provider_denied';
const SUPCHECKOUT_MATRIX_PAYMENT_COMPLETE = 'supcheckout_matrix_payment_complete';
const SUPCHECKOUT_MATRIX_OFFICIAL = 'upayments/UPayments.php';

/**
 * Run `wp <command>` in a fresh process, exactly as an operator would (a plugin's
 * `supcheckout takeover` command is deferred by WP-CLI and cannot run in this process).
 *
 * @param string $command Command after `wp`.
 * @return object{stdout:string, stderr:string, return_code:int}
 */
function supcheckout_matrix_wp($command) {
    $result = WP_CLI::runcommand($command, array('return' => 'all', 'launch' => true, 'exit_error' => false));
    supcheckout_cert_note('wp ' . $command . ' -> exit ' . $result->return_code);
    return $result;
}

/**
 * @param string $command Command after `wp`.
 * @return array<string, mixed>
 */
function supcheckout_matrix_wp_json($command) {
    $result = supcheckout_matrix_wp($command);
    $decoded = json_decode(trim($result->stdout), true);
    supcheckout_cert_assert(is_array($decoded), '`wp ' . $command . '` prints one JSON document: ' . $result->stdout . $result->stderr);
    return $decoded;
}

/** @return string Directory for the cell's evidence files. */
function supcheckout_matrix_dir() {
    $dir = (string) getenv('SUPCHECKOUT_MATRIX_DIR');
    supcheckout_cert_assert($dir !== '' && is_dir($dir) && is_writable($dir), 'SUPCHECKOUT_MATRIX_DIR is a writable directory');
    return rtrim($dir, '/');
}

/**
 * @param string $name File name.
 * @param mixed  $data JSON-encodable data.
 * @return void
 */
function supcheckout_matrix_save($name, $data) {
    $json = wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    supcheckout_cert_assert(is_string($json) && file_put_contents(supcheckout_matrix_dir() . '/' . $name, $json) !== false, 'evidence file written: ' . $name);
}

/**
 * @param string $name File name.
 * @return array<string, mixed>
 */
function supcheckout_matrix_load($name) {
    $raw = file_get_contents(supcheckout_matrix_dir() . '/' . $name);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    supcheckout_cert_assert(is_array($data), 'evidence file readable: ' . $name);
    return $data;
}

/** @return bool HPOS is the authoritative order store. */
function supcheckout_matrix_hpos() {
    return class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/** @return void Drop every cached object so the next read comes from the database. */
function supcheckout_matrix_flush() {
    wp_cache_flush();
    if (class_exists(\Simplixi\SUPCheckout\Takeover\TakeoverState::class, false)) {
        \Simplixi\SUPCheckout\Takeover\TakeoverState::refresh();
    }
}

/**
 * Raw rows of one order's meta in the authoritative store, in row order.
 *
 * @param int               $order_id Order.
 * @param list<string>|null $keys     Only these keys (null: all).
 * @return list<array{0:string,1:string}> [meta_key, raw meta_value]
 */
function supcheckout_matrix_raw_order_meta($order_id, $keys = null) {
    global $wpdb;
    if (supcheckout_matrix_hpos()) {
        $rows = $wpdb->get_results($wpdb->prepare('SELECT meta_key, meta_value FROM %i WHERE order_id = %d ORDER BY id', $wpdb->prefix . 'wc_orders_meta', $order_id), ARRAY_N);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare('SELECT meta_key, meta_value FROM %i WHERE post_id = %d ORDER BY meta_id', $wpdb->postmeta, $order_id), ARRAY_N);
    }
    $out = array();
    foreach (is_array($rows) ? $rows : array() as $row) {
        if ($keys === null || in_array($row[0], $keys, true)) {
            $out[] = array((string) $row[0], (string) $row[1]);
        }
    }
    return $out;
}

/**
 * Raw legacy-name user meta of one user.
 *
 * @param int $user_id User.
 * @return list<array{0:string,1:string}>
 */
function supcheckout_matrix_raw_user_meta($user_id) {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT meta_key, meta_value FROM %i WHERE user_id = %d ORDER BY umeta_id', $wpdb->usermeta, $user_id), ARRAY_N);
    $out = array();
    foreach (is_array($rows) ? $rows : array() as $row) {
        $legacy = array_key_exists($row[0], Keys::user_meta());
        foreach (array_keys(Keys::user_meta_prefixes()) as $prefix) {
            $legacy = $legacy || strpos((string) $row[0], $prefix) === 0;
        }
        if ($legacy) {
            $out[] = array((string) $row[0], (string) $row[1]);
        }
    }
    return $out;
}

/**
 * @param string $name Option.
 * @return string|null The raw stored value, or null when absent.
 */
function supcheckout_matrix_raw_option($name) {
    global $wpdb;
    $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name));
    return $value === null ? null : (string) $value;
}

/**
 * @param string $table Table name without prefix.
 * @return list<array<string, mixed>>|null Rows by cycle key, or null when the table is absent.
 */
function supcheckout_matrix_billing_rows($table) {
    global $wpdb;
    $name = $wpdb->prefix . $table;
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) !== $name) {
        return null;
    }
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY cycle_key', $name), ARRAY_A);
    return is_array($rows) ? $rows : array();
}

/**
 * Everything the takeover may write under a legacy name, read raw: the values Rollback
 * must restore byte for byte.
 *
 * @param list<int>    $order_ids Orders.
 * @param list<int>    $user_ids  Users.
 * @param list<string> $extra     More option names (third-party shapes).
 * @return array<string, mixed>
 */
function supcheckout_matrix_snapshot(array $order_ids, array $user_ids, array $extra) {
    supcheckout_matrix_flush();
    $options = array();
    $names = array_merge(Keys::settings_sources(), array_keys(Keys::options()),
        array('woocommerce_gateway_order', 'woocommerce_default_gateway', 'woocommerce_currency'), $extra);
    foreach (array_unique($names) as $name) {
        $options[$name] = supcheckout_matrix_raw_option($name);
    }
    $orders = array();
    foreach ($order_ids as $order_id) {
        $order = wc_get_order((int) $order_id);
        if (!$order instanceof WC_Order) {
            throw new RuntimeException('FAIL: snapshot: order ' . $order_id . ' does not load');
        }
        $orders[(string) $order_id] = array(
            'payment_method' => $order->get_payment_method(),
            'status' => $order->get_status(),
            'transaction_id' => $order->get_transaction_id(),
            'total' => $order->get_total(),
            'currency' => $order->get_currency(),
            'meta' => supcheckout_matrix_raw_order_meta((int) $order_id, array_keys(Keys::order_meta())),
        );
    }
    $users = array();
    foreach ($user_ids as $user_id) {
        $users[(string) $user_id] = supcheckout_matrix_raw_user_meta((int) $user_id);
    }
    return array(
        'options' => $options,
        'orders' => $orders,
        'users' => $users,
        'billing_legacy' => supcheckout_matrix_billing_rows('upayments_billing_attempts'),
    );
}

/**
 * Byte-for-byte comparison of two snapshots, except the orders a post-cutover runtime
 * write legitimately changed (asserted separately by the caller).
 *
 * @param array<string, mixed> $before  Pre-switch snapshot.
 * @param array<string, mixed> $after   Snapshot now.
 * @param list<int>            $touched Orders written after the cutover.
 * @param bool                 $table_updated The snapshot is from after a switch and its rollback, which
 *                                      bring an older billing table to the current columns. False
 *                                      for an update in place, which must change nothing.
 * @return void
 */
function supcheckout_matrix_assert_restored(array $before, array $after, array $touched, bool $table_updated = false) {
    foreach ($before['options'] as $name => $value) {
        if ($value === null && $after['options'][$name] !== null && array_key_exists($name, Keys::options())) {
            // SUPCheckout-owned state the runtime first created after the cutover (for
            // example the billing schema version, with the new billing table) is back-synced
            // to its legacy name, so the legacy runtime sees the same state. Not a pre-switch value.
            supcheckout_cert_note('option ' . $name . ' did not exist before the switch; created after the cutover and back-synced');
            if ($name === 'upay_billing_cycle_schema_version') {
                supcheckout_cert_assert(is_array($after['billing_legacy']), 'the back-synced billing schema version comes with the legacy billing table');
            }
            continue;
        }
        $schema = \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::SCHEMA_VERSION;
        if ($table_updated && $name === 'upay_billing_cycle_schema_version' && $value !== $schema) {
            // The switch brings an older billing table to the current columns and the rollback
            // keeps them (old rows are compared below), so the version names the table as it is.
            supcheckout_cert_assert(is_string($value) && (int) $value > 0 && (int) $value < (int) $schema, 'the billing table had an older schema version before the switch');
            supcheckout_cert_assert($after['options'][$name] === $schema, 'the billing schema version names the updated table after the rollback');
            supcheckout_cert_assert(is_array($after['billing_legacy']) && $after['billing_legacy'] !== array(), 'the updated legacy billing table still holds its rows');
            foreach ($after['billing_legacy'] as $row) {
                supcheckout_cert_assert(array_diff(\Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::required_columns(), array_keys($row)) === array(), 'the legacy billing table has the current columns');
            }
            continue;
        }
        supcheckout_cert_assert($after['options'][$name] === $value, 'option ' . $name . ' restored byte for byte');
    }
    $checked = 0;
    foreach ($before['orders'] as $order_id => $order) {
        if (in_array((int) $order_id, $touched, true)) {
            continue;
        }
        if ($after['orders'][$order_id] !== $order) {
            throw new RuntimeException('FAIL: order ' . $order_id . ' differs from its pre-switch values: ' . wp_json_encode(array('before' => $order, 'after' => $after['orders'][$order_id])));
        }
        ++$checked;
    }
    supcheckout_cert_assert($checked > 0, $checked . ' untouched orders hold exactly their pre-switch payment method, status, transaction, totals and legacy meta rows');
    foreach ($before['users'] as $user_id => $rows) {
        supcheckout_cert_assert($after['users'][$user_id] === $rows, 'user ' . $user_id . ': legacy user meta restored byte for byte');
    }
    if (is_array($before['billing_legacy'])) {
        $now = array();
        foreach ((array) $after['billing_legacy'] as $row) {
            $now[$row['cycle_key']] = $row;
        }
        foreach ($before['billing_legacy'] as $row) {
            supcheckout_cert_assert(isset($now[$row['cycle_key']]) && supcheckout_matrix_same_billing_row($row, $now[$row['cycle_key']]), 'legacy billing row ' . substr($row['cycle_key'], 0, 12) . ' restored byte for byte');
        }
    }
}

/**
 * @param array<string, mixed> $before Row before the switch, perhaps of an older table.
 * @param array<string, mixed> $now    Row now: the update adds columns, it changes no old one.
 * @return bool
 */
function supcheckout_matrix_same_billing_row(array $before, array $now) {
    return array_intersect_key($now, $before) === $before;
}

/**
 * Every legacy order-meta key's value list equals its new-name list, in order (no row
 * dropped, none added twice).
 *
 * @param WC_Order $order Order.
 * @return array<string, list<string>> New-name lists, for a later same-result comparison.
 */
function supcheckout_matrix_assert_copied(WC_Order $order) {
    $lists = array();
    foreach (Keys::order_meta() as $legacy => $new) {
        $legacy_values = array_map('maybe_serialize', \Simplixi\SUPCheckout\Takeover\OrderCopier::values($order, $legacy));
        $new_values = array_map('maybe_serialize', \Simplixi\SUPCheckout\Takeover\OrderCopier::values($order, $new));
        if ($legacy_values !== $new_values) {
            throw new RuntimeException('FAIL: order ' . $order->get_id() . ' key ' . $legacy . ': legacy rows ' . wp_json_encode($legacy_values) . ' != new rows ' . wp_json_encode($new_values));
        }
        if ($new_values !== array()) {
            $lists[$new] = $new_values;
        }
    }
    return $lists;
}

/**
 * Replace (or add) provider fixtures served by the matrix must-use plugin.
 *
 * @param array<string, array{code:int, body:string}> $fixtures Route => response.
 * @return void
 */
function supcheckout_matrix_fixtures(array $fixtures) {
    wp_cache_delete(SUPCHECKOUT_MATRIX_FIXTURES, 'options');
    $current = get_option(SUPCHECKOUT_MATRIX_FIXTURES, array());
    update_option(SUPCHECKOUT_MATRIX_FIXTURES, array_merge(is_array($current) ? $current : array(), $fixtures), false);
}

/**
 * The authenticated status answer for a captured KNET payment, bound to the order, its
 * amount and its currency.
 *
 * @param WC_Order $order      Order.
 * @param string   $track      Track ID.
 * @param string   $payment_id Provider payment ID.
 * @return array{code:int, body:string} A fixture for `get-payment-status/<track>`.
 */
function supcheckout_matrix_captured_status(WC_Order $order, $track, $payment_id) {
    return array('code' => 201, 'body' => (string) wp_json_encode(array(
        'status' => true,
        'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'track_id' => $track,
            'merchant_requested_order_id' => (string) Keys::read_order_meta($order, 'UPayments_order_id'),
            'total_price' => wc_format_decimal($order->get_total(), 3),
            'currency_type' => 'KWD',
            'reference' => (string) $order->get_id(),
            'payment_id' => $payment_id,
            'payment_type' => 'knet',
        )),
    )));
}

/**
 * @param string $option Counter option.
 * @param string $name   Counter.
 * @return int
 */
function supcheckout_matrix_counter($option, $name) {
    wp_cache_delete($option, 'options');
    $counts = get_option($option, array());
    return is_array($counts) && isset($counts[$name]) ? (int) $counts[$name] : 0;
}

/** @return void */
function supcheckout_matrix_assert_no_denied_provider_call() {
    wp_cache_delete(SUPCHECKOUT_MATRIX_DENIED, 'options');
    $denied = get_option(SUPCHECKOUT_MATRIX_DENIED, array());
    supcheckout_cert_assert($denied === array(), 'no provider request without a fixture was attempted: ' . wp_json_encode($denied));
}

/**
 * @param array<string, mixed> $report Preflight report.
 * @param string               $list   blocking, warnings or facts.
 * @param string               $code   Finding code.
 * @return array<string, mixed>|null
 */
function supcheckout_matrix_finding(array $report, $list, $code) {
    foreach ($report[$list] as $finding) {
        if ($finding['code'] === $code) {
            return $finding;
        }
    }
    return null;
}

/**
 * Rows of a billing table for one parent order.
 *
 * @param string $table  Table without prefix.
 * @param int    $parent Parent order id.
 * @return list<array<string, mixed>>
 */
function supcheckout_matrix_claims($table, $parent) {
    $rows = supcheckout_matrix_billing_rows($table);
    return array_values(array_filter(is_array($rows) ? $rows : array(), static function ($row) use ($parent) {
        return (int) $row['parent_order_id'] === (int) $parent;
    }));
}

/**
 * Run the renewal of one parent through SUPCheckout's scheduler, as its Action Scheduler
 * worker does, against the stubbed provider.
 *
 * @param int $parent_id Parent order.
 * @return string Scheduler outcome.
 */
function supcheckout_matrix_renew($parent_id) {
    supcheckout_matrix_flush();
    $parent = wc_get_order($parent_id);
    supcheckout_cert_assert($parent instanceof WC_Order, 'the subscription parent loads');
    return \Simplixi\SUPCheckout\Subscription\Cron\Scheduler::process_parent_order($parent);
}

/**
 * The provider fixtures a renewal needs: the explicit card is one of the customer's saved
 * cards, and the auto-deduct answer is success-shaped and bound to the cycle economics.
 *
 * @param string $customer_token Customer token.
 * @param string $card_token     Card token.
 * @param string $amount         Parent total.
 * @param string $reference      Parent UPayments_Ref.
 * @return void
 */
function supcheckout_matrix_renewal_fixtures($customer_token, $card_token, $amount, $reference) {
    supcheckout_matrix_fixtures(array(
        'retrieve-customer-cards' => array('code' => 201, 'body' => (string) wp_json_encode(array(
            'status' => true,
            'data' => array('customerUniqueToken' => $customer_token, 'customerCards' => array(array('token' => $card_token, 'number' => '4111 11** **** 4242'))),
        ))),
        'auto-deduct' => array('code' => 201, 'body' => (string) wp_json_encode(array(
            'status' => true,
            'data' => array('transaction' => array(
                'paymentId' => 'matrix-renewal-pay-1',
                'paid_amount' => $amount,
                'paid_currency' => 'KWD',
                'reference' => $reference,
                'trackId' => 'matrix-renewal-track-1',
                'invoiceId' => 'matrix-renewal-invoice-1',
            )),
        ))),
    ));
}

/**
 * Run one renewal with the automatic-charge gate forced open: the renewal engine behind
 * Scheduler::process_parent_order()'s gate (fix A1-01), reached by reflection the way the
 * pre-dispatch revalidation tests reach Scheduler internals. It proves the post-dispatch
 * safety engine (cycle claim, verifier, held handling, billing-table placement) still holds
 * for the day an approved capture contract opens the gate. Production never takes this path
 * while AutoDeductResultVerifier::can_verify_success() is false.
 *
 * @param int $parent_id Parent order.
 * @return string Scheduler outcome.
 */
function supcheckout_matrix_renew_gate_open($parent_id) {
    supcheckout_matrix_flush();
    $parent = wc_get_order($parent_id);
    supcheckout_cert_assert($parent instanceof WC_Order, 'the subscription parent loads');
    supcheckout_cert_assert(\Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::maybe_install(), 'the billing-attempts table in use is ready');
    $scheduler = \Simplixi\SUPCheckout\Subscription\Cron\Scheduler::class;
    $outcome = new ReflectionProperty($scheduler, 'last_outcome');
    $engine = new ReflectionMethod($scheduler, 'process_one_order');
    if (PHP_VERSION_ID < 80100) {
        $outcome->setAccessible(true);
        $engine->setAccessible(true);
    }
    $outcome->setValue(null, \Simplixi\SUPCheckout\Subscription\Cron\Scheduler::OUTCOME_NOT_ELIGIBLE);
    $engine->invoke(null, $parent, new DateTime('now', wp_timezone()), array('source' => 'upayments-cron'));
    return (string) $outcome->getValue();
}

/**
 * @param int $parent_id Parent order.
 * @return int Order notes on the parent that say automatic renewal charges are paused.
 */
function supcheckout_matrix_paused_notes($parent_id) {
    return count(supcheckout_matrix_paused_note_texts($parent_id));
}

/**
 * @param int $parent_id Parent order.
 * @return list<string> The paused-renewal notes on the parent.
 */
function supcheckout_matrix_paused_note_texts($parent_id) {
    $texts = array();
    foreach (wc_get_order_notes(array('order_id' => (int) $parent_id)) as $note) {
        if (strpos((string) $note->content, 'Automatic renewal charges are paused') === 0) {
            $texts[] = (string) $note->content;
        }
    }
    return $texts;
}

/**
 * Review I1: a parent with a held or dispatching cycle (a possible earlier debit) gets the
 * "check the UPayments dashboard first" note; any other parent gets the plain one.
 *
 * @param int  $parent_id   Parent order.
 * @param bool $unconfirmed Whether the parent has a possibly debited earlier cycle.
 * @return void
 */
function supcheckout_matrix_assert_paused_note_kind($parent_id, $unconfirmed) {
    $texts = supcheckout_matrix_paused_note_texts($parent_id);
    supcheckout_cert_assert(count($texts) === 1, 'exactly one paused-renewal note: ' . wp_json_encode($texts));
    $warns = strpos($texts[0], 'Check the UPayments dashboard') !== false;
    supcheckout_cert_assert($warns === (bool) $unconfirmed, $unconfirmed
        ? 'the parent with a held cycle is told to check the UPayments dashboard before collecting'
        : 'a parent with no held or dispatching cycle gets the plain collect-manually note');
}

/**
 * The renewal contract after the switch.
 *
 * Fix A1-01 (owner decision 2026-10-22, "Block auto-charges") tightened this pinned
 * contract: with the bound-success fixture in place, SUPCheckout's renewal sends ZERO
 * auto-deduct requests (it used to send exactly one, then hold the cycle), writes no claim
 * row for the cycle, and adds exactly one parent note; a second pass adds none.
 *
 * The engine behind the gate is then exercised with the gate forced open, so the rest of
 * the matrix (back-sync of the held cycle on rollback, its copy on the second run, never a
 * second charge) still certifies it: exactly one claim in the new billing table, exactly one
 * auto-deduct request, never a second one, and one renewal order, on-hold and unpaid
 * (automatic recurring VERIFIED_SUCCESS is FAIL-CLOSED). The fixture answers with the parent's
 * reference instead of the renewal's, so the cycle is held.
 *
 * @param int $parent_id         Parent order.
 * @param int $renewals_before   Renewal orders of the parent before.
 * @return void
 */
function supcheckout_matrix_assert_renewal_once($parent_id, $renewals_before) {
    $calls_before = supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct');
    $cards_before = supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'retrieve-customer-cards');
    $notes_before = supcheckout_matrix_paused_notes($parent_id);
    $outcome = supcheckout_matrix_renew($parent_id);
    supcheckout_cert_note('renewal outcome: ' . $outcome);
    supcheckout_cert_assert($outcome === 'not_eligible', 'the due pre-switch parent is not charged: automatic renewal charges are blocked while their success cannot be verified (not_eligible, never retried)');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before, 'zero auto-deduct requests were sent');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'retrieve-customer-cards') === $cards_before, 'zero renewal-card lookups were sent');
    supcheckout_cert_assert(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id) === array(), 'zero claim rows for the cycle in supcheckout_billing_attempts');
    supcheckout_cert_assert(supcheckout_matrix_claims('upayments_billing_attempts', $parent_id) === array(), 'zero claim rows for the cycle in the legacy billing table');
    supcheckout_cert_assert(supcheckout_matrix_paused_notes($parent_id) === $notes_before + 1, 'exactly one paused-renewal note was added to the parent');
    supcheckout_matrix_assert_paused_note_kind($parent_id, false);

    supcheckout_cert_assert(supcheckout_matrix_renewal_count($parent_id) === $renewals_before, 'no renewal order was created');

    $again = supcheckout_matrix_renew($parent_id);
    supcheckout_cert_assert($again === 'not_eligible', 'a second pass is not charged either: ' . $again);
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before, 'the second pass sent no auto-deduct request');
    supcheckout_cert_assert(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id) === array(), 'still zero claim rows for the cycle');
    supcheckout_cert_assert(supcheckout_matrix_paused_notes($parent_id) === $notes_before + 1, 'the second pass added no second note');

    // Gate forced open: the post-dispatch engine is intact.
    $outcome = supcheckout_matrix_renew_gate_open($parent_id);
    supcheckout_cert_note('gate-open renewal outcome: ' . $outcome);
    supcheckout_cert_assert($outcome === 'held', 'gate forced open: the pre-switch parent renews through SUPCheckout: claimed, dispatched once and held (auto-deduct capture stays fail-closed)');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before + 1, 'gate forced open: exactly one auto-deduct request was sent');
    $claims = supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id);
    supcheckout_cert_assert(count($claims) === 1 && $claims[0]['state'] === 'held', 'gate forced open: exactly one claim for the cycle, in supcheckout_billing_attempts: ' . wp_json_encode($claims));
    supcheckout_cert_assert(supcheckout_matrix_claims('upayments_billing_attempts', $parent_id) === array(), 'gate forced open: the legacy billing table holds no claim for it (single-written new table while cut over)');

    $again = supcheckout_matrix_renew_gate_open($parent_id);
    supcheckout_cert_assert($again === 'held', 'gate forced open: a second run finds the held cycle and claims nothing: ' . $again);
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before + 1, 'gate forced open: the second run sent no auto-deduct request');
    supcheckout_cert_assert(count(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id)) === 1, 'gate forced open: still exactly one claim for the cycle');
    supcheckout_cert_assert(supcheckout_matrix_renewal_count($parent_id) === $renewals_before + 1, 'gate forced open: exactly one renewal order was created');
    $renewal = wc_get_order((int) \Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::get((string) $claims[0]['cycle_key'])['renewal_order_id']);
    supcheckout_cert_assert($renewal instanceof WC_Order && $renewal->get_status() === 'on-hold' && $renewal->get_transaction_id() === '' && !$renewal->needs_payment(), 'gate forced open: the renewal order on the claim is on-hold, unpaid and not payable');
}

/**
 * @param int $parent_id Parent order.
 * @return int Renewal orders that name this parent.
 */
function supcheckout_matrix_renewal_count($parent_id) {
    $count = 0;
    foreach (wc_get_orders(array('limit' => -1, 'return' => 'objects', 'payment_method' => array('upayments', 'supcheckout'))) as $order) {
        if ((int) Keys::read_order_meta($order, 'UPayments_ParentOrderID') === (int) $parent_id) {
            ++$count;
        }
    }
    return $count;
}
