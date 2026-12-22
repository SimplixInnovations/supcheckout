<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ChargeLookup;

/** What a Charge response tells SUPCheckout about finding the payment later. */
final class ChargeLookupTest extends TestCase {
    private const SESSION = '202513323503122837348352398992325171488591617987212';

    public function test_reads_session_from_documented_hosted_link(): void {
        foreach (array(
            'hosted' => 'https://sandbox.upayments.com?session_id=' . self::SESSION,
            'whitelabel card' => 'https://sandbox.upayments.com/merchant/?session_id=' . self::SESSION,
            'apex' => 'https://upayments.com/?session_id=' . self::SESSION,
            'another parameter' => 'https://sandbox.upayments.com/?lang=en&session_id=' . self::SESSION,
        ) as $label => $link) {
            self::assertSame(
                array('session' => self::SESSION, 'track' => null),
                ChargeLookup::from_charge_response(array('link' => $link)),
                $label
            );
        }
        self::assertSame(
            self::SESSION,
            ChargeLookup::from_charge_response(array('transactionData' => array('redirect_url' => 'https://sandbox.upayments.com/?session_id=' . self::SESSION)))['session'],
            'the saved-card redirect'
        );
    }

    /** @return array<string,array{0:mixed}> */
    public static function unusable_links(): array {
        $id = self::SESSION;
        return array(
            'foreign host' => array("https://evil.example/?session_id=$id"),
            'look-alike suffix' => array("https://upayments.com.evil.example/?session_id=$id"),
            'look-alike prefix' => array("https://evilupayments.com/?session_id=$id"),
            'plain http' => array("http://sandbox.upayments.com/?session_id=$id"),
            'user info' => array("https://sandbox.upayments.com@evil.example/?session_id=$id"),
            'user info on our host' => array("https://user@sandbox.upayments.com/?session_id=$id"),
            'port' => array("https://sandbox.upayments.com:8443/?session_id=$id"),
            'two ids' => array("https://sandbox.upayments.com/?session_id=$id&session_id=$id"),
            'array id' => array("https://sandbox.upayments.com/?session_id[]=$id"),
            'second id encoded' => array("https://sandbox.upayments.com/?session_id=$id&session%5Fid=$id"),
            'encoded value' => array("https://sandbox.upayments.com/?session_id=$id%26invoice_id%3D1"),
            'too short' => array('https://sandbox.upayments.com/?session_id=1234567'),
            'too long' => array('https://sandbox.upayments.com/?session_id=' . str_repeat('1', 129)),
            'trailing newline' => array("https://sandbox.upayments.com/?session_id=$id\n"),
            'in the fragment' => array("https://sandbox.upayments.com/#session_id=$id"),
            'no id' => array('https://sandbox.upayments.com/pay/123'),
            'not a string' => array(array("https://sandbox.upayments.com/?session_id=$id")),
        );
    }

    #[DataProvider('unusable_links')]
    public function test_rejects_session_from_foreign_host_duplicate_or_malformed_query($link): void {
        self::assertSame(array('session' => null, 'track' => null), ChargeLookup::from_charge_response(array('link' => $link)));
    }

    public function test_reads_track_from_data_trackId_and_transactionData(): void {
        self::assertSame('9bf8387bd32d45dda56f6c1c009eca4fv2', ChargeLookup::from_charge_response(array('trackId' => '9bf8387bd32d45dda56f6c1c009eca4fv2'))['track']);
        self::assertSame('abc123', ChargeLookup::from_charge_response(array('transactionData' => array('track_id' => 'abc123')))['track']);
        // JSON can carry an all-digit track as a number.
        self::assertSame('100202513', ChargeLookup::from_charge_response(array('trackId' => 100202513))['track']);
        self::assertSame('100202513', ChargeLookup::from_charge_response(array('transactionData' => array('track_id' => 100202513)))['track']);
        foreach (array('', '../charge', "abc\n", 0, -5, 5.5, 1.0E+25, true, null, array('abc')) as $bad) {
            self::assertNull(ChargeLookup::from_charge_response(array('trackId' => $bad))['track']);
        }
        self::assertSame(array('session' => null, 'track' => null), ChargeLookup::from_charge_response(array('transactionData' => 'x')));
    }

    public function test_an_order_keeps_the_newest_three_attempts_and_the_earliest_due_time(): void {
        $order = new ChargeLookupOrder();
        $ids = array('session' => self::SESSION, 'track' => null);
        foreach (array(1000, 2000, 3000, 4000) as $now) {
            self::assertTrue(ChargeLookup::remember($order, 'attempt-' . $now, $ids, $now));
        }

        $entries = ChargeLookup::entries($order);
        self::assertSame(array('attempt-2000', 'attempt-3000', 'attempt-4000'), array_column($entries, 'requested'));
        self::assertSame(2000 + 2700, $order->meta[ChargeLookup::DUE_META], '45 minutes after the oldest kept Charge');
        self::assertSame(array('lookup'), array_unique(array_map('strval', array($order->meta[ChargeLookup::NOTE_FLAG_META]))));

        ChargeLookup::resolve($order, 'attempt-2000');
        self::assertSame(3000 + 2700, $order->meta[ChargeLookup::DUE_META]);
        ChargeLookup::store($order, array());
        self::assertArrayNotHasKey(ChargeLookup::ENTRIES_META, $order->meta);
        self::assertArrayNotHasKey(ChargeLookup::DUE_META, $order->meta);
        self::assertArrayNotHasKey(ChargeLookup::UPKEEP_META, $order->meta);
    }

    public function test_the_upkeep_time_is_the_owed_note_and_then_the_48_hours_of_the_oldest_attempt(): void {
        $order = new ChargeLookupOrder();
        $ids = array('session' => self::SESSION, 'track' => null);
        ChargeLookup::remember($order, 'a', $ids, 1000);
        self::assertSame(1000 + 2700, $order->meta[ChargeLookup::UPKEEP_META]);
        ChargeLookup::remember($order, 'b', $ids, 2000);
        self::assertSame(2000 + 2700, $order->meta[ChargeLookup::UPKEEP_META], 'the note waits for the newest attempt');
        ChargeLookup::remember($order, 'c', $ids, 1000 + 172800);
        self::assertSame(1000 + 172800, $order->meta[ChargeLookup::UPKEEP_META], 'but no identifier waits for the note');

        $order->meta[ChargeLookup::NOTE_FLAG_META] = 1;
        ChargeLookup::store($order, array_slice(ChargeLookup::entries($order), 1));
        self::assertSame(2000 + 172800, $order->meta[ChargeLookup::UPKEEP_META], 'the note is written');
    }

    public function test_a_charge_track_gives_way_to_the_session_only_while_a_question_is_left(): void {
        $entry = array('requested' => 'a', 'session' => self::SESSION, 'track' => 'track-a', 'charged_at' => 1000, 'tries' => 0, 'runs' => 0, 'due' => 1000);

        self::assertTrue(ChargeLookup::can_fall_back($entry, 5000));
        foreach (array(array('session' => null), array('track' => null), array('runs' => 5), array('tries' => 1), array('charged_at' => 5000 - 172800)) as $changes) {
            self::assertFalse(ChargeLookup::can_fall_back($changes + $entry, 5000), json_encode($changes));
        }
        $next = ChargeLookup::fall_back($entry, 5000);
        self::assertSame(array(null, self::SESSION, 1), array($next['track'], $next['session'], $next['tries']));
        self::assertGreaterThan(5000, $next['due']);
        self::assertLessThan(5000 + 3600, $next['due'], 'the next hourly sweep asks for the session');
    }

    public function test_an_attempt_without_an_identifier_stores_nothing(): void {
        $order = new ChargeLookupOrder();

        self::assertFalse(ChargeLookup::remember($order, 'attempt-1', array('session' => null, 'track' => null), 1000));
        self::assertSame(array(), $order->meta, 'the order keeps the early missing-callback note');
    }

    public function test_an_order_that_already_had_a_callback_or_the_note_keeps_its_flag(): void {
        $order = new ChargeLookupOrder();
        $order->meta[ChargeLookup::NOTE_FLAG_META] = 1;

        ChargeLookup::remember($order, 'attempt-1', array('session' => null, 'track' => 'track-1'), 1000);

        self::assertSame(1, $order->meta[ChargeLookup::NOTE_FLAG_META]);
    }

    public function test_malformed_stored_entries_are_ignored(): void {
        $order = new ChargeLookupOrder();
        $good = array('requested' => 'a', 'session' => self::SESSION, 'track' => null, 'charged_at' => 10, 'tries' => 0, 'runs' => 0, 'due' => 20);
        $order->meta[ChargeLookup::ENTRIES_META] = array(
            'text',
            array('requested' => 'a'),
            array('session' => '../x') + $good,
            array('requested' => '') + $good,
            array('charged_at' => 'soon') + $good,
            $good,
        );

        self::assertSame(array($good), ChargeLookup::entries($order));
        $order->meta[ChargeLookup::ENTRIES_META] = 'text';
        self::assertSame(array(), ChargeLookup::entries($order));
    }

    public function test_a_claim_counts_its_run_before_the_call_and_takes_the_oldest_due_entry(): void {
        $order = new ChargeLookupOrder();
        ChargeLookup::remember($order, 'a', array('session' => self::SESSION, 'track' => null), 1000);
        ChargeLookup::remember($order, 'b', array('session' => null, 'track' => 'track-b'), 2000);

        list($entries, $claimed) = ChargeLookup::claim(ChargeLookup::entries($order), 1000 + 2699);
        self::assertNull($claimed, 'nothing is due yet');

        list($entries, $claimed) = ChargeLookup::claim($entries, 1000 + 2700);
        self::assertSame('a', $claimed['requested']);
        self::assertSame(array(1, 0), array_column($entries, 'runs'));
        self::assertGreaterThan(1000 + 2700, $entries[0]['due']);
    }

    public function test_entries_close_after_two_answers_six_runs_or_48_hours(): void {
        $entry = array('requested' => 'a', 'session' => self::SESSION, 'track' => null, 'charged_at' => 1000, 'tries' => 0, 'runs' => 0, 'due' => 1000);

        self::assertTrue(ChargeLookup::is_open($entry, 1000 + 172799));
        self::assertFalse(ChargeLookup::is_open($entry, 1000 + 172800));
        self::assertFalse(ChargeLookup::is_open(array('tries' => 2) + $entry, 1000));
        self::assertTrue(ChargeLookup::is_open(array('runs' => 5) + $entry, 1000));
        self::assertFalse(ChargeLookup::is_open(array('runs' => 6) + $entry, 1000));
    }

    public function test_forget_removes_the_identifiers_and_restores_the_ordinary_note(): void {
        $order = new ChargeLookupOrder();
        ChargeLookup::remember($order, 'a', array('session' => self::SESSION, 'track' => null), 1000);

        self::assertTrue(ChargeLookup::forget($order));
        self::assertSame(array(), $order->meta);
        self::assertFalse(ChargeLookup::forget($order));

        $order->meta[ChargeLookup::NOTE_FLAG_META] = 1;
        self::assertFalse(ChargeLookup::forget($order));
        self::assertSame(array(ChargeLookup::NOTE_FLAG_META => 1), $order->meta);
    }
}

final class ChargeLookupOrder {
    /** @var array<string,mixed> */
    public $meta = array();

    public function get_meta($key) { return array_key_exists($key, $this->meta) ? $this->meta[$key] : ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
}
