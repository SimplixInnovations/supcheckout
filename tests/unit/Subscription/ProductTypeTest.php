<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * WordPress.org readiness B3: the subscription product classes are namespaced. The
 * retired global WCProductCustomType is never declared; ProductType carries the new type
 * (fresh installs) and LegacyProductType the historical `custom_type`.
 */
final class ProductTypeTest extends TestCase {
    private const PRODUCT_TYPE = 'Simplixi\\SUPCheckout\\Subscription\\ProductType';
    private const LEGACY_PRODUCT_TYPE = 'Simplixi\\SUPCheckout\\Subscription\\LegacyProductType';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_is_inert_when_woocommerce_simple_product_base_is_absent(): void {
        self::assertFalse(class_exists('WC_Product_Simple', false));

        require dirname(__DIR__, 3) . '/src/Subscription/ProductType.php';
        require dirname(__DIR__, 3) . '/src/Subscription/LegacyProductType.php';

        self::assertFalse(class_exists(self::PRODUCT_TYPE, false));
        self::assertFalse(class_exists(self::LEGACY_PRODUCT_TYPE, false));
        self::assertFalse(class_exists('WCProductCustomType', false));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_declares_namespaced_children_and_both_product_types_when_base_exists(): void {
        require dirname(__DIR__, 2) . '/fixtures/subscription-product-type-base.php';

        require dirname(__DIR__, 3) . '/src/Subscription/ProductType.php';
        require dirname(__DIR__, 3) . '/src/Subscription/LegacyProductType.php';

        self::assertTrue(class_exists(self::PRODUCT_TYPE, false));
        self::assertSame('WC_Product_Simple', (new ReflectionClass(self::PRODUCT_TYPE))->getParentClass()->getName());
        self::assertSame(self::PRODUCT_TYPE, (new ReflectionClass(self::LEGACY_PRODUCT_TYPE))->getParentClass()->getName());
        self::assertSame('supcheckout_subscription', (new \Simplixi\SUPCheckout\Subscription\ProductType())->get_type());
        self::assertSame('custom_type', (new \Simplixi\SUPCheckout\Subscription\LegacyProductType())->get_type());
        self::assertFalse(class_exists('WCProductCustomType', false), 'no global class is declared');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_coexists_with_a_preexisting_global_compatibility_class(): void {
        require dirname(__DIR__, 2) . '/fixtures/subscription-product-type-base.php';
        require dirname(__DIR__, 2) . '/fixtures/subscription-product-type-existing.php';

        require dirname(__DIR__, 3) . '/src/Subscription/ProductType.php';
        require dirname(__DIR__, 3) . '/src/Subscription/LegacyProductType.php';

        self::assertSame('existing_type', (new \WCProductCustomType())->get_type(), 'another plugin\'s global class is left alone');
        self::assertSame('custom_type', (new \Simplixi\SUPCheckout\Subscription\LegacyProductType())->get_type());
    }
}
