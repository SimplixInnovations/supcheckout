<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Payment\UnpaidOrderHold;
use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * Signed notifications while the API key or the Secret Key (HMAC) is missing or wrong, and the
 * check of the open orders after it is corrected. The signature must add nothing and take
 * nothing away: the order is held, checked again and paid once, signed or not.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NotificationSignatureCredentialsTest extends TestCase {
    private const START = 1800000000;
    private const SETTINGS = 'woocommerce_upayments_settings';
    private const RIGHT = array('api_key' => 'right-key', 'hmac_signature_key' => 'right-secret', 'test_mode' => 'no', 'title' => 'KNET');
    private const FORMS = array('unsigned', 'valid', 'wrong');

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'payment-clock.php';
        require_once $support . 'reconciliation-sweep-stubs.php';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        require_once $support . 'php-input.php';
        // The real code ends the request after status_header(); the exception takes the place of exit().
        eval('namespace Simplixi\SUPCheckout\Payment; function status_header($code) { throw new \RuntimeException("answer", (int) $code); }');
        eval('function home_url($path = "", $scheme = null) { return "https://example.test" . $path; }');
        $this->shop();
    }

    protected function tearDown(): void {
        unset($GLOBALS['supcheckout_test_now']);
    }

    private function shop(): void {
        \supcheckout_test_reset_lost_callback();
        \supcheckout_sweep_test_reset();
        TakeoverState::flush_cache();
        $GLOBALS['supcheckout_test_now'] = self::START;
        $GLOBALS['supcheckout_test_action_calls'] = array();
        ReconciliationSweep::register();
        WebhookDiagnostics::register();
        \update_option(self::SETTINGS, self::RIGHT);
        $this->use(self::RIGHT);
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) {
            return self::provider($url);
        };
    }

    /** UPayments: refuses a wrong Secret Key and a wrong API key, else the payment was made. */
    private static function provider(string $url): array {
        $gateway = \WC()->gateway;
        if ($gateway->hmacSecret !== self::RIGHT['hmac_signature_key'] || $gateway->apiKey !== self::RIGHT['api_key']) {
            $message = $gateway->hmacSecret !== self::RIGHT['hmac_signature_key'] ? 'INVALID_SIGNATURE' : 'Unauthenticated.';
            return array('response' => array('code' => 401), 'body' => json_encode(array('status' => false, 'message' => $message)));
        }
        $id = substr((string) preg_replace('#^.*/#', '', $url), strlen('track-'));
        return array('response' => array('code' => 201), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => array(
            'result' => 'CAPTURED',
            'isTerminalStatus' => true,
            'track_id' => 'track-' . $id,
            'merchant_requested_order_id' => 'attempt-' . $id,
            'total_price' => '10.000',
            'currency_type' => 'KWD',
            'reference' => $id,
            'payment_id' => 'payment-' . $id,
            'payment_type' => 'knet',
        )))));
    }

    /** @param array<string, string> $settings */
    private function use(array $settings): void {
        $gateway = \WC()->gateway;
        $gateway->apiKey = $settings['api_key'];
        $gateway->hmacSecret = $settings['hmac_signature_key'];
        $gateway->sandbox = $settings['test_mode'] === 'yes';
    }

    /**
     * Saves the settings and runs the hooks WordPress runs for a changed option.
     *
     * @param array<string, string> $changes Changes to the right settings.
     * @return list<string> The classes that were called.
     */
    private function save(array $changes = array()): array {
        $old = \get_option(self::SETTINGS);
        $new = $changes + self::RIGHT;
        \update_option(self::SETTINGS, $new);
        $this->use($new);
        $called = array();
        foreach ($GLOBALS['supcheckout_test_action_calls'] as $call) {
            if ($call[0] === 'update_option_' . self::SETTINGS && $old !== $new) {
                \call_user_func_array($call[1], array_slice(array($old, $new, self::SETTINGS), 0, $call[3]));
                $called[] = (string) substr((string) strrchr($call[1][0], '\\'), 1);
            }
        }
        sort($called);
        return $called;
    }

    /** One notification for a new order, through the notification route up to the HTTP answer. */
    private function notify(string $form, int $id = 42): void {
        \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('created' => self::START - 600));
        $body = 'track_id=track-' . $id . '&requested_order_id=attempt-' . $id;
        $uri = '/wc-api/wc_upayments/?wc_order_id=' . $id;
        $time = (string) \time();
        $_GET = array('wc_order_id' => (string) $id);
        parse_str($body, $_POST);
        $_SERVER = array('REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri);
        if ($form !== 'unsigned') {
            // UPayments signs with the merchant's real key, whatever is saved here.
            $signed = hash_hmac('sha256', $time . 'POSThttps://example.test' . $uri . $body, 'right-secret', true);
            $_SERVER += array('HTTP_X_TIMESTAMP' => $time, 'HTTP_X_SIGNATURE' => base64_encode($form === 'valid' ? $signed : str_repeat('x', 32)));
        }
        \SUPCheckout_Test_Php_Input::set($body);
        try {
            PaymentLifecycle::handle_callback();
            self::fail('the request must be answered');
        } catch (\RuntimeException $answer) {
            self::assertSame(array('answer', 200), array($answer->getMessage(), $answer->getCode()));
        } finally {
            \SUPCheckout_Test_Php_Input::restore();
        }
    }

    private function saved(int $id = 42): array {
        return \SUPCheckout_Test_Lost_Callback_Order::$saved[$id];
    }

    private function requests(): int {
        return count($GLOBALS['supcheckout_test_http_calls']);
    }

    /** @return array{valid_at:int, last_at:int, unconfirmed:bool, unknown_format:bool, reason:string} */
    private static function signature_state(): array {
        return WebhookDiagnostics::status(\get_option(WebhookDiagnostics::OPTION), \time());
    }

    private function assert_paid_once(int $id = 42): void {
        self::assertSame(array('processing', array('payment-' . $id)), array($this->saved($id)['status'], $this->saved($id)['completed_with']));
    }

    /** @return array<string, array{0: array<string, string>, 1: int}> What is wrong, and the requests of one notification. */
    public static function credentials(): array {
        return array(
            'no Secret Key' => array(array('hmac_signature_key' => ''), 0),
            'no API key' => array(array('api_key' => ''), 0),
            'refused with INVALID_SIGNATURE' => array(array('hmac_signature_key' => 'wrong-secret'), 1),
            'refused with a plain 401' => array(array('api_key' => 'wrong-key'), 1),
        );
    }

    /** @param array<string, string> $wrong */
    #[DataProvider('credentials')]
    public function test_a_notification_the_keys_made_impossible_to_check_is_held_and_paid_after_the_correction(array $wrong, int $requests): void {
        $held = array();
        foreach (self::FORMS as $form) {
            $this->shop();
            $this->save($wrong);
            $GLOBALS['supcheckout_sweep_test']['credential_checks'] = array();

            $this->notify($form);

            self::assertSame($requests, $this->requests(), $form);
            self::assertSame('pending', $this->saved()['status'], $form);
            self::assertFalse(UnpaidOrderHold::filter(true, new \SUPCheckout_Test_Lost_Callback_Order(42)), $form . ': WooCommerce must not cancel it');
            $held[$form] = $this->saved();
            $state = \get_option(WebhookDiagnostics::OPTION);
            if ($form === 'valid' && !isset($wrong['hmac_signature_key'])) {
                self::assertSame(array(true, 0), array($state['valid_at'] > 0, $state['failures']), 'the signature is valid even though the API key is wrong');
            } else {
                self::assertFalse($state, $form . ': no failure of the notification');
            }

            self::assertSame(array('CredentialRecheck', 'WebhookDiagnostics'), $this->save(), $form . ': each once');
            self::assertSame(array(self::START + 60), $GLOBALS['supcheckout_sweep_test']['credential_checks'], $form . ': one check');
            $GLOBALS['supcheckout_test_now'] = self::START + 60;
            ReconciliationSweep::run('credentials');

            self::assertSame($requests + 1, $this->requests(), $form);
            $this->assert_paid_once();
            self::assertSame($state, \get_option(WebhookDiagnostics::OPTION), $form . ': the check says nothing about a signature');
        }
        self::assertSame($held['unsigned'], $held['valid']);
        self::assertSame($held['unsigned'], $held['wrong']);
    }

    /** @return array<string, array{0: array<string, string>, 1: int, 2: bool}> Change, scheduled checks, and whether the warning ends. */
    public static function saves(): array {
        return array(
            'another Secret Key' => array(array('hmac_signature_key' => 'second-secret'), 1, true),
            'another API key' => array(array('api_key' => 'second-key'), 1, false),
            'the Secret Key is removed' => array(array('hmac_signature_key' => ''), 0, true),
            'only the title' => array(array('title' => 'Cards'), 0, false),
        );
    }

    /** @param array<string, string> $change */
    #[DataProvider('saves')]
    public function test_one_save_starts_at_most_one_check_and_ends_the_warning_only_for_another_secret_key(array $change, int $checks, bool $ends): void {
        $warning = array('valid_at' => 0, 'failed_at' => \time(), 'failures' => 3, 'reason' => 'mismatch', 'unknown_at' => 0);
        \update_option(WebhookDiagnostics::OPTION, $warning);

        self::assertSame(array('CredentialRecheck', 'WebhookDiagnostics'), $this->save($change));

        self::assertCount($checks, $GLOBALS['supcheckout_sweep_test']['credential_checks']);
        self::assertSame(!$ends, self::signature_state()['unconfirmed']);
        self::assertSame(0, $this->requests());
        self::assertSame(array(), $this->save($change), 'the same settings again: WordPress runs no hook');
    }

    public function test_after_the_correction_the_signature_is_judged_with_the_new_key(): void {
        $this->save(array('hmac_signature_key' => 'wrong-secret'));
        $this->notify('valid');
        $this->save();
        ReconciliationSweep::run('credentials');
        self::assertFalse(\get_option(WebhookDiagnostics::OPTION));

        $this->notify('valid', 43);
        $this->assert_paid_once(43);
        self::assertGreaterThan(0, self::signature_state()['valid_at']);
    }

    private static function use_up(string $source): void {
        for ($i = 0; $i < 40; $i++) {
            StatusRateGate::acquire(\WC()->gateway, $source);
        }
    }

    /** Signed notifications have taken every slot they may: the check still gets three, and no order is lost. */
    public function test_the_check_after_a_correction_keeps_its_slots_and_loses_no_order(): void {
        $this->save(array('hmac_signature_key' => ''));
        for ($id = 1; $id <= 5; $id++) {
            $this->notify('valid', $id);
        }
        $this->save();
        self::use_up('webhook');
        self::use_up(StatusRateGate::SIGNED_WEBHOOK);

        ReconciliationSweep::run('credentials');

        self::assertSame(3, $this->requests());
        for ($id = 1; $id <= 5; $id++) {
            if ($id > 3) {
                self::assertSame('pending', $this->saved($id)['status']);
                self::assertFalse(UnpaidOrderHold::filter(true, new \SUPCheckout_Test_Lost_Callback_Order($id)), 'still held');
                self::assertArrayHasKey('simplixpay_upayments_reconcile_order[' . $id . ']', $GLOBALS['supcheckout_test_cron'], 'its own re-check waits');
                $GLOBALS['supcheckout_test_now'] = self::START + 60;
                unset($GLOBALS['supcheckout_test_cron']['simplixpay_upayments_reconcile_order[' . $id . ']']);
                PaymentLifecycle::reconcile_order($id);
            }
            $this->assert_paid_once($id);
        }
        self::assertSame(5, $this->requests());
    }

    /** The check of ten orders starts at the other end, so it takes no slot reserved for a signed notification. */
    public function test_a_signed_notification_during_the_check_is_still_answered_at_once(): void {
        $this->save(array('hmac_signature_key' => ''));
        for ($id = 1; $id <= 3; $id++) {
            $this->notify('unsigned', $id);
        }
        $this->save();
        self::use_up('webhook');
        ReconciliationSweep::run('credentials');
        for ($id = 1; $id <= 3; $id++) {
            $this->assert_paid_once($id);
        }

        $this->notify('unsigned', 50);
        self::assertSame(array('pending', 3), array($this->saved(50)['status'], $this->requests()), 'made-up callbacks used up what an unsigned one may take');
        $this->notify('valid', 51);
        $this->assert_paid_once(51);
        self::assertSame(4, $this->requests());
    }
}
