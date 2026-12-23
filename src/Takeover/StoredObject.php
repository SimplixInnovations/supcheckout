<?php

namespace Simplixi\SUPCheckout\Takeover;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Caching\WPCacheEngine;

defined('ABSPATH') || exit;

/**
 * Makes the next wc_get_order() / wc_get_product() read the database.
 *
 * With High-Performance Order Storage, WooCommerce keeps the order object itself for the rest
 * of the request. Up to WooCommerce 11.2 that copy shares its meta with the object a step just
 * changed, so a change whose save() was lost still looks done. forget() drops what WooCommerce
 * and WordPress hold for this one object, in this request and in a persistent object cache.
 * It runs no query. Call it after a save. OrderLock::acquire() calls forget_order(), because
 * another process may have changed the order while this one waited.
 */
final class StoredObject {
    /** WooCommerce's HPOS data caches (`woocommerce_hpos_datastore_caching_enabled`). */
    private const HPOS_GROUPS = array('orders_data', 'orders_meta');

    /**
     * @param object $object WooCommerce order or product.
     * @return void
     */
    public static function forget($object) {
        $id = method_exists($object, 'get_id') ? (int) $object->get_id() : 0;
        if ($object instanceof \WC_Product) {
            self::forget_rows($id, 'products');
        } else {
            self::forget_order($id);
        }
    }

    /**
     * @param int $id Order ID.
     * @return void
     */
    public static function forget_order($id) {
        $id = (int) $id;
        self::forget_rows($id, 'orders');
        if ($id <= 0 || !function_exists('wc_get_container') || !class_exists(OrderCache::class) || !class_exists(WPCacheEngine::class)) {
            return;
        }
        $container = wc_get_container();
        $container->get(OrderCache::class)->remove($id);
        foreach (self::HPOS_GROUPS as $hpos_group) {
            $container->get(WPCacheEngine::class)->delete_cached_object((string) $id, $hpos_group);
        }
    }

    /**
     * @param int    $id    Object ID.
     * @param string $group WooCommerce's cache group, `orders` or `products`.
     * @return void
     */
    private static function forget_rows($id, $group) {
        if ($id <= 0 || !function_exists('wp_cache_delete')) {
            return;
        }
        wp_cache_delete($id, 'posts');
        wp_cache_delete($id, 'post_meta');
        if (is_callable(array('WC_Data', 'generate_meta_cache_key'))) {
            wp_cache_delete(\WC_Data::generate_meta_cache_key($id, $group), $group);
        }
    }
}
