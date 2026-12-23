<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\StatusRateGate;

final class StatusRateGateTest extends TestCase {
    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
    }

    public function test_invalid_gateway_or_empty_salt_fails_before_option_mutation(): void {
        self::assertFalse(StatusRateGate::acquire(null));
        self::assertFalse(StatusRateGate::acquire(new \stdClass()));

        $GLOBALS['supcheckout_test_wp_salt'] = '';
        self::assertFalse(StatusRateGate::acquire($this->gateway('secret', false)));
        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
    }

    /** @return int Slots the source gets before the gate refuses it. */
    private function drain(object $gateway, string $source): int {
        for ($granted = 0; $granted < 40 && StatusRateGate::acquire($gateway, $source); $granted++);
        return $granted;
    }

    public function test_rechecks_and_sweeps_always_leave_slots_for_callbacks(): void {
        $gateway = $this->gateway('credential-a', false);

        self::assertSame(18, $this->drain($gateway, 'reconcile'), 're-checks and sweeps get at most 18 of the 30 slots');
        self::assertSame(12, $this->drain($gateway, 'webhook'), 'callbacks keep the other 12, however many re-checks run first');
    }

    public function test_callbacks_always_leave_slots_for_rechecks(): void {
        $gateway = $this->gateway('credential-a', false);

        self::assertSame(24, $this->drain($gateway, 'webhook'));
        self::assertSame(6, $this->drain($gateway, 'reconcile'));
    }

    public function test_a_flood_of_unsigned_callbacks_leaves_a_slot_for_a_signed_one(): void {
        $gateway = $this->gateway('credential-a', false);

        self::assertSame(24, $this->drain($gateway, 'webhook'), 'unsigned callbacks have the slots they always had');
        self::assertTrue(StatusRateGate::acquire($gateway, StatusRateGate::SIGNED_WEBHOOK));
    }

    public function test_signed_callbacks_always_leave_slots_for_rechecks(): void {
        $gateway = $this->gateway('credential-a', false);

        self::assertSame(27, $this->drain($gateway, StatusRateGate::SIGNED_WEBHOOK));
        self::assertSame(0, $this->drain($gateway, 'webhook'));
        self::assertSame(3, $this->drain($gateway, 'reconcile'));
    }

    public function test_the_total_never_passes_thirty_whatever_the_order_of_sources(): void {
        $sources = array('webhook', StatusRateGate::SIGNED_WEBHOOK, 'reconcile');
        foreach (array(array(0, 1, 2), array(0, 2, 1), array(1, 0, 2), array(1, 2, 0), array(2, 0, 1), array(2, 1, 0)) as $n => $order) {
            $gateway = $this->gateway('credential-' . $n, false);
            $total = 0;
            foreach ($order as $index) {
                $total += $this->drain($gateway, $sources[$index]);
            }
            self::assertSame(30, $total, implode(',', $order));
        }
    }

    public function test_exactly_thirty_atomic_slots_are_available_per_minute(): void {
        $gateway = $this->gateway('credential-a', false);

        self::assertSame(30, $this->drain($gateway, 'reconcile') + $this->drain($gateway, 'webhook'));

        self::assertFalse(StatusRateGate::acquire($gateway));
        self::assertSame(30, StatusRateGate::limit_per_minute());

        $slot_names = array_filter(array_keys($GLOBALS['supcheckout_test_options']), function ($name) {
            return strpos($name, 'simplixpay_upay_status_v1_') === 0
                && substr($name, -7) !== '_bucket';
        });
        self::assertCount(30, $slot_names);
    }

    public function test_credential_and_mode_scopes_are_isolated_without_leaking_secrets(): void {
        $live_a = $this->gateway('credential-a', false);
        $test_a = $this->gateway('credential-a', true);
        $live_b = $this->gateway('credential-b', false);

        self::assertTrue(StatusRateGate::acquire($live_a));
        self::assertTrue(StatusRateGate::acquire($test_a));
        self::assertTrue(StatusRateGate::acquire($live_b));

        $names = implode('\n', array_keys($GLOBALS['supcheckout_test_options']));
        self::assertStringNotContainsString('credential-a', $names);
        self::assertStringNotContainsString('credential-b', $names);

        $markers = array_filter(array_keys($GLOBALS['supcheckout_test_options']), function ($name) {
            return substr($name, -7) === '_bucket';
        });
        self::assertCount(3, $markers);
    }

    public function test_previous_valid_bucket_slots_are_deleted_before_acquisition(): void {
        $gateway = $this->gateway('credential-a', false);
        self::assertTrue(StatusRateGate::acquire($gateway));

        $marker = null;
        foreach (array_keys($GLOBALS['supcheckout_test_options']) as $name) {
            if (substr($name, -7) === '_bucket') {
                $marker = $name;
                break;
            }
        }
        self::assertIsString($marker);

        $scope = substr($marker, strlen('simplixpay_upay_status_v1_'), 16);
        $old_bucket = '200001010000';
        $GLOBALS['supcheckout_test_options'][$marker] = $old_bucket;
        for ($slot = 0; $slot < 30; $slot++) {
            $old_name = 'simplixpay_upay_status_v1_' . $scope . '_' . $old_bucket . '_' . $slot;
            $GLOBALS['supcheckout_test_options'][$old_name] = 1;
        }

        // Another credential's slots in the same old minute must survive this scope's cleanup.
        $other = 'simplixpay_upay_status_v1_' . str_repeat('f', 16) . '_' . $old_bucket . '_0';
        $GLOBALS['supcheckout_test_options'][$other] = 1;
        $GLOBALS['supcheckout_test_option_calls'] = array();

        self::assertTrue(StatusRateGate::acquire($gateway));
        for ($slot = 0; $slot < 30; $slot++) {
            $old_name = 'simplixpay_upay_status_v1_' . $scope . '_' . $old_bucket . '_' . $slot;
            self::assertArrayNotHasKey($old_name, $GLOBALS['supcheckout_test_options']);
        }
        self::assertArrayHasKey($other, $GLOBALS['supcheckout_test_options']);
        // One scoped DELETE instead of thirty delete_option() round trips.
        $deletes = array_filter($GLOBALS['supcheckout_test_option_calls'], static function ($call) { return $call[0] === 'delete'; });
        self::assertCount(0, $deletes);
    }

    private function gateway($api_key, $test_mode) {
        return new class($api_key, $test_mode) {
            public $apiKey;
            private $testMode;

            public function __construct($api_key, $test_mode) {
                $this->apiKey = $api_key;
                $this->testMode = $test_mode;
            }

            public function getMode() {
                return $this->testMode;
            }
        };
    }
}
