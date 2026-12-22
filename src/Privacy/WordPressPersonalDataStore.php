<?php

namespace Simplixi\SUPCheckout\Privacy;

use Simplixi\SUPCheckout\Subscription\RenewalCardBaseline;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Preflight;

defined('ABSPATH') || exit;

/**
 * The WordPress and WooCommerce side of PersonalDataStore.
 */
final class WordPressPersonalDataStore implements PersonalDataStore {
    public function user_id_for_email($email) {
        $user = function_exists('get_user_by') ? get_user_by('email', (string) $email) : false;
        return $user instanceof \WP_User && $user->ID > 0 ? (int) $user->ID : null;
    }

    public function order_ids($email, $user_id, $page, $per_page) {
        if (!function_exists('wc_get_orders')) {
            return array();
        }
        // The same customer query as WooCommerce's own order exporter and eraser, limited to
        // the orders of this gateway: only they carry the UPayments tokens and references.
        $customer = array((string) $email);
        if ($user_id !== null) {
            $customer[] = (int) $user_id;
        }
        $ids = wc_get_orders(array(
            'customer' => $customer,
            'payment_method' => Keys::payment_method_query(),
            'type' => 'shop_order',
            'status' => 'any',
            'limit' => (int) $per_page,
            'page' => (int) $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'ids',
        ));
        return is_array($ids) ? array_values(array_map('intval', $ids)) : array();
    }

    public function charged_order_ids($user_id, $old, $limit) {
        if (!function_exists('wc_get_orders')) {
            return array();
        }
        return RenewalCardBaseline::charged_order_ids((int) $user_id, $old ? '<' : '>=', RenewalCardBaseline::needed_since(), (int) $limit) ?? array();
    }

    public function order($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : false;
        return is_object($order) ? $order : null;
    }

    public function user_meta($user_id) {
        $meta = get_user_meta((int) $user_id);
        if (!is_array($meta)) {
            return array();
        }
        $out = array();
        foreach ($meta as $key => $values) {
            $out[(string) $key] = is_array($values) ? array_values(array_map('maybe_unserialize', $values)) : array();
        }
        return $out;
    }

    public function delete_user_meta($user_id, $key) {
        return (bool) delete_user_meta((int) $user_id, (string) $key);
    }

    public function blog_id() {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }

    public function official_plugin_evidence() {
        return Preflight::official_evidence(Environment::from_wordpress());
    }
}
