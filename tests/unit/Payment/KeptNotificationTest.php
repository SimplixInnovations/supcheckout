<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ChargeLookup;
use Simplixi\SUPCheckout\Payment\CredentialRecheck;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Payment\UnpaidOrderHold;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * A payment whose notification came while the API key or the Secret Key (HMAC) was missing or
 * wrong: SUPCheckout could not ask UPayments and kept the track ID. Until UPayments answers,
 * the order must stay due for the hourly check, and WooCommerce must not cancel it as unpaid.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KeptNotificationTest extends TestCase {
    private const START = 1800000000;
    private const TRACK = '_simplixpay_upayments_unverified_track_v1';
    private const REQUESTED = '_simplixpay_upayments_unverified_requested_v1';
    private const SWEPT = '_supcheckout_sweep_checked_at_v1';
    private const QUEUE = '_simplixpay_upayments_secondary_pending_v1';
    private const LEGACY_SETTINGS = 'woocommerce_upayments_settings';
    private const NEW_SETTINGS = 'woocommerce_supcheckout_settings';

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'payment-clock.php';
        require_once $support . 'reconciliation-sweep-stubs.php';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        \supcheckout_test_reset_lost_callback();
        \supcheckout_sweep_test_reset();
        $this->at(0);
        $this->answer_captured();
    }

    protected function tearDown(): void {
        unset($GLOBALS['supcheckout_test_now']);
    }

    private function at(int $minutes): void {
        $GLOBALS['supcheckout_test_now'] = self::START + 60 * $minutes;
        // A new minute: the rate gate's slots are free again.
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    private function secret(string $secret): void {
        \WC()->gateway->hmacSecret = $secret;
    }

    private function answer_captured(): void {
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) {
            $track = (string) preg_replace('#^.*/#', '', $url);
            $id = substr($track, strlen('track-'));
            return array(
                'response' => array('code' => 201),
                'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
                    'result' => 'CAPTURED',
                    'isTerminalStatus' => true,
                    'track_id' => $track,
                    'merchant_requested_order_id' => 'attempt-' . $id,
                    'total_price' => '10.000',
                    'currency_type' => 'KWD',
                    'reference' => $id,
                    'payment_id' => 'payment-' . $id,
                    'payment_type' => 'knet',
                )))),
            );
        };
    }

    private function answer(int $code, string $body = '{}'): void {
        $GLOBALS['supcheckout_test_http_response'] = array('response' => array('code' => $code), 'body' => $body);
    }

    private function answer_signature_rejected(): void {
        $this->answer(401, (string) json_encode(array('status' => false, 'message' => 'INVALID_SIGNATURE')));
    }

    /** An order whose notification was kept: its track was never checked. */
    private function kept_order(int $id = 42, array $state = array(), array $meta = array()): void {
        \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, $state + array(
            'created' => self::START - 600,
            'meta' => $meta + array(self::TRACK => 'track-' . $id, self::REQUESTED => 'attempt-' . $id),
        ));
    }

    private function order(int $id = 42): \SUPCheckout_Test_Lost_Callback_Order {
        return new \SUPCheckout_Test_Lost_Callback_Order($id);
    }

    private function saved(int $id = 42): array {
        return \SUPCheckout_Test_Lost_Callback_Order::$saved[$id];
    }

    /** One notification from UPayments, as the callback routes it. */
    private function notify(string $track = 'track-42', string $requested = 'attempt-42', int $id = 42): array {
        return PaymentLifecycle::route_callback(\WC()->gateway, $this->order($id), $track, $requested, 'webhook');
    }

    private function requests(): int {
        return count($GLOBALS['supcheckout_test_http_calls']);
    }

    private function assert_paid_once(int $id = 42): void {
        self::assertSame('processing', $this->saved($id)['status']);
        self::assertSame(array('payment-' . $id), $this->saved($id)['completed_with']);
    }

    // ---- The hourly check ----

    public static function first_check(): array {
        return array(
            'the key is saved before the first hourly check' => array('test-hmac-secret'),
            'an hourly check ran while no key was saved' => array(''),
        );
    }

    #[DataProvider('first_check')]
    public function test_the_payment_is_found_within_the_hour_after_the_key_is_saved(string $secret_at_first_check): void {
        $this->kept_order();
        $this->at(5);
        $this->secret($secret_at_first_check);
        ReconciliationSweep::run();
        $this->at(65);
        $this->secret('test-hmac-secret');
        ReconciliationSweep::run();

        $this->assert_paid_once();
    }

    public function test_a_rejected_signature_does_not_count_as_a_check(): void {
        $this->kept_order();
        $this->at(5);
        $this->answer_signature_rejected();
        ReconciliationSweep::run();

        self::assertSame(1, $this->requests());
        self::assertArrayNotHasKey(self::SWEPT, $this->saved()['meta'], 'an order that was never checked stays never checked');

        $this->at(65);
        $this->answer_captured();
        ReconciliationSweep::run();
        $this->assert_paid_once();
    }

    public function test_a_rejected_signature_puts_the_earlier_check_time_back(): void {
        $earlier = self::START - 7 * 3600;
        $this->kept_order(42, array(), array(self::SWEPT => $earlier));
        $this->answer_signature_rejected();

        ReconciliationSweep::run();

        self::assertSame(1, $this->requests());
        self::assertSame($earlier, $this->saved()['meta'][self::SWEPT]);
    }

    public function test_a_real_answer_still_rotates_the_order_out(): void {
        $this->kept_order();
        $this->answer(404);

        ReconciliationSweep::run();

        self::assertSame(self::START, $this->saved()['meta'][self::SWEPT]);
    }

    public function test_the_time_is_written_before_the_check_so_a_crash_rotates_the_order_out(): void {
        $this->kept_order();
        $during = null;
        $GLOBALS['supcheckout_test_http_response'] = function () use (&$during) {
            $during = $this->saved()['meta'][self::SWEPT] ?? null;
            throw new \RuntimeException('the worker dies here');
        };

        ReconciliationSweep::run();

        self::assertSame(self::START, $during);
        self::assertSame(self::START, $this->saved()['meta'][self::SWEPT]);
    }

    public function test_changes_made_during_the_rejected_request_are_kept(): void {
        $this->kept_order();
        $rejected = array('response' => array('code' => 401), 'body' => '{"message":"INVALID_SIGNATURE"}');
        $GLOBALS['supcheckout_test_http_response'] = static function () use ($rejected) {
            $meta = &\SUPCheckout_Test_Lost_Callback_Order::$saved[42]['meta'];
            $meta[self::TRACK] = 'track-newer';
            $meta[self::SWEPT] = self::START + 9;
            return $rejected;
        };

        ReconciliationSweep::run();

        self::assertSame('track-newer', $this->saved()['meta'][self::TRACK]);
        self::assertSame(self::START + 9, $this->saved()['meta'][self::SWEPT], 'another run has checked it since');
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function unusable_credentials(): array {
        return array('no Secret Key' => array('test-api-key-secret', ''), 'no API key' => array('', 'test-hmac-secret'));
    }

    #[DataProvider('unusable_credentials')]
    public function test_without_a_key_the_run_asks_nothing_and_writes_no_order(string $api_key, string $secret): void {
        $this->kept_order(1);
        $this->kept_order(2, array('status' => 'failed'));
        $this->charged_without_callback(3);
        \WC()->gateway->apiKey = $api_key;
        $this->secret($secret);
        $before = \SUPCheckout_Test_Lost_Callback_Order::$saved;

        ReconciliationSweep::run();

        self::assertSame($before, \SUPCheckout_Test_Lost_Callback_Order::$saved, 'no check time, no used-up lookup');
        self::assertSame(0, $this->requests());
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['follow_ups']);
    }

    public function test_a_gateway_that_did_not_load_costs_no_order_its_check(): void {
        $this->kept_order();
        \WC()->gateway = null;

        ReconciliationSweep::run();

        self::assertArrayNotHasKey(self::SWEPT, $this->saved()['meta']);
    }

    public function test_one_rejected_request_ends_the_run(): void {
        for ($id = 1; $id <= 4; $id++) {
            $this->kept_order($id);
        }
        $this->charged_without_callback(5);
        $this->answer_signature_rejected();

        ReconciliationSweep::run();

        self::assertSame(1, $this->requests(), 'no other re-check and no lookup');
        for ($id = 1; $id <= 4; $id++) {
            self::assertArrayNotHasKey(self::SWEPT, $this->saved($id)['meta']);
        }
    }

    public function test_a_track_always_answered_with_401_never_stops_the_sweep(): void {
        $this->kept_order(1);
        $this->kept_order(2);
        $captured = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($captured) {
            return substr($url, -7) === 'track-1' ? array('response' => array('code' => 401), 'body' => '{}') : $captured($url);
        };

        ReconciliationSweep::run();

        self::assertSame(self::START, $this->saved(1)['meta'][self::SWEPT], 'it counts as a check, so the order rotates out');
        $this->assert_paid_once(2);
    }

    /** A Charge with neither notification nor return; its session lookup is due. */
    private function charged_without_callback(int $id): void {
        \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('created' => self::START - 600, 'meta' => array(
            ChargeLookup::NOTE_FLAG_META => ChargeLookup::NOTE_PENDING,
        )));
        $order = $this->order($id);
        ChargeLookup::store($order, array(array(
            'requested' => 'attempt-' . $id, 'session' => 'session-' . $id, 'track' => null,
            'charged_at' => self::START - 1200, 'tries' => 0, 'runs' => 0, 'due' => self::START - 60,
        )));
        $order->save();
    }

    public function test_a_rejected_signature_uses_up_no_lookup(): void {
        $this->charged_without_callback(5);
        $before = $this->saved(5)['meta'][ChargeLookup::ENTRIES_META];
        $this->answer_signature_rejected();

        for ($hour = 0; $hour < 8; $hour++) {
            $this->at(60 * $hour);
            self::assertSame(PaymentLifecycle::LOOKUP_DOWN, PaymentLifecycle::recover_lost_callback(5));
        }

        self::assertSame($before, $this->saved(5)['meta'][ChargeLookup::ENTRIES_META]);
    }

    // ---- The check after the credentials change ----

    /** @return array<string,mixed> */
    private static function settings(array $changes = array()): array {
        return $changes + array('enabled' => 'yes', 'title' => 'KNET', 'api_key' => 'key-1', 'hmac_signature_key' => 'secret-1', 'test_mode' => 'no');
    }

    /** @return array<string,array{0:array,1:array,2:bool}> */
    public static function settings_changes(): array {
        $base = self::settings();
        return array(
            'the Secret Key is added' => array(array_diff_key($base, array('hmac_signature_key' => 1)), $base, true),
            'the Secret Key is replaced' => array($base, self::settings(array('hmac_signature_key' => 'secret-2')), true),
            'the API key is replaced' => array($base, self::settings(array('api_key' => 'key-2')), true),
            'test mode is switched' => array($base, self::settings(array('test_mode' => 'yes')), true),
            'only the title changes' => array($base, self::settings(array('title' => 'Cards')), false),
            'the Secret Key only gains spaces' => array($base, self::settings(array('hmac_signature_key' => ' secret-1 ')), false),
            'the Secret Key is removed' => array($base, self::settings(array('hmac_signature_key' => '')), false),
            'the API key is removed' => array($base, self::settings(array('api_key' => '')), false),
            'a new API key without a Secret Key' => array(self::settings(array('hmac_signature_key' => '')), self::settings(array('api_key' => 'key-2', 'hmac_signature_key' => '')), false),
        );
    }

    #[DataProvider('settings_changes')]
    public function test_a_check_is_scheduled_only_for_a_real_change_to_usable_credentials(array $old, array $new, bool $expected): void {
        CredentialRecheck::settings_updated($old, $new, self::LEGACY_SETTINGS);

        self::assertSame($expected ? array(self::START + 60) : array(), $GLOBALS['supcheckout_sweep_test']['credential_checks']);
        self::assertSame(0, $this->requests(), 'the save itself asks UPayments nothing');
    }

    public function test_the_first_save_of_the_settings_schedules_a_check(): void {
        CredentialRecheck::settings_added(self::LEGACY_SETTINGS, self::settings());

        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['credential_checks']);
    }

    public function test_a_second_change_schedules_no_second_check(): void {
        CredentialRecheck::settings_updated(array(), self::settings(), self::LEGACY_SETTINGS);
        CredentialRecheck::settings_updated(self::settings(), self::settings(array('hmac_signature_key' => 'secret-2')), self::LEGACY_SETTINGS);

        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['credential_checks']);
    }

    public function test_a_change_during_a_running_check_schedules_another_one(): void {
        // Action Scheduler reports a run in progress as scheduled too, but it may have asked
        // with the old key already.
        $GLOBALS['supcheckout_sweep_test']['running'] = array('credentials');
        self::assertTrue(as_has_scheduled_action(ReconciliationSweep::HOOK, array('credentials'), 'supcheckout'));

        CredentialRecheck::settings_updated(array(), self::settings(), self::LEGACY_SETTINGS);
        self::assertSame(array(self::START + 60), $GLOBALS['supcheckout_sweep_test']['credential_checks']);

        CredentialRecheck::settings_updated(self::settings(), self::settings(array('api_key' => 'key-2')), self::LEGACY_SETTINGS);
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['credential_checks'], 'the one that waits is enough');
    }

    /** @return array<string,array{0:string}> */
    public static function kinds_of_run(): array {
        return array('hourly' => array(''), 'lookups' => array('lookups'), 'credentials' => array('credentials'), 'the rest of them' => array('credentials_rest'));
    }

    #[DataProvider('kinds_of_run')]
    public function test_another_plugins_broken_gateway_never_fails_the_scheduled_action(string $only): void {
        $this->kept_order(1);
        $this->charged_without_callback(2);
        \SUPCheckout_Test_Lost_Callback_Order::create(3, 'attempt-3', array('created' => self::START - 7200));
        \WC()->gateways_throw = true;

        ReconciliationSweep::run($only);

        self::assertSame(0, $this->requests());
        self::assertArrayNotHasKey(self::SWEPT, $this->saved(1)['meta']);
    }

    public function test_only_the_settings_the_gateway_reads_count(): void {
        CredentialRecheck::settings_added(self::NEW_SETTINGS, self::settings());
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['credential_checks'], 'the takeover copies the settings before it switches');

        $this->cut_over();
        CredentialRecheck::settings_updated(array(), self::settings(), self::LEGACY_SETTINGS);
        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['credential_checks']);
        CredentialRecheck::settings_updated(array(), self::settings(), self::NEW_SETTINGS);
        self::assertCount(1, $GLOBALS['supcheckout_sweep_test']['credential_checks']);
    }

    private function cut_over(): void {
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => 'cut_over', 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
    }

    public function test_a_refused_schedule_never_breaks_the_save(): void {
        $GLOBALS['supcheckout_sweep_test']['single_throws'] = true;
        CredentialRecheck::settings_updated(array(), self::settings(), self::LEGACY_SETTINGS);
        $GLOBALS['supcheckout_sweep_test']['single_throws'] = false;
        $GLOBALS['supcheckout_sweep_test']['as_initialized'] = false;
        CredentialRecheck::settings_updated(array(), self::settings(), self::LEGACY_SETTINGS);
        CredentialRecheck::settings_updated('broken', false, self::LEGACY_SETTINGS);

        self::assertSame(array(), $GLOBALS['supcheckout_sweep_test']['credential_checks']);
    }

    public function test_every_settings_name_is_watched(): void {
        $GLOBALS['supcheckout_test_action_calls'] = array();
        ReconciliationSweep::register();

        $hooks = array_column($GLOBALS['supcheckout_test_action_calls'], 0);
        foreach (Keys::all_settings_option_names() as $name) {
            self::assertContains('update_option_' . $name, $hooks);
            self::assertContains('add_option_' . $name, $hooks);
        }
    }

    public function test_the_check_after_a_change_finds_an_order_an_earlier_version_rotated_out(): void {
        // Ten newer orders UPayments already answered must not take its place.
        for ($id = 1; $id <= 10; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('created' => self::START - 600, 'meta' => array(
                '_simplixpay_upayments_status_track_v1' => 'track-' . $id,
                '_simplixpay_upayments_status_requested_v1' => 'attempt-' . $id,
            )));
        }
        $this->kept_order(42, array(), array(self::SWEPT => self::START - 120));
        $this->kept_order(43, array('status' => 'failed'), array(self::SWEPT => self::START - 120));

        ReconciliationSweep::run('credentials');

        $this->assert_paid_once(42);
        $this->assert_paid_once(43);
    }

    // ---- WooCommerce's unpaid-order job ----

    /** The order's notification arrived while no Secret Key was saved. */
    private function refused_notification(array $state = array(), array $meta = array()): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', $state + array('created' => self::START - 600, 'meta' => $meta));
        $this->secret('');
        self::assertSame('signing_secret_missing', $this->notify()['reason']);
    }

    public function test_woocommerce_keeps_an_order_whose_notification_could_not_be_checked(): void {
        $this->refused_notification();

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));

        $notes = $this->saved()['notes'];
        self::assertCount(1, $notes, 'one note, once per order');
        self::assertStringContainsString('could not check it with UPayments yet', $notes[0]);
        self::assertSame('pending', $this->saved()['status']);

        $this->at(65);
        $this->secret('test-hmac-secret');
        ReconciliationSweep::run();
        $this->assert_paid_once();
        self::assertTrue(UnpaidOrderHold::filter(true, $this->order()), 'nothing is held after the answer');
    }

    public function test_a_rejected_signature_holds_the_order_too_under_the_new_names(): void {
        $this->cut_over();
        \supcheckout_test_load_own_gateway();
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('payment_method' => 'supcheckout', 'created' => self::START - 600));
        $this->answer_signature_rejected();
        $this->notify();

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    /** @return array<string,array{0:array,1:array}> State and meta changed after the refused notification. */
    public static function orders_that_are_not_held(): array {
        return array(
            'another payment method' => array(array('payment_method' => 'cod'), array()),
            'older than 48 hours' => array(array('created' => self::START - 172800), array()),
            'no longer pending' => array(array('status' => 'on-hold'), array()),
            'a verified capture' => array(array(), array('_upay_verified_capture' => '1')),
            'a new payment attempt' => array(array(), array('UPayments_order_id' => 'attempt-43')),
            'UPayments answered this attempt' => array(array(), array('_simplixpay_upayments_status_track_v1' => 'track-42', '_simplixpay_upayments_status_requested_v1' => 'attempt-42')),
            'the notification is gone' => array(array(), array(self::TRACK => '')),
        );
    }

    #[DataProvider('orders_that_are_not_held')]
    public function test_every_other_order_keeps_woocommerces_decision(array $state, array $meta): void {
        $this->refused_notification();
        $saved = &\SUPCheckout_Test_Lost_Callback_Order::$saved[42];
        $saved = array_replace($saved, $state);
        $saved['meta'] = array_replace($saved['meta'], $meta);

        self::assertTrue(UnpaidOrderHold::filter(true, $this->order()));
        self::assertSame(array(), $saved['notes']);
    }

    public function test_a_note_that_cannot_be_written_never_ends_the_hold(): void {
        $this->refused_notification();
        \SUPCheckout_Test_Lost_Callback_Order::$notes_throw = true;

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    public function test_an_order_just_inside_48_hours_is_held(): void {
        $this->refused_notification(array('created' => self::START - 172799));

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    public function test_an_order_woocommerce_already_keeps_is_left_alone(): void {
        $this->refused_notification();

        self::assertFalse(UnpaidOrderHold::filter(false, $this->order()));
        self::assertSame(0, UnpaidOrderHold::filter(0, $this->order()), 'the given value is returned unchanged');
        self::assertSame(array(), $this->saved()['notes']);
        self::assertTrue(UnpaidOrderHold::filter(true, null));
    }

    /** @return array<string,array{0:int}> */
    public static function answers_about_a_made_up_track(): array {
        return array('unknown' => array(404), 'bad request' => array(400), 'forbidden' => array(403), 'server error' => array(500), 'too many requests' => array(429));
    }

    /**
     * A callback is not authenticated. With working credentials a made-up track ID gains
     * nothing: once UPayments was asked, or the few re-checks are used up, WooCommerce decides.
     * A 401 is not in the list: it refuses the saved API key, and a Charge needs the same key,
     * so while it lasts nobody can create an order to hold.
     */
    #[DataProvider('answers_about_a_made_up_track')]
    public function test_a_forged_notification_holds_nothing_while_the_credentials_work(int $code): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('created' => self::START - 600));
        $this->answer($code);
        $this->notify('track-forged');
        for ($run = 0; $run < 6 && $GLOBALS['supcheckout_test_cron'] !== array(); $run++) {
            $this->at((int) ceil((max($GLOBALS['supcheckout_test_cron']) - self::START) / 60));
            $GLOBALS['supcheckout_test_cron'] = array();
            PaymentLifecycle::reconcile_order(42);
        }

        self::assertLessThan(self::START + 3600 - 600, $GLOBALS['supcheckout_test_now'], 'all of it ends before WooCommerce would cancel the order');
        self::assertTrue(UnpaidOrderHold::filter(true, $this->order()));
        $this->notify('track-forged-2');
        $GLOBALS['supcheckout_test_cron'] = array();
        self::assertTrue(UnpaidOrderHold::filter(true, $this->order()), 'another made-up track starts nothing new');
    }

    public function test_a_forged_notification_kept_without_a_key_is_released_by_the_first_answer(): void {
        $this->refused_notification();
        $this->secret('test-hmac-secret');
        $this->answer(404);
        ReconciliationSweep::run('credentials');
        $GLOBALS['supcheckout_test_cron'] = array();

        self::assertTrue(UnpaidOrderHold::filter(true, $this->order()));
    }

    public function test_an_order_is_held_while_upayments_cannot_be_reached(): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('created' => self::START - 600));
        $GLOBALS['supcheckout_test_http_response'] = new \SUPCheckout_Test_WP_Error();
        $this->notify();

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    /** @return array<string,array{0:string,1:list<string>}> The wrong credential and what happens. */
    public static function wrong_credentials(): array {
        $orders = array(
            'the unpaid-order job, then the key' => array('notify', 'job', 'save', 'check'),
            'an hourly check, the job, then the key' => array('notify', 'hourly', 'job', 'save', 'check'),
            'the job, an hourly check, the job again' => array('notify', 'job', 'hourly', 'job', 'save', 'check'),
            'the key in time, but the job before its check' => array('notify', 'save', 'job', 'check'),
            'an hourly check, the key, the job, its check' => array('notify', 'hourly', 'save', 'job', 'check'),
            'the key, its check, then the job' => array('notify', 'save', 'check', 'job'),
            'the key, then the hourly check instead' => array('notify', 'job', 'save', 'job', 'hourly'),
            'a second notification' => array('notify', 'job', 'notify', 'job', 'save', 'check'),
        );
        $cases = array();
        foreach (array('the API key is wrong', 'test mode is wrong') as $wrong) {
            foreach ($orders as $name => $steps) {
                $cases[$wrong . ': ' . $name] = array($wrong, $steps);
            }
        }
        return $cases;
    }

    /** Every step is an hour after the last. */
    #[DataProvider('wrong_credentials')]
    public function test_a_payment_whose_check_was_refused_with_401_is_paid_once_after_the_correction(string $wrong, array $steps): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('created' => self::START - 600));
        $gateway = \WC()->gateway;
        $gateway->apiKey = $wrong === 'the API key is wrong' ? 'wrong-key' : 'right-key';
        $gateway->sandbox = $wrong === 'test mode is wrong';
        $this->answer_captured();
        $captured = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($gateway, $captured) {
            return $gateway->apiKey === 'right-key' && !$gateway->sandbox
                ? $captured($url)
                : array('response' => array('code' => 401), 'body' => '{"status":false,"message":"Unauthenticated."}');
        };
        foreach ($steps as $hour => $step) {
            $this->at(60 * $hour);
            $GLOBALS['supcheckout_test_cron'] = array();
            if ($step === 'notify') {
                $this->notify();
            } elseif ($step === 'save') {
                $gateway->apiKey = 'right-key';
                $gateway->sandbox = false;
            } elseif ($step === 'job') {
                $this->run_unpaid_order_job();
            } else {
                ReconciliationSweep::run($step === 'check' ? 'credentials' : '');
            }
        }

        $this->assert_paid_once();
    }

    /** What wc_cancel_unpaid_orders() does with a pending order that is old enough. */
    private function run_unpaid_order_job(): void {
        $order = $this->order();
        if ($order->get_status() === 'pending' && UnpaidOrderHold::filter(true, $order)) {
            $order->update_status('cancelled', 'Unpaid order cancelled - time limit reached.');
        }
    }

    #[DataProvider('unusable_credentials')]
    public function test_a_process_killed_right_after_keeping_the_notification_still_leaves_the_hold(string $api_key, string $secret): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('created' => self::START - 600));
        \WC()->gateway->apiKey = $api_key;
        $this->secret($secret);
        \SUPCheckout_Test_Lost_Callback_Order::$saves_left = 1;
        $this->notify();
        \SUPCheckout_Test_Lost_Callback_Order::$saves_left = null;

        self::assertSame('track-42', $this->saved()['meta'][self::TRACK]);
        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    public function test_with_usable_credentials_keeping_a_notification_records_no_hold(): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-42', array('created' => self::START - 600));
        \SUPCheckout_Test_Lost_Callback_Order::$saves_left = 1;
        $this->notify();

        self::assertSame('track-42', $this->saved()['meta'][self::TRACK]);
        self::assertArrayNotHasKey('_supcheckout_notice_unanswered_v1', $this->saved()['meta']);
    }

    /** @return array<string,array{0:int}> */
    public static function answers_about_the_service(): array {
        return array('server error' => array(503), 'too many requests' => array(429), 'the API key is refused' => array(401));
    }

    #[DataProvider('answers_about_the_service')]
    public function test_an_answer_about_the_service_does_not_end_the_hold(int $code): void {
        $this->refused_notification();
        $this->secret('test-hmac-secret');
        $this->answer($code);
        PaymentLifecycle::reconcile_order(42);

        self::assertSame(1, $this->requests());
        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    public function test_a_notification_the_local_limit_refused_does_not_end_the_hold(): void {
        $this->refused_notification();
        for ($i = 0; $i < 4; $i++) {
            $last = $this->notify();
        }
        self::assertSame('callback_rate_limited', $last['reason']);

        self::assertFalse(UnpaidOrderHold::filter(true, $this->order()));
    }

    // ---- A notification for another payment attempt ----

    private function order_with_a_retry(): void {
        \SUPCheckout_Test_Lost_Callback_Order::create(42, 'attempt-43', array('created' => self::START - 600, 'meta' => array(
            '_simplixpay_upayments_prior_requested_v1' => array('attempt-42'),
        )));
    }

    public function test_a_notification_for_an_earlier_attempt_is_queued_and_paid_once_the_key_is_saved(): void {
        $this->order_with_a_retry();
        $this->secret('');
        self::assertSame('signing_secret_missing', $this->notify()['reason']);
        self::assertSame(array('track-42'), array_column($this->saved()['meta'][self::QUEUE], 'track'));

        // More checks without the key than a track gets with it.
        for ($run = 1; $run <= 5; $run++) {
            $this->at(5 * $run);
            $GLOBALS['supcheckout_test_cron'] = array();
            PaymentLifecycle::reconcile_secondary(42);
        }
        self::assertSame(array(0), array_column($this->saved()['meta'][self::QUEUE], 'runs'), 'a check that asked nothing uses up nothing');
        self::assertNotSame(array(), $GLOBALS['supcheckout_test_cron']);

        $this->secret('test-hmac-secret');
        PaymentLifecycle::reconcile_secondary(42);
        $this->assert_paid_once();
    }

    public function test_a_queued_track_without_a_key_ends_with_a_note(): void {
        $this->order_with_a_retry();
        $this->secret('');
        $this->notify();
        for ($run = 1; $run <= 8; $run++) {
            $this->at(5 * $run);
            $GLOBALS['supcheckout_test_cron'] = array();
            PaymentLifecycle::reconcile_secondary(42);
        }

        self::assertSame(array(), $GLOBALS['supcheckout_test_cron']);
        self::assertCount(1, $this->saved()['notes']);
        self::assertStringContainsString('Check the UPayments merchant dashboard', $this->saved()['notes'][0]);
    }
}
