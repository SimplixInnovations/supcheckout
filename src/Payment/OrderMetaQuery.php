<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

/**
 * Meta conditions for wc_get_orders() on both WooCommerce order storages.
 *
 * WooCommerce reads a meta_query argument only with HPOS. The legacy post storage ignores
 * it (and warns), so there the conditions travel under their own argument and a filter
 * adds them to the storage's own query. A call site passes both arguments:
 *
 *     'meta_query' => OrderMetaQuery::hpos($conditions),
 *     OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($conditions),
 */
final class OrderMetaQuery {
    public const POSTS_ARG = 'supcheckout_meta_query';

    /**
     * @param array<mixed> $conditions
     * @return array<mixed> The conditions with HPOS, else none.
     */
    public static function hpos(array $conditions) {
        return self::uses_hpos() ? $conditions : array();
    }

    /**
     * @param array<mixed> $conditions
     * @return array<mixed> The conditions on the legacy post storage, else none.
     */
    public static function posts(array $conditions) {
        if (self::uses_hpos()) {
            return array();
        }
        // The same callback again is a no-op in WordPress; it acts only on queries that
        // carry POSTS_ARG.
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', array(self::class, 'filter_posts_query'), 10, 2);
        return $conditions;
    }

    /**
     * Adds conditions to order query arguments that another caller will run.
     *
     * @param array<string,mixed> $args       wc_get_orders() arguments.
     * @param array<mixed>        $conditions One meta_query clause.
     * @return array<string,mixed>
     */
    public static function add_to(array $args, array $conditions) {
        $name = self::uses_hpos() ? 'meta_query' : self::POSTS_ARG;
        $existing = isset($args[$name]) && is_array($args[$name]) ? $args[$name] : array();
        $existing[] = $conditions;
        $args[$name] = $name === self::POSTS_ARG ? self::posts($existing) : $existing;
        return $args;
    }

    /**
     * @param mixed $query      WP_Query arguments of the legacy order storage.
     * @param mixed $query_vars The wc_get_orders() arguments.
     * @return mixed
     */
    public static function filter_posts_query($query, $query_vars) {
        if (!is_array($query) || !is_array($query_vars)
            || empty($query_vars[self::POSTS_ARG]) || !is_array($query_vars[self::POSTS_ARG])
        ) {
            return $query;
        }
        $existing = isset($query['meta_query']) && is_array($query['meta_query']) ? $query['meta_query'] : array();
        $query['meta_query'] = $existing === array()
            ? $query_vars[self::POSTS_ARG]
            : array('relation' => 'AND', $existing, $query_vars[self::POSTS_ARG]);
        return $query;
    }

    private static function uses_hpos() {
        return class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    private function __construct() {}
}
