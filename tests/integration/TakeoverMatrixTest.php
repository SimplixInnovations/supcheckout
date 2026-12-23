<?php
/**
 * Sub-project 0b Task 12: the real-WordPress migration matrix.
 *
 * Driven by .github/workflows/takeover-migration-matrix.yml, one SUPCHECKOUT_MATRIX_PHASE
 * per step, each in a fresh WP-CLI process. Takeover commands always run as launched `wp`
 * processes (a plugin's deferred command cannot run inside eval-file).
 *
 * Official-plugin cells (the real official plugin at a pinned upaymentskwt/woocommerce
 * commit, HPOS or legacy storage, WCML gateway-restriction shapes seeded or not):
 *   seed          official plugin active, SUPCheckout inactive: seed the store (plan step 2);
 *   paused        SUPCheckout activated and paused (step 3); preflight (step 4); constants;
 *                 the pre-switch snapshot is written;
 *   killed        after `run` was SIGKILLed in the middle of the second copy batch (step 7);
 *   verify        after the resumed `run --yes` stopped before the cutover (the official
 *                 plugin active), the administrator's `wp plugin deactivate upayments` and
 *                 the `run --yes` that continued and cut over (steps 5-6);
 *   webhook       after two legacy-route webhook deliveries and one on the new route;
 *   rollback      `rollback --yes` (step 8), which leaves the official plugin inactive and
 *                 says to activate it on the Plugins screen; the administrator then runs
 *                 `wp plugin activate upayments` (WordPress.org B1: SUPCheckout never changes
 *                 another plugin's activation);
 *   rolled_back   pre-switch values restored byte for byte, paid orders still paid;
 *   rerun         `run` again (step 9), which stops before the cutover while the official
 *                 plugin is active; after the administrator deactivates it and `run` cuts
 *                 over, rerun_verify: the same result, in a fresh process;
 *   finalize      (guarded: only when src/Takeover/Finalize.php exists, 0b Task 11) the irreversible
 *                 finalize forced after review, with one legacy value made to differ;
 *   finalized     legacy names removed only where they verified equal; the official
 *                 plugin's own data kept and reported (S1).
 * Live-path lane (official 3.1.1 in live mode, saved without a Secret Key (HMAC), which that
 * version has no field for; the phases are in lib/takeover-matrix-live.php):
 *   live_seed         official plugin active: the store above, with two pending orders;
 *   live_blocked      SUPCheckout paused: preflight blocks for the missing key alone, and
 *                     `run --yes` refuses and changes nothing;
 *   live_no_key       after the administrator deactivated the official plugin: SUPCheckout
 *                     runs under the old names, is not offered, and keeps a notification;
 *                     WooCommerce's unpaid-order job leaves that order pending;
 *   live_save_key     the key saved through the WooCommerce settings form, in which nothing
 *                     else changes but what the form normalizes;
 *   live_key_saved    the check that the save scheduled settles the kept notification although
 *                     an hourly check ran without the key; the same for a payment whose check
 *                     was refused because of a wrong API key; and a new order gets a signed
 *                     Charge under the old names;
 *   live_reactivated  the administrator changed their mind: the official plugin is back;
 *   live_ready        official plugin inactive again: preflight blocks nothing.
 *   Then the official cells' own run, verify, webhook, rollback and rolled_back, and
 *   live_rolled_back  against the store as it was before the key was saved.
 * Pre-0b SUPCheckout lane: pre0b_seed, pre0b_switch, pre0b_rollback, pre0b_rerun.
 * Large-store cells (A5-02 adds the web-memory walks; the WP-CLI end-to-end switch is kept):
 *   large-store      large_seed, large_copy (WP-CLI copy and verify; it stops before the
 *                    cutover while the official plugin is active), the administrator's
 *                    `wp plugin deactivate upayments`, large_run (WP-CLI cutover; copy + verify
 *                    + cutover within budget), then large_walks: the finalize dry run and a
 *                    budgeted rollback, each in one request at a web memory limit with bounded
 *                    peak-memory growth;
 *   large-store-web  large_seed, large_copy, the administrator's `wp plugin deactivate
 *                    upayments`, then large_cutover: the switch in one request at a web memory
 *                    limit with bounded peak-memory growth, copy + cutover within the same budget.
 *
 * Provider traffic: none. tests/integration/fixtures/takeover-matrix-mu-plugin.php answers
 * every UPayments request from a fixture this test stores, refuses anything else, and the
 * workflow sinkholes the UPayments hosts for the official plugin's raw cURL.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/takeover-matrix-lib.php';
require_once __DIR__ . '/fixtures/official-plugin-seed.php';
require_once __DIR__ . '/lib/takeover-matrix-live.php';

use Simplixi\SUPCheckout\Takeover\CliCommands;
use Simplixi\SUPCheckout\Takeover\Finalize;
use Simplixi\SUPCheckout\Takeover\Journal;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\BudgetedWordPressSystem;
use Simplixi\SUPCheckout\Takeover\Onboarding\DriverStep;
use Simplixi\SUPCheckout\Takeover\Onboarding\Onboarding;
use Simplixi\SUPCheckout\Takeover\OrderCopier;
use Simplixi\SUPCheckout\Takeover\Rollback;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Takeover\WordPressCopyStore;
use Simplixi\SUPCheckout\Takeover\WordPressCutoverSystem;
use Simplixi\SUPCheckout\Token\CustomerTokenIdentity;

$phase = (string) getenv('SUPCHECKOUT_MATRIX_PHASE');
$version = (string) getenv('SUPCHECKOUT_MATRIX_OFFICIAL_VERSION');
$storage = (string) getenv('SUPCHECKOUT_MATRIX_STORAGE');
$wcml = getenv('SUPCHECKOUT_MATRIX_WCML') === 'yes';

/** @return array<string, mixed> */
function supcheckout_matrix_manifest() {
    wp_cache_delete(SUPCHECKOUT_MATRIX_MANIFEST, 'options');
    $manifest = get_option(SUPCHECKOUT_MATRIX_MANIFEST, null);
    supcheckout_cert_assert(is_array($manifest), 'the seed manifest exists');
    return $manifest;
}

/**
 * @param string $storage legacy or hpos.
 * @return void
 */
function supcheckout_matrix_assert_storage($storage) {
    supcheckout_cert_assert(supcheckout_matrix_hpos() === ($storage === 'hpos'), 'the authoritative order store is ' . $storage);
    supcheckout_cert_assert(get_option('woocommerce_custom_orders_table_data_sync_enabled') !== 'yes', 'compatibility sync is off');
}

/**
 * @param array<string, mixed> $status `status --format=json`.
 * @return int Orders the copy runner processed.
 */
function supcheckout_matrix_copied_orders(array $status) {
    return isset($status['totals']['orders']) ? (int) $status['totals']['orders'] : -1;
}

/**
 * A5-02: the large-store walks run in one request at a web memory limit (the Action
 * Scheduler queue runner raises PHP to WP_MAX_MEMORY_LIMIT, 256M by default), not WP-CLI's -1.
 *
 * @return string The limit now in force.
 */
function supcheckout_matrix_web_memory_limit() {
    $limit = (string) getenv('SUPCHECKOUT_MATRIX_WEB_MEMORY_LIMIT');
    supcheckout_cert_assert(preg_match('/^[0-9]+M$/', $limit) === 1 && ini_set('memory_limit', $limit) !== false && ini_get('memory_limit') === $limit, 'memory_limit is ' . $limit);
    return $limit;
}

/**
 * @param callable $walk function (): mixed.
 * @return array{0:mixed, 1:int} The walk's result and its peak-memory growth in bytes.
 */
function supcheckout_matrix_peak_growth(callable $walk) {
    supcheckout_cert_assert(function_exists('memory_reset_peak_usage'), 'PHP can reset the peak-memory mark');
    supcheckout_matrix_flush();
    memory_reset_peak_usage();
    $base = memory_get_usage(true);
    $result = $walk();
    return array($result, memory_get_peak_usage(true) - $base);
}

/**
 * Without the runtime-cache flush a walk grows by tens of KB per order: hundreds of MB at
 * 10,000 orders, past the web memory limit. With it, the growth is bounded by one batch.
 *
 * @param string               $walk     What ran.
 * @param int                  $growth   Peak growth in bytes.
 * @param array<string, mixed> $manifest Manifest.
 * @return void
 */
function supcheckout_matrix_assert_growth($walk, $growth, array $manifest) {
    $bound = (int) getenv('SUPCHECKOUT_MATRIX_WALK_GROWTH_MB');
    supcheckout_cert_assert($bound > 0, 'SUPCHECKOUT_MATRIX_WALK_GROWTH_MB is set');
    supcheckout_cert_note(sprintf('%s of %d orders: peak memory growth %.1f MB (bound %d MB)', $walk, $manifest['orders_count'], $growth / 1048576, $bound));
    supcheckout_cert_assert($growth <= $bound * 1048576, $walk . ': peak memory growth stays within ' . $bound . ' MB');
}

/**
 * The fixed shape of the rest of an official cell, shared by the verify and rerun phases.
 *
 * @param array<string, mixed> $manifest Manifest.
 * @return array<string, array<string, list<string>>> Order id => new-name lists.
 */
function supcheckout_matrix_assert_cut_over_store(array $manifest) {
    supcheckout_matrix_flush();
    supcheckout_cert_assert(!is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL), 'the official plugin is deactivated');
    supcheckout_cert_assert(defined('SUPCHECKOUT_VERSION'), 'SUPCheckout boots fully');
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::CUT_OVER, 'state is cut_over');
    $lists = array();
    foreach ($manifest['orders'] as $order_id) {
        $order = wc_get_order((int) $order_id);
        supcheckout_cert_assert($order instanceof WC_Order, 'order ' . $order_id . ' loads');
        $verify = OrderCopier::verify($order);
        if (!$verify['ok']) {
            throw new RuntimeException('FAIL: order ' . $order_id . ' does not verify: ' . wp_json_encode($verify['mismatches']));
        }
        $lists[(string) $order_id] = supcheckout_matrix_assert_copied($order);
        if ($order->get_payment_method() !== 'upayments') {
            throw new RuntimeException('FAIL: order ' . $order_id . ': historical payment_method was rewritten to ' . $order->get_payment_method());
        }
    }
    supcheckout_cert_assert(true, 'every seeded order keeps payment_method upayments');
    supcheckout_cert_note(count($manifest['orders']) . ' seeded orders verify, legacy and new row lists equal');
    $whs = wc_get_order((int) $manifest['roles']['whs_multi']);
    $whs_legacy = OrderCopier::values($whs, 'UPayments_WHS');
    $whs_new = OrderCopier::values($whs, '_supcheckout_public_status');
    supcheckout_cert_assert(is_array($whs_legacy) && count($whs_legacy) >= 2 && $whs_new === $whs_legacy, 'the multi-valued UPayments_WHS kept every row, in order: legacy ' . wp_json_encode($whs_legacy) . ' new ' . wp_json_encode($whs_new));
    supcheckout_cert_assert(get_option(Keys::SETTINGS_OPTION) === get_option('woocommerce_upayments_settings'), 'settings copied verbatim from woocommerce_upayments_settings, the legacy option kept');
    supcheckout_cert_assert(has_action('woocommerce_api_wc_upayments') !== false && has_action('woocommerce_api_supcheckout') !== false, 'both callback routes are served');
    foreach (array('UP_PLUGIN_URL', 'UP_PLUGIN_PATH', 'UPAYMENTS_PLUGIN_FILE', 'UPayments_PLUGIN_URL', 'UPayments_PLUGIN_PATH') as $constant) {
        supcheckout_cert_assert(!defined($constant), 'the booted SUPCheckout defines no official constant: ' . $constant);
    }
    supcheckout_matrix_assert_wcml_untouched($manifest);
    return $lists;
}

/**
 * WCML gateway rules are report-only: never written, journaled or restored.
 *
 * @param array<string, mixed> $manifest Manifest.
 * @return void
 */
function supcheckout_matrix_assert_wcml_untouched(array $manifest) {
    if ($manifest['wcml'] === array()) {
        return;
    }
    $seeded = supcheckout_matrix_load('wcml-seeded.json');
    foreach ($manifest['wcml'] as $name) {
        supcheckout_cert_assert(supcheckout_matrix_raw_option($name) === $seeded[$name], 'WCML option ' . $name . ' is byte-for-byte untouched (report-only contract)');
    }
    supcheckout_cert_assert(get_option('wcml_payment_gateway_supcheckout', null) === null, 'no WCML rule was invented under supcheckout');
    $journaled = array();
    foreach (Journal::entries() as $entry) {
        if (in_array($entry['path'], $manifest['wcml'], true)) {
            $journaled[] = $entry['path'];
        }
    }
    supcheckout_cert_assert($journaled === array(), 'no journal entry for a WCML option: ' . wp_json_encode($journaled));
}

/**
 * Place an order through the registered gateway (stubbed hosted Charge): after the cutover,
 * or, in the live-path lane, before it under the old names.
 *
 * @param array<string, mixed>      $manifest   Manifest.
 * @param string                    $gateway_id supcheckout after the cutover, upayments before.
 * @param array<string, mixed>|null $request    Set to the Charge request: url, headers and body.
 * @return int Order id.
 */
function supcheckout_matrix_place_new_order(array $manifest, $gateway_id = 'supcheckout', &$request = null) {
    $switched = $gateway_id === 'supcheckout';
    $when = $switched ? 'after cutover' : 'before the switch';
    $route = $switched ? 'supcheckout' : 'wc_upayments';
    $gateways = WC()->payment_gateways()->payment_gateways();
    supcheckout_cert_assert(isset($gateways[$gateway_id]) && !isset($gateways[$switched ? 'upayments' : 'supcheckout']), $when . ' WooCommerce registers the gateway as ' . $gateway_id . ' only: ' . wp_json_encode(array_keys($gateways)));
    $gateway = $gateways[$gateway_id];
    if (!WC()->session) {
        WC()->session = new WC_Session_Handler();
        WC()->session->init();
    }
    $product = new WC_Product_Simple();
    $product->set_name('Matrix post-cutover product');
    $product->set_regular_price('7.500');
    $product->set_price('7.500');
    $product->save();
    $order = wc_create_order(array('customer_id' => (int) $manifest['user_id']));
    $order->add_product($product, 1);
    $order->set_payment_method($gateway);
    $order->set_currency('KWD');
    $order->set_billing_first_name('Matrix');
    $order->set_billing_last_name('Customer');
    $order->set_billing_email('matrix-customer@example.invalid');
    $order->set_billing_phone('96512345678');
    $order->set_billing_country('KW');
    $order->calculate_totals(false);
    $order->set_status('pending');
    $order->save();

    supcheckout_matrix_fixtures(array('charge' => array('code' => 201, 'body' => (string) wp_json_encode(array(
        'status' => true,
        'data' => array('link' => 'https://sandbox.upayments.com/?session_id=matrix-post-cutover'),
    )))));
    $charge_body = null;
    add_filter('pre_http_request', static function ($preempt, $args, $url) use (&$charge_body, &$request) {
        if (strpos((string) $url, '/api/v1/charge') !== false) {
            $charge_body = isset($args['body']) ? (string) $args['body'] : '';
            $request = array('url' => (string) $url, 'headers' => isset($args['headers']) ? (array) $args['headers'] : array(), 'body' => $charge_body);
        }
        return $preempt;
    }, 0, 3);
    $_POST = array();
    $result = $gateway->process_payment($order->get_id());
    supcheckout_cert_assert(is_array($result) && $result['result'] === 'success', 'the gateway takes a new order to the hosted payment page: ' . wp_json_encode($result) . ' ' . wp_json_encode(wc_get_notices()));
    $charge = json_decode((string) $charge_body, true);
    foreach (array('returnUrl', 'cancelUrl', 'notificationUrl') as $field) {
        $url = isset($charge[$field]) ? (string) $charge[$field] : (isset($charge['order'][$field]) ? (string) $charge['order'][$field] : '');
        if ($url === '' && is_array($charge)) {
            array_walk_recursive($charge, static function ($value, $key) use ($field, &$url) {
                if ($key === $field) {
                    $url = (string) $value;
                }
            });
        }
        supcheckout_cert_assert(strpos($url, 'wc-api=' . $route) !== false, 'the new Charge carries the ' . $route . ' callback route in ' . $field . ': ' . $url);
    }
    supcheckout_matrix_flush();
    $placed = wc_get_order($order->get_id());
    supcheckout_cert_assert($placed->get_payment_method() === $gateway_id, 'the order placed ' . $when . ' has payment_method ' . $gateway_id);
    supcheckout_cert_assert(Keys::read_order_meta($placed, 'UPayments_order_id') !== '' && ($placed->get_meta('_supcheckout_provider_order_id') !== '') === $switched, 'its provider order identity is stored under the ' . ($switched ? 'new name' : 'old name only'));
    return (int) $placed->get_id();
}

if ($phase === 'seed') {
    supcheckout_matrix_assert_storage($storage);
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && !is_plugin_active('supcheckout/supcheckout.php'), 'the official plugin is active and SUPCheckout is not');
    $headers = get_plugin_data(WP_PLUGIN_DIR . '/' . SUPCHECKOUT_MATRIX_OFFICIAL, false, false);
    supcheckout_cert_assert($headers['Version'] === $version, 'the official plugin header is version ' . $version . ': ' . $headers['Version']);
    $gateways = WC()->payment_gateways()->payment_gateways();
    supcheckout_cert_assert(isset($gateways['upayments']) && strpos(get_class($gateways['upayments']), 'Simplixi') === false, 'the real official plugin registers the upayments gateway: ' . (isset($gateways['upayments']) ? get_class($gateways['upayments']) : 'none'));
    $manifest = supcheckout_matrix_seed_official($version, $wcml);
    if ($wcml) {
        $raw = array();
        foreach ($manifest['wcml'] as $name) {
            $raw[$name] = supcheckout_matrix_raw_option($name);
        }
        supcheckout_matrix_save('wcml-seeded.json', $raw);
    }
    if ($version === '3.0.0') {
        $page = (int) get_option('upayments_block_checkout_page_id');
        supcheckout_cert_assert($page > 0 && get_post_status($page) === 'publish', 'the real 3.0.0 activation published its "Checkout (Block)" page');
        supcheckout_matrix_save('block-page.json', array('page' => $page));
    }
    supcheckout_cert_assert(count($manifest['orders']) === SUPCHECKOUT_MATRIX_ORDER_TARGET, 'seeded ' . count($manifest['orders']) . ' official orders');
    $whs_rows = supcheckout_matrix_raw_order_meta((int) $manifest['roles']['whs_multi'], array('UPayments_WHS'));
    supcheckout_cert_assert(count($whs_rows) >= 2, 'the WHS order holds several UPayments_WHS rows in storage: ' . wp_json_encode($whs_rows));
    return;
}

if ($phase === 'paused') {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && is_plugin_active('supcheckout/supcheckout.php'), 'both plugins are active');
    supcheckout_cert_assert(!defined('SUPCHECKOUT_VERSION') && !defined('SUPCHECKOUT_PLUGIN_URL') && !defined('SUPCHECKOUT_PLUGIN_PATH'), 'SUPCheckout is paused and defined none of its runtime constants');
    $official_dir = wp_normalize_path(WP_PLUGIN_DIR . '/upayments/');
    foreach (array('UP_PLUGIN_URL', 'UP_PLUGIN_PATH', 'UPAYMENTS_PLUGIN_FILE', 'UPayments_PLUGIN_URL', 'UPayments_PLUGIN_PATH') as $constant) {
        if (defined($constant)) {
            $value = (string) constant($constant);
            supcheckout_cert_assert(strpos(wp_normalize_path($value), $official_dir) === 0 || strpos($value, '/plugins/upayments/') !== false, $constant . ' is the official plugin\'s own (no shared constant): ' . $value);
        }
    }
    supcheckout_cert_assert(has_action('woocommerce_api_supcheckout') === false, 'the paused SUPCheckout registers no callback route');
    $report = supcheckout_matrix_wp_json('supcheckout takeover preflight --format=json');
    supcheckout_cert_assert($report['blocking'] === array(), 'preflight reports nothing blocking: ' . wp_json_encode($report['blocking']));
    $official = supcheckout_matrix_finding($report, 'facts', 'official_plugin_active');
    supcheckout_cert_assert(is_array($official) && $official['data']['plugins'][0]['version'] === $version, 'preflight reports the official plugin ' . $version);
    $source = supcheckout_matrix_finding($report, 'facts', 'settings_source');
    supcheckout_cert_assert($source['data']['source'] === 'woocommerce_upayments_settings', 'settings come from woocommerce_upayments_settings');
    if ($version === '3.0.0') {
        supcheckout_cert_assert(in_array('woocommerce_your_gateway_id_settings', $source['data']['sources_present'], true), 'the real 3.0.0 activation left its placeholder settings (hazard 3), reported as a second source');
    }
    supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'facts', 'whs_multi_valued')), 'preflight reports the multi-valued UPayments_WHS');
    supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'warnings', 'pending_with_open_link')), 'preflight warns about the pending order with an open link');
    supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'warnings', 'duplicate_renewals')), 'preflight warns about the duplicate renewals (hazard 6)');
    supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'warnings', 'official_debug_log_present')), 'preflight reports the debug.log the official archive ships, by path only');
    if ($storage === 'hpos') {
        supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'warnings', 'hpos_meta_disagreement')), 'HPOS with sync off: preflight reports values that exist only in the order tables');
    }
    $third = supcheckout_matrix_finding($report, 'warnings', 'third_party_references');
    if ($wcml) {
        foreach ($manifest['wcml'] as $name) {
            supcheckout_cert_assert(is_array($third) && in_array($name, $third['data']['unknown'], true), 'preflight reports the WCML option ' . $name . ' for review (report-only)');
        }
    } else {
        $unknown = is_array($third) ? $third['data']['unknown'] : array();
        supcheckout_cert_assert(preg_grep('/wcml/', $unknown) === array(), 'no WCML reference is reported without WCML data');
    }
    if (version_compare($version, '3.1.2', '>=')) {
        // Official 3.2: the update checker and the KFAST customer token are reported, kept.
        $names = supcheckout_matrix_finding($report, 'facts', 'official_only_names');
        supcheckout_cert_assert(is_array($names) && in_array('external_updates-woocommerce-upayments', $names['data']['options'], true)
            && in_array('puc_cron_check_updates-woocommerce-upayments', $names['data']['cron_hooks'], true), 'preflight reports the official 3.2 update checker: ' . wp_json_encode($names));
        $user_meta = supcheckout_matrix_finding($report, 'facts', 'official_only_user_meta');
        supcheckout_cert_assert(is_array($user_meta) && (int) ($user_meta['data']['user_meta']['customer_unique_token'] ?? 0) >= 1, 'preflight counts the official customer_unique_token holders: ' . wp_json_encode($user_meta));
    }
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::IDLE, 'the takeover starts idle');
    supcheckout_matrix_save('snapshot-pre-switch.json', supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), $manifest['wcml']));
    return;
}

if ($phase === 'killed') {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    $state = TakeoverState::get();
    supcheckout_cert_assert($state['status'] === TakeoverState::COPYING && $state['phase'] === 'orders', 'the killed run left the store copying orders');
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL), 'the killed run deactivated nothing');
    $orders = $manifest['orders'];
    $cursor = (int) $state['cursor'];
    supcheckout_cert_note('cursor after the kill: ' . $cursor);
    supcheckout_cert_assert($cursor >= (int) $orders[49] && $cursor < (int) $orders[56], 'the kill hit the second batch of 50: the cursor stopped before the order being copied');
    $in_flight = wc_get_order((int) $orders[56]);
    supcheckout_cert_assert($in_flight->get_meta('_supcheckout_provider_order_id') !== '', 'the order being copied at the kill was already saved (it is re-processed on resume)');
    $lock = get_option('supcheckout_takeover_copy_runner_v1', '');
    supcheckout_cert_assert(is_string($lock) && preg_match('/^([0-9]+):[a-z0-9]+$/', $lock, $m) === 1 && (int) $m[1] >= time(), 'the killed runner still holds its lock; the resumed run must outwait it');
    return;
}

if ($phase === 'verify') {
    $manifest = supcheckout_matrix_manifest();
    $lists = supcheckout_matrix_assert_cut_over_store($manifest);
    $status = supcheckout_matrix_wp_json('supcheckout takeover status --format=json');
    supcheckout_cert_assert(supcheckout_matrix_copied_orders($status) === count($manifest['orders']), 'the interrupted and resumed copy processed every order exactly once in its totals: ' . wp_json_encode($status['totals']));
    supcheckout_cert_assert(array_sum(array_map(static function ($group) {
        return (int) $group['count'];
    }, $status['mismatches'])) === 0, 'no mismatch was recorded');
    supcheckout_cert_assert(Journal::entries() !== array(), 'the cutover is journaled');
    supcheckout_matrix_save('first-run.json', array('orders' => supcheckout_matrix_copied_orders($status), 'lists' => $lists));

    $new_order = supcheckout_matrix_place_new_order($manifest);
    update_option('supcheckout_matrix_post_cutover_order', $new_order, false);

    $parent_id = (int) $manifest['roles']['subscription_parent'];
    $parent = wc_get_order($parent_id);
    supcheckout_matrix_renewal_fixtures(SUPCHECKOUT_MATRIX_CUSTOMER_TOKEN, SUPCHECKOUT_MATRIX_CARD_TOKEN, wc_format_decimal($parent->get_total(), 3), 'matrix-ref-parent');
    supcheckout_matrix_assert_renewal_once($parent_id, 2);

    // The legacy-route webhook for the pending pre-switch order: the provider status it
    // gets back is authenticated (Bearer, provider host), bound to the order, amount and currency.
    $pending = wc_get_order((int) $manifest['roles']['pending_open_link']);
    supcheckout_matrix_fixtures(array('get-payment-status/matrix-webhook-track' => supcheckout_matrix_captured_status($pending, 'matrix-webhook-track', 'matrix-webhook-pay')));
    supcheckout_matrix_assert_no_denied_provider_call();
    return;
}

if ($phase === 'webhook') {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    $pending = wc_get_order((int) $manifest['roles']['pending_open_link']);
    supcheckout_cert_assert($pending->is_paid() && $pending->get_status() === 'processing', 'the legacy-route webhook paid the pending pre-switch order');
    supcheckout_cert_assert($pending->get_transaction_id() === 'matrix-webhook-pay', 'its transaction is the provider payment id');
    supcheckout_cert_assert($pending->get_meta('_supcheckout_payment_id') === 'matrix-webhook-pay', 'the payment id is written under the new name');
    supcheckout_cert_assert($pending->get_payment_method() === 'upayments', 'its historical payment_method is unchanged');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_PAYMENT_COMPLETE, (string) $pending->get_id()) === 1, 'payment_complete fired exactly once over three deliveries (exactly-once)');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'get-payment-status/matrix-webhook-track') === 1, 'one authenticated status lookup; the repeated deliveries were answered locally');
    supcheckout_matrix_assert_no_denied_provider_call();
    return;
}

if ($phase === 'rollback') {
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::CUT_OVER, 'the store is cut over before the rollback');
    $rollback = supcheckout_matrix_wp('supcheckout takeover rollback --yes');
    supcheckout_cert_note('rollback output: ' . $rollback->stdout);
    supcheckout_cert_assert($rollback->return_code === CliCommands::OK, 'rollback --yes exits 0: ' . $rollback->stdout . $rollback->stderr);
    foreach (array('rolled_back', 'copies_removed', 'preflight_ok') as $step) {
        supcheckout_cert_assert(strpos($rollback->stdout, $step) !== false, 'the rollback reached ' . $step);
    }
    // WordPress.org B1: the rollback never activates the official plugin; it says how to.
    supcheckout_cert_assert(strpos($rollback->stdout, 'official_reactivated') === false && strpos($rollback->stdout, \Simplixi\SUPCheckout\Takeover\PluginsScreen::activate_message()) !== false, 'the rollback leaves the official plugin inactive and says to activate it on the Plugins screen: ' . $rollback->stdout);
    supcheckout_cert_assert(stripos($rollback->stdout . $rollback->stderr, 'Cannot redeclare') === false && stripos($rollback->stderr, 'Fatal error') === false, 'the real official plugin was never loaded into the booted rollback process');
    supcheckout_matrix_flush();
    supcheckout_cert_assert(!is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL), 'the official plugin stays inactive after the rollback');
    $next = supcheckout_matrix_wp('eval "echo defined(\'SUPCHECKOUT_VERSION\') ? \'booted\' : \'paused\';"');
    supcheckout_cert_assert($next->return_code === 0 && trim($next->stdout) === 'booted', 'until the administrator activates it, SUPCheckout keeps serving the store: ' . $next->stdout . $next->stderr);
    return;
}

if ($phase === 'rolled_back') {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && !defined('SUPCHECKOUT_VERSION'), 'the official plugin is active again and SUPCheckout paused');
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::PREFLIGHT_OK, 'rolled_back -> preflight_ok once the copies are removed');
    $pending_id = (int) $manifest['roles']['pending_open_link'];
    $before = supcheckout_matrix_load('snapshot-pre-switch.json');
    $after = supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), $manifest['wcml']);
    supcheckout_matrix_assert_restored($before, $after, array($pending_id));
    foreach ($manifest['orders'] as $order_id) {
        $order = wc_get_order((int) $order_id);
        foreach (array_merge(array_values(Keys::order_meta()), Keys::takeover_markers()) as $new) {
            if ($order->get_meta($new, false) !== array()) {
                throw new RuntimeException('FAIL: order ' . $order_id . ': the new-name copy ' . $new . ' is left after the rollback');
            }
        }
    }
    supcheckout_cert_assert(true, 'no new-name copy or takeover marker is left on any seeded order');
    supcheckout_cert_assert(get_option(Keys::SETTINGS_OPTION, null) === null, 'the settings copy is removed');
    $paid = wc_get_order($pending_id);
    supcheckout_cert_assert($paid->is_paid() && $paid->get_transaction_id() === 'matrix-webhook-pay' && $paid->get_meta('UPayments_PaymentID') === 'matrix-webhook-pay', 'the order the webhook paid after cutover is still paid, its payment id on the legacy name');
    foreach (array('processing', 'completed') as $status) {
        supcheckout_cert_assert(wc_get_order((int) $manifest['roles']['status_' . $status])->is_paid(), 'the pre-switch ' . $status . ' order is still paid');
    }
    $placed = wc_get_order((int) get_option('supcheckout_matrix_post_cutover_order'));
    supcheckout_cert_assert($placed->get_payment_method() === 'upayments' && $placed->get_meta('UPayments_order_id') !== '', 'the order placed after cutover is back on upayments with its provider identity on the legacy name');
    $legacy_claims = supcheckout_matrix_claims('upayments_billing_attempts', (int) $manifest['roles']['subscription_parent']);
    supcheckout_cert_assert(count($legacy_claims) === 1 && $legacy_claims[0]['state'] === 'held', 'the held renewal cycle is back-synced to the legacy billing table, so it can never be claimed again');
    supcheckout_matrix_assert_wcml_untouched($manifest);
    return;
}

if ($phase === 'rerun') {
    // This process booted with the official plugin active (SUPCheckout paused). WordPress.org
    // B1: the run copies and verifies, then stops before the cutover (exit 2) with the
    // Plugins-screen instruction; the retired --deactivate-official flag is ignored. The
    // administrator deactivates it and `run` cuts over in the next steps; the switched store
    // is verified by rerun_verify, in a fresh process.
    $run = supcheckout_matrix_wp('supcheckout takeover run --yes --deactivate-official');
    supcheckout_cert_assert($run->return_code === CliCommands::BLOCKED && strpos($run->stdout . $run->stderr, 'Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen') !== false, 'run again after the rollback stops before the cutover while the official plugin is active: ' . $run->stdout . $run->stderr);
    supcheckout_matrix_flush();
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && TakeoverState::get()['status'] === TakeoverState::VERIFIED, 'the official plugin stays active and the store verified');
    return;
}

if ($phase === 'rerun_verify') {
    $manifest = supcheckout_matrix_manifest();
    $lists = supcheckout_matrix_assert_cut_over_store($manifest);
    $first = supcheckout_matrix_load('first-run.json');
    $status = supcheckout_matrix_wp_json('supcheckout takeover status --format=json');
    supcheckout_cert_assert(supcheckout_matrix_copied_orders($status) === $first['orders'] + 2, 'the second copy processed the same orders plus the one placed and the renewal order made after the first cutover');
    $changed = array((string) $manifest['roles']['pending_open_link']);
    foreach ($first['lists'] as $order_id => $order_lists) {
        if (!in_array((string) $order_id, $changed, true)) {
            supcheckout_cert_assert($lists[$order_id] === $order_lists, 'order ' . $order_id . ': the second copy equals the first');
        }
    }
    $claims = supcheckout_matrix_claims('supcheckout_billing_attempts', (int) $manifest['roles']['subscription_parent']);
    supcheckout_cert_assert(count($claims) === 1 && $claims[0]['state'] === 'held', 'the held cycle was copied back to supcheckout_billing_attempts');
    $outcome = supcheckout_matrix_renew((int) $manifest['roles']['subscription_parent']);
    supcheckout_cert_assert($outcome === 'not_eligible' && supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === 1, 'automatic renewal charges stay blocked after rollback and run: no auto-deduct request');
    // Fix A1-01: the engine behind the gate, forced open, still refuses the held cycle.
    $outcome = supcheckout_matrix_renew_gate_open((int) $manifest['roles']['subscription_parent']);
    supcheckout_cert_assert($outcome === 'held' && supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === 1, 'gate forced open: the held cycle is never charged again after rollback and run');
    return;
}

/**
 * Step 9 runs exactly when this checkout ships Finalize (Sub-project 0b Task 11). The guard
 * is the source file, never the CLI's answer: a renamed command, a boot failure or a help
 * quirk must fail the step, not skip it.
 *
 * @return bool
 */
/**
 * What the official plugin left that Finalize must keep (S1): its Keys::official_only()
 * options, cron hooks and user meta key counts, by name. The values of the options are
 * compared too, so a rewrite is caught as well as a deletion.
 *
 * @return array<string, mixed>
 */
function supcheckout_matrix_official_left() {
    global $wpdb;
    $official = Keys::official_only();
    $options = array();
    foreach (array_merge($official['options'], array('_transient_upayments_cron_lock')) as $name) {
        $value = get_option($name, null);
        if ($value !== null) {
            $options[$name] = md5((string) maybe_serialize($value));
        }
    }
    $hooks = array();
    foreach ((array) _get_cron_array() as $events) {
        foreach (array_keys((array) $events) as $hook) {
            if (in_array($hook, $official['cron_hooks'], true) || Keys::is_official_update_checker_name((string) $hook, $official['cron_hook_prefixes'])) {
                $hooks[$hook] = true;
            }
        }
    }
    ksort($hooks);
    ksort($options);
    $user_meta = array();
    foreach ($official['user_meta'] as $key) {
        $user_meta[$key] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->usermeta, $key));
    }
    return array('options' => $options, 'cron_hooks' => array_keys($hooks), 'user_meta' => $user_meta);
}

function supcheckout_matrix_has_finalize() {
    $has = is_file(dirname(__DIR__, 2) . '/src/Takeover/Finalize.php');
    if (!$has) {
        supcheckout_cert_note('this checkout has no src/Takeover/Finalize.php (Sub-project 0b Task 11 not merged): step 9 finalize is skipped');
    }
    return $has;
}

if ($phase === 'finalize') {
    if (!supcheckout_matrix_has_finalize()) {
        return;
    }
    $help = supcheckout_matrix_wp('help supcheckout takeover finalize');
    supcheckout_cert_assert($help->return_code === 0 && strpos($help->stdout, '--force-after-review') !== false, 'the build ships Finalize, so `wp supcheckout takeover finalize` is registered with --force-after-review: ' . $help->stdout . $help->stderr);
    $manifest = supcheckout_matrix_manifest();
    $early = supcheckout_matrix_wp('supcheckout takeover finalize --yes');
    supcheckout_cert_assert($early->return_code === CliCommands::STATE, 'finalize inside the 30 days without --force-after-review exits 6: ' . $early->stdout);
    // One legacy value differs from its copy (a third party wrote it): it must be kept.
    global $wpdb;
    $diverged = (int) $manifest['roles']['status_completed'];
    if (supcheckout_matrix_hpos()) {
        $wpdb->query($wpdb->prepare('UPDATE %i SET meta_value = %s WHERE order_id = %d AND meta_key = %s', $wpdb->prefix . 'wc_orders_meta', 'matrix-diverged', $diverged, 'UPayments_Auth'));
    } else {
        $wpdb->query($wpdb->prepare('UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, 'matrix-diverged', $diverged, 'UPayments_Auth'));
    }
    update_option('supcheckout_matrix_diverged_order', $diverged, false);
    // S1 (WordPress.org readiness): whatever the official plugin left is kept by Finalize.
    supcheckout_matrix_save('official-before-finalize.json', supcheckout_matrix_official_left());
    $finalize = supcheckout_matrix_wp('supcheckout takeover finalize --yes --force-after-review');
    supcheckout_cert_note('finalize output: ' . $finalize->stdout);
    supcheckout_cert_assert($finalize->return_code === CliCommands::CONFLICTS, 'finalize --yes --force-after-review finalizes and exits 8 for the kept value: ' . $finalize->stdout . $finalize->stderr);
    supcheckout_cert_assert(preg_match('/kept: \S+ UPayments_Auth /', $finalize->stdout) === 1, 'the differing UPayments_Auth is reported as kept');
    supcheckout_cert_assert(preg_match('/^takeover finalize steps: .*\bofficial_reported\b/m', $finalize->stdout) === 1
        && strpos($finalize->stdout, 'official_removed') === false, 'S1: the official phase only reports: ' . $finalize->stdout);
    return;
}

if ($phase === 'finalized') {
    if (!supcheckout_matrix_has_finalize()) {
        return;
    }
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::FINALIZED, 'state is finalized');
    $diverged = (int) get_option('supcheckout_matrix_diverged_order');
    foreach ($manifest['orders'] as $order_id) {
        $order = wc_get_order((int) $order_id);
        foreach (Keys::order_meta() as $legacy => $new) {
            $legacy_rows = OrderCopier::values($order, $legacy);
            if ((int) $order_id === $diverged && $legacy === 'UPayments_Auth') {
                supcheckout_cert_assert($legacy_rows === array('matrix-diverged') && OrderCopier::values($order, $new) !== array(), 'the differing legacy value is kept beside its copy');
                continue;
            }
            if ($legacy_rows !== array()) {
                throw new RuntimeException('FAIL: order ' . $order_id . ': legacy ' . $legacy . ' was kept although it verified equal');
            }
        }
        if ($order->get_meta(Keys::TAKEOVER_COPY_MARKER, false) !== array()) {
            throw new RuntimeException('FAIL: order ' . $order_id . ': the takeover marker survived finalize');
        }
    }
    supcheckout_cert_assert(true, 'finalize removed every verified-equal legacy order key and every takeover marker');
    supcheckout_cert_assert(has_action('woocommerce_api_wc_upayments') !== false, 'the legacy callback route is kept forever');
    $official_before = supcheckout_matrix_load('official-before-finalize.json');
    supcheckout_cert_assert(supcheckout_matrix_official_left() === $official_before, 'S1: Finalize kept every official option, cron event and user meta: ' . wp_json_encode($official_before));
    if (version_compare($version, '3.1.2', '>=')) {
        // The official plugin's own update checker removes its cron event when that plugin is
        // deactivated (PUC UpdateChecker: register_deactivation_hook -> removeUpdaterCron), so the
        // event is already gone here. TakeoverCliTest proves Finalize keeps one that is still there.
        supcheckout_cert_assert(isset($official_before['options']['external_updates-woocommerce-upayments'])
            && $official_before['user_meta']['customer_unique_token'] >= 1, 'the official 3.2 update checker and customer token were there to keep: ' . wp_json_encode($official_before));
        supcheckout_cert_assert(get_user_meta((int) $manifest['user_id'], 'customer_unique_token', true) === '12345678', 'the official customer token is customer data: never read, copied or removed');
    }
    if ($version === '3.0.0') {
        $page = (int) supcheckout_matrix_load('block-page.json')['page'];
        supcheckout_cert_assert($page > 0 && get_post_status($page) === 'publish', 'the official "Checkout (Block)" page is reported, never removed');
    }
    supcheckout_matrix_assert_wcml_untouched($manifest);
    return;
}

// ---------------------------------------------------------------------------------------
// Pre-0b SUPCheckout lane (no official plugin).
// ---------------------------------------------------------------------------------------

/**
 * Saved-card access for the seeded customer, read with the real CustomerTokenIdentity.
 *
 * @param array<string, mixed> $manifest Manifest.
 * @return array<string, mixed>|null
 */
function supcheckout_matrix_saved_cards(array $manifest) {
    $calls = 0;
    $cards = CustomerTokenIdentity::get_saved_cards_for_current_user((int) $manifest['user_id'], SUPCHECKOUT_MATRIX_API_KEY, true, static function ($token) use (&$calls, $manifest) {
        ++$calls;
        supcheckout_cert_assert($token === $manifest['token'], 'saved-card retrieval uses the H12 customer token');
        return array('result' => 'success', 'data' => array(array('token' => SUPCHECKOUT_MATRIX_CARD_TOKEN)));
    });
    supcheckout_cert_assert($calls <= 1, 'at most one bounded retrieval');
    return $cards;
}

/**
 * Hide every legacy H12 name inside a database transaction, read saved cards, roll back:
 * proves the new names alone verify.
 *
 * @param array<string, mixed> $manifest Manifest.
 * @return void
 */
function supcheckout_matrix_assert_cards_under_new_names_only(array $manifest) {
    global $wpdb;
    $wpdb->query('START TRANSACTION');
    try {
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE user_id = %d AND meta_key LIKE %s', $wpdb->usermeta, (int) $manifest['user_id'], $wpdb->esc_like('_upay_customer_token_v2_b') . '%'));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s', $wpdb->options, 'upayments_token_identity_secret_v2'));
        wp_cache_flush();
        supcheckout_cert_assert(get_user_meta((int) $manifest['user_id'], '_upay_customer_token_v2_b1_' . $manifest['scope'], true) === '', 'inside the probe the legacy provenance row is gone');
        $cards = supcheckout_matrix_saved_cards($manifest);
        supcheckout_cert_assert(is_array($cards) && $cards['result'] === 'success', 'saved-card access verifies under the new names alone (provenance and secret copied)');
    } finally {
        $wpdb->query('ROLLBACK');
        wp_cache_flush();
    }
    supcheckout_cert_assert(supcheckout_matrix_raw_option('upayments_token_identity_secret_v2') !== null, 'the probe rolled back: the legacy secret is intact');
}

if ($phase === 'pre0b_seed') {
    supcheckout_cert_assert(defined('SUPCHECKOUT_VERSION') && !class_exists('Simplixi\\SUPCheckout\\Takeover\\TakeoverState'), 'the pre-0b SUPCheckout package is active (no takeover engine)');
    update_option('woocommerce_currency', 'KWD');
    update_option('woocommerce_upayments_settings', supcheckout_matrix_merchant_settings('3.1.1'));
    delete_option(CustomerTokenIdentity::SECRET_OPTION);
    $user_id = (int) wp_insert_user(array('user_login' => 'matrix-h12-customer', 'user_pass' => wp_generate_password(24, true, true), 'user_email' => 'matrix-h12@example.invalid', 'role' => 'customer'));
    // The real H12 path: the provider confirms the submitted canonical token with a 201.
    $identity = CustomerTokenIdentity::get_or_establish_token($user_id, SUPCHECKOUT_MATRIX_API_KEY, true, static function ($candidate) {
        return array('transport_ok' => true, 'http_status' => 201, 'curl_errno' => 0, 'body' => wp_json_encode(array('status' => true, 'data' => array('customerUniqueToken' => $candidate))));
    });
    supcheckout_cert_assert($identity['success'] === true && $identity['established'] === true, 'the pre-0b runtime established an H12-provenanced customer token');
    $scope = (string) $identity['scope'];
    $key = '_upay_customer_token_v2_b1_' . $scope;
    supcheckout_cert_assert(is_array(get_user_meta($user_id, $key, true)), 'the provenance lives at ' . $key);
    update_user_meta($user_id, 'simplixpay_upayments_migration_v1', array('version' => 1, 'status' => 'migrated', 'token_digest' => hash('sha256', $identity['token']), 'scope' => $scope, 'generation_id' => (string) $identity['generation_id'], 'completed_at_gmt' => time()));
    update_user_meta($user_id, '_simplixpay_upayments_migration_result_v1', array('version' => 1, 'batch_digest' => hash('sha256', 'matrix'), 'position' => 0, 'next_offset' => 1, 'input_count' => 1, 'dry_run' => false, 'mode' => 'test'));

    \Simplixi\SUPCheckout\Subscription\Presentation::register_product_class();
    // The class the pre-0b package ships; LegacyProductType replaced it later.
    $product = new WCProductCustomType();
    $product->set_name('Matrix H12 subscription');
    $product->set_regular_price('10.000');
    $product->set_price('10.000');
    $product->save();
    $parent = supcheckout_matrix_order(array('customer_id' => $user_id), 'processing', array(
        'UPayments_order_id' => md5('matrix-h12-parent'),
        'UPayments_PaymentID' => 'matrix-h12-pay',
        'UPayments_Ref' => 'matrix-h12-ref',
        'UPayments_AutoDeduction' => 'no',
        '_upay_customer_unique_token' => $identity['token'],
        '_upay_credit_card_token' => SUPCHECKOUT_MATRIX_CARD_TOKEN,
        '_upay_subscription_plan' => 'monthly',
        '_upay_subscription_interval' => '1',
        '_upay_subscription_status' => 'active',
        '_upay_last_billed_at' => gmdate('Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS),
        '_upay_verified_capture' => '1',
    ), array($product));

    // The billing-attempts table with history: one resolved and one held earlier cycle.
    supcheckout_cert_assert(\Simplixi\SUPCheckout\Subscription\Cron\CycleClaim::maybe_install(), 'the pre-0b billing-attempts table is installed');
    global $wpdb;
    foreach (array('resolved' => 'a', 'held' => 'b') as $state => $fill) {
        $wpdb->insert($wpdb->prefix . 'upayments_billing_attempts', array(
            'cycle_key' => str_repeat($fill, 64), 'parent_order_id' => $parent->get_id(), 'owner_token' => 'matrix-owner-' . $fill,
            'state' => $state, 'cycle_due_gmt' => gmdate('Y-m-d H:i:s', time() - 70 * DAY_IN_SECONDS), 'created_gmt' => gmdate('Y-m-d H:i:s', time() - 70 * DAY_IN_SECONDS),
            'updated_gmt' => gmdate('Y-m-d H:i:s', time() - 69 * DAY_IN_SECONDS), 'expected_amount' => '10', 'expected_currency' => 'KWD',
        ));
    }
    $manifest = array('user_id' => $user_id, 'token' => $identity['token'], 'scope' => $scope, 'orders' => array($parent->get_id()), 'roles' => array('subscription_parent' => $parent->get_id()), 'wcml' => array());
    update_option(SUPCHECKOUT_MATRIX_MANIFEST, $manifest, false);
    $cards = supcheckout_matrix_saved_cards($manifest);
    supcheckout_cert_assert(is_array($cards) && $cards['result'] === 'success', 'saved-card access verifies on the pre-0b runtime');
    supcheckout_matrix_save('snapshot-pre-switch.json', supcheckout_matrix_snapshot($manifest['orders'], array($user_id), array()));
    return;
}

if ($phase === 'pre0b_switch' || $phase === 'pre0b_rerun') {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_cert_assert(class_exists(TakeoverState::class), 'the 0b package was updated in place over the pre-0b one');
    if ($phase === 'pre0b_switch') {
        $before = supcheckout_matrix_load('snapshot-pre-switch.json');
        supcheckout_matrix_assert_restored($before, supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array()), array());
        supcheckout_cert_note('the in-place update changed no persisted value');
        $report = supcheckout_matrix_wp_json('supcheckout takeover preflight --format=json');
        supcheckout_cert_assert($report['blocking'] === array(), 'preflight reports nothing blocking: ' . wp_json_encode($report['blocking']));
    }
    $run = supcheckout_matrix_wp('supcheckout takeover run --yes');
    supcheckout_cert_note('run output: ' . $run->stdout);
    supcheckout_cert_assert($run->return_code === CliCommands::OK, 'run --yes cuts the pre-0b store over: ' . $run->stdout . $run->stderr);
    supcheckout_matrix_flush();
    supcheckout_cert_assert(TakeoverState::is_cut_over(), 'state is cut_over');
    $user_id = (int) $manifest['user_id'];
    supcheckout_cert_assert(get_user_meta($user_id, '_supcheckout_customer_token_v2_b1_' . $manifest['scope'], true) === get_user_meta($user_id, '_upay_customer_token_v2_b1_' . $manifest['scope'], true), 'the H12 provenance row is copied verbatim to its new name');
    supcheckout_cert_assert(get_option('supcheckout_token_identity_secret_v2') === get_option('upayments_token_identity_secret_v2'), 'the token-identity secret is copied verbatim');
    foreach (Keys::user_meta() as $legacy => $new) {
        supcheckout_cert_assert(get_user_meta($user_id, $new, true) === get_user_meta($user_id, $legacy, true) && get_user_meta($user_id, $new, true) !== '', 'migration ledger ' . $legacy . ' copied to ' . $new);
    }
    supcheckout_cert_assert(CustomerTokenIdentity::get_user_meta_key('1', $manifest['scope']) === '_supcheckout_customer_token_v2_b1_' . $manifest['scope'], 'after cutover the provenance key in use is the new name');
    supcheckout_matrix_assert_cards_under_new_names_only($manifest);
    $parent_id = (int) $manifest['roles']['subscription_parent'];
    $history = supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id);
    $states = array_column($history, 'state');
    sort($states);
    $parent = wc_get_order($parent_id);
    supcheckout_matrix_renewal_fixtures((string) $manifest['token'], SUPCHECKOUT_MATRIX_CARD_TOKEN, wc_format_decimal($parent->get_total(), 3), 'matrix-h12-ref');
    if ($phase === 'pre0b_switch') {
        supcheckout_cert_assert($states === array('held', 'resolved'), 'the billing history is copied to supcheckout_billing_attempts: ' . wp_json_encode($states));
        // Fix A1-01: automatic renewal charges are blocked: the due cycle sends nothing and
        // claims nothing.
        $calls_before = supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct');
        supcheckout_cert_assert(supcheckout_matrix_renew($parent_id) === 'not_eligible', 'the due renewal is not charged while its success cannot be verified');
        supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before, 'zero auto-deduct requests');
        supcheckout_cert_assert(count(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id)) === 2, 'no claim row is written for the due cycle');
        supcheckout_cert_assert(supcheckout_matrix_paused_notes($parent_id) === 1, 'exactly one paused-renewal note on the parent');
        // Review I1: the parent's billing history holds a held cycle (a possible earlier debit).
        supcheckout_matrix_assert_paused_note_kind($parent_id, true);
        // Gate forced open: the held cycle may have been charged, so no other cycle of this
        // parent is claimed or charged (one open claim per parent).
        supcheckout_cert_assert(supcheckout_matrix_renew_gate_open($parent_id) === 'held', 'gate forced open: the held cycle of the old version holds the parent');
        supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before, 'gate forced open: no auto-deduct request while an earlier cycle is not settled');
        supcheckout_cert_assert(count(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id)) === 2, 'gate forced open: no new cycle is claimed');
        supcheckout_cert_assert(count(supcheckout_matrix_claims('upayments_billing_attempts', $parent_id)) === 2, 'the legacy table is not written while cut over');
        supcheckout_matrix_save('pre0b-first.json', array('claims' => supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id)));
    } else {
        $first = supcheckout_matrix_load('pre0b-first.json');
        supcheckout_cert_assert(supcheckout_matrix_claims('supcheckout_billing_attempts', $parent_id) === $first['claims'], 'rollback and run again leave exactly the same billing rows in supcheckout_billing_attempts');
        $calls_before = supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct');
        supcheckout_cert_assert(supcheckout_matrix_renew($parent_id) === 'not_eligible', 'automatic renewal charges stay blocked after rollback and run');
        supcheckout_cert_assert(supcheckout_matrix_paused_notes($parent_id) === 1, 'still exactly one paused-renewal note on the parent');
        supcheckout_matrix_renew_gate_open($parent_id);
        supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'auto-deduct') === $calls_before, 'gate forced open: the cycle held before the rollback is never charged again');
    }
    supcheckout_matrix_assert_no_denied_provider_call();
    return;
}

if ($phase === 'pre0b_rollback') {
    $manifest = supcheckout_matrix_manifest();
    $rollback = supcheckout_matrix_wp('supcheckout takeover rollback --yes');
    supcheckout_cert_note('rollback output: ' . $rollback->stdout);
    supcheckout_cert_assert($rollback->return_code === CliCommands::OK, 'rollback --yes exits 0: ' . $rollback->stdout . $rollback->stderr);
    supcheckout_matrix_flush();
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::PREFLIGHT_OK, 'rolled back to preflight_ok');
    $before = supcheckout_matrix_load('snapshot-pre-switch.json');
    $after = supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array());
    $before_rows = $before['billing_legacy'];
    $before['billing_legacy'] = null;
    supcheckout_matrix_assert_restored($before, $after, array(), true);
    $now = array();
    foreach ($after['billing_legacy'] as $row) {
        $now[$row['cycle_key']] = $row;
    }
    foreach ($before_rows as $row) {
        supcheckout_cert_assert(supcheckout_matrix_same_billing_row($row, $now[$row['cycle_key']]), 'pre-switch billing row restored byte for byte');
    }
    supcheckout_cert_assert(count($now) === count($before_rows), 'the legacy table has the same cycles as before the switch');
    supcheckout_cert_assert(get_user_meta((int) $manifest['user_id'], '_supcheckout_customer_token_v2_b1_' . $manifest['scope'], false) === array(), 'the new provenance copy is removed');
    $cards = supcheckout_matrix_saved_cards($manifest);
    supcheckout_cert_assert(is_array($cards) && $cards['result'] === 'success', 'saved-card access verifies under the legacy names after the rollback');
    return;
}

// ---------------------------------------------------------------------------------------
// Large-store cell.
// ---------------------------------------------------------------------------------------

if ($phase === 'large_seed') {
    supcheckout_matrix_assert_storage($storage);
    $count = (int) getenv('SUPCHECKOUT_MATRIX_LARGE_ORDERS');
    supcheckout_cert_assert($count >= 10000, 'the large cell seeds at least 10,000 orders');
    $started = time();
    supcheckout_matrix_seed_large($count);
    supcheckout_cert_note('seeded ' . $count . ' orders in ' . (time() - $started) . ' s');
    return;
}

if ($phase === 'large_run') {
    // After large_copy and the administrator's `wp plugin deactivate upayments`, the rerun
    // continues from verified and cuts over (its final verify walks every order again).
    $manifest = supcheckout_matrix_manifest();
    $budget = (int) getenv('SUPCHECKOUT_MATRIX_COPY_BUDGET');
    $started = microtime(true);
    $run = supcheckout_matrix_wp('supcheckout takeover run --yes');
    $elapsed = microtime(true) - $started;
    supcheckout_cert_assert($run->return_code === CliCommands::OK, 'the large store cuts over: ' . substr($run->stdout, -2000) . $run->stderr);
    $copy = supcheckout_matrix_load('large-copy.json');
    supcheckout_cert_note(sprintf('cutover of %d orders: %.1f s; copy + verify + cutover %.1f s (budget %d s)', $manifest['orders_count'], $elapsed, $copy['elapsed'] + $elapsed, $budget));
    supcheckout_cert_assert($copy['elapsed'] + $elapsed <= $budget, 'copy + verify + cutover complete within the CI budget');
    $status = supcheckout_matrix_wp_json('supcheckout takeover status --format=json');
    supcheckout_cert_assert($status['status'] === 'cut_over' && supcheckout_matrix_copied_orders($status) === (int) $manifest['orders_count'], 'every order was copied and verified: ' . wp_json_encode($status['totals']));
    return;
}

if ($phase === 'large_copy') {
    $manifest = supcheckout_matrix_manifest();
    $budget = (int) getenv('SUPCHECKOUT_MATRIX_COPY_BUDGET');
    $started = microtime(true);
    // WP-CLI copies (its CLI memory_limit is -1). With the official plugin still active,
    // `run` copies and verifies every order, then stops before the switch (WordPress.org B1:
    // SUPCheckout never deactivates it). The switch itself runs after the administrator's
    // `wp plugin deactivate upayments`: large_run (WP-CLI) or, in the A5-02 web lane,
    // large_cutover at a web memory limit.
    $run = supcheckout_matrix_wp('supcheckout takeover run --yes');
    $elapsed = microtime(true) - $started;
    supcheckout_cert_assert($run->return_code === CliCommands::BLOCKED && strpos($run->stdout . $run->stderr, 'the copy is verified but the store was not switched') !== false && strpos($run->stdout . $run->stderr, 'Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen') !== false, 'the large store copies and verifies, then waits for the administrator to deactivate the official plugin: ' . substr($run->stdout, -2000) . $run->stderr);
    supcheckout_cert_note(sprintf('copy + verify of %d orders: %.1f s (budget %d s)', $manifest['orders_count'], $elapsed, $budget));
    supcheckout_cert_assert($elapsed <= $budget, 'the copy completes within the CI budget');
    supcheckout_matrix_save('large-copy.json', array('elapsed' => $elapsed));
    preg_match_all('/takeover copy: phase=orders cursor=[0-9]+ orders=([0-9]+)/', $run->stdout, $matches);
    $totals = array_map('intval', $matches[1]);
    supcheckout_cert_assert(count($totals) >= (int) ceil($manifest['orders_count'] / 50), 'one progress line per batch: ' . count($totals));
    $previous = 0;
    $largest = 0;
    foreach ($totals as $total) {
        $largest = max($largest, $total - $previous);
        $previous = $total;
    }
    supcheckout_cert_assert($largest <= 50, 'no copy batch processed more than 50 orders (largest ' . $largest . ')');
    $status = supcheckout_matrix_wp_json('supcheckout takeover status --format=json');
    supcheckout_cert_assert($status['status'] === 'verified' && supcheckout_matrix_copied_orders($status) === (int) $manifest['orders_count'], 'every order was copied and verified: ' . wp_json_encode($status['totals']));
    return;
}

if ($phase === 'large_cutover') {
    $manifest = supcheckout_matrix_manifest();
    $limit = supcheckout_matrix_web_memory_limit();
    $started = microtime(true);
    list($outcome, $growth) = supcheckout_matrix_peak_growth(static function () {
        return Onboarding::from_wordpress()->cutover();
    });
    $elapsed = microtime(true) - $started;
    supcheckout_cert_assert($outcome->is_ok(), 'the large store cuts over in one request at memory_limit=' . $limit . ': ' . $outcome->message() . ' ' . wp_json_encode($outcome->data()));
    supcheckout_matrix_assert_growth('Cutover (final verify of every order)', $growth, $manifest);
    $copy = supcheckout_matrix_load('large-copy.json');
    $budget = (int) getenv('SUPCHECKOUT_MATRIX_COPY_BUDGET');
    supcheckout_cert_note(sprintf('cutover of %d orders: %.1f s; copy + verify + cutover %.1f s (budget %d s)', $manifest['orders_count'], $elapsed, $copy['elapsed'] + $elapsed, $budget));
    supcheckout_cert_assert($copy['elapsed'] + $elapsed <= $budget, 'copy + verify + cutover complete within the CI budget');
    $status = supcheckout_matrix_wp_json('supcheckout takeover status --format=json');
    supcheckout_cert_assert($status['status'] === 'cut_over' && supcheckout_matrix_copied_orders($status) === (int) $manifest['orders_count'], 'every order was copied and verified: ' . wp_json_encode($status['totals']));
    return;
}

if ($phase === 'large_walks') {
    $manifest = supcheckout_matrix_manifest();
    $limit = supcheckout_matrix_web_memory_limit();
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::CUT_OVER, 'state is cut_over');
    list($plan, $growth) = supcheckout_matrix_peak_growth(static function () {
        return (new Finalize())->plan();
    });
    supcheckout_cert_assert($plan['status'] === TakeoverState::CUT_OVER && $plan['removed']['order_meta'] >= (int) $manifest['orders_count'], 'the finalize dry run walks every order at memory_limit=' . $limit . ': ' . wp_json_encode($plan['removed']));
    supcheckout_matrix_assert_growth('Finalize dry run', $growth, $manifest);
    supcheckout_matrix_flush();
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::CUT_OVER, 'the dry run changed no state');
    // A rollback as the REST / Action Scheduler driver runs it (AsyncDriver: a long tick,
    // real waits): a BudgetedSystem that yields once its budget is spent (the back-sync of
    // every order runs before the transition).
    list($rollback, $growth) = supcheckout_matrix_peak_growth(static function () {
        $system = new BudgetedWordPressSystem(new WordPressCutoverSystem(), time() + DriverStep::TICK_BUDGET, 'time', true);
        return (new Rollback(new WordPressCopyStore(), $system))->run();
    });
    supcheckout_cert_assert(in_array('orders_synced', $rollback['steps'], true) && in_array('rolled_back', $rollback['steps'], true) && ($rollback['ok'] || $rollback['error'] === 'yielded'), 'the budgeted rollback back-syncs every order and transitions: ' . wp_json_encode(array('error' => $rollback['error'], 'steps' => $rollback['steps'])));
    supcheckout_matrix_assert_growth('budgeted Rollback (back-sync of every order)', $growth, $manifest);
    return;
}

if (strpos($phase, 'live_') === 0) {
    supcheckout_matrix_live_phase($phase);
    return;
}

throw new RuntimeException('Unknown SUPCHECKOUT_MATRIX_PHASE: ' . $phase);
