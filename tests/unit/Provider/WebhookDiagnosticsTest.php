<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookSignature;

/** What the setup checks can say about signed UPayments notifications. */
final class WebhookDiagnosticsTest extends TestCase {
    private const NOW = 1766059200;
    private const BOUND = array('state' => 'captured', 'reason' => 'captured');

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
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
        self::assertSame(self::NOW, WebhookDiagnostics::status($first)['valid_at']);

        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + WebhookDiagnostics::WRITE_INTERVAL - 1);
        self::assertSame($first, self::stored());

        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + WebhookDiagnostics::WRITE_INTERVAL);
        self::assertSame(self::NOW + WebhookDiagnostics::WRITE_INTERVAL, WebhookDiagnostics::status(self::stored())['valid_at']);
    }

    public function test_repeated_failures_without_a_valid_one_are_a_warning(): void {
        self::fail_times(2);
        self::assertFalse(WebhookDiagnostics::status(self::stored())['never_matches'], 'two are not enough');
        self::fail_times(1, self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL, WebhookSignature::EXPIRED);
        $status = WebhookDiagnostics::status(self::stored());
        self::assertTrue($status['never_matches']);
        self::assertSame(WebhookSignature::EXPIRED, $status['reason']);
    }

    public function test_a_burst_of_failures_counts_once(): void {
        for ($i = 0; $i < 50; $i++) {
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, self::BOUND, self::NOW + $i);
        }
        self::assertFalse(WebhookDiagnostics::status(self::stored())['never_matches']);
    }

    public function test_one_valid_notification_ends_the_warning_at_once(): void {
        self::fail_times(3);
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL + 1);
        $status = WebhookDiagnostics::status(self::stored());
        self::assertFalse($status['never_matches']);
        self::assertSame(self::NOW + 2 * WebhookDiagnostics::WRITE_INTERVAL + 1, $status['valid_at']);
    }

    /** A store where some notifications match is never warned, in whatever order they come. */
    public function test_a_store_where_some_match_is_never_warned(): void {
        for ($i = 0; $i < 20; $i++) {
            $at = self::NOW + $i * WebhookDiagnostics::WRITE_INTERVAL * 2;
            WebhookDiagnostics::record(WebhookSignature::MISMATCH, self::BOUND, $at);
            WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, $at + 1);
            self::assertFalse(WebhookDiagnostics::status(self::stored())['never_matches']);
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
        self::assertFalse(self::stored());

        // A wrong Secret Key or clock makes UPayments refuse our own status check too.
        WebhookDiagnostics::record(WebhookSignature::MISMATCH, array('state' => 'unchanged', 'reason' => 'signature_rejected'), self::NOW);
        self::assertIsArray(self::stored());
    }

    public function test_the_option_holds_times_a_count_and_a_fixed_code_and_is_not_autoloaded(): void {
        self::fail_times(1);
        self::assertSame(array('valid_at' => 0, 'failed_at' => self::NOW, 'failures' => 1, 'reason' => 'mismatch'), self::stored());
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
        self::assertSame(self::NOW, WebhookDiagnostics::status(self::stored())['valid_at']);
    }

    public function test_a_damaged_option_reads_as_nothing_seen(): void {
        $nothing = array('valid_at' => 0, 'never_matches' => false, 'reason' => '');
        foreach (array(false, null, '', 'garbage', array('valid_at' => 'x', 'failures' => array(9), 'reason' => array()), new \stdClass()) as $value) {
            self::assertSame($nothing, WebhookDiagnostics::status($value));
        }
        \update_option(WebhookDiagnostics::OPTION, 'garbage');
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        self::assertSame(self::NOW, WebhookDiagnostics::status(self::stored())['valid_at']);
    }

    public function test_saving_the_gateway_settings_forgets_the_failures_and_keeps_the_last_valid_time(): void {
        WebhookDiagnostics::record(WebhookSignature::VALID, self::BOUND, self::NOW);
        self::fail_times(3, self::NOW + WebhookDiagnostics::WRITE_INTERVAL);
        self::assertTrue(WebhookDiagnostics::status(self::stored())['never_matches']);

        SigningDiagnostics::clear_rejection();

        self::assertSame(array('valid_at' => self::NOW, 'never_matches' => false, 'reason' => ''), WebhookDiagnostics::status(self::stored()));
    }

    public function test_saving_the_gateway_settings_writes_nothing_without_failures(): void {
        SigningDiagnostics::clear_rejection();
        self::assertFalse(self::stored());
    }
}
