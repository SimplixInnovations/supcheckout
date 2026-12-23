<?php

namespace Simplixi\SUPCheckout\Tests\Takeover\Onboarding;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Takeover\Onboarding\Bounded;
use Simplixi\SUPCheckout\Takeover\Environment;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\SetupChecks;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Tests\Takeover\PreflightFakeDb;
use Simplixi\SUPCheckout\Tests\Takeover\PreflightFixtures;

/** 0c Task 5: the new-merchant setup checks (spec section 5.5). */
final class SetupChecksTest extends TestCase {
    private const SECRET = 'sk-test-SECRET-0c';
    private const LEGACY_SETTINGS = 'woocommerce_upayments_settings';

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    protected function tearDown(): void {
        \supcheckout_test_reset_wp_options();
        TakeoverState::flush_cache();
    }

    /**
     * @param array<string, mixed> $options  Extra option values.
     * @param array<string, mixed> $extra    Environment overrides.
     * @param array<string, mixed> $settings Gateway settings.
     */
    private static function env(array $options = array(), array $extra = array(), array $settings = array()): Environment {
        // No takeover state is stored in these tests: the gateway uses the name of the official plugin.
        return PreflightFixtures::env($extra + array('option_values' => $options + array(
            self::LEGACY_SETTINGS => $settings + array('enabled' => 'yes', 'api_key' => 'k', 'hmac_signature_key' => 'hmac-k', 'test_mode' => 'yes'),
        )));
    }

    /** @param list<string> $detected */
    private static function run_checks(Environment $env, array $detected = array()): array {
        return (new SetupChecks($env, static function () use ($detected) {
            return $detected;
        }))->run();
    }

    private static function check(array $report, string $id): array {
        foreach ($report['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }
        self::fail('no check ' . $id);
    }

    /** @return array<string, mixed> The seed shape of supcheckout_matrix_seed_wcml(). */
    private static function wcml_seed(): array {
        return array(
            '_wcml_settings' => array(
                'enable_multi_currency' => 2,
                'currency_options' => array(
                    'KWD' => array('rate' => 1, 'gateways_enabled' => 1, 'gateways_settings' => array(
                        Keys::GATEWAY_LEGACY => array('currency' => 'KWD', 'value' => ''),
                        'bacs' => array('currency' => 'KWD', 'value' => ''),
                    )),
                    'SAR' => array('rate' => 12.2, 'gateways_enabled' => 1, 'gateways_settings' => array(
                        Keys::GATEWAY_LEGACY => array('currency' => 'KWD', 'value' => ''),
                    )),
                ),
            ),
            'wcml_payment_gateway_' . Keys::GATEWAY_LEGACY => array('mode' => 'include', 'countries' => array('KW', 'SA')),
        );
    }

    public function test_setup_checks_list_their_checks_in_order(): void {
        $report = self::run_checks(self::env());

        self::assertSame(array('hmac_secret', 'credential', 'clock_skew', 'account_mode', 'currency', 'currency_decimals', 'callback_reachable', 'webhook_signature', 'cache_exclusion', 'cache_layers', 'multilingual', 'test_payment'), array_column($report['checks'], 'id'));
        self::assertTrue($report['ok']);
        self::assertSame(PreflightFixtures::NOW, $report['ran_at']);
        foreach ($report['checks'] as $check) {
            self::assertSame(array('id', 'result', 'code', 'message', 'data'), array_keys($check));
        }
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $options @param array<string, mixed> $extra */
    private static function signature_check(array $record, array $options = array(), array $extra = array(), array $settings = array()): array {
        $record += array('valid_at' => 0, 'failed_at' => 0, 'failures' => 0, 'reason' => '', 'unknown_at' => 0);
        $report = self::run_checks(self::env(array(WebhookDiagnostics::OPTION => $record) + $options, $extra, $settings));
        return self::check($report, 'webhook_signature') + array('report_ok' => $report['ok']);
    }

    public function test_no_signed_notification_yet_is_information_and_never_a_failure(): void {
        $check = self::signature_check(array());

        self::assertSame(array('skipped', 'no_signed_notification', array(), true), array($check['result'], $check['code'], $check['data'], $check['report_ok']));
    }

    public function test_a_few_unconfirmed_signatures_and_old_ones_are_no_warning(): void {
        $now = PreflightFixtures::NOW;
        foreach (array(array('failed_at' => $now - 60, 'failures' => 2), array('failed_at' => $now - 8 * 86400, 'failures' => 3)) as $record) {
            $check = self::signature_check($record + array('reason' => 'mismatch'));
            self::assertSame(array('skipped', 'no_signed_notification'), array($check['result'], $check['code']));
        }
    }

    public function test_the_last_valid_signed_notification_is_shown(): void {
        $check = self::signature_check(array('valid_at' => 1766059200));

        self::assertSame(array('pass', null, array('last_valid_at' => 1766059200)), array($check['result'], $check['code'], $check['data']));
        self::assertStringContainsString('2025-12-18 12:00 UTC', $check['message']);
    }

    /** UPayments accepted our signed status check for these notifications, so the key is right: never send the merchant there. */
    public function test_unconfirmed_signatures_are_a_warning_that_leaves_the_key_alone(): void {
        $check = self::signature_check(array('failed_at' => PreflightFixtures::NOW - 60, 'failures' => 3, 'reason' => 'mismatch'));

        self::assertSame(array('warn', 'webhook_signature_unconfirmed', array('last_valid_at' => null, 'reason' => 'mismatch'), true), array($check['result'], $check['code'], $check['data'], $check['report_ok']));
        self::assertStringContainsString('could not be confirmed', $check['message']);
        self::assertStringContainsString('Secret Key (HMAC) SUPCheckout uses works', $check['message']);
        // The API key can be refused at the same time, so this speaks only for itself.
        self::assertStringContainsString('This warning alone needs no change for payments to work.', $check['message']);
        self::assertDoesNotMatchRegularExpression('/check (the|your) secret key|clock|enter|not affect/i', $check['message']);
    }

    /** The public sandbox Secret Key is built in: a store that uses it has saved none. */
    public function test_the_warning_does_not_say_that_a_key_is_saved_when_the_public_sandbox_key_is_used(): void {
        $check = self::signature_check(array('failed_at' => PreflightFixtures::NOW - 60, 'failures' => 3, 'reason' => 'mismatch'), array(), array(), array(
            'hmac_signature_key' => '', 'api_key' => SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], 'test_mode' => 'yes',
        ));

        self::assertSame('webhook_signature_unconfirmed', $check['code']);
        self::assertStringNotContainsStringIgnoringCase('saved', $check['message']);
    }

    private const UNKNOWN_FORMAT = 'A notification arrived with a signature in a format SUPCheckout does not know yet. This does not affect payments.';

    public function test_a_format_supcheckout_does_not_know_is_neutral_information(): void {
        $check = self::signature_check(array('unknown_at' => PreflightFixtures::NOW - 60));

        self::assertSame(array('skipped', 'signature_format_unknown', array(), true), array($check['result'], $check['code'], $check['data'], $check['report_ok']));
        self::assertSame(self::UNKNOWN_FORMAT, $check['message']);
    }

    /** Anyone with an unpaid order can send one odd signature. */
    public function test_an_unknown_format_is_shown_next_to_the_last_valid_notification(): void {
        $check = self::signature_check(array('valid_at' => 1766059200, 'unknown_at' => PreflightFixtures::NOW - 60));

        self::assertSame(array('pass', null, array('last_valid_at' => 1766059200, 'unknown_format' => true)), array($check['result'], $check['code'], $check['data']));
        self::assertSame('The last UPayments notification with a valid signature arrived on 2025-12-18 12:00 UTC. ' . self::UNKNOWN_FORMAT, $check['message']);
    }

    /** @return array<string, array{0: string|null, 1: bool}> The stored status, and whether the store uses the supcheckout names. */
    public static function takeover_states(): array {
        return array(
            'legacy store, never switched' => array(null, false),
            'idle' => array('idle', false),
            'preflight done' => array('preflight_ok', false),
            'during a copy' => array('copying', false),
            'copied, not switched' => array('verified', false),
            'cut over' => array('cut_over', true),
            'rolled back' => array('rolled_back', false),
            'finalized' => array('finalized', true),
            'fresh install' => array('fresh', true),
            'unreadable record' => array('garbage', false),
        );
    }

    private static function takeover_state(?string $status): void {
        if ($status === 'fresh') {
            self::assertTrue(TakeoverState::record_classification(true));
        } elseif ($status !== null) {
            \update_option(TakeoverState::OPTION, (string) json_encode(array('status' => $status)));
        }
        TakeoverState::flush_cache();
    }

    /** The checks judge the settings the gateway itself uses, never a leftover under the other name. */
    #[DataProvider('takeover_states')]
    public function test_the_checks_read_the_settings_the_gateway_uses(?string $status, bool $switched): void {
        self::takeover_state($status);
        $used = $switched ? Keys::SETTINGS_OPTION : self::LEGACY_SETTINGS;
        self::assertSame($used, 'woocommerce_' . Keys::gateway_id() . '_settings', 'the name WooCommerce builds for the gateway');
        $unused = array_values(array_diff(Keys::all_settings_option_names(), array($used)));
        $probed = array();
        $extra = array('availability' => static function (array $settings) use (&$probed) {
            $probed[] = $settings['api_key'];
            return PreflightFixtures::canonical_success();
        });
        $working = array('api_key' => 'used', 'hmac_signature_key' => 'used-secret', 'test_mode' => 'no');
        $leftover = array('api_key' => 'leftover', 'hmac_signature_key' => 'leftover-secret', 'test_mode' => 'no');
        $run = static function (array $options) use ($extra) {
            return self::run_checks(PreflightFixtures::env($extra + array('option_values' => $options)));
        };

        $report = $run(array($used => $working) + array_fill_keys($unused, $leftover));
        self::assertSame(array('used'), $probed);
        self::assertSame(array('pass', 'pass', 'no_signed_notification'), array(self::check($report, 'hmac_secret')['result'], self::check($report, 'credential')['result'], self::check($report, 'webhook_signature')['code']));

        foreach (array(array(), array($used => array())) as $nothing_saved) {
            $report = $run($nothing_saved + array_fill_keys($unused, $leftover));
            self::assertSame(array('used'), $probed, 'a leftover is never sent');
            self::assertSame(array('fail', 'hmac_secret_missing'), array(self::check($report, 'hmac_secret')['result'], self::check($report, 'hmac_secret')['code']));
        }
    }

    /** The multi-merchant warning of the currency check reads the same settings. */
    #[DataProvider('takeover_states')]
    public function test_the_currency_check_reads_the_settings_the_gateway_uses(?string $status, bool $switched): void {
        self::takeover_state($status);
        $names = array(self::LEGACY_SETTINGS, Keys::SETTINGS_OPTION);
        $fixed = array('enable_multimerchant' => 'yes', 'knet_charge_type' => 'fixed', 'knet_charge' => '1');
        foreach ($names as $name) {
            $check = self::check(self::run_checks(PreflightFixtures::env(array('option_values' => self::wcml_seed() + array($name => $fixed)))), 'currency');
            self::assertSame($name === $names[(int) $switched] ? 'multimerchant_fixed_charge_multicurrency' : null, $check['code'], $name);
        }
    }

    /** Nothing was recorded since, and this run got no verdict: only the old refusal is known. */
    public function test_an_old_refusal_of_our_own_request_is_told_as_an_old_one(): void {
        $now = PreflightFixtures::NOW;
        $no_verdict = array('availability' => static function () { return array('result' => 'cooldown'); });
        foreach (array(array(), array('valid_at' => $now - 200000), array('failed_at' => $now - 200000, 'failures' => 3, 'reason' => 'mismatch')) as $record) {
            foreach (array(86399 => 'own_requests_first', 86400 => 'own_requests_unknown', 199999 => 'own_requests_unknown') as $age => $code) {
                $check = self::signature_check($record, array(SigningDiagnostics::REJECTED_OPTION => array('at' => $now - $age, 'clock_skew' => 0)), $no_verdict);

                self::assertSame(array('skipped', $code, array()), array($check['result'], $check['code'], $check['data']), (string) $age);
                self::assertStringNotContainsString('not affect', $check['message']);
                self::assertSame($code === 'own_requests_unknown', strpos($check['message'], gmdate('Y-m-d H:i', $now - $age) . ' UTC') !== false);
                self::assertSame($code === 'own_requests_unknown', strpos($check['message'], 'does not know whether') !== false);
            }
        }
    }

    /** While UPayments refuses our own requests, payments are affected: no text here may say otherwise. */
    public function test_a_refused_or_unsigned_request_of_our_own_comes_first(): void {
        $now = PreflightFixtures::NOW;
        $refused = array('availability' => static function () {
            return array('result' => 'failure', 'http_status' => 401, 'provider_unavailable' => false, 'signature_rejected' => true);
        });
        $cooldown = array('availability' => static function () {
            return array('result' => 'cooldown');
        });
        $records = array(array(), array('valid_at' => $now - 90), array('unknown_at' => $now - 90), array('failed_at' => $now - 90, 'failures' => 3, 'reason' => 'mismatch'));
        foreach ($records as $record) {
            foreach (array(
                'this run' => self::signature_check($record, array(), $refused),
                'no key' => self::signature_check($record, array(), array(), array('hmac_signature_key' => '', 'test_mode' => 'no')),
                'no key and no API key' => self::signature_check($record, array(), array(), array('hmac_signature_key' => '', 'api_key' => '')),
                'the last status check' => self::signature_check($record, array(SigningDiagnostics::REJECTED_OPTION => array('at' => $now - 30, 'clock_skew' => 0)), $cooldown),
            ) as $case => $check) {
                self::assertSame(array('skipped', 'own_requests_first', array()), array($check['result'], $check['code'], $check['data']), $case);
                self::assertStringNotContainsString('not affect', $check['message']);
                self::assertStringContainsString('Secret Key (HMAC) check', $check['message']);
            }
        }
    }

    public function test_a_refusal_that_is_over_does_not_hide_the_result(): void {
        $now = PreflightFixtures::NOW;
        $cooldown = array('availability' => static function () {
            return array('result' => 'cooldown');
        });
        $record = array('failed_at' => $now - 30, 'failures' => 3, 'reason' => 'mismatch');
        $refusal = static function (int $at) {
            return array(SigningDiagnostics::REJECTED_OPTION => array('at' => $at, 'clock_skew' => 0));
        };
        self::assertSame('warn', self::signature_check($record, $refusal($now - 90), $cooldown)['result'], 'UPayments accepted a later request');
        self::assertSame('warn', self::signature_check($record, $refusal($now - 10))['result'], 'UPayments accepted the request of this run');
    }

    /** UPayments request signing: the Secret Key (HMAC) every request is signed with. */
    public function test_hmac_secret_fails_in_live_mode_when_no_secret_is_saved_and_nothing_is_probed(): void {
        $calls = 0;
        $env = self::env(array(), array('availability' => static function () use (&$calls) {
            $calls++;
            return PreflightFixtures::canonical_success();
        }), array('hmac_signature_key' => '', 'test_mode' => 'no'));

        $report = self::run_checks($env);
        $hmac = self::check($report, 'hmac_secret');
        $credential = self::check($report, 'credential');

        self::assertSame(array('fail', 'hmac_secret_missing', array('test_mode' => false)), array($hmac['result'], $hmac['code'], $hmac['data']));
        self::assertStringContainsString('Merchant API Detail', $hmac['message']);
        self::assertSame(array('skipped', 'secret_missing'), array($credential['result'], $credential['code']));
        self::assertSame('skipped', self::check($report, 'clock_skew')['result']);
        self::assertFalse($report['ok']);
        self::assertSame(0, $calls, 'no provider request without a secret');
    }

    public function test_hmac_secret_passes_with_a_saved_secret_or_the_public_sandbox_default(): void {
        $saved = self::check(self::run_checks(self::env(array(), array(), array('hmac_signature_key' => 'merchant-hmac-secret', 'test_mode' => 'no'))), 'hmac_secret');
        self::assertSame(array('pass', null, array('test_mode' => false, 'source' => 'configured')), array($saved['result'], $saved['code'], $saved['data']));

        $report = self::run_checks(self::env(array(), array(), array('hmac_signature_key' => '', 'api_key' => SigningSecret::PUBLIC_SANDBOX_API_KEYS[0], 'test_mode' => 'yes')));
        $public = self::check($report, 'hmac_secret');
        self::assertSame(array('pass', null, array('test_mode' => true, 'source' => 'public_sandbox')), array($public['result'], $public['code'], $public['data']));
        self::assertTrue($report['ok']);
        $encoded = (string) json_encode($report);
        self::assertStringNotContainsString('merchant-hmac-secret', (string) json_encode(self::run_checks(self::env(array(), array(), array('hmac_signature_key' => 'merchant-hmac-secret')))));
        self::assertStringNotContainsString(SigningSecret::PUBLIC_SANDBOX_SECRET, $encoded);
    }

    /** Round 1 L-2: a saved secret the probe proved wrong never passes. */
    public function test_hmac_secret_fails_when_the_same_run_probe_was_refused_for_its_signature(): void {
        $env = self::env(array(), array('availability' => static function () {
            return array('result' => 'failure', 'http_status' => 401, 'provider_unavailable' => false, 'signature_rejected' => true);
        }), array('hmac_signature_key' => 'wrong-merchant-hmac-secret', 'test_mode' => 'no'));

        $report = self::run_checks($env);
        $hmac = self::check($report, 'hmac_secret');

        self::assertSame(array('fail', 'signature_rejected'), array($hmac['result'], $hmac['code']));
        self::assertSame(array('test_mode' => false, 'source' => 'configured', 'reason' => 'signature_rejected'), $hmac['data']);
        self::assertStringContainsString('check the Secret Key (HMAC) and the server clock', $hmac['message']);
        self::assertSame('fail', self::check($report, 'credential')['result']);
        self::assertFalse($report['ok']);
        self::assertStringNotContainsString('wrong-merchant-hmac-secret', (string) json_encode($report));
    }

    public function test_clock_skew_compares_the_provider_date_with_the_local_clock(): void {
        $probe = static function (int $offset) {
            return static function () use ($offset) {
                // What Gateway::execute_upayments_request() does with the probe's response.
                SigningDiagnostics::observe(201, '{}', gmdate('D, d M Y H:i:s', time() - $offset) . ' GMT');
                return PreflightFixtures::canonical_success();
            };
        };

        $close = self::check(self::run_checks(self::env(array(), array('availability' => $probe(4)))), 'clock_skew');
        self::assertSame('pass', $close['result']);
        self::assertEqualsWithDelta(4, $close['data']['skew_seconds'], 2);

        $far = self::check(self::run_checks(self::env(array(), array('availability' => $probe(-95)))), 'clock_skew');
        self::assertSame(array('warn', 'clock_skew'), array($far['result'], $far['code']));
        self::assertEqualsWithDelta(-95, $far['data']['skew_seconds'], 2);
        self::assertStringContainsString('server clock', $far['message']);

        // No provider answer in this run: an earlier skew is never reported.
        $none = self::check(self::run_checks(self::env(array(), array('availability' => static function () {
            return PreflightFixtures::canonical_success();
        }))), 'clock_skew');
        self::assertSame(array('skipped', 'clock_unchecked'), array($none['result'], $none['code']));
    }

    public function test_the_test_payment_is_deferred(): void {
        $check = self::check(self::run_checks(self::env()), 'test_payment');

        self::assertSame(array('deferred', 'test_payment_ui_driven'), array($check['result'], $check['code']));
    }

    public function test_credential_and_account_mode_checks(): void {
        $report = self::run_checks(self::env());

        self::assertSame('pass', self::check($report, 'credential')['result']);
        $mode = self::check($report, 'account_mode');
        self::assertSame(array('pass', 'hosted', true), array($mode['result'], $mode['data']['mode'], $mode['data']['test_mode']));
    }

    public function test_a_provider_outage_is_reported_with_its_http_status(): void {
        $env = self::env(array(), array('availability' => static function () {
            return array('result' => 'failure', 'provider_unavailable' => true, 'http_status' => 503);
        }));

        $report = self::run_checks($env);
        $credential = self::check($report, 'credential');

        self::assertSame(array('fail', 'credential_unverified', 'provider_unavailable', 503, false), array($credential['result'], $credential['code'], $credential['data']['reason'], $credential['data']['http_status'], $report['ok']));
        self::assertSame('unknown', self::check($report, 'account_mode')['data']['mode']);
    }

    public function test_a_cooldown_warns_without_failing(): void {
        $env = self::env(array(), array('availability' => static function () {
            return array('result' => 'cooldown');
        }));

        $report = self::run_checks($env);
        $credential = self::check($report, 'credential');

        self::assertSame(array('warn', 'cooldown', true), array($credential['result'], $credential['code'], $report['ok']));
    }

    public function test_an_unsupported_store_currency_fails(): void {
        $report = self::run_checks(self::env(array(), array('currency' => 'GBP')));

        $check = self::check($report, 'currency');
        self::assertSame(array('fail', 'currency_unsupported', 'GBP', false), array($check['result'], $check['code'], $check['data']['currency'], $report['ok']));
    }

    public function test_wcml_secondary_currency_outside_the_supported_list_warns(): void {
        $options = array('_wcml_settings' => array(
            'enable_multi_currency' => 2,
            'currency_options' => array('KWD' => array('rate' => 1), 'SAR' => array('rate' => 12), 'XYZ' => array('rate' => 3)),
        ));

        $report = self::run_checks(self::env($options));
        $check = self::check($report, 'currency');

        self::assertSame(array('warn', 'wcml_currency_unsupported', array('XYZ'), true), array($check['result'], $check['code'], $check['data']['unsupported'], $report['ok']));
    }

    public function test_wcml_currencies_are_ignored_unless_multi_currency_is_enabled(): void {
        $options = array('_wcml_settings' => array('enable_multi_currency' => 1, 'currency_options' => array('XYZ' => array('rate' => 3))));

        self::assertSame('pass', self::check(self::run_checks(self::env($options)), 'currency')['result']);
    }

    public function test_store_price_decimals_within_the_currency_minor_units_pass(): void {
        foreach (array(array('KWD', '3'), array('KWD', 2), array('AED', '2'), array('USD', '0')) as $case) {
            $env = self::env(array('woocommerce_price_num_decimals' => $case[1]), array('currency' => $case[0]));

            $check = self::check(self::run_checks($env), 'currency_decimals');

            self::assertSame(array('pass', null), array($check['result'], $check['code']), $case[0] . ' ' . $case[1]);
        }
    }

    public function test_a_store_without_a_price_decimals_option_uses_the_woocommerce_default(): void {
        $check = self::check(self::run_checks(self::env(array(), array('currency' => 'AED'))), 'currency_decimals');

        self::assertSame('pass', $check['result']);
    }

    public function test_store_price_decimals_beyond_the_currency_minor_units_warn(): void {
        $env = self::env(array('woocommerce_price_num_decimals' => '3'), array('currency' => 'AED'));

        $report = self::run_checks($env);
        $check = self::check($report, 'currency_decimals');

        self::assertSame(array('warn', 'currency_decimals_exceed_minor_units'), array($check['result'], $check['code']));
        self::assertSame(array('currency' => 'AED', 'decimals' => 3, 'allowed' => 2), array_intersect_key($check['data'], array('currency' => 1, 'decimals' => 1, 'allowed' => 1)));
        self::assertStringContainsString('AED', $check['message']);
        self::assertTrue($report['ok'], 'report-only: a warning never fails the report');
    }

    public function test_a_wcml_currency_with_more_decimals_than_its_minor_units_warns(): void {
        $options = array(
            'woocommerce_price_num_decimals' => '3',
            '_wcml_settings' => array(
                'enable_multi_currency' => 2,
                'currency_options' => array(
                    'KWD' => array('rate' => 1, 'num_decimals' => '3'),
                    'SAR' => array('rate' => 12.2, 'num_decimals' => 2),
                    'AED' => array('rate' => 12, 'num_decimals' => '3'),
                ),
            ),
        );

        $report = self::run_checks(self::env($options));
        $check = self::check($report, 'currency_decimals');

        self::assertSame(array('warn', 'currency_decimals_exceed_minor_units'), array($check['result'], $check['code']));
        self::assertSame(array('AED', 3, 2), array($check['data']['currency'], $check['data']['decimals'], $check['data']['allowed']));
        self::assertSame(array(array('currency' => 'AED', 'decimals' => 3, 'allowed' => 2)), $check['data']['mismatches']);
        self::assertTrue($report['ok']);
    }

    public function test_every_mismatched_currency_is_listed(): void {
        $options = array(
            'woocommerce_price_num_decimals' => '3',
            '_wcml_settings' => array(
                'enable_multi_currency' => 2,
                'currency_options' => array(
                    'USD' => array('num_decimals' => '4'),
                    'KWD' => array('num_decimals' => '4'),
                ),
            ),
        );

        $check = self::check(self::run_checks(self::env($options, array('currency' => 'AED'))), 'currency_decimals');

        self::assertSame('warn', $check['result']);
        self::assertSame(array('AED', 3, 2), array($check['data']['currency'], $check['data']['decimals'], $check['data']['allowed']));
        self::assertSame(array(
            array('currency' => 'AED', 'decimals' => 3, 'allowed' => 2),
            array('currency' => 'USD', 'decimals' => 4, 'allowed' => 2),
            array('currency' => 'KWD', 'decimals' => 4, 'allowed' => 3),
        ), $check['data']['mismatches']);
    }

    public function test_wcml_decimals_are_ignored_unless_multi_currency_is_enabled(): void {
        $options = array('_wcml_settings' => array('enable_multi_currency' => 1, 'currency_options' => array('AED' => array('num_decimals' => '3'))));

        self::assertSame('pass', self::check(self::run_checks(self::env($options)), 'currency_decimals')['result']);
    }

    public function test_unsupported_or_unreadable_currencies_are_left_to_the_other_checks(): void {
        $options = array('_wcml_settings' => array(
            'enable_multi_currency' => 2,
            'currency_options' => array(
                'XYZ' => array('num_decimals' => '5'),
                'AED' => array('num_decimals' => 'three'),
                'SAR' => array('num_decimals' => array(3)),
                'USD' => 'garbage',
            ),
        ));

        self::assertSame('pass', self::check(self::run_checks(self::env($options)), 'currency_decimals')['result']);
        self::assertSame('pass', self::check(self::run_checks(self::env(array('woocommerce_price_num_decimals' => '5'), array('currency' => 'GBP'))), 'currency_decimals')['result']);
    }

    public function test_the_currency_decimals_check_never_writes(): void {
        self::run_checks(self::env(array('woocommerce_price_num_decimals' => '3'), array('currency' => 'AED')));

        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
    }

    public function test_wcml_per_currency_settings_naming_only_the_legacy_id_warn(): void {
        $report = self::run_checks(self::env(self::wcml_seed()));
        $check = self::check($report, 'multilingual');

        self::assertSame(array('warn', 'wcml_gateway_settings_legacy_only'), array($check['result'], $check['code']));
        self::assertSame(array('new' => false, 'legacy' => true), $check['data']['location_rule']);
        self::assertTrue($check['data']['multi_currency']);
        self::assertSame(array(
            array('code' => 'KWD', 'gateways_enabled' => true, 'new_id' => false, 'legacy_id' => true),
            array('code' => 'SAR', 'gateways_enabled' => true, 'new_id' => false, 'legacy_id' => true),
        ), $check['data']['currencies']);
        self::assertTrue($report['ok'], 'report-only: a warning never fails the report');
    }

    public function test_a_location_rule_naming_only_the_legacy_id_warns(): void {
        $check = self::check(self::run_checks(self::env(array('wcml_payment_gateway_' . Keys::GATEWAY_LEGACY => array('mode' => 'include', 'countries' => array('KW'))))), 'multilingual');

        self::assertSame(array('warn', 'wcml_gateway_settings_legacy_only', array('new' => false, 'legacy' => true)), array($check['result'], $check['code'], $check['data']['location_rule']));
    }

    public function test_settings_naming_the_new_id_as_well_pass(): void {
        $options = self::wcml_seed();
        foreach (array('KWD', 'SAR') as $code) {
            $options['_wcml_settings']['currency_options'][$code]['gateways_settings'][Keys::GATEWAY] = array('currency' => 'KWD', 'value' => '');
        }
        $options['wcml_payment_gateway_' . Keys::GATEWAY] = array('mode' => 'include', 'countries' => array('KW'));

        $check = self::check(self::run_checks(self::env($options)), 'multilingual');

        self::assertSame(array('pass', null, array('new' => true, 'legacy' => true)), array($check['result'], $check['code'], $check['data']['location_rule']));
    }

    public function test_an_option_that_is_not_the_known_shape_reports_unknown_shape(): void {
        $shapes = array(
            'a string' => 'garbage',
            'currency_options not an array' => array('enable_multi_currency' => 2, 'currency_options' => 'x'),
            'a currency that is not an array' => array('enable_multi_currency' => 2, 'currency_options' => array('KWD' => 'x')),
            'gateways_settings not an array' => array('enable_multi_currency' => 2, 'currency_options' => array('KWD' => array('gateways_settings' => 'x'))),
        );

        foreach ($shapes as $label => $value) {
            $check = self::check(self::run_checks(self::env(array('_wcml_settings' => $value))), 'multilingual');
            self::assertSame(array('warn', 'unknown_shape'), array($check['result'], $check['code']), $label);
        }
    }

    public function test_a_store_without_wcml_has_nothing_to_warn_about(): void {
        $check = self::check(self::run_checks(self::env()), 'multilingual');

        self::assertSame('pass', $check['result']);
        self::assertSame(array(false, false, false, array(), array('new' => false, 'legacy' => false)), array($check['data']['wpml_active'], $check['data']['wcml_active'], $check['data']['multi_currency'], $check['data']['currencies'], $check['data']['location_rule']));
    }

    public function test_the_multilingual_check_never_writes(): void {
        self::run_checks(self::env(self::wcml_seed()));

        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
    }

    /**
     * A database whose WPML String Translation tables hold $rows ("name|language" of each
     * completed translation in the admin_texts_woocommerce_gateways context).
     *
     * @param list<string>|null $rows Null: the WPML String Translation tables do not exist.
     */
    private static function wpml_db(?array $rows): PreflightFakeDb {
        return PreflightFixtures::db(array(
            'SHOW TABLES LIKE' => static function (array $args) use ($rows) {
                $table = stripslashes((string) $args[0]);
                return $rows !== null && in_array($table, array('wp_icl_strings', 'wp_icl_string_translations'), true) ? $table : null;
            },
            't.string_id = s.id' => $rows === null ? array() : $rows,
        ));
    }

    /** WPML String Translation is active: only in a separate process, the constant stays. */
    private static function with_wpml_st(): void {
        if (!defined('WPML_ST_VERSION')) {
            define('WPML_ST_VERSION', '3.2.19');
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_wpml_translations_only_under_the_legacy_gateway_strings_warn(): void {
        self::with_wpml_st();
        $db = self::wpml_db(array(
            'supcheckout_gateway_title|ar',
            'upayments_gateway_description|ar',
            'upayments_gateway_title|ar',
            'upayments_gateway_title|fr',
        ));

        $report = self::run_checks(self::env(array(), array('db' => $db)));
        $check = self::check($report, 'multilingual');

        self::assertSame(array('warn', 'wpml_gateway_strings_legacy_only'), array($check['result'], $check['code']));
        self::assertSame(array(
            array('string' => 'supcheckout_gateway_description', 'language' => 'ar'),
            array('string' => 'supcheckout_gateway_title', 'language' => 'fr'),
        ), $check['data']['gateway_strings']['untranslated']);
        self::assertTrue($check['data']['gateway_strings']['checked']);
        self::assertSame(array('wpml_gateway_strings_legacy_only'), $check['data']['codes'], 'codes is always a list');
        self::assertSame(array($check['message']), $check['data']['messages']);
        self::assertStringContainsString('supcheckout_gateway_description', $check['message']);
        self::assertStringContainsString('admin_texts_woocommerce_gateways', $check['message']);
        self::assertTrue($report['ok'], 'report-only: a warning never fails the report');
        $lookup = $db->executed_matching('t.string_id = s.id');
        self::assertCount(1, $lookup, 'one bounded read');
        self::assertStringStartsWith('SELECT ', $lookup[0]['query']);
        self::assertStringContainsString(' LIMIT ', $lookup[0]['query']);
        self::assertContains('admin_texts_woocommerce_gateways', $lookup[0]['args']);
        self::assertContains('wp_icl_string_translations', $lookup[0]['args'], 'the table names are placeholders');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_wpml_gateway_strings_translated_under_both_ids_pass(): void {
        self::with_wpml_st();
        $db = self::wpml_db(array(
            'supcheckout_gateway_description|ar',
            'supcheckout_gateway_title|ar',
            'upayments_gateway_description|ar',
            'upayments_gateway_title|ar',
        ));

        $check = self::check(self::run_checks(self::env(array(), array('db' => $db))), 'multilingual');

        self::assertSame(array('pass', null, array()), array($check['result'], $check['code'], $check['data']['gateway_strings']['untranslated']));
    }

    public function test_a_store_without_wpml_string_translation_reads_no_string_table(): void {
        $db = self::wpml_db(null);

        $check = self::check(self::run_checks(self::env(array(), array('db' => $db))), 'multilingual');

        self::assertSame('pass', $check['result']);
        self::assertFalse($check['data']['gateway_strings']['checked']);
        self::assertSame(array(), $db->executed_matching('t.string_id = s.id'));
    }

    public function test_string_tables_left_by_a_removed_wpml_string_translation_are_not_read(): void {
        // No WPML_ST_VERSION in this process: the plugin is not active, its tables may remain.
        $db = self::wpml_db(array('upayments_gateway_description|ar'));

        $check = self::check(self::run_checks(self::env(array(), array('db' => $db))), 'multilingual');

        self::assertSame(array('pass', false), array($check['result'], $check['data']['gateway_strings']['checked']));
        self::assertSame(array(), $db->executed_matching('SHOW TABLES LIKE'));
        self::assertSame(array(), $db->executed_matching('t.string_id = s.id'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_unknown_string_names_and_languages_are_ignored(): void {
        self::with_wpml_st();
        $db = self::wpml_db(array('upayments_gateway_other|ar', 'upayments_gateway_title|a r;', 'garbage', 'upayments_gateway_title|'));

        self::assertSame('pass', self::check(self::run_checks(self::env(array(), array('db' => $db))), 'multilingual')['result']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_legacy_only_wcml_settings_and_wpml_strings_are_both_reported(): void {
        self::with_wpml_st();
        $db = self::wpml_db(array('upayments_gateway_description|ar'));

        $check = self::check(self::run_checks(self::env(self::wcml_seed(), array('db' => $db))), 'multilingual');

        self::assertSame(array('warn', 'wcml_gateway_settings_legacy_only'), array($check['result'], $check['code']));
        self::assertSame(array('wcml_gateway_settings_legacy_only', 'wpml_gateway_strings_legacy_only'), $check['data']['codes']);
        self::assertStringContainsString('WooCommerce Multilingual gateway settings', $check['message']);
        self::assertStringNotContainsString('supcheckout_gateway_description', $check['message'], 'the lead message only');
        self::assertCount(2, $check['data']['messages']);
        self::assertSame($check['message'], $check['data']['messages'][0]);
        self::assertStringContainsString('supcheckout_gateway_description', $check['data']['messages'][1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_every_combined_message_survives_the_report_bounding_whole(): void {
        self::with_wpml_st();
        $multilingual = self::run_checks(self::env(self::wcml_seed(), array('db' => self::wpml_db(array('upayments_gateway_description|ar')))));
        $currency = self::run_checks(self::env(
            array('_wcml_settings' => array('enable_multi_currency' => 2, 'currency_options' => array('KWD' => array('rate' => 1), 'XYZ' => array('rate' => 3)))),
            array(),
            self::multimerchant('fixed', 'fixed')
        ));

        foreach (array('multilingual' => $multilingual, 'currency' => $currency) as $id => $report) {
            $raw = self::check($report, $id);
            $bounded = self::check(Bounded::document($report), $id);

            self::assertCount(2, $raw['data']['messages'], $id);
            self::assertSame($raw['data']['messages'], $bounded['data']['messages'], $id . ': no message is cut');
            self::assertSame($raw['message'], $bounded['message'], $id);
            foreach ($bounded['data']['messages'] as $message) {
                self::assertLessThanOrEqual(Bounded::STRING_LIMIT, strlen($message), $id);
            }
        }
        self::assertStringContainsString('admin_texts_woocommerce_gateways', self::check(Bounded::document($multilingual), 'multilingual')['data']['messages'][1]);
        self::assertStringEndsWith('SUPCheckout does not change the settings.', self::check(Bounded::document($currency), 'currency')['data']['messages'][1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_wpml_string_check_never_writes(): void {
        self::with_wpml_st();
        self::run_checks(self::env(array(), array('db' => self::wpml_db(array('upayments_gateway_description|ar')))));

        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
    }

    /** @return array<string, mixed> Multi-merchant gateway settings with the given charge types. */
    private static function multimerchant(string $knet_type, string $cc_type, string $knet = '0.250', string $cc = '1.5'): array {
        return array('enable_multimerchant' => 'yes', 'knet_charge' => $knet, 'knet_charge_type' => $knet_type, 'cc_charge' => $cc, 'cc_charge_type' => $cc_type);
    }

    /** @return array<string, mixed> WooCommerce Multilingual with the store currency and SAR. */
    private static function multicurrency(int $mode = 2): array {
        return array('_wcml_settings' => array('enable_multi_currency' => $mode, 'currency_options' => array('KWD' => array('rate' => 1), 'SAR' => array('rate' => 12.2))));
    }

    public function test_a_fixed_multimerchant_charge_under_multicurrency_warns(): void {
        $report = self::run_checks(self::env(self::multicurrency(), array(), self::multimerchant('fixed', 'percentage')));
        $check = self::check($report, 'currency');

        self::assertSame(array('warn', 'multimerchant_fixed_charge_multicurrency'), array($check['result'], $check['code']));
        self::assertSame(array('knet'), $check['data']['fixed_charges']);
        self::assertSame(array('SAR'), $check['data']['other_currencies']);
        self::assertSame(array('multimerchant_fixed_charge_multicurrency'), $check['data']['codes'], 'codes is always a list');
        self::assertSame(array($check['message']), $check['data']['messages']);
        self::assertStringContainsString('order', $check['message']);
        self::assertTrue($report['ok'], 'report-only: a warning never fails the report');
    }

    public function test_fixed_multimerchant_charges_warn_only_with_multicurrency_and_a_charge_to_convert(): void {
        $cases = array(
            'percentage charges' => array(self::multicurrency(), self::multimerchant('percentage', 'percentage')),
            'multi-merchant off' => array(self::multicurrency(), array('enable_multimerchant' => 'no') + self::multimerchant('fixed', 'fixed')),
            'multi-currency off' => array(self::multicurrency(1), self::multimerchant('fixed', 'fixed')),
            'zero fixed charges' => array(self::multicurrency(), self::multimerchant('fixed', 'fixed', '0.000', '0')),
            'no other currency' => array(array('_wcml_settings' => array('enable_multi_currency' => 2, 'currency_options' => array('KWD' => array('rate' => 1)))), self::multimerchant('fixed', 'fixed')),
        );
        foreach ($cases as $label => $case) {
            $check = self::check(self::run_checks(self::env($case[0], array(), $case[1])), 'currency');

            self::assertSame(array('pass', null), array($check['result'], $check['code']), $label);
        }
    }

    public function test_an_unsupported_secondary_currency_and_a_fixed_charge_are_both_reported(): void {
        $options = array('_wcml_settings' => array('enable_multi_currency' => 2, 'currency_options' => array('KWD' => array('rate' => 1), 'XYZ' => array('rate' => 3))));

        $check = self::check(self::run_checks(self::env($options, array(), self::multimerchant('fixed', 'fixed'))), 'currency');

        self::assertSame(array('warn', 'wcml_currency_unsupported'), array($check['result'], $check['code']));
        self::assertSame(array('wcml_currency_unsupported', 'multimerchant_fixed_charge_multicurrency'), $check['data']['codes']);
        self::assertCount(2, $check['data']['messages']);
        self::assertSame($check['message'], $check['data']['messages'][0], 'the lead message only');
        self::assertSame(array('XYZ'), $check['data']['unsupported']);
        self::assertSame(array('knet', 'cc'), $check['data']['fixed_charges']);
    }

    public function test_the_fixed_charge_check_never_writes_and_never_reports_the_charge_value(): void {
        $report = self::run_checks(self::env(self::multicurrency(), array(), self::multimerchant('fixed', 'fixed', '0.737', '0.919')));

        self::assertSame(array(), $GLOBALS['supcheckout_test_options']);
        $json = (string) wp_json_encode(self::check($report, 'currency'));
        self::assertStringNotContainsString('0.737', $json);
        self::assertStringNotContainsString('0.919', $json);
    }

    public function test_cache_layers_report_plugins_and_a_cloudflare_proxy(): void {
        $proxy = self::env(array(), array('http_get' => static function () {
            return array('status' => 200, 'headers' => array('x-supcheckout-probe' => '1', 'cf-ray' => '8a1b2c3d4e5f-KWI'));
        }));

        $quiet = self::check(self::run_checks(self::env(), array('w3tc')), 'cache_layers');
        $proxied = self::check(self::run_checks($proxy, array('w3tc')), 'cache_layers');
        $plugin = self::check(self::run_checks(self::env(), array('litespeed', 'cloudflare')), 'cache_layers');

        self::assertSame(array('pass', array('w3tc'), false), array($quiet['result'], $quiet['data']['plugins'], $quiet['data']['cloudflare_proxied']));
        self::assertSame(array('pass', true), array($proxied['result'], $proxied['data']['cloudflare_proxied']), 'a proxy alone is not a manual purge');
        self::assertSame(array('warn', array('litespeed', 'cloudflare')), array($plugin['result'], $plugin['data']['plugins']), 'the Cloudflare plugin needs a manual purge');
    }

    public function test_a_cached_callback_warns_in_both_cache_checks(): void {
        $env = self::env(array(), array('http_get' => static function () {
            return array('status' => 200, 'headers' => array('x-supcheckout-probe' => '1', 'age' => '42'));
        }));

        $report = self::run_checks($env);
        $layers = self::check($report, 'cache_layers');

        self::assertSame(array('pass', 'warn', 'warn', 'cache_exclusion_missing'), array(self::check($report, 'callback_reachable')['result'], self::check($report, 'cache_exclusion')['result'], $layers['result'], $layers['code']));
    }

    public function test_an_unreachable_callback_fails(): void {
        $env = self::env(array(), array('http_get' => static function () {
            return null;
        }));

        $report = self::run_checks($env);
        $callback = self::check($report, 'callback_reachable');

        self::assertSame(array('fail', 'callback_unreachable', false), array($callback['result'], $callback['code'], $report['ok']));
    }

    public function test_no_check_ever_contains_the_api_key(): void {
        $env = self::env(array(), array('availability' => static function (array $settings) {
            return array('result' => 'failure', 'echo' => $settings['api_key']);
        }), array('api_key' => self::SECRET));

        self::assertFalse(strpos((string) wp_json_encode(self::run_checks($env)), self::SECRET));
    }
}
