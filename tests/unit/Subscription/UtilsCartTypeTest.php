<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Helpers\Utils;

/**
 * WordPress.org readiness B3: a cart line is a subscription line under either product
 * type name; the mixed-cart rule treats both alike.
 */
final class UtilsCartTypeTest extends TestCase {
    protected function setUp(): void {
        \supcheckout_test_reset_subscription_presentation();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_subscription_presentation();
    }

    /** @param list<string> $types */
    private static function cart(array $types): void {
        $items = array();
        foreach ($types as $type) {
            $items[] = array('data' => new class($type) {
                /** @var string */
                private $type;
                public function __construct(string $type) { $this->type = $type; }
                public function get_type() { return $this->type; }
            });
        }
        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = (object) array('cart' => new class($items) {
            /** @var array<int, array<string, object>> */
            private $items;
            /** @param array<int, array<string, object>> $items */
            public function __construct(array $items) { $this->items = $items; }
            /** @return array<int, array<string, object>> */
            public function get_cart() { return $this->items; }
        });
    }

    public function test_both_product_type_names_are_subscription_lines(): void {
        foreach (array('custom_type', 'supcheckout_subscription') as $type) {
            self::cart(array($type));
            self::assertTrue(Utils::cartHasCustomType(), $type);
            self::assertFalse(Utils::cartHasNormalProduct(), $type);
        }
    }

    public function test_a_simple_product_is_a_normal_line(): void {
        self::cart(array('simple', 'supcheckout_subscription'));
        self::assertTrue(Utils::cartHasCustomType());
        self::assertTrue(Utils::cartHasNormalProduct());

        self::cart(array('simple'));
        self::assertFalse(Utils::cartHasCustomType());
        self::assertTrue(Utils::cartHasNormalProduct());
    }
}
