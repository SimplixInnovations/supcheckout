<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Takeover\Cutover;
use Simplixi\SUPCheckout\Tests\Takeover\CutoverTest;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCopyStore;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCrudObject;
use Simplixi\SUPCheckout\Tests\Takeover\FakeCutoverSystem;

/**
 * Runs the real takeover steps on a parent of the renewal engine fixture (PARENT).
 */
trait TakeoverOfEngineOrder {
    /** The real Cutover of the parent as it is saved. */
    private static function cut_over_for_real(): FakeCopyStore {
        $GLOBALS['supcheckout_test_options']['woocommerce_upayments_settings'] = array('enabled' => 'yes', 'api_key' => 'test-api-key-123');
        $GLOBALS['supcheckout_test_options']['upayments_token_identity_secret_v2'] = hash('sha256', 'secret');
        $store = new FakeCopyStore();
        $store->new_table_exists = true;
        CycleClaim::maybe_install();
        $store->columns = $store->new_columns = array_keys($GLOBALS['wpdb']->tables[CycleClaim::table_name()]['columns']);
        self::cut_over_again($store);
        CycleClaim::maybe_install();
        return $store;
    }

    private static function cut_over_again(FakeCopyStore $store): void {
        CutoverTest::state('verified');
        $result = self::with_takeover_order(static function () use ($store) {
            return (new Cutover($store, self::official_is_off()))->run();
        });
        self::assertTrue($result['ok'], (string) json_encode($result));
    }

    private static function official_is_off(): FakeCutoverSystem {
        $system = new FakeCutoverSystem();
        $system->official = null;
        return $system;
    }

    /**
     * Runs a takeover step on the parent, and keeps what it did to the meta.
     *
     * @param callable $step function (FakeCrudObject $order): mixed.
     * @return mixed What the step returns.
     */
    private static function with_takeover_order(callable $step) {
        $engine_orders = $GLOBALS['supcheckout_test_status_orders'];
        $engine_db = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = $engine_db->store;
        $order = new FakeCrudObject(self::PARENT, 'upayments', \WC_Order::$saved[self::PARENT]['meta']);
        $GLOBALS['supcheckout_test_status_orders'] = array(self::PARENT => $order);
        try {
            return $step($order);
        } finally {
            $GLOBALS['supcheckout_test_status_orders'] = $engine_orders;
            $GLOBALS['wpdb'] = $engine_db;
            \WC_Order::$saved[self::PARENT]['meta'] = $order->persisted_meta();
        }
    }

    private static function use_table(FakeCopyStore $store, string $which): void {
        CycleClaim::maybe_install();
        $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows'] = $store->tables[$which];
    }
}
