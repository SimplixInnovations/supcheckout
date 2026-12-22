<?php
/**
 * The live-path lane of tests/integration/TakeoverMatrixTest.php: the exact switch of a live
 * store that runs the official plugin 3.1.1, which has no Secret Key (HMAC) field. The key can
 * only be saved after the administrator deactivated the official plugin, in SUPCheckout's
 * settings form under the old names. Never shipped.
 *
 * Screens are read over HTTP from the store's own web server with an administrator session,
 * and the settings form is submitted as a browser submits it. Every notice an administrator
 * sees is printed as a `CERT: ADMIN SEES` line.
 */

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Provider\RequestSigner;
use Simplixi\SUPCheckout\Takeover\CliCommands;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

const SUPCHECKOUT_MATRIX_LIVE_SETTINGS = 'woocommerce_upayments_settings';
const SUPCHECKOUT_MATRIX_LIVE_SCREEN = 'admin.php?page=wc-settings&tab=checkout&section=upayments';
const SUPCHECKOUT_MATRIX_LIVE_TRACK = 'matrix-no-key-track';
/**
 * What saving SUPCheckout's form changes beside the added key: with Multimerchant off the five
 * allocation fields are stored empty (the official form does the same on its own save).
 */
const SUPCHECKOUT_MATRIX_LIVE_NORMALIZED = array('cc_charge_type' => '', 'knet_charge_type' => '');

/**
 * @param string $phase A live_* phase.
 * @return void
 */
function supcheckout_matrix_live_phase($phase) {
    $phases = array(
        'live_seed' => 'supcheckout_matrix_live_seed',
        'live_blocked' => 'supcheckout_matrix_live_blocked',
        'live_no_key' => 'supcheckout_matrix_live_no_key',
        'live_save_key' => 'supcheckout_matrix_live_save_key',
        'live_key_saved' => 'supcheckout_matrix_live_key_saved',
        'live_reactivated' => 'supcheckout_matrix_live_reactivated',
        'live_ready' => 'supcheckout_matrix_live_ready',
        'live_rolled_back' => 'supcheckout_matrix_live_rolled_back',
    );
    supcheckout_cert_assert(isset($phases[$phase]), 'the live phase ' . $phase . ' exists');
    supcheckout_matrix_assert_storage('hpos');
    $phases[$phase]();
}

/**
 * One request to the store's own web server. Redirects are not followed.
 *
 * @param string                    $path   Path below the site URL.
 * @param array<string, string>     $cookie Cookies.
 * @param string|array<mixed>|null  $body   POST body; null for GET.
 * @return array{code:int, body:string, location:string}
 */
function supcheckout_matrix_http($path, array $cookie = array(), $body = null) {
    $pairs = array();
    foreach ($cookie as $name => $value) {
        $pairs[] = $name . '=' . rawurlencode($value);
    }
    $response = wp_remote_request(home_url('/' . $path), array(
        'method' => $body === null ? 'GET' : 'POST',
        'timeout' => 120,
        'redirection' => 0,
        'headers' => $pairs === array() ? array() : array('Cookie' => implode('; ', $pairs)),
        'body' => $body,
    ));
    supcheckout_cert_assert(!is_wp_error($response), 'the store answers ' . $path . (is_wp_error($response) ? ': ' . $response->get_error_message() : ''));
    $location = wp_remote_retrieve_header($response, 'location');
    return array(
        'code' => (int) wp_remote_retrieve_response_code($response),
        'body' => (string) wp_remote_retrieve_body($response),
        'location' => is_string($location) ? $location : '',
    );
}

/**
 * A logged-in administrator's cookies, as wp-login.php sets them.
 *
 * @return array<string, string>
 */
function supcheckout_matrix_admin_cookies() {
    $admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
    supcheckout_cert_assert($admins !== array() && user_can((int) $admins[0], 'manage_woocommerce'), 'the store has an administrator who may manage WooCommerce');
    $user_id = (int) $admins[0];
    $expiration = time() + HOUR_IN_SECONDS;
    $token = WP_Session_Tokens::get_instance($user_id)->create($expiration);
    return array(
        AUTH_COOKIE => wp_generate_auth_cookie($user_id, $expiration, 'auth', $token),
        LOGGED_IN_COOKIE => wp_generate_auth_cookie($user_id, $expiration, 'logged_in', $token),
    );
}

/**
 * @param string $html Page.
 * @return DOMXPath
 */
function supcheckout_matrix_dom($html) {
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/**
 * An admin screen as the administrator opens it; its UPayments, SUPCheckout and "saved"
 * notices are printed.
 *
 * @param string                $screen Screen below wp-admin/.
 * @param string                $where  Screen name for the evidence line.
 * @param array<string, string> $cookie Administrator cookies.
 * @param string|null           $body   POST body.
 * @return array{html:string, notices:list<string>}
 */
function supcheckout_matrix_admin_screen($screen, $where, array $cookie, $body = null) {
    $page = supcheckout_matrix_http('wp-admin/' . $screen, $cookie, $body);
    supcheckout_cert_assert($page['code'] === 200 && strpos($page['body'], 'There has been a critical error') === false, 'the screen "' . $where . '" opens without an error: HTTP ' . $page['code']);
    $notices = array();
    $nodes = supcheckout_matrix_dom($page['body'])->query('//div[contains(concat(" ", normalize-space(@class), " "), " notice ") or contains(concat(" ", normalize-space(@class), " "), " updated ") or contains(concat(" ", normalize-space(@class), " "), " error ")]');
    foreach ($nodes as $node) {
        $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
        if (preg_match('/UPayments|SUPCheckout|settings have been saved/', $text) === 1 && !in_array($text, $notices, true)) {
            $notices[] = $text;
            supcheckout_cert_note('ADMIN SEES (' . $where . '): ' . $text);
        }
    }
    return array('html' => $page['body'], 'notices' => $notices);
}

/**
 * The fields a browser would submit for the WooCommerce settings form, in document order.
 *
 * @param string $html Settings screen.
 * @return list<array{0:string, 1:string}>
 */
function supcheckout_matrix_settings_form($html) {
    $dom = supcheckout_matrix_dom($html);
    $fields = array();
    foreach ($dom->query('//form[@id="mainform"]//*[(self::input or self::select or self::textarea) and @name and not(@disabled)]') as $node) {
        $name = $node->getAttribute('name');
        $type = $node->nodeName === 'input' ? strtolower($node->getAttribute('type')) : $node->nodeName;
        if (in_array($type, array('submit', 'button', 'image', 'reset', 'file'), true)
            || (in_array($type, array('checkbox', 'radio'), true) && !$node->hasAttribute('checked'))
        ) {
            continue;
        }
        if ($type === 'select') {
            $selected = $dom->query('.//option[@selected]', $node);
            $option = $selected->length > 0 ? $selected->item($selected->length - 1) : $dom->query('.//option', $node)->item(0);
            if ($option !== null) {
                $fields[] = array($name, $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent);
            }
            continue;
        }
        $value = $type === 'textarea' ? $node->textContent : $node->getAttribute('value');
        // HTML forms submit every line break as CRLF.
        $fields[] = array($name, (string) preg_replace('/\r\n|\r|\n/', "\r\n", $value));
    }
    supcheckout_cert_assert($fields !== array(), 'the WooCommerce settings form is on the page');
    return $fields;
}

/**
 * @param list<array{0:string, 1:string}> $fields Form fields.
 * @param string                          $name   Field.
 * @return string|null The value PHP receives: the last one of that name.
 */
function supcheckout_matrix_form_value(array $fields, $name) {
    $value = null;
    foreach ($fields as $field) {
        $value = $field[0] === $name ? $field[1] : $value;
    }
    return $value;
}

/** @return list<string> The payment methods the store's own checkout offers a shopper (Store API). */
function supcheckout_matrix_offered_methods() {
    $cart = supcheckout_matrix_http('?rest_route=/wc/store/v1/cart');
    $data = json_decode($cart['body'], true);
    supcheckout_cert_assert($cart['code'] === 200 && is_array($data) && isset($data['payment_methods']) && is_array($data['payment_methods']), 'the storefront answers its checkout data: HTTP ' . $cart['code']);
    return array_values(array_map('strval', $data['payment_methods']));
}

/**
 * The stored gateway settings, compared as the exact stored string.
 *
 * @return array{raw:string, settings:array<string, mixed>}
 */
function supcheckout_matrix_live_stored() {
    supcheckout_matrix_flush();
    $raw = supcheckout_matrix_raw_option(SUPCHECKOUT_MATRIX_LIVE_SETTINGS);
    $settings = maybe_unserialize((string) $raw);
    supcheckout_cert_assert(is_string($raw) && is_array($settings), 'the gateway settings are stored under ' . SUPCHECKOUT_MATRIX_LIVE_SETTINGS);
    return array('raw' => $raw, 'settings' => $settings);
}

/** @return array<string, string> The settings after the key is saved, in stored order. */
function supcheckout_matrix_live_expected() {
    return array_merge(supcheckout_matrix_live_settings(), SUPCHECKOUT_MATRIX_LIVE_NORMALIZED, array('hmac_signature_key' => SUPCHECKOUT_MATRIX_HMAC_SECRET));
}

/**
 * Everything a refused `run` could have written: every SUPCheckout or UPayments option, every
 * order row and meta row, the user meta and the tables.
 *
 * @return array<string, string>
 */
function supcheckout_matrix_live_fingerprint() {
    global $wpdb;
    supcheckout_matrix_flush();
    $prints = array();
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT option_name, option_value FROM %i WHERE (option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s) AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name',
        $wpdb->options, '%supcheckout%', '%upay%', 'woocommerce%gateway%', $wpdb->esc_like('supcheckout_matrix_') . '%', $wpdb->esc_like('_transient_') . '%'
    ), ARRAY_N);
    foreach ($rows as $row) {
        $prints['option ' . $row[0]] = md5((string) $row[1]);
    }
    foreach (array('wc_orders' => 'id', 'wc_orders_meta' => 'id', 'usermeta' => 'umeta_id', 'postmeta' => 'meta_id') as $table => $id) {
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY %i', $wpdb->prefix . $table, $id), ARRAY_N);
        $prints['table ' . $table] = count($rows) . ' rows ' . md5((string) wp_json_encode($rows));
    }
    $prints['tables'] = implode(',', $wpdb->get_col('SHOW TABLES'));
    return $prints;
}

/**
 * One notification from UPayments, over HTTP on the old callback route.
 *
 * @param WC_Order $order Order.
 * @param string   $track Track ID.
 * @param string   $extra More query arguments (`&page=success`: the customer's own return).
 * @return array{code:int, body:string, location:string}
 */
function supcheckout_matrix_live_callback(WC_Order $order, $track, $extra = '') {
    return supcheckout_matrix_http('?wc-api=wc_upayments&wc_order_id=' . $order->get_id() . $extra, array(), array(
        'track_id' => $track,
        'requested_order_id' => (string) $order->get_meta('UPayments_order_id'),
    ));
}

/** @return WC_Order The order whose notification arrives while no key is saved, read fresh. */
function supcheckout_matrix_live_pending() {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    $order = wc_get_order((int) $manifest['roles']['pending_no_key']);
    supcheckout_cert_assert($order instanceof WC_Order, 'the pending order loads');
    return $order;
}

/** @return void */
function supcheckout_matrix_live_seed() {
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && !is_plugin_active('supcheckout/supcheckout.php'), 'the official plugin is active and SUPCheckout is not');
    $headers = get_plugin_data(WP_PLUGIN_DIR . '/' . SUPCHECKOUT_MATRIX_OFFICIAL, false, false);
    supcheckout_cert_assert($headers['Version'] === '3.1.1', 'the official plugin is 3.1.1: ' . $headers['Version']);
    $manifest = supcheckout_matrix_seed_live();
    // WooCommerce sends the first administrator visit after an installation to its set-up wizard.
    delete_transient('_wc_activation_redirect');
    $stored = supcheckout_matrix_live_stored();
    supcheckout_cert_assert($stored['settings'] === supcheckout_matrix_live_settings() && $stored['settings']['test_mode'] === 'no' && !array_key_exists('hmac_signature_key', $stored['settings']), 'the store runs in live mode and holds no Secret Key');
    supcheckout_cert_assert(count($manifest['orders']) === SUPCHECKOUT_MATRIX_ORDER_TARGET + 1, 'seeded ' . count($manifest['orders']) . ' official orders, two of them pending with an open payment link');
}

/**
 * Step 1: the official plugin is active, SUPCheckout is installed and paused.
 *
 * @return void
 */
function supcheckout_matrix_live_blocked() {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && is_plugin_active('supcheckout/supcheckout.php') && !defined('SUPCHECKOUT_VERSION'), 'both plugins are active and SUPCheckout is paused');
    $screen = supcheckout_matrix_admin_screen('plugins.php', 'Plugins', supcheckout_matrix_admin_cookies());
    supcheckout_cert_assert(count(preg_grep('/^SUPCheckout is paused\. The UPayments plugin is also active/', $screen['notices'])) === 1, 'the Plugins screen says that SUPCheckout is paused');

    $report = supcheckout_matrix_wp_json('supcheckout takeover preflight --format=json');
    supcheckout_cert_note('preflight: ' . supcheckout_matrix_wp('supcheckout takeover preflight')->stdout);
    $blocking = array_column($report['blocking'], 'code');
    sort($blocking);
    supcheckout_cert_assert($blocking === array('credential_unverified', 'hmac_secret_missing'), 'only the missing Secret Key blocks: ' . wp_json_encode($report['blocking']));
    supcheckout_cert_assert(supcheckout_matrix_finding($report, 'blocking', 'credential_unverified')['data']['reason'] === 'secret_missing', 'the API key was not checked because no Secret Key is saved');
    supcheckout_cert_assert(supcheckout_matrix_finding($report, 'blocking', 'hmac_secret_missing')['data']['test_mode'] === false, 'the store is in live mode');
    supcheckout_cert_assert(is_array(supcheckout_matrix_finding($report, 'warnings', 'pending_with_open_link')), 'preflight warns about the pending orders with an open link');

    $before = supcheckout_matrix_live_fingerprint();
    $run = supcheckout_matrix_wp('supcheckout takeover run --yes');
    supcheckout_cert_note('blocked run output: ' . $run->stdout . $run->stderr);
    supcheckout_cert_assert($run->return_code === CliCommands::BLOCKED && strpos($run->stdout . $run->stderr, 'blocked by preflight; nothing changed') !== false, '`run --yes` refuses with exit 2');
    $after = supcheckout_matrix_live_fingerprint();
    supcheckout_cert_assert($after === $before, 'the refused run changed no option, order, user, product or table: ' . wp_json_encode(array_merge(array_diff_assoc($before, $after), array_diff_assoc($after, $before))));
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::IDLE && get_option(Keys::SETTINGS_OPTION, null) === null, 'the takeover is idle and no settings were copied');
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL), 'the official plugin stays active');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'check-payment-button-status') === 0, 'SUPCheckout sent UPayments no request');
    supcheckout_matrix_assert_no_denied_provider_call();

    supcheckout_matrix_save('live-official.json', supcheckout_matrix_live_official_view());
    supcheckout_matrix_save('live-before-key.json', supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array()));
}

/**
 * How the active official plugin reads its settings, for the before/after comparison of a
 * change of mind.
 *
 * @return array<string, mixed>
 */
function supcheckout_matrix_live_official_view() {
    $gateways = WC()->payment_gateways()->payment_gateways();
    supcheckout_cert_assert(isset($gateways['upayments']) && strpos(get_class($gateways['upayments']), 'Simplixi') === false && !isset($gateways['supcheckout']), 'the real official plugin serves the upayments gateway');
    $read = array();
    foreach (array_diff(array_keys(supcheckout_matrix_live_settings()), array_keys(SUPCHECKOUT_MATRIX_LIVE_NORMALIZED)) as $name) {
        $read[$name] = $gateways['upayments']->get_option($name);
    }
    supcheckout_matrix_admin_screen(SUPCHECKOUT_MATRIX_LIVE_SCREEN, 'UPayments settings, official plugin', supcheckout_matrix_admin_cookies());
    return array('settings' => $read, 'available' => $gateways['upayments']->is_available(), 'offered' => supcheckout_matrix_offered_methods());
}

/**
 * Step 2: the administrator deactivated the official plugin; no Secret Key is saved yet.
 *
 * @return void
 */
function supcheckout_matrix_live_no_key() {
    $manifest = supcheckout_matrix_manifest();
    supcheckout_matrix_flush();
    supcheckout_cert_assert(!is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && defined('SUPCHECKOUT_VERSION') && TakeoverState::get()['status'] === TakeoverState::IDLE, 'SUPCheckout boots in full and the takeover is idle');
    $gateways = WC()->payment_gateways()->payment_gateways();
    supcheckout_cert_assert(isset($gateways['upayments']) && $gateways['upayments'] instanceof \Simplixi\SUPCheckout\Gateway\Gateway && !isset($gateways['supcheckout']), 'SUPCheckout serves the gateway under its old name');
    supcheckout_cert_assert(supcheckout_matrix_live_stored()['settings'] === supcheckout_matrix_live_settings(), 'the stored settings are untouched');

    supcheckout_cert_assert(!in_array('upayments', supcheckout_matrix_offered_methods(), true), 'checkout does not offer UPayments: live mode without a Secret Key');
    supcheckout_cert_assert(supcheckout_matrix_http('')['code'] === 200, 'the storefront opens');
    $cookie = supcheckout_matrix_admin_cookies();
    foreach (array('plugins.php' => 'Plugins', SUPCHECKOUT_MATRIX_LIVE_SCREEN => 'UPayments settings') as $screen => $where) {
        $notices = supcheckout_matrix_admin_screen($screen, $where, $cookie)['notices'];
        supcheckout_cert_assert(count(preg_grep('/^UPayments payments are blocked\. .*no Secret Key \(HMAC\) is saved/', $notices)) === 1, 'the screen "' . $where . '" names the missing Secret Key');
    }
    supcheckout_matrix_admin_screen('admin.php?page=wc-orders&action=edit&id=' . (int) $manifest['roles']['status_completed'], 'an old order', $cookie);

    $before = supcheckout_matrix_load('live-before-key.json');
    $now = supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array());
    supcheckout_cert_assert($now['orders'] === $before['orders'], 'all ' . count($manifest['orders']) . ' old orders are as the official plugin left them');
    supcheckout_cert_assert(wc_get_payment_gateway_by_order((int) $manifest['roles']['status_completed']) === $gateways['upayments'], 'an old order belongs to SUPCheckout\'s gateway');

    // A payment completes while no key is saved: UPayments notifies the store once, and the
    // customer returns.
    $pending = supcheckout_matrix_live_pending();
    $notified = supcheckout_matrix_live_callback($pending, SUPCHECKOUT_MATRIX_LIVE_TRACK);
    supcheckout_cert_assert($notified['code'] === 200, 'the old callback route answers the notification');
    $returned = supcheckout_matrix_live_callback($pending, SUPCHECKOUT_MATRIX_LIVE_TRACK, '&page=success');
    supcheckout_cert_assert($returned['code'] === 302 && strpos($returned['location'], 'upayments_verification=pending') !== false, 'the customer returns to a "still checking" page: ' . $returned['location']);
    $pending = supcheckout_matrix_live_pending();
    supcheckout_cert_assert($pending->get_status() === 'pending' && !$pending->is_paid() && $pending->get_transaction_id() === '', 'nothing is decided about the order without a verified answer');
    supcheckout_cert_assert($pending->get_meta('_simplixpay_upayments_unverified_track_v1') === SUPCHECKOUT_MATRIX_LIVE_TRACK, 'the notification is kept on the order for a later check');

    // The hourly check and WooCommerce's unpaid-order job both come before the key.
    do_action(ReconciliationSweep::HOOK);
    $pending = supcheckout_matrix_live_pending();
    supcheckout_cert_assert($pending->get_meta('_supcheckout_sweep_checked_at_v1') === '', 'an hourly check without a key does not count as a check of the order');
    supcheckout_matrix_live_assert_held($pending->get_id());
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, 'get-payment-status/' . SUPCHECKOUT_MATRIX_LIVE_TRACK) === 0, 'no unsigned request was sent');
    supcheckout_matrix_assert_no_denied_provider_call();
}

/**
 * WooCommerce's own unpaid-order job, twice, an hour after the order was last changed. A
 * second order without a notification shows that the job did cancel.
 *
 * @param int $order_id Order whose notification got no answer.
 * @return void
 */
function supcheckout_matrix_live_assert_held($order_id) {
    global $wpdb;
    supcheckout_cert_assert(get_option('woocommerce_manage_stock') === 'yes' && (int) get_option('woocommerce_hold_stock_minutes', 60) === 60, 'WooCommerce cancels unpaid orders after 60 minutes');
    $other = supcheckout_matrix_live_checkout_order('matrix-never-notified');
    foreach (array('first', 'second') as $time) {
        foreach (array($order_id, $other->get_id()) as $id) {
            $wpdb->update($wpdb->prefix . 'wc_orders', array('date_updated_gmt' => gmdate('Y-m-d H:i:s', time() - 61 * MINUTE_IN_SECONDS)), array('id' => $id));
        }
        supcheckout_matrix_flush();
        wc_cancel_unpaid_orders();
        supcheckout_matrix_flush();
        supcheckout_cert_assert(wc_get_order($order_id)->get_status() === 'pending', 'WooCommerce keeps the order whose notification got no answer, ' . $time . ' time');
        supcheckout_cert_assert(wc_get_order($other->get_id())->get_status() === 'cancelled', 'the same job cancelled an unpaid order without a notification');
    }
    $other->delete(true);
    $held = 0;
    foreach (wc_get_order_notes(array('order_id' => $order_id)) as $note) {
        supcheckout_cert_note('ADMIN SEES (order note): ' . $note->content);
        $held += strpos($note->content, 'could not check it with UPayments yet') !== false ? 1 : 0;
    }
    supcheckout_cert_assert($held === 1, 'one order note says why the order is still pending');
}

/**
 * @param string $requested Provider order ID of its payment attempt.
 * @return WC_Order A pending UPayments order from checkout. The caller deletes it.
 */
function supcheckout_matrix_live_checkout_order($requested) {
    $order = wc_create_order(array('created_via' => 'checkout', 'status' => 'pending'));
    $fee = new WC_Order_Item_Fee();
    $fee->set_name('Matrix');
    $fee->set_total('5.000');
    $order->add_item($fee);
    $order->set_currency('KWD');
    $order->set_payment_method('upayments');
    $order->calculate_totals(false);
    $order->update_meta_data('UPayments_order_id', md5($requested));
    $order->save();
    return $order;
}

/**
 * The same with a wrong API key: UPayments answers the check of the notification with a plain
 * HTTP 401, and with the payment once the key is right.
 *
 * @return void
 */
function supcheckout_matrix_live_wrong_api_key() {
    $track = 'matrix-wrong-key-track';
    $route = 'get-payment-status/' . $track;
    $order = supcheckout_matrix_live_checkout_order('matrix-wrong-key');
    $id = $order->get_id();
    supcheckout_matrix_fixtures(array($route => array('code' => 401, 'body' => '{"status":false,"message":"Unauthenticated."}')));
    supcheckout_cert_assert(supcheckout_matrix_live_callback($order, $track)['code'] === 200, 'the notification is answered although UPayments refuses the API key');
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_CALLS, $route) === 1, 'UPayments was asked once and refused the key');
    supcheckout_matrix_flush();
    // The few re-checks after a refusal end within minutes, long before the unpaid-order job.
    wp_clear_scheduled_hook(Keys::cron_hook('simplixpay_upayments_reconcile_order'), array($id));
    supcheckout_matrix_live_assert_held($id);

    supcheckout_matrix_fixtures(array($route => supcheckout_matrix_captured_status(wc_get_order($id), $track, 'matrix-wrong-key-pay')));
    do_action(ReconciliationSweep::HOOK, 'credentials');
    supcheckout_matrix_flush();
    $paid = wc_get_order($id);
    supcheckout_cert_assert($paid->is_paid() && $paid->get_transaction_id() === 'matrix-wrong-key-pay' && supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_PAYMENT_COMPLETE, (string) $id) === 1, 'with the right key the check paid the order exactly once: ' . $paid->get_status());
    $paid->delete(true);
}

/**
 * Step 3: only the Secret Key is entered in the WooCommerce settings form and saved.
 *
 * @return void
 */
function supcheckout_matrix_live_save_key() {
    $cookie = supcheckout_matrix_admin_cookies();
    $form = supcheckout_matrix_settings_form(supcheckout_matrix_admin_screen(SUPCHECKOUT_MATRIX_LIVE_SCREEN, 'UPayments settings', $cookie)['html']);
    $prefix = 'woocommerce_upayments_';
    supcheckout_cert_assert(supcheckout_matrix_form_value($form, $prefix . 'api_key') === '' && supcheckout_matrix_form_value($form, $prefix . 'hmac_signature_key') === '', 'the form shows neither key; both fields are empty');
    supcheckout_cert_assert((string) supcheckout_matrix_form_value($form, '_wpnonce') !== '', 'the form carries the WooCommerce settings nonce');
    $form[] = array($prefix . 'hmac_signature_key', SUPCHECKOUT_MATRIX_HMAC_SECRET);
    $form[] = array('save', 'Save changes');
    $body = implode('&', array_map(static function ($field) {
        return urlencode($field[0]) . '=' . urlencode($field[1]);
    }, $form));

    // The save schedules a check a minute later; WP-Cron may run it before the next phase.
    supcheckout_matrix_fixtures(array('get-payment-status/' . SUPCHECKOUT_MATRIX_LIVE_TRACK => supcheckout_matrix_captured_status(supcheckout_matrix_live_pending(), SUPCHECKOUT_MATRIX_LIVE_TRACK, 'matrix-no-key-pay')));
    $before = supcheckout_matrix_live_stored();
    supcheckout_cert_assert(as_next_scheduled_action(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout') === false, 'no check is waiting for a key yet');
    $saved_at = time();
    $saved = supcheckout_matrix_admin_screen(SUPCHECKOUT_MATRIX_LIVE_SCREEN, 'UPayments settings, saved', $cookie, $body);
    $checks = as_get_scheduled_actions(array('hook' => ReconciliationSweep::HOOK, 'args' => array('credentials'), 'group' => 'supcheckout'));
    supcheckout_cert_assert(count($checks) === 1, 'the save scheduled exactly one check of the open orders');
    $due = reset($checks)->get_schedule()->get_date()->getTimestamp();
    supcheckout_cert_assert($due >= $saved_at + 60 && $due <= time() + 60, 'it is due a minute after the save');
    supcheckout_cert_assert(in_array('Your settings have been saved.', $saved['notices'], true), 'WooCommerce says the settings are saved');
    $after = supcheckout_matrix_live_stored();
    foreach (array_keys($before['settings'] + $after['settings']) as $name) {
        if (!array_key_exists($name, $before['settings']) || !array_key_exists($name, $after['settings']) || $before['settings'][$name] !== $after['settings'][$name]) {
            supcheckout_cert_note('changed by the save: ' . $name . ($name === 'hmac_signature_key' ? ' (added)' : ': ' . wp_json_encode($before['settings'][$name] ?? null) . ' -> ' . wp_json_encode($after['settings'][$name] ?? null)));
        }
    }
    supcheckout_cert_assert($after['raw'] === serialize(supcheckout_matrix_live_expected()), 'beside the Secret Key only the listed settings changed; the API key and every other setting are the same bytes');
    foreach (array('plugins.php' => 'Plugins', SUPCHECKOUT_MATRIX_LIVE_SCREEN => 'UPayments settings') as $screen => $where) {
        supcheckout_cert_assert(preg_grep('/^UPayments payments are blocked/', supcheckout_matrix_admin_screen($screen, $where, $cookie)['notices']) === array(), 'the screen "' . $where . '" no longer says that payments are blocked');
    }
    supcheckout_cert_assert(in_array('upayments', supcheckout_matrix_offered_methods(), true), 'checkout offers UPayments again');
}

/**
 * Step 3, in a process that started with the key saved: the check that the save scheduled
 * finds the payment whose notification came without a key, although an hourly check ran in
 * between, and a new order is charged.
 *
 * @return void
 */
function supcheckout_matrix_live_key_saved() {
    supcheckout_cert_assert(has_action(ReconciliationSweep::HOOK) !== false, 'the hourly check is registered');
    do_action(ReconciliationSweep::HOOK, 'credentials');
    $paid = supcheckout_matrix_live_pending();
    supcheckout_cert_assert($paid->is_paid() && $paid->get_transaction_id() === 'matrix-no-key-pay', 'the check after the save paid the order whose notification came without a key: ' . $paid->get_status());
    supcheckout_cert_assert(supcheckout_matrix_counter(SUPCHECKOUT_MATRIX_PAYMENT_COMPLETE, (string) $paid->get_id()) === 1, 'it was paid exactly once');
    supcheckout_matrix_live_wrong_api_key();
    supcheckout_matrix_live_first_charge();
}

/**
 * A new order under the old names, with a signed Charge to the live API.
 *
 * @return void
 */
function supcheckout_matrix_live_first_charge() {
    $manifest = supcheckout_matrix_manifest();
    $request = null;
    $order_id = supcheckout_matrix_place_new_order($manifest, 'upayments', $request);
    supcheckout_cert_assert($request['url'] === 'https://apiv2api.upayments.com/api/v1/charge', 'the Charge goes to the live API: ' . $request['url']);
    $timestamp = (string) ($request['headers'][RequestSigner::HEADER_TIMESTAMP] ?? '');
    $signature = base64_encode(hash_hmac('sha256', $timestamp . 'POST' . 'charge' . $request['body'], SUPCHECKOUT_MATRIX_HMAC_SECRET, true));
    supcheckout_cert_assert(abs(time() - (int) $timestamp) < 60 && ($request['headers'][RequestSigner::HEADER_SIGNATURE] ?? '') === $signature, 'the Charge is signed with the saved Secret Key');
    supcheckout_matrix_assert_no_denied_provider_call();

    $manifest['orders'][] = $order_id;
    update_option(SUPCHECKOUT_MATRIX_MANIFEST, $manifest, false);
    // The store the switch starts from: rolled_back compares with this one byte for byte.
    supcheckout_matrix_save('snapshot-pre-switch.json', supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array()));
}

/**
 * Step 5: a change of mind before the switch. The official plugin is active again.
 *
 * @return void
 */
function supcheckout_matrix_live_reactivated() {
    supcheckout_cert_assert(is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && !defined('SUPCHECKOUT_VERSION'), 'the official plugin is active again and SUPCheckout paused');
    supcheckout_cert_assert(supcheckout_matrix_live_stored()['raw'] === serialize(supcheckout_matrix_live_expected()), 'activating it changed no setting; the added key is still stored');
    $before = supcheckout_matrix_load('live-official.json');
    $now = json_decode((string) wp_json_encode(supcheckout_matrix_live_official_view()), true);
    supcheckout_cert_assert($now === $before && $now['available'] === true, 'the official plugin reads the same settings and is available as before: ' . wp_json_encode(array('available' => $now['available'], 'offered' => $now['offered'])));
    supcheckout_cert_assert(TakeoverState::get()['status'] === TakeoverState::IDLE, 'the takeover is still idle');
}

/**
 * Step 4, before `run --yes`: the official plugin is inactive again and nothing blocks.
 *
 * @return void
 */
function supcheckout_matrix_live_ready() {
    supcheckout_cert_assert(!is_plugin_active(SUPCHECKOUT_MATRIX_OFFICIAL) && defined('SUPCHECKOUT_VERSION'), 'SUPCheckout runs the store');
    $report = supcheckout_matrix_wp_json('supcheckout takeover preflight --format=json');
    supcheckout_cert_note('preflight: ' . supcheckout_matrix_wp('supcheckout takeover preflight')->stdout);
    supcheckout_cert_assert($report['blocking'] === array(), 'nothing blocks the switch: ' . wp_json_encode($report['blocking']));
}

/**
 * Step 6, after rolled_back: beside the Secret Key and what the save normalized, the store
 * is the one the official plugin had before the key was saved.
 *
 * @return void
 */
function supcheckout_matrix_live_rolled_back() {
    $manifest = supcheckout_matrix_manifest();
    $before = supcheckout_matrix_load('live-before-key.json');
    $before['options'][SUPCHECKOUT_MATRIX_LIVE_SETTINGS] = serialize(supcheckout_matrix_live_expected());
    $after = supcheckout_matrix_snapshot($manifest['orders'], array((int) $manifest['user_id']), array());
    supcheckout_matrix_assert_restored($before, $after, array((int) $manifest['roles']['pending_open_link'], (int) $manifest['roles']['pending_no_key']));
    supcheckout_cert_assert(supcheckout_matrix_live_pending()->get_transaction_id() === 'matrix-no-key-pay', 'the order paid before the switch keeps its payment');
    $view = json_decode((string) wp_json_encode(supcheckout_matrix_live_official_view()), true);
    supcheckout_cert_assert($view === supcheckout_matrix_load('live-official.json'), 'the official plugin reads its old settings and is available as before the switch');
}
