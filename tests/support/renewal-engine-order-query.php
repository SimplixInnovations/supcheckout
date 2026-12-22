<?php

namespace Simplixi\SUPCheckout\Subscription;

/**
 * Test double for wc_get_orders() as the renewal engine calls it: order IDs by one exact meta
 * value, read the way the legacy order storage reads it, or by the transaction ID. In the caller's namespace, so it wins
 * over the global double of the test bootstrap. Development-only; excluded from plugin
 * distribution.
 */
function wc_get_orders($args = array()) {
    $GLOBALS['supcheckout_test_order_queries'][] = $args;
    if (isset($args['transaction_id'])) {
        if (!empty($GLOBALS['supcheckout_test_order_search_fails'])) {
            return null;
        }
        return array_slice(array_keys(array_filter(\WC_Order::$saved, static function ($state) use ($args) {
            return $state['transaction'] === $args['transaction_id'] && $state['status'] !== 'trash';
        })), 0, $args['limit']);
    }
    $meta_query = \supcheckout_test_effective_meta_query($args, array(array(\Simplixi\SUPCheckout\Payment\OrderMetaQuery::class, 'filter_posts_query')));
    $found = array();
    foreach (\WC_Order::$saved as $id => $state) {
        if (\supcheckout_test_meta_matches(array_filter($state['meta']), $meta_query)) {
            $found[] = $id;
        }
    }
    return array_slice($found, 0, $args['limit']);
}
