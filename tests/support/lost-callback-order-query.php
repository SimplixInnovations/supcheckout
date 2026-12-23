<?php

namespace Simplixi\SUPCheckout\Payment;

/**
 * wc_get_orders() for the hourly sweep over the orders of lost-callback-fixture.php. In this
 * namespace because tests/support/wordpress-migration-core.php owns the global name.
 *
 * Legacy order storage: the meta conditions arrive through WooCommerce's query filter.
 */
function wc_get_orders($args = array()) {
    $GLOBALS['supcheckout_test_order_queries'][] = $args;
    $meta_query = \supcheckout_test_effective_meta_query($args, array(array(OrderMetaQuery::class, 'filter_posts_query')), class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil', false));
    $found = array();
    // A named clause in orderby sorts by that clause's meta value.
    $name = isset($args['orderby']) && is_array($args['orderby']) ? key($args['orderby']) : null;
    // '>time' or 'from...to', as the sweep writes it.
    $date = isset($args['date_created']) ? (string) $args['date_created'] : '>0';
    list($from, $to) = strpos($date, '...') === false ? array((int) substr($date, 1) + 1, PHP_INT_MAX) : array_map('intval', explode('...', $date));
    foreach (\SUPCheckout_Test_Lost_Callback_Order::$saved as $id => $state) {
        $rows = array_map(static function ($value) { return array($value); }, $state['meta']);
        if ((isset($args['status']) && !in_array($state['status'], (array) $args['status'], true))
            || (isset($args['created_via']) && $args['created_via'] !== ($state['via'] ?? 'checkout'))
            || $state['created'] < $from || $state['created'] > $to
            || (isset($args['payment_method']) && !in_array($state['payment_method'], (array) $args['payment_method'], true))
            || ($meta_query !== array() && !\supcheckout_test_meta_matches($rows, $meta_query))
        ) {
            continue;
        }
        $found[$id] = $name === null ? $id : (int) $state['meta'][$meta_query[$name]['key']];
    }
    if ($name !== null && $args['orderby'][$name] === 'DESC') {
        arsort($found);
    } else {
        asort($found);
    }
    return array_slice(array_keys($found), 0, (int) $args['limit']);
}
