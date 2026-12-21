<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

require_once __DIR__ . '/ProductType.php';

// WordPress.org readiness B3: products typed `custom_type` (official 3.1.1 and every store
// with legacy data) keep loading; their type term is never rewritten.
if (!class_exists(__NAMESPACE__ . '\\LegacyProductType', false) && class_exists(__NAMESPACE__ . '\\ProductType', false)) {
    /**
     * Subscription product under the historical type (Keys::SUBSCRIPTION_PRODUCT_TYPE_LEGACY).
     */
    class LegacyProductType extends ProductType {
        /** @return string */
        public function get_type() {
            return 'custom_type';
        }
    }
}
