<?php

namespace Simplixi\SUPCheckout\Privacy;

use Simplixi\SUPCheckout\Payment\AttemptPlan;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Subscription\RenewalCardBaseline;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;
use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * WordPress' personal data exporter and eraser (Tools > Export / Erase Personal Data) for
 * what SUPCheckout itself stores about a shopper:
 *
 * - the UPayments customer token record in the user's profile (H12 provenance, one per
 *   site and credential scope), under its legacy and SUPCheckout names;
 * - the UPayments card token and customer token kept on each order;
 * - erased only: the payment-session identifiers an order keeps for up to 48 hours to find
 *   a payment whose callback was lost (Payment\ChargeLookup), and the keyed card digests of
 *   an unfinished payment (Subscription\RenewalCardBaseline, Payment\AttemptPlan), and the
 *   times of the shopper's payments with a customer token that are older than a week;
 * - read-only: the customer token another plugin saved in the user profile
 *   (Keys::official_only()['user_meta']; the UPayments plugin writes it). The key is not
 *   namespaced, so the token is labelled as the UPayments plugin's data only when the store
 *   shows other evidence of that plugin, and neutrally otherwise. It is exported and never
 *   erased: the eraser reports it as kept.
 *
 * Tokens are exported masked. The eraser keeps what an active (or paused) subscription
 * still needs to renew, and the order's UPayments payment references (the payment record
 * of the order), and reports why. WooCommerce's own customer and order data, payment
 * tokens included, are left to WooCommerce's exporters and erasers. Saved-card display
 * data is cached only in the WooCommerce session, never stored by SUPCheckout.
 */
final class PersonalData {
    /** Exporter and eraser ID. */
    public const ID = 'supcheckout';
    /** Export group. */
    public const GROUP_ID = 'supcheckout-upayments';
    /** Orders per page (WooCommerce's own exporter uses 10). */
    public const PAGE_SIZE = 10;
    /** Pages the eraser reads to find an active subscription before it fails closed. */
    public const MAX_SCAN_PAGES = 100;

    /** Order meta that holds a provider token (legacy names; both names are handled). */
    private const ORDER_TOKENS = array('_upay_credit_card_token', '_upay_customer_unique_token');
    /** Order meta that is the order's UPayments payment record (legacy names). */
    private const PAYMENT_REFERENCES = array(
        'UPayments_order_id', 'UPayments_TrackID', 'UPayments_PaymentID', 'UPayments_TranID',
        'UPayments_Ref', 'UPayments_reference', 'UPayments_InvoiceID', 'UPayments_Auth',
    );

    /** @return void */
    public static function register() {
        add_filter('wp_privacy_personal_data_exporters', array(self::class, 'add_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array(self::class, 'add_eraser'));
    }

    /**
     * @param mixed $exporters Registered exporters.
     * @return array<string, mixed>
     */
    public static function add_exporter($exporters) {
        $exporters = is_array($exporters) ? $exporters : array();
        $exporters[self::ID] = array(
            'exporter_friendly_name' => __('UPayments payment tokens (SUPCheckout)', 'supcheckout'),
            'callback' => array(self::class, 'export'),
        );
        return $exporters;
    }

    /**
     * @param mixed $erasers Registered erasers.
     * @return array<string, mixed>
     */
    public static function add_eraser($erasers) {
        $erasers = is_array($erasers) ? $erasers : array();
        $erasers[self::ID] = array(
            'eraser_friendly_name' => __('UPayments payment tokens (SUPCheckout)', 'supcheckout'),
            'callback' => array(self::class, 'erase'),
        );
        return $erasers;
    }

    /**
     * @param string $email Email address.
     * @param int    $page  1-based page.
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public static function export($email, $page = 1) {
        return self::export_with(new WordPressPersonalDataStore(), $email, $page);
    }

    /**
     * @param string $email Email address.
     * @param int    $page  1-based page.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public static function erase($email, $page = 1) {
        return self::erase_with(new WordPressPersonalDataStore(), $email, $page);
    }

    /**
     * When a customer-token record was saved, in UTC. CustomerTokenIdentity stores time(), an
     * int; a numeric string is accepted too. Anything else gives ''.
     *
     * @param mixed $timestamp Stored established_at_gmt.
     * @return string
     */
    public static function saved_on($timestamp) {
        if (is_string($timestamp) && preg_match('/^[0-9]{1,12}$/', $timestamp) === 1) {
            $timestamp = (int) $timestamp;
        }
        if (!is_int($timestamp) || $timestamp <= 0) {
            return '';
        }
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * @param PersonalDataStore $store Store.
     * @param string            $email Email address.
     * @param int               $page  1-based page.
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public static function export_with(PersonalDataStore $store, $email, $page) {
        $page = max(1, (int) $page);
        $user_id = $store->user_id_for_email((string) $email);
        $data = array();
        if ($page === 1 && $user_id !== null) {
            foreach (self::token_records($store, $user_id) as $index => $record) {
                $data[] = self::item('supcheckout-customer-token-' . ($index + 1), array(
                    __('UPayments customer token', 'supcheckout') => self::mask(isset($record['token']) ? $record['token'] : ''),
                    __('Saved on (UTC)', 'supcheckout') => self::saved_on(isset($record['established_at_gmt']) ? $record['established_at_gmt'] : null),
                ));
            }
            $official = self::official_customer_token($store, $user_id);
            if ($official !== '') {
                $data[] = $store->official_plugin_evidence()
                    ? self::item('supcheckout-upayments-plugin-customer-token', array(
                        __('UPayments customer token', 'supcheckout') => self::mask($official),
                        __('Saved by', 'supcheckout') => __('The UPayments plugin. SUPCheckout only reads it; an administrator or the UPayments plugin removes it.', 'supcheckout'),
                    ))
                    : self::item('supcheckout-profile-customer-token', array(
                        __('Customer token', 'supcheckout') => self::mask($official),
                        __('Saved by', 'supcheckout') => __('Not SUPCheckout (user profile field customer_unique_token). SUPCheckout only reads it; an administrator or the plugin that saved it removes it.', 'supcheckout'),
                    ));
            }
        }
        $ids = $store->order_ids((string) $email, $user_id, $page, self::PAGE_SIZE);
        foreach ($ids as $order_id) {
            $order = $store->order($order_id);
            if ($order === null) {
                continue;
            }
            $card = self::order_value($order, '_upay_credit_card_token');
            $customer = self::order_value($order, '_upay_customer_unique_token');
            if ($card === '' && $customer === '') {
                continue;
            }
            $fields = array(__('Order', 'supcheckout') => (string) $order->get_order_number());
            if ($customer !== '') {
                $fields[__('UPayments customer token', 'supcheckout')] = self::mask($customer);
            }
            if ($card !== '') {
                $fields[__('UPayments card token', 'supcheckout')] = self::mask($card);
            }
            $data[] = self::item('supcheckout-order-' . (int) $order->get_id(), $fields);
        }
        return array('data' => $data, 'done' => count($ids) < self::PAGE_SIZE);
    }

    /**
     * @param PersonalDataStore $store Store.
     * @param string            $email Email address.
     * @param int               $page  1-based page.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public static function erase_with(PersonalDataStore $store, $email, $page) {
        $page = max(1, (int) $page);
        $user_id = $store->user_id_for_email((string) $email);
        $result = array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);

        if ($page === 1 && $user_id !== null && self::token_record_keys($store, $user_id) !== array()) {
            $result = self::erase_token_records($store, (string) $email, $user_id, $result);
        }
        if ($page === 1 && $user_id !== null && self::official_customer_token($store, $user_id) !== '') {
            $result['items_retained'] = true;
            $result['messages'][] = $store->official_plugin_evidence()
                ? __('Kept the UPayments customer token the UPayments plugin saved in the user profile: it is that plugin\'s data, so SUPCheckout does not erase it. An administrator or the UPayments plugin removes it.', 'supcheckout')
                : __('Kept the customer token in the user profile field customer_unique_token: SUPCheckout did not save it, so it does not erase it. An administrator or the plugin that saved it removes it.', 'supcheckout');
        }

        $ids = $store->order_ids((string) $email, $user_id, $page, self::PAGE_SIZE);
        foreach ($ids as $order_id) {
            $order = $store->order($order_id);
            if ($order !== null) {
                $result = self::erase_order($order, $result);
            }
        }
        $result['done'] = count($ids) < self::PAGE_SIZE;
        return $result['done'] && $user_id !== null ? self::erase_payment_times($store, $user_id, $result) : $result;
    }

    /**
     * When this shopper paid with the customer token: one bounded batch of orders per request,
     * after the shopper's own orders. The orders can belong to somebody else; nothing else on
     * them is touched, though saving has WooCommerce's usual effects (modified date, update hook).
     * Recent times stay, because an open card check can still need them. A search that fails is
     * reported, never read as "nothing left".
     *
     * @param PersonalDataStore    $store   Store.
     * @param int                  $user_id The shopper's account.
     * @param array<string, mixed> $result  Result so far.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    private static function erase_payment_times(PersonalDataStore $store, $user_id, array $result) {
        $ids = $store->charged_order_ids($user_id, true, self::PAGE_SIZE);
        foreach ($ids ?? array() as $order_id) {
            $order = $store->order($order_id);
            if ($order !== null && RenewalCardBaseline::forget_old_charges($order, $user_id)) {
                $order->save();
                $result['items_removed'] = true;
            }
        }
        // WordPress asks for the next page until it is done, so a batch that did not change
        // anything has to end it.
        $left = $ids === null || $ids === array() ? $ids : $store->charged_order_ids($user_id, true, self::PAGE_SIZE);
        if ($left !== null && $left !== array() && $left !== $ids) {
            $result['done'] = false;
            return $result;
        }
        $recent = $store->charged_order_ids($user_id, false, 1);
        if ($left !== array() || $recent === null) {
            $result['items_retained'] = true;
            $result['messages'][] = __('Could not remove every time of the shopper\'s UPayments payments. Run the erase tool again.', 'supcheckout');
        }
        if ($recent !== null && $recent !== array()) {
            $result['items_retained'] = true;
            $result['messages'][] = __('Kept the times of the shopper\'s UPayments payments in the last 7 days: an unfinished check of a renewal card may still need them. Run the erase tool again after 7 days to remove them.', 'supcheckout');
        }
        return $result;
    }

    /**
     * Masked for export: only the last four characters show.
     *
     * @param mixed $value Token.
     * @return string
     */
    public static function mask($value) {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        return strlen($value) < 8 ? '****' : '****' . substr($value, -4);
    }

    /**
     * @param PersonalDataStore    $store   Store.
     * @param string               $email   Email.
     * @param int                  $user_id User.
     * @param array<string, mixed> $result  Result so far.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    private static function erase_token_records(PersonalDataStore $store, $email, $user_id, array $result) {
        $needed = self::active_subscription_order($store, $email, $user_id);
        if ($needed === false) {
            $result['items_retained'] = true;
            $result['messages'][] = __('Kept the UPayments customer token in the user profile: SUPCheckout could not confirm that no active subscription needs it. Run the erase again, or cancel the subscriptions first.', 'supcheckout');
            return $result;
        }
        if ($needed !== null) {
            $result['items_retained'] = true;
            $result['messages'][] = sprintf(
                /* translators: %s: order number of the subscription. */
                __('Kept the UPayments customer token in the user profile: the active subscription in order #%s needs it to renew.', 'supcheckout'),
                $needed
            );
            return $result;
        }
        foreach (self::token_record_keys($store, $user_id) as $key) {
            if ($store->delete_user_meta($user_id, $key)) {
                $result['items_removed'] = true;
            }
        }
        return $result;
    }

    /**
     * @param object               $order  Order.
     * @param array<string, mixed> $result Result so far.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    private static function erase_order($order, array $result) {
        $number = (string) $order->get_order_number();
        // Payment-session identifiers kept for up to 48 hours to find a lost callback.
        if (ChargeLookup::forget($order)) {
            $order->save();
            $result['items_removed'] = true;
        }
        // Digests that compare saved cards; an unfinished card check then ends as "Card needed".
        foreach (array(RenewalCardBaseline::META, AttemptPlan::META) as $digests) {
            if ($order->get_meta($digests) !== '') {
                $order->delete_meta_data($digests);
                $order->save();
                $result['items_removed'] = true;
            }
        }
        $has_tokens = self::order_value($order, '_upay_credit_card_token') !== '' || self::order_value($order, '_upay_customer_unique_token') !== '';
        if ($has_tokens && self::is_active_subscription($order)) {
            $result['items_retained'] = true;
            $result['messages'][] = sprintf(
                /* translators: %s: order number. */
                __('Kept the UPayments card and customer tokens of order #%s: its subscription is active and needs them to renew.', 'supcheckout'),
                $number
            );
        } elseif ($has_tokens) {
            foreach (self::ORDER_TOKENS as $legacy) {
                foreach (Keys::meta_names($legacy) as $name) {
                    $order->delete_meta_data($name);
                }
            }
            $order->save();
            $result['items_removed'] = true;
        }
        if (self::has_payment_references($order)) {
            $result['items_retained'] = true;
            $result['messages'][] = sprintf(
                /* translators: %s: order number. */
                __('Kept the UPayments payment references of order #%s: they are the payment record of the order.', 'supcheckout'),
                $number
            );
        }
        return $result;
    }

    /**
     * The order number of an active subscription of this customer, null when there is
     * none, or false when the scan could not finish (the caller keeps the token).
     *
     * @param PersonalDataStore $store   Store.
     * @param string            $email   Email.
     * @param int               $user_id User.
     * @return string|null|false
     */
    private static function active_subscription_order(PersonalDataStore $store, $email, $user_id) {
        for ($page = 1; $page <= self::MAX_SCAN_PAGES; $page++) {
            $ids = $store->order_ids($email, $user_id, $page, self::PAGE_SIZE);
            foreach ($ids as $order_id) {
                $order = $store->order($order_id);
                if ($order !== null && self::is_active_subscription($order)) {
                    return (string) $order->get_order_number();
                }
            }
            if (count($ids) < self::PAGE_SIZE) {
                return null;
            }
        }
        return false;
    }

    /**
     * A subscription's parent order (a recurring plan, not a renewal) that is not
     * cancelled: renewals read its tokens. Paused counts, since it can resume; an empty
     * status is active (historical orders).
     *
     * @param object $order Order.
     * @return bool
     */
    private static function is_active_subscription($order) {
        $plan = self::order_value($order, '_upay_subscription_plan');
        if ($plan === '' || $plan === 'one_time') {
            return false;
        }
        if (self::order_value($order, 'UPayments_AutoDeduction') === 'yes') {
            return false;
        }
        // Without a renewal card (A1-08) there is nothing the tokens could renew.
        return self::order_value($order, '_upay_subscription_status') !== 'cancelled' && !RenewalCardCapture::needs_card($order);
    }

    /**
     * @param object $order Order.
     * @return bool
     */
    private static function has_payment_references($order) {
        foreach (self::PAYMENT_REFERENCES as $legacy) {
            if (self::order_value($order, $legacy) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * The value under the SUPCheckout name, else the legacy name.
     *
     * @param object $order  Order.
     * @param string $legacy Legacy meta key.
     * @return string
     */
    private static function order_value($order, $legacy) {
        foreach (Keys::meta_names($legacy) as $name) {
            $value = $order->get_meta($name, true);
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }
        return '';
    }

    /**
     * The customer token another plugin saved in the user profile (not SUPCheckout's user
     * meta, Keys::official_only()['user_meta']), or ''. Read only.
     *
     * @param PersonalDataStore $store   Store.
     * @param int               $user_id User.
     * @return string
     */
    private static function official_customer_token(PersonalDataStore $store, $user_id) {
        $meta = $store->user_meta($user_id);
        foreach (Keys::official_only()['user_meta'] as $key) {
            foreach (isset($meta[$key]) && is_array($meta[$key]) ? $meta[$key] : array() as $value) {
                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }
        }
        return '';
    }

    /**
     * This site's customer token record keys, under either name.
     *
     * @param PersonalDataStore $store   Store.
     * @param int               $user_id User.
     * @return list<string>
     */
    private static function token_record_keys(PersonalDataStore $store, $user_id) {
        $prefixes = array();
        // The H12 provenance prefix (CustomerTokenIdentity::PROVENANCE_PREFIX) and its copy.
        foreach (Keys::user_meta_prefixes() as $legacy => $new) {
            $prefixes[] = $legacy . (int) $store->blog_id() . '_';
            $prefixes[] = $new . (int) $store->blog_id() . '_';
        }
        $keys = array();
        foreach (array_keys($store->user_meta($user_id)) as $key) {
            foreach ($prefixes as $prefix) {
                if (strpos((string) $key, $prefix) === 0) {
                    $keys[] = (string) $key;
                    break;
                }
            }
        }
        sort($keys);
        return $keys;
    }

    /**
     * This site's customer token records, one per scope (a legacy record and its
     * SUPCheckout copy with the same value count once).
     *
     * @param PersonalDataStore $store   Store.
     * @param int               $user_id User.
     * @return list<array<string, mixed>>
     */
    private static function token_records(PersonalDataStore $store, $user_id) {
        $meta = $store->user_meta($user_id);
        $records = array();
        foreach (self::token_record_keys($store, $user_id) as $key) {
            foreach (isset($meta[$key]) && is_array($meta[$key]) ? $meta[$key] : array() as $value) {
                if (is_array($value) && !in_array($value, $records, true)) {
                    $records[] = $value;
                }
            }
        }
        return $records;
    }

    /**
     * @param string                $item_id Item ID.
     * @param array<string, string> $fields  Name => value.
     * @return array<string, mixed>
     */
    private static function item($item_id, array $fields) {
        $data = array();
        foreach ($fields as $name => $value) {
            $data[] = array('name' => (string) $name, 'value' => (string) $value);
        }
        return array(
            'group_id' => self::GROUP_ID,
            'group_label' => __('UPayments (SUPCheckout)', 'supcheckout'),
            'group_description' => __('UPayments customer and card tokens for saved cards and subscriptions, on the shopper\'s orders and profile, whether or not SUPCheckout saved them. Shown masked.', 'supcheckout'),
            'item_id' => $item_id,
            'data' => $data,
        );
    }

    private function __construct() {}
}
