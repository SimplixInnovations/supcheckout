<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\CredentialRecheck;
use Simplixi\SUPCheckout\Payment\ReconciliationSweep;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * The run after a change of the API key or the Secret Key (HMAC) asks about ten orders. While
 * orders are left whose notification was never checked with these credentials, another run
 * follows five minutes later, and the chain always ends.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CredentialFollowUpTest extends TestCase {
    private const START = 1800000000;
    private const TRACK = '_simplixpay_upayments_unverified_track_v1';
    private const REQUESTED = '_simplixpay_upayments_unverified_requested_v1';
    private const SWEPT = '_supcheckout_sweep_checked_at_v1';
    private const CHAIN = 'supcheckout_credentials_checked_since';
    private const SETTINGS = 'woocommerce_upayments_settings';

    protected function setUp(): void {
        $support = dirname(__DIR__, 2) . '/support/';
        require_once $support . 'payment-clock.php';
        require_once $support . 'reconciliation-sweep-stubs.php';
        require_once $support . 'wordpress-payment-runtime.php';
        require_once $support . 'lost-callback-fixture.php';
        \supcheckout_test_reset_lost_callback();
        \supcheckout_sweep_test_reset();
        $GLOBALS['supcheckout_test_now'] = self::START;
        self::answer();
    }

    protected function tearDown(): void {
        foreach ($GLOBALS['supcheckout_test_order_queries'] as $query) {
            self::assertTrue(!in_array('on-hold', (array) ($query['status'] ?? array()), true) || $query['created_via'] === 'supcheckout_renewal', 'no other order on hold is ever read');
        }
        unset($GLOBALS['supcheckout_test_now']);
    }

    /** UPayments' answer to every question; a code other than 201 refuses it. */
    private static function answer(int $code = 201, string $message = ''): void {
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($code, $message) {
            $track = (string) preg_replace('#^.*/#', '', $url);
            $id = substr($track, strlen('track-'));
            return array('response' => array('code' => $code), 'body' => json_encode($code !== 201 ? array('status' => false, 'message' => $message) : array('status' => true, 'data' => array('transaction' => array(
                'result' => 'CAPTURED', 'isTerminalStatus' => true, 'track_id' => $track, 'merchant_requested_order_id' => 'attempt-' . $id, 'total_price' => '10.000',
                'currency_type' => 'KWD', 'reference' => $id, 'payment_id' => 'payment-' . $id, 'payment_type' => 'knet',
            )))));
        };
    }

    /** Orders whose notification was kept. An hourly run with the wrong API key has already counted them. */
    private static function kept(int $from, int $to, array $state = array(), array $meta = array()): void {
        for ($id = $from; $id <= $to; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, $state + array(
                'created' => self::START - 7200,
                'meta' => $meta + array(self::TRACK => 'track-' . $id, self::REQUESTED => 'attempt-' . $id, self::SWEPT => self::START - 600),
            ));
        }
    }

    private static function renewals(int $from, int $to): void {
        self::kept($from, $to, array('status' => 'on-hold', 'via' => 'supcheckout_renewal'));
    }

    /** The merchant saves another Secret Key. */
    private static function save_the_keys(string $secret = 'secret-2'): void {
        $settings = array('api_key' => 'key-1', 'hmac_signature_key' => 'secret-1', 'test_mode' => 'no');
        CredentialRecheck::settings_updated($settings, array('hmac_signature_key' => $secret) + $settings, self::SETTINGS);
    }

    /** @return array{credentials: list<int>, credentials_rest: list<int>} Seconds from now to the waiting runs. */
    private static function waiting(): array {
        $from_now = static function (array $times) { return array_map(static function ($time) { return $time - $GLOBALS['supcheckout_test_now']; }, $times); };
        return array('credentials' => $from_now($GLOBALS['supcheckout_sweep_test']['credential_checks']), 'credentials_rest' => $from_now($GLOBALS['supcheckout_sweep_test']['credential_rests']));
    }

    /** Action Scheduler runs the next waiting run at its time. @return string|null Its argument; null when none waits. */
    private static function next_run(): ?string {
        $waiting = array_filter(array('credentials' => $GLOBALS['supcheckout_sweep_test']['credential_checks'], 'credentials_rest' => $GLOBALS['supcheckout_sweep_test']['credential_rests']));
        if ($waiting === array()) {
            return null;
        }
        self::assertSame(1, count($waiting), 'never two runs at once');
        self::assertCount(1, current($waiting));
        $only = (string) key($waiting);
        $GLOBALS['supcheckout_test_now'] = current($waiting)[0];
        $GLOBALS['supcheckout_sweep_test'][$only === 'credentials' ? 'credential_checks' : 'credential_rests'] = array();
        self::free_the_requests();
        $GLOBALS['supcheckout_sweep_test']['running'] = array($only);
        ReconciliationSweep::run($only);
        $GLOBALS['supcheckout_sweep_test']['running'] = array();
        return $only;
    }

    /** @return int How many runs there were until none waited. */
    private static function run_all(int $limit = 30): int {
        for ($runs = 0; self::next_run() !== null; $runs++) {
            self::assertLessThan($limit, $runs, 'the chain must end');
        }
        return $runs;
    }

    /** The requests of a minute are free again. */
    private static function free_the_requests(): void {
        foreach (array_keys($GLOBALS['supcheckout_test_options']) as $name) {
            if (strpos((string) $name, 'upay_status_v1_') !== false) {
                unset($GLOBALS['supcheckout_test_options'][$name]);
            }
        }
    }

    /** @return list<int> Orders UPayments was asked about, in order. */
    private static function asked(): array {
        return array_map(static function ($url) { return (int) substr((string) strrchr($url, '-'), 1); }, array_column($GLOBALS['supcheckout_test_http_calls'], 'url'));
    }

    private static function order_status(int $id): string { return \SUPCheckout_Test_Lost_Callback_Order::$saved[$id]['status']; }

    public function test_every_held_order_is_paid_by_a_chain_of_runs_and_then_none_waits(): void {
        self::kept(1, 24);
        self::save_the_keys();

        self::assertSame('credentials', self::next_run());
        self::assertSame(range(1, 10), self::asked());
        self::assertSame(array('credentials' => array(), 'credentials_rest' => array(300)), self::waiting());
        self::assertSame('credentials_rest', self::next_run());
        self::assertSame(range(1, 20), self::asked());
        self::assertSame('credentials_rest', self::next_run());

        self::assertSame(range(1, 24), self::asked(), 'each order once');
        self::assertNull(self::next_run());
        self::assertSame(array_fill(0, 24, 'processing'), array_map(array(self::class, 'order_status'), range(1, 24)));
        self::assertSame(self::START + 60 + 600, $GLOBALS['supcheckout_test_now']);
    }

    /** RR-9: 16 renewals behind 12 ordinary orders. */
    public function test_waiting_renewals_are_reached_after_the_ordinary_orders(): void {
        self::renewals(1, 16);
        self::kept(31, 36);
        self::kept(37, 42, array('status' => 'failed'));
        self::save_the_keys();

        self::assertSame(3, self::run_all());

        self::assertSame(array_merge(range(31, 42), range(1, 16)), self::asked());
        self::assertSame(array_fill(0, 16, 'processing'), array_map(array(self::class, 'order_status'), range(1, 16)));
    }

    public function test_ten_orders_need_no_second_run(): void {
        self::kept(1, 10);
        self::save_the_keys();

        self::assertSame(1, self::run_all());

        self::assertCount(10, self::asked());
    }

    /** Free places of the first run go to the orders of the hourly run, as before. */
    public function test_the_first_run_also_asks_about_the_other_open_orders(): void {
        self::kept(1, 2);
        \SUPCheckout_Test_Lost_Callback_Order::create(50, 'attempt-50', array('created' => self::START - 7200, 'meta' => array(
            '_simplixpay_upayments_status_track_v1' => 'track-50', '_simplixpay_upayments_status_requested_v1' => 'attempt-50',
        )));
        self::save_the_keys();

        self::assertSame(1, self::run_all());

        self::assertSame(array(1, 2, 50), self::asked());
        self::assertContains(array('update', self::CHAIN, array('since' => self::START + 60, 'blocked' => array()), false), $GLOBALS['supcheckout_test_option_calls'], 'the time is not autoloaded');
    }

    /** The first run asks about other orders too; the ones after it ask only about unchecked notifications. */
    public function test_the_following_runs_leave_every_other_order_alone(): void {
        self::kept(1, 11);
        $answered = array('meta' => array('_simplixpay_upayments_status_track_v1' => 'track-50', '_simplixpay_upayments_status_requested_v1' => 'attempt-50'), 'created' => self::START - 7200);
        \SUPCheckout_Test_Lost_Callback_Order::create(50, 'attempt-50', $answered);
        self::kept(51, 51, array('status' => 'on-hold'));
        self::kept(52, 52, array('status' => 'cancelled'));
        // Its notification comes after the change, so it was asked about with the new keys.
        self::kept(53, 53, array('created' => self::START + 100), array(self::SWEPT => self::START + 200));
        \SUPCheckout_Test_Lost_Callback_Order::create(54, 'attempt-54', array('created' => self::START + 100, 'meta' => array(self::TRACK => 'track-54', self::REQUESTED => 'attempt-54')));
        self::save_the_keys();

        self::assertSame(2, self::run_all());

        self::assertSame(range(1, 11), self::asked());
    }

    /** @return array<string, array{0: int, 1: string, 2: int, 3: int}> Answer, message, requests and runs. */
    public static function refusals(): array {
        return array(
            'the signature is refused' => array(401, 'INVALID_SIGNATURE', 1, 1),
            'a plain 401 counts, once for each order' => array(401, 'Unauthenticated.', 24, 3),
            'UPayments does not know the payments' => array(404, '', 24, 3),
        );
    }

    #[DataProvider('refusals')]
    public function test_the_chain_ends_when_the_keys_are_still_wrong(int $code, string $message, int $requests, int $runs): void {
        self::kept(1, 12);
        self::renewals(13, 24);
        self::answer($code, $message);
        self::save_the_keys();

        self::assertSame($runs, self::run_all());

        self::assertCount($requests, self::asked());
        self::answer();
        $GLOBALS['supcheckout_test_cron'] = array();
        $GLOBALS['supcheckout_test_http_calls'] = array();
        self::save_the_keys('secret-3');
        self::assertSame(3, self::run_all(), 'the right keys start again from the beginning');
        self::assertSame(range(1, 24), self::asked());
    }

    public function test_the_chain_ends_when_the_keys_are_removed(): void {
        self::kept(1, 24);
        self::save_the_keys();
        self::next_run();
        \WC()->gateway->hmacSecret = '';
        $queries = count($GLOBALS['supcheckout_test_order_queries']);

        self::assertSame(1, self::run_all());

        self::assertCount(10, self::asked());
        self::assertCount($queries, $GLOBALS['supcheckout_test_order_queries'], 'no order is even looked for');
    }

    /** Also when some orders of the same run were still accepted. */
    public function test_a_refused_signature_in_the_middle_of_a_run_ends_the_chain(): void {
        self::kept(1, 24);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer) {
            return strpos($url, 'track-3') === false ? $answer($url) : array('response' => array('code' => 401), 'body' => '{"status":false,"message":"INVALID_SIGNATURE"}');
        };
        self::save_the_keys();

        self::assertSame(1, self::run_all());

        self::assertSame(array(1, 2, 3), self::asked());
    }

    /** The requests of the minute are used up: the orders keep their own check, and the chain ends. */
    public function test_an_order_that_our_own_limit_refuses_is_left_to_its_own_check(): void {
        self::kept(1, 24);
        self::save_the_keys();
        $GLOBALS['supcheckout_test_now'] += 60;
        while (\Simplixi\SUPCheckout\Payment\StatusRateGate::acquire(\WC()->gateway, 'reconcile')) {
            continue;
        }
        $GLOBALS['supcheckout_sweep_test']['credential_checks'] = array();
        ReconciliationSweep::run('credentials');

        self::assertSame(array(), self::asked());
        self::assertCount(10, $GLOBALS['supcheckout_test_cron'], 'each has a check of its own');
        self::assertSame(array(300), self::waiting()['credentials_rest']);
        self::assertSame(2, self::run_all());
        self::assertSame(range(11, 24), self::asked());
    }

    /** Orders with a check of their own are passed over, however many there are. */
    public function test_many_orders_with_their_own_check_hide_no_other_order(): void {
        self::kept(1, 70);
        self::kept(101, 103);
        foreach (range(1, 70) as $id) {
            wp_schedule_single_event(self::START + 1800, 'simplixpay_upayments_reconcile_order', array($id));
        }
        self::save_the_keys();

        self::assertSame(1, self::run_all());

        self::assertSame(range(101, 103), self::asked());
    }

    /** The merchant saves other keys while a run waits: one run waits, and it starts from the beginning. */
    public function test_another_change_replaces_the_run_that_waits(): void {
        self::kept(1, 24);
        self::answer(401, 'Unauthenticated.');
        self::save_the_keys();
        self::next_run();
        self::assertSame(array('credentials' => array(), 'credentials_rest' => array(300)), self::waiting());

        self::answer();
        self::save_the_keys('secret-3');

        self::assertSame(array('credentials' => array(60), 'credentials_rest' => array()), self::waiting());
        $GLOBALS['supcheckout_test_http_calls'] = array();
        self::assertSame(3, self::run_all());
        self::assertSame(range(1, 24), self::asked());
    }

    /** The change comes while a run is asking: its new run is enough. */
    public function test_a_change_during_a_run_leaves_only_the_new_run_waiting(): void {
        self::kept(1, 24);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer) {
            if (strpos($url, 'track-10') !== false) {
                self::save_the_keys('secret-3');
            }
            return $answer($url);
        };
        self::save_the_keys();
        self::next_run();

        self::assertSame(array('credentials' => array(60), 'credentials_rest' => array()), self::waiting());
        self::assertSame(2, self::run_all());
        self::assertSame(range(1, 24), self::asked());
    }

    /** The change comes when a run has just begun, before it looks for the next one. */
    public function test_a_run_schedules_nothing_beside_the_run_after_a_newer_change(): void {
        self::kept(1, 24);
        self::save_the_keys();
        self::next_run();
        $GLOBALS['supcheckout_sweep_test']['credential_rests'] = array();
        self::save_the_keys('secret-3');
        self::free_the_requests();

        ReconciliationSweep::run('credentials_rest');

        self::assertSame(array('credentials' => array(60), 'credentials_rest' => array()), self::waiting());
        self::assertSame(1, self::run_all());
        self::assertSame(range(1, 24), self::asked());
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> Orders that cannot be saved, runs, and payments of the 12 others. */
    public static function orders_that_cannot_be_saved(): array {
        return array('some' => array(3, 2, 12), 'a whole batch' => array(10, 3, 12));
    }

    /** Another plugin stops their sweep time from being saved, so they are never "checked". */
    #[DataProvider('orders_that_cannot_be_saved')]
    public function test_orders_that_cannot_be_saved_never_keep_the_chain_alive(int $broken, int $runs, int $paid): void {
        self::kept(1, $broken);
        self::kept(31, 42);
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_save = range(1, $broken);
        $right = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($right) {
            return (int) substr((string) strrchr($url, '-'), 1) > 30 ? $right($url) : array('response' => array('code' => 403), 'body' => '{}');
        };
        self::save_the_keys();

        self::assertSame($runs, self::run_all());

        self::assertCount($paid, array_filter(array_map(array(self::class, 'order_status'), range(31, 42)), static function ($status) { return $status === 'processing'; }));
    }

    /** The payment of such an order cannot be saved either, so every question repeats its emails. */
    public function test_an_order_that_cannot_be_saved_is_asked_about_once_in_a_chain(): void {
        $blocked = array(1, 2, 3, 4, 5, 6, 7, 8, 60);
        self::kept(1, 8);
        self::kept(11, 34);
        self::renewals(60, 61);
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_save = $blocked;
        self::save_the_keys();

        self::next_run();
        self::assertSame(array('since' => self::START + 60, 'blocked' => range(1, 8)), $GLOBALS['supcheckout_test_options'][self::CHAIN], 'only the orders that could not be saved are kept');
        self::assertSame(3, self::run_all());

        self::assertSame(array_merge(range(1, 8), range(11, 34), array(60, 61)), self::asked(), 'each order once');
        self::assertSame(array_fill(0, 24, 'processing'), array_map(array(self::class, 'order_status'), range(11, 34)));
        self::assertSame($blocked, $GLOBALS['supcheckout_test_options'][self::CHAIN]['blocked']);
        foreach ($GLOBALS['supcheckout_test_option_calls'] as $call) {
            self::assertTrue($call[1] !== self::CHAIN || $call[0] !== 'update' || $call[3] === false, 'the list is never autoloaded');
        }

        // The hourly run and another change of the keys take them as before.
        $GLOBALS['supcheckout_test_now'] += 21600;
        self::free_the_requests();
        $GLOBALS['supcheckout_test_http_calls'] = array();
        ReconciliationSweep::run();
        self::assertSame(range(1, 8), self::asked());
        $GLOBALS['supcheckout_test_http_calls'] = array();
        self::save_the_keys('secret-3');
        self::assertSame(1, self::run_all());
        self::assertSame($blocked, self::asked());
    }

    /** A run ends in time when UPayments is slow, and the next one goes on. */
    public function test_slow_answers_leave_the_rest_to_the_next_run(): void {
        self::kept(1, 6);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer) {
            $GLOBALS['supcheckout_test_now'] += 60;
            return $answer($url);
        };
        self::save_the_keys();

        self::next_run();
        self::assertSame(range(1, 4), self::asked());
        self::assertSame(1, self::run_all());

        self::assertSame(range(1, 6), self::asked());
    }

    /** The list of orders that cannot be saved is bounded, and the chain ends when it is full. */
    public function test_a_chain_ends_when_a_hundred_orders_cannot_be_saved(): void {
        self::kept(1, 125);
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_save = range(1, 120);
        self::save_the_keys();

        self::assertSame(10, self::run_all());

        self::assertSame(range(1, 100), self::asked());
        self::assertSame(range(1, 100), $GLOBALS['supcheckout_test_options'][self::CHAIN]['blocked']);
    }

    /** Without the list, an order that cannot be saved could come back: nothing is asked, and the chain ends. */
    public function test_the_chain_ends_when_its_list_cannot_be_saved(): void {
        self::kept(1, 24);
        self::save_the_keys();
        self::next_run();
        $GLOBALS['supcheckout_test_get_option_filter'] = static function ($name, $value) {
            return $name === self::CHAIN ? array('since' => self::START + 60, 'blocked' => array()) : $value;
        };

        self::assertSame(1, self::run_all());

        self::assertSame(range(1, 10), self::asked());
    }

    /** The server stops at an order that cannot be saved: the next run goes on behind it. */
    public function test_a_run_that_is_cut_off_at_such_an_order_is_continued_behind_it(): void {
        self::kept(1, 14);
        \SUPCheckout_Test_Lost_Callback_Order::$refuse_save = array(1);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $at_that_moment = null;
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer, &$at_that_moment) {
            $at_that_moment = $at_that_moment ?? $GLOBALS['supcheckout_test_options'][self::CHAIN];
            return $answer($url);
        };
        self::save_the_keys();
        self::next_run();

        self::assertSame(array('since' => self::START + 60, 'blocked' => array(1)), $at_that_moment, 'it is kept before the question');
    }

    /** Whether it was saved is unknown, so the chain must not ask about it again. */
    public function test_an_order_that_cannot_be_read_after_the_question_counts_as_not_saved(): void {
        self::kept(1, 14);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer) {
            unset($GLOBALS['supcheckout_test_status_orders'][1]);
            return $answer($url);
        };
        self::save_the_keys();
        self::next_run();

        self::assertSame(array(1), $GLOBALS['supcheckout_test_options'][self::CHAIN]['blocked']);
    }

    /** @return array<string, array{0: bool}> */
    public static function ends_of_the_old_run(): array {
        return array('nothing is left for it' => array(false), 'its keys are refused' => array(true));
    }

    /** RR-11: the keys changed again, and the run after that change works while the old one still waits for UPayments. */
    #[DataProvider('ends_of_the_old_run')]
    public function test_an_old_run_leaves_the_runs_of_a_newer_change_alone(bool $is_refused): void {
        self::kept(1, 4);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer, $is_refused) {
            if (strpos($url, 'track-3') === false) {
                return $answer($url);
            }
            $GLOBALS['supcheckout_test_http_response'] = $answer;
            self::save_the_keys('secret-3');
            self::kept(11, 25, array('created' => self::START + 90));
            self::next_run();
            self::assertSame(array('credentials' => array(), 'credentials_rest' => array(300)), self::waiting());
            return $is_refused ? array('response' => array('code' => 401), 'body' => '{"status":false,"message":"INVALID_SIGNATURE"}') : $answer($url);
        };
        self::save_the_keys();
        self::next_run();

        self::assertSame(array('credentials' => array(), 'credentials_rest' => array(300)), self::waiting(), 'the next run of the new chain still waits');
        $asked = count(self::asked());
        self::assertSame(1, self::run_all());
        self::assertSame(array_fill(0, 15, 'processing'), array_map(array(self::class, 'order_status'), range(11, 25)));
        self::assertGreaterThan($asked, count(self::asked()));
        self::assertSame(1, count(array_keys(self::asked(), 4, true)), 'the old run asks nothing more');
        self::assertContains(array(self::CHAIN, 'options'), $GLOBALS['supcheckout_test_cache_deletes'], 'the newer chain is another process: its start is read past the cache');
    }

    /** The server stops in the middle of a run: the next one was already waiting. */
    public function test_a_run_that_is_cut_off_is_continued(): void {
        self::kept(1, 14);
        $answer = $GLOBALS['supcheckout_test_http_response'];
        self::save_the_keys();
        $GLOBALS['supcheckout_sweep_test']['credential_checks'] = array();
        $GLOBALS['supcheckout_test_http_response'] = static function ($url) use ($answer) {
            if (strpos($url, 'track-4') !== false) {
                // Nothing after this line belongs to the run any more.
                self::assertSame(array(300), self::waiting()['credentials_rest']);
            }
            return $answer($url);
        };
        ReconciliationSweep::run('credentials');

        self::assertSame(1, self::run_all());
        self::assertSame(range(1, 14), self::asked());
    }

    /** With the new names, after the switch from the official plugin. */
    public function test_the_chain_works_under_the_new_names(): void {
        \supcheckout_test_load_own_gateway();
        $GLOBALS['supcheckout_test_options'][TakeoverState::OPTION] = (string) json_encode(array('status' => 'cut_over', 'cut_over_at' => 1, 'cursor' => 0, 'totals' => array()));
        TakeoverState::flush_cache();
        for ($id = 1; $id <= 24; $id++) {
            \SUPCheckout_Test_Lost_Callback_Order::create($id, 'attempt-' . $id, array('payment_method' => 'supcheckout', 'created' => self::START - 7200, 'meta' => array(
                '_supcheckout_provider_order_id' => 'attempt-' . $id, '_supcheckout_unverified_track_v1' => 'track-' . $id, '_supcheckout_unverified_requested_v1' => 'attempt-' . $id, self::SWEPT => self::START - 600,
            )));
        }
        $settings = array('api_key' => 'key-1', 'hmac_signature_key' => 'secret-1', 'test_mode' => 'no');
        CredentialRecheck::settings_updated(array(), $settings, 'woocommerce_supcheckout_settings');

        self::assertSame(3, self::run_all());

        self::assertSame(range(1, 24), self::asked());
    }

    /** An action that is left over, for example after a reactivation, does nothing. */
    public function test_a_following_run_without_a_change_asks_nothing(): void {
        self::kept(1, 3);

        ReconciliationSweep::run('credentials_rest');

        self::assertSame(array(), self::asked());
        self::assertSame(array(), $GLOBALS['supcheckout_test_order_queries'], 'and looks for no order');
        self::assertSame(array('credentials' => array(), 'credentials_rest' => array()), self::waiting());
    }

    /** The hourly run is as before: ten orders, and an order that was asked about waits its six hours. */
    public function test_the_hourly_run_starts_no_chain(): void {
        self::kept(1, 24, array(), array(self::SWEPT => self::START - 30000));

        ReconciliationSweep::run();

        self::assertSame(range(1, 10), self::asked());
        self::assertSame(array('credentials' => array(), 'credentials_rest' => array()), self::waiting());
    }
}
