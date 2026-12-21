<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

// WordPress.org readiness B3: the subscription product class is namespaced (it was the
// global WCProductCustomType). Declared only when WooCommerce's simple product exists.
if (!class_exists(__NAMESPACE__ . '\\ProductType', false) && class_exists('WC_Product_Simple')) {
    /**
     * Subscription product under the type a fresh install writes
     * (Keys::SUBSCRIPTION_PRODUCT_TYPE).
     */
    class ProductType extends \WC_Product_Simple {
        /** @return string */
        public function get_type() {
            return 'supcheckout_subscription';
        }
    }
}
