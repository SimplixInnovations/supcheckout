<?php
/**
 * How WooCommerce reads an order meta query, for test doubles of wc_get_orders().
 *
 * HPOS reads the meta_query argument. The legacy post storage ignores it (and warns) and
 * applies the filter woocommerce_order_data_store_cpt_get_orders_query to its own query.
 */

if (!function_exists('supcheckout_test_effective_meta_query')) {
    /**
     * @param array<string,mixed> $args      wc_get_orders() arguments.
     * @param list<callable>      $callbacks Callbacks on the legacy storage's query filter.
     * @param bool                $hpos      Whether orders are in WooCommerce's own tables.
     * @return array<mixed> The meta query the storage runs.
     */
    function supcheckout_test_effective_meta_query(array $args, array $callbacks, $hpos = false) {
        if ($hpos) {
            return isset($args['meta_query']) ? $args['meta_query'] : array();
        }
        $query = array('meta_query' => array());
        foreach ($callbacks as $callback) {
            $query = call_user_func($callback, $query, $args);
        }
        return $query['meta_query'];
    }

    /**
     * WP_Meta_Query semantics for '=', '<', '<=', '>=', EXISTS and NOT EXISTS, one key or a list of keys.
     *
     * @param array<string,list<mixed>> $meta  Meta rows by key.
     * @param array<mixed>              $query Meta query or clause.
     */
    function supcheckout_test_meta_matches(array $meta, array $query) {
        if (isset($query['key'])) {
            $compare = isset($query['compare']) ? $query['compare'] : '=';
            $rows = array();
            foreach ((array) $query['key'] as $key) {
                $rows = array_merge($rows, isset($meta[$key]) ? $meta[$key] : array());
            }
            if ($compare === 'EXISTS') { return $rows !== array(); }
            if ($compare === 'NOT EXISTS') { return $rows === array(); }
            if ($compare === '<' || $compare === '<=') {
                foreach ($rows as $row) {
                    if ($compare === '<' ? (float) $row < (float) $query['value'] : (float) $row <= (float) $query['value']) { return true; }
                }
                return false;
            }
            if ($compare === '>=') {
                foreach ($rows as $row) {
                    if ((float) $row >= (float) $query['value']) { return true; }
                }
                return false;
            }
            if ($compare !== '=') { throw new \LogicException('unsupported compare ' . $compare); }
            return in_array((string) $query['value'], array_map('strval', array_filter($rows, 'is_scalar')), true);
        }
        $or = isset($query['relation']) && $query['relation'] === 'OR';
        foreach (array_filter($query, 'is_array') as $clause) {
            if (supcheckout_test_meta_matches($meta, $clause) === $or) { return $or; }
        }
        return !$or;
    }
}
