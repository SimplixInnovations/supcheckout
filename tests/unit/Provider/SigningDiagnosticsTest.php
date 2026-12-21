<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\SigningSecret;

final class SigningDiagnosticsTest extends TestCase {
    private const NOW = 1766059200;

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        SigningDiagnostics::reset();
        $GLOBALS['supcheckout_test_logged'] = array();
        if (!function_exists('wc_get_logger')) {
            eval('function wc_get_logger() { return new class() {
                public function __call($level, $args) { $GLOBALS["supcheckout_test_logged"][] = $args[0]; }
            }; }');
        }
    }

    protected function tearDown(): void {
        SigningDiagnostics::reset();
    }

    public function test_a_401_invalid_signature_is_recorded_without_any_request_value(): void {
        $date = gmdate('D, d M Y H:i:s', self::NOW - 45) . ' GMT';

        self::assertTrue(SigningDiagnostics::observe(401, '{"status":false,"message":"INVALID_SIGNATURE"}', $date, self::NOW));

        self::assertSame(
            array('at' => self::NOW, 'clock_skew' => 45),
            \get_option(SigningDiagnostics::REJECTED_OPTION)
        );
        self::assertSame(45, SigningDiagnostics::last_clock_skew());
    }

    /** Round 4: the exact body the sandbox returned for an invalid signature on 2026-12-21. */
    public function test_the_observed_sandbox_rejection_body_is_recorded(): void {
        self::assertTrue(SigningDiagnostics::observe(401, '{"error":"Invalid signature"}', '', self::NOW));
        self::assertIsArray(\get_option(SigningDiagnostics::REJECTED_OPTION));
    }

    public function test_other_responses_record_no_refusal(): void {
        self::assertFalse(SigningDiagnostics::observe(401, '{"message":"Unauthenticated."}', '', self::NOW));
        self::assertFalse(SigningDiagnostics::observe(201, '{"status":true}', '', self::NOW));
        self::assertFalse(SigningDiagnostics::observe(0, null, null, self::NOW));
        self::assertFalse(\get_option(SigningDiagnostics::REJECTED_OPTION));
    }

    public function test_clock_skew_comes_from_the_date_header(): void {
        self::assertSame(0, SigningDiagnostics::clock_skew(gmdate('D, d M Y H:i:s', self::NOW) . ' GMT', self::NOW));
        self::assertSame(-31, SigningDiagnostics::clock_skew(gmdate('D, d M Y H:i:s', self::NOW + 31) . ' GMT', self::NOW));
        self::assertNull(SigningDiagnostics::clock_skew('not a date', self::NOW));
        self::assertNull(SigningDiagnostics::clock_skew('', self::NOW));
        self::assertNull(SigningDiagnostics::clock_skew(null, self::NOW));

        SigningDiagnostics::observe(201, '{}', gmdate('D, d M Y H:i:s', self::NOW - 3) . ' GMT', self::NOW);
        self::assertSame(3, SigningDiagnostics::last_clock_skew());
        SigningDiagnostics::observe(201, '{}', '', self::NOW);
        self::assertSame(3, SigningDiagnostics::last_clock_skew(), 'a response without a Date header keeps the last measurement');
    }

    public function test_response_date_reads_the_date_header_case_insensitively(): void {
        self::assertSame('Thu, 18 Dec 2025 12:00:00 GMT', SigningDiagnostics::response_date(array('headers' => array('Date' => 'Thu, 18 Dec 2025 12:00:00 GMT'))));
        self::assertSame('', SigningDiagnostics::response_date(array('headers' => array())));
        self::assertSame('', SigningDiagnostics::response_date(null));
    }

    public function test_a_missing_secret_shows_a_blocking_admin_notice_naming_where_to_find_it(): void {
        $html = SigningDiagnostics::notice_html(array('api_key' => 'merchant-key', 'test_mode' => 'no'), null, self::NOW);

        self::assertStringContainsString('notice-error', $html);
        self::assertStringContainsString('Enter your Secret Key (HMAC) from the UPayments dashboard', $html);
        self::assertStringContainsString('Merchant API Detail', $html);
    }

    public function test_no_missing_secret_notice_when_a_secret_resolves_or_the_gateway_is_off(): void {
        self::assertSame('', SigningDiagnostics::notice_html(array('api_key' => 'k', 'hmac_signature_key' => 's'), null, self::NOW));
        self::assertSame('', SigningDiagnostics::notice_html(array('api_key' => SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], 'test_mode' => 'yes'), null, self::NOW));
        self::assertSame('', SigningDiagnostics::notice_html(array('api_key' => 'k', 'enabled' => 'no'), null, self::NOW));
        self::assertSame('', SigningDiagnostics::notice_html(array('api_key' => ''), null, self::NOW), 'no API key yet: the key notice comes first');
    }

    public function test_a_recorded_refusal_shows_the_signature_diagnosis_for_a_day(): void {
        $settings = array('api_key' => 'k', 'hmac_signature_key' => 's');
        $html = SigningDiagnostics::notice_html($settings, array('at' => self::NOW - 60, 'clock_skew' => null), self::NOW);

        self::assertStringContainsString('Signature rejected: check the Secret Key (HMAC) in the gateway settings and the server clock', $html);
        self::assertSame('', SigningDiagnostics::notice_html($settings, array('at' => self::NOW - SigningDiagnostics::REJECTION_NOTICE_TTL, 'clock_skew' => null), self::NOW));
        self::assertSame('', SigningDiagnostics::notice_html($settings, 'garbage', self::NOW));
    }

    public function test_saving_the_settings_clears_the_refusal(): void {
        SigningDiagnostics::observe(401, 'INVALID_SIGNATURE', '', self::NOW);
        self::assertIsArray(\get_option(SigningDiagnostics::REJECTED_OPTION));

        SigningDiagnostics::clear_rejection();

        self::assertFalse(\get_option(SigningDiagnostics::REJECTED_OPTION));
    }

    public function test_the_messages_never_carry_a_secret(): void {
        foreach (array(SigningDiagnostics::missing_secret_message(), SigningDiagnostics::rejected_message()) as $message) {
            self::assertStringNotContainsString(SigningSecret::PUBLIC_SANDBOX_SECRET, $message);
            self::assertStringNotContainsString('sk_', $message);
        }
    }

    /** Round 1 L-4: the log line names the real cause as a fixed reason code. */
    public function test_each_refusal_logs_its_fixed_reason_code_and_no_secret(): void {
        SigningDiagnostics::refused(SigningDiagnostics::REASON_SECRET_MISSING);
        SigningDiagnostics::refused(SigningDiagnostics::REASON_UNSIGNABLE_REQUEST);
        SigningDiagnostics::observe(401, '{"message":"INVALID_SIGNATURE"}', '', self::NOW);
        SigningDiagnostics::refused('anything else');

        $logged = $GLOBALS['supcheckout_test_logged'];
        self::assertCount(4, $logged);
        self::assertStringStartsWith('[reason=secret_missing] ', $logged[0]);
        self::assertStringStartsWith('[reason=unsignable_request] ', $logged[1]);
        self::assertStringContainsString('not a UPayments API address', $logged[1]);
        self::assertStringStartsWith('[reason=signature_rejected] ', $logged[2]);
        self::assertStringStartsWith('[reason=unsignable_request] ', $logged[3], 'an unknown cause is never echoed into the log');
        foreach ($logged as $line) {
            self::assertStringNotContainsString(SigningSecret::PUBLIC_SANDBOX_SECRET, $line);
        }
        self::assertSame(SigningDiagnostics::REASON_SECRET_MISSING, SigningDiagnostics::refusal_reason(null));
        self::assertSame(SigningDiagnostics::REASON_UNSIGNABLE_REQUEST, SigningDiagnostics::refusal_reason('resolved-secret'));
    }

    /** Round 1 L-7: any write of a gateway settings option (screen, REST, CLI) clears the refusal. */
    public function test_register_clears_the_refusal_on_every_gateway_settings_option_write(): void {
        $GLOBALS['supcheckout_test_hook_calls'] = array();
        $GLOBALS['supcheckout_test_action_calls'] = array();

        SigningDiagnostics::register();

        $hooks = array();
        foreach ($GLOBALS['supcheckout_test_action_calls'] as $call) {
            $hooks[$call[0]] = $call[1];
        }
        self::assertSame(array(SigningDiagnostics::class, 'render_notice'), $hooks['admin_notices']);
        foreach (array('woocommerce_supcheckout_settings', 'woocommerce_upayments_settings', 'woocommerce_your_gateway_id_settings') as $option) {
            self::assertSame(array(SigningDiagnostics::class, 'clear_rejection'), $hooks['update_option_' . $option], $option);
            self::assertSame(array(SigningDiagnostics::class, 'clear_rejection'), $hooks['add_option_' . $option], $option);
        }
        self::assertCount(7, $GLOBALS['supcheckout_test_action_calls']);
    }
}
