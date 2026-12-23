<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookSignature;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/** What the setup checks can say about signed UPayments notifications. */
final class WebhookDiagnosticsTest extends TestCase {
    private const NOW = 1766059200;
    private const BOUND = array('state' => 'captured', 'reason' => 'captured');
    private const DAY = 86400;
    private const LEGACY_SETTINGS = 'woocommerce_upayments_settings';
    private const NEW_SETTINGS = 'woocommerce_supcheckout_settings';

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    /** @return mixed */
    private static function stored() {
        return \get_option(WebhookDiagnostics::OPTION);
    }

    private static function fail_times(int $times, int $from = self::NOW, string $result = WebhookSignature::MISMATCH): void {
        for ($i = 0; $i < $times; $i++) {
            WebhookDiagnostics::record($result, self::BOUND, $from + $i * WebhookDiagnostics::WRITE_INTERVAL);
        }
    }

    public function test_unsigned_and_unchecked_notifications_store_nothing(): void {
        foreach (array(WebhookSignature::UNSIGNED, WebhookSignature::NOT_CHECKED, WebhookSignature::OTHER_ORDER) as $result) {
            WebhookDiagnostics::record($result, self::BOUND, self::NOW);
        }
        self::assertFalse(self::stored());
    }

    public function test_a_valid_notification_is_remembered_and_written_at_most_once_per_interval(): void {
        WebhookDiagnostics::record(WebhookSignature::VALID, array('state' => 'unchanged', 'reason' => 'x'), self::NOW);
        $first = self::stored();
        self::assertSame(self::NOW, WebhookDiagnostics::status($first, self::NOW)['valid_at']);

        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + WebhookDiagnostics::WRITE_INTERVAL - 1);
        self::assertSame($first, self::stored());

        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + WebhookDiagnostics::WRITE_INTERVAL);
        self::assertSame(self::NOW + WebhookDiagnostics::WRITE_INTERVAL, WebhookDiagnostics::status(self::stored(), self::NOW)['valid_at']);
    }

    public function test_repeated_failures_without_a_valid_one_are_a_warning(): void {
        self::fail_times(2);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), self::NOW)['unconfirmed'], 'two are not enough');
        self::fail_times(1, self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL, WebhookSignature::EXPIRED);
        $status = WebhookDiagnostics::status(self::stored(), self::NOW);
        self::assertTrue($status['unconfirmed']);
        self::assertSame(WebhookSignature::EXPIRED, $status['reason']);
    }

    public function test_a_burst_of_failures_counts_once(): void {
        for ($i = 0; $i < 50; $i++) {
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, self::BOUND, self::NOW + $i);
        }
        self::assertFalse(WebhookDiagnostics::status(self::stored(), self::NOW)['unconfirmed']);
    }

    public function test_one_valid_notification_ends_the_warning_at_once(): void {
        self::fail_times(3);
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL + 1);
        $status = WebhookDiagnostics::status(self::stored(), self::NOW);
        self::assertFalse($status['unconfirmed']);
        self::assertSame(self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL + 1, $status['valid_at']);
    }

    /** A store where some notifications match is never warned, in whatever order they come. */
    public function test_a_store_where_some_match_is_never_warned(): void {
        for ($i = 0; $i < 20; $i++) {
            $at = self::NOW + $i * WebhookDiagnostics::WRITE_INTERVAL * 2;
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, self::BOUND, $at);
            WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, $at + 1);
            self::assertFalse(WebhookDiagnostics::status(self::stored(), self::NOW)['unconfirmed']);
        }
    }

    /** Anyone can post a made-up signature; only a notification UPayments confirmed is evidence. */
    public function test_a_failure_counts_only_for_a_notification_that_upayments_confirmed(): void {
        for ($i = 0; $i < 10; $i++) {
            foreach (array('local_preflight_failed', 'unexpected_http_404', 'binding_reference', 'status_rate_limited', 'callback_rate_limited') as $reason) {
                WebhookDiagnostics::record(WebhookSignature::MISMATCH, array('state' => 'unchanged', 'reason' => $reason), self::NOW + $i * WebhookDiagnostics::WRITE_INTERVAL);
            }
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, null, self::NOW + $i * WebhookDiagnostics::WRITE_INTERVAL);
        }
        // Refused: UPayments did not accept our own request. Already paid: answered without a request.
        foreach (array(array('state' => 'unchanged', 'reason' => 'signature_rejected'), array('state' => 'captured', 'reason' => 'already_verified')) as $outcome) {
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, $outcome, self::NOW);
            WebhookDiagnostics::record(WebhookSignature::MALFORMED, $outcome, self::NOW);
        }
        self::assertFalse(self::stored());
    }

    public function test_the_option_holds_times_a_count_and_a_fixed_code_and_is_not_autoloaded(): void {
        self::fail_times(1);
        self::assertSame(array('valid_at' => 0, 'failed_at' => self::NOW, 'failures' => 1, 'reason' => 'mismatch', 'unknown_at' => 0), self::stored());
        self::fail_times(9, self::NOW + WebhookDiagnostics::WRITE_INTERVAL);
        self::assertSame(3, self::stored()['failures'], 'the count stops at the warning');
        self::assertSame('supcheckout_webhook_signature_v1', WebhookDiagnostics::OPTION);
        $call = end($GLOBALS['supcheckout_test_option_calls']);
        self::assertSame(array('update', false), array($call[0], $call[3]), 'not autoloaded');
    }

    public function test_a_failing_option_write_never_reaches_the_notification(): void {
        $GLOBALS['supcheckout_test_get_option_filter'] = static function () {
            throw new \RuntimeException('another plugin');
        };
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        $GLOBALS['supcheckout_test_get_option_filter'] = null;
        self::assertFalse(self::stored());
    }

    public function test_the_clock_going_back_does_not_stop_the_record(): void {
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + 864000);
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        self::assertSame(self::NOW, WebhookDiagnostics::status(self::stored(), self::NOW)['valid_at']);
    }

    public function test_a_damaged_option_reads_as_nothing_seen(): void {
        $nothing = array('valid_at' => 0, 'last_at' => 0, 'unconfirmed' => false, 'unknown_format' => false, 'reason' => '');
        foreach (array(false, null, '', 'garbage', array('valid_at' => 'x', 'failures' => array(9), 'reason' => array()), new \stdClass()) as $value) {
            self::assertSame($nothing, WebhookDiagnostics::status($value, self::NOW));
        }
        \update_option(WebhookDiagnostics::OPTION, 'garbage');
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        self::assertSame(self::NOW, WebhookDiagnostics::status(self::stored(), self::NOW)['valid_at']);
    }

    /** Another format is information about UPayments, not a failure of this store. */
    public function test_a_format_supcheckout_does_not_know_never_warns(): void {
        self::fail_times(20, self::NOW, WebhookSignature::MALFORMED);
        $status = WebhookDiagnostics::status(self::stored(), self::NOW);
        self::assertSame(array(false, true), array($status['unconfirmed'], $status['unknown_format']));

        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + self::DAY);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), self::NOW + self::DAY)['unknown_format'], 'a valid one ends it');
    }

    public function test_a_warning_and_the_format_information_end_seven_days_after_the_last_one(): void {
        self::fail_times(3);
        $last = self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL;
        self::assertTrue(WebhookDiagnostics::status(self::stored(), $last + 7 * self::DAY)['unconfirmed']);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), $last + 7 * self::DAY + 1)['unconfirmed']);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), $last - 7 * self::DAY - 1)['unconfirmed'], 'a clock that was set back does not keep it');

        WebhookDiagnostics::record(WebhookSignature::MISMATCH, self::BOUND, $last + 8 * self::DAY);
        self::assertSame(1, self::stored()['failures'], 'old failures do not count towards a new warning');

        WebhookDiagnostics::record(WebhookSignature::MALFORMED, self::BOUND, $last + 9 * self::DAY);
        self::assertTrue(WebhookDiagnostics::status(self::stored(), $last + 16 * self::DAY)['unknown_format']);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), $last + 16 * self::DAY + 1)['unknown_format']);
    }

    /** @param array<string, mixed> $changes @return array<string, mixed> */
    private static function settings(array $changes = array()): array {
        return $changes + array('api_key' => 'k', 'hmac_signature_key' => 'old', 'test_mode' => 'no', 'title' => 'a');
    }

    public function test_only_a_changed_secret_key_forgets_the_failures_and_keeps_the_last_valid_time(): void {
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        WebhookDiagnostics::record(WebhookSignature::MALFORMED, self::BOUND, self::NOW + WebhookDiagnostics::WRITE_INTERVAL);
        self::fail_times(3, self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL);
        $before = self::stored();

        SigningDiagnostics::clear_rejection();
        WebhookDiagnostics::settings_updated(self::settings(), self::settings(), self::LEGACY_SETTINGS);
        WebhookDiagnostics::settings_updated(self::settings(), self::settings(array('title' => 'b', 'test_mode' => 'yes', 'hmac_signature_key' => ' old ')), self::LEGACY_SETTINGS);
        WebhookDiagnostics::settings_updated(false, 'garbage', self::LEGACY_SETTINGS);
        self::assertSame($before, self::stored(), 'the same key');

        WebhookDiagnostics::settings_updated(self::settings(), self::settings(array('hmac_signature_key' => 'new')), self::LEGACY_SETTINGS);
        self::assertSame(array('valid_at' => self::NOW, 'failed_at' => 0, 'failures' => 0, 'reason' => '', 'unknown_at' => 0), self::stored());
    }

    public function test_a_changed_secret_key_also_ends_the_format_information(): void {
        WebhookDiagnostics::record(WebhookSignature::MALFORMED, self::BOUND, self::NOW);
        WebhookDiagnostics::settings_updated(self::settings(), self::settings(array('hmac_signature_key' => 'new')), self::LEGACY_SETTINGS);
        self::assertFalse(WebhookDiagnostics::status(self::stored(), self::NOW)['unknown_format']);
    }

    public function test_a_changed_secret_key_writes_nothing_when_nothing_is_stored(): void {
        WebhookDiagnostics::settings_updated(self::settings(), self::settings(array('hmac_signature_key' => 'new')), self::LEGACY_SETTINGS);
        self::assertFalse(self::stored());
    }

    /** The takeover also writes the option the gateway does not read: that is no new key. */
    #[DataProvider('switched')]
    public function test_only_the_settings_the_gateway_reads_count(bool $switched): void {
        if ($switched) {
            \update_option(TakeoverState::OPTION, (string) json_encode(array('status' => TakeoverState::CUT_OVER)));
            TakeoverState::flush_cache();
        }
        self::fail_times(3);
        $before = self::stored();
        $change = array(self::settings(), self::settings(array('hmac_signature_key' => 'new')));

        WebhookDiagnostics::settings_updated($change[0], $change[1], $switched ? self::LEGACY_SETTINGS : self::NEW_SETTINGS);
        WebhookDiagnostics::settings_updated($change[0], $change[1], 'woocommerce_your_gateway_id_settings');
        self::assertSame($before, self::stored());

        WebhookDiagnostics::settings_updated($change[0], $change[1], $switched ? self::NEW_SETTINGS : self::LEGACY_SETTINGS);
        self::assertSame(0, self::stored()['failures']);
    }

    /** @return array<string, array{0: bool}> */
    public static function switched(): array {
        return array('before the switch' => array(false), 'after the switch' => array(true));
    }

    public function test_register_watches_every_gateway_settings_option(): void {
        $GLOBALS['supcheckout_test_action_calls'] = array();
        WebhookDiagnostics::register();
        $names = array('woocommerce_supcheckout_settings', 'woocommerce_upayments_settings', 'woocommerce_your_gateway_id_settings');
        $calls = $GLOBALS['supcheckout_test_action_calls'];
        self::assertCount(3, $calls);
        foreach ($calls as $call) {
            self::assertContains(substr($call[0], strlen('update_option_')), $names);
            self::assertSame(array(array(WebhookDiagnostics::class, 'settings_updated'), 10, 3), array_slice($call, 1, 3));
        }
    }
}
