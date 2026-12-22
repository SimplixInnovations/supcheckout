<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * WordPress.org readiness B3: the subscription product's generic names. The note meta is
 * a copied product identity; the product type is a single-valued term that is never
 * retyped (like an order's payment_method), so only a fresh install writes the new one;
 * the My Account POST field follows the switch. Every reader accepts both names.
 */
final class SubscriptionNamesTest extends TestCase {
    private const OPTION = 'supcheckout_takeover_state_v1';

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    private static function state(string $status): void {
        $GLOBALS['supcheckout_test_options'][self::OPTION] = (string) json_encode(array('status' => $status, 'cut_over_at' => 1700000000, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
    }

    private static function fresh(): void {
        self::assertTrue(TakeoverState::record_classification(true));
    }

    public function test_the_generic_subscription_note_is_never_a_copied_identity(): void {
        // Review H1: `_custom_field_id` is generic (other plugins use it), so the takeover
        // never copies or removes it; like the type term it keeps its name on legacy stores.
        self::assertArrayNotHasKey('_custom_field_id', Keys::product_meta());
        self::assertNull(Keys::legacy_for('_supcheckout_subscription_note'));
        self::assertArrayHasKey('_custom_field_id', Keys::unchanged_persisted());
        self::assertStringContainsString('_supcheckout_subscription_note', Keys::unchanged_persisted()['_custom_field_id']);
    }

    public function test_only_a_fresh_install_writes_the_new_note_key(): void {
        foreach (array(null, 'idle', 'copying', 'cut_over', 'rolled_back', 'finalized') as $status) {
            \supcheckout_test_reset_wp_options();
            TakeoverState::flush_cache();
            if ($status !== null) {
                self::state($status);
            }
            self::assertSame('_custom_field_id', Keys::subscription_note_key(), (string) $status);
            self::assertSame(array('_custom_field_id', '_supcheckout_subscription_note'), Keys::subscription_note_keys(), (string) $status);
        }
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
        self::fresh();
        self::assertSame('_supcheckout_subscription_note', Keys::subscription_note_key());
        self::assertSame(array('_supcheckout_subscription_note', '_custom_field_id'), Keys::subscription_note_keys());
    }

    public function test_the_legacy_product_type_term_keeps_its_name_and_says_why(): void {
        $unchanged = Keys::unchanged_persisted();
        self::assertArrayHasKey('custom_type', $unchanged);
        self::assertStringContainsString('supcheckout_subscription', $unchanged['custom_type']);
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    public static function product_type_by_state(): array {
        return array(
            'no record' => array(null, 'custom_type'),
            'idle' => array('idle', 'custom_type'),
            'copying' => array('copying', 'custom_type'),
            'cut_over' => array('cut_over', 'custom_type'),
            'rolled_back' => array('rolled_back', 'custom_type'),
            'finalized after a takeover' => array('finalized', 'custom_type'),
            'unreadable record' => array('invalid', 'custom_type'),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('product_type_by_state')]
    public function test_a_store_with_legacy_data_keeps_writing_the_legacy_product_type(?string $status, string $expected): void {
        if ($status === 'invalid') {
            $GLOBALS['supcheckout_test_options'][self::OPTION] = '{broken';
            TakeoverState::flush_cache();
        } elseif ($status !== null) {
            self::state($status);
        }
        self::assertSame($expected, Keys::subscription_product_type());
    }

    public function test_a_fresh_install_writes_the_new_product_type(): void {
        self::fresh();
        self::assertSame('supcheckout_subscription', Keys::subscription_product_type());
    }

    public function test_both_product_types_are_recognised_on_a_store_with_legacy_data(): void {
        foreach (array(null, 'idle', 'copying', 'cut_over', 'rolled_back', 'finalized', 'invalid') as $status) {
            \supcheckout_test_reset_wp_options();
            TakeoverState::flush_cache();
            if ($status !== null) {
                self::state($status);
            }
            self::assertSame(array('custom_type', 'supcheckout_subscription'), Keys::subscription_product_types(), (string) $status);
            self::assertTrue(Keys::is_subscription_product_type('custom_type'), (string) $status);
            self::assertTrue(Keys::is_subscription_product_type('supcheckout_subscription'), (string) $status);
            self::assertFalse(Keys::is_subscription_product_type('simple'), (string) $status);
            self::assertFalse(Keys::is_subscription_product_type(null), (string) $status);
            self::assertFalse(Keys::is_subscription_product_type('Custom_Type'), (string) $status);
        }
    }

    /**
     * Final review F9: a fresh store had no `custom_type` term when it was classified, so a
     * `custom_type` product appearing later belongs to another plugin; it is not ours.
     */
    public function test_a_fresh_install_recognises_only_the_new_product_type(): void {
        self::fresh();

        self::assertSame(array('supcheckout_subscription'), Keys::subscription_product_types());
        self::assertTrue(Keys::is_subscription_product_type('supcheckout_subscription'));
        self::assertFalse(Keys::is_subscription_product_type('custom_type'), 'another plugin\'s generic custom_type is not a SUPCheckout subscription');
        self::assertFalse(Keys::is_subscription_product_type('simple'));
    }

    public function test_the_action_field_follows_the_switch(): void {
        self::assertSame('upay_action', Keys::subscription_action_field());
        self::assertSame(array('upay_action', 'supcheckout_subscription_action'), Keys::subscription_action_fields());
        self::state('cut_over');
        self::assertSame('supcheckout_subscription_action', Keys::subscription_action_field());
        self::assertSame(array('supcheckout_subscription_action', 'upay_action'), Keys::subscription_action_fields());
        \supcheckout_test_reset_wp_options();
        self::fresh();
        self::assertSame('supcheckout_subscription_action', Keys::subscription_action_field());
    }
}
