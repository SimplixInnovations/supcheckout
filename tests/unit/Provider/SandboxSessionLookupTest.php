<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The CI sandbox lookup (tests/provider/sandbox-session-lookup.php), offline. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SandboxSessionLookupTest extends TestCase {
    private const SESSION = 'session-1234567890';

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/provider/sandbox-session-lookup.php';
    }

    /** @return array{0: array<string, mixed>, 1: list<array{0: string, 1: array<string, mixed>}>} */
    private function lookup(array $charge_data, array $transaction = array(), $status = 201): array {
        $sent = array();
        $result = \supcheckout_provider_session_lookup($charge_data, 'order-1', 'reference-1', 'sandbox-key', 'sandbox-secret',
            static function ($url, $args) use (&$sent, $transaction, $status) {
                $sent[] = array($url, $args);
                return array('response' => array('code' => $status), 'body' => json_encode(array('status' => true, 'data' => array('transaction' => $transaction + array(
                    'session_id' => 'session-1234567890', 'merchant_requested_order_id' => 'order-1', 'reference' => 'reference-1', 'track_id' => null,
                )))));
            }
        );
        return array($result, $sent);
    }

    public function test_an_unpaid_session_is_looked_up_once_and_signed(): void {
        list($result, $sent) = $this->lookup(array('link' => 'https://sandbox.upayments.com?session_id=' . self::SESSION));

        self::assertSame(array('outcome' => 'awaiting:no_track_yet', 'requests' => 1, 'http_status' => 201, 'track_is_null' => true), $result);
        self::assertCount(1, $sent);
        self::assertSame('https://sandboxapi.upayments.com/api/v1/get-payment-status?session_id=' . self::SESSION, $sent[0][0]);
        self::assertSame(0, $sent[0][1]['redirection']);
        self::assertNotSame('', $sent[0][1]['headers']['X-Signature']);
    }

    public function test_a_charge_without_a_session_sends_nothing_and_fails_the_smoke(): void {
        list($result, $sent) = $this->lookup(array('link' => 'https://sandbox.upayments.com/pay/abc'));

        self::assertSame('no_session', $result['outcome']);
        self::assertSame(array(), $sent);
        self::assertSame(array(false, false, false, false), array_column(\supcheckout_provider_session_lookup_checks($result), 0));
    }

    public function test_the_smoke_passes_only_for_the_documented_unpaid_session(): void {
        $link = array('link' => 'https://sandbox.upayments.com?session_id=' . self::SESSION);
        $passes = function (...$answer) use ($link) {
            return !in_array(false, array_column(\supcheckout_provider_session_lookup_checks($this->lookup($link, ...$answer)[0]), 0), true);
        };

        self::assertTrue($passes());
        self::assertFalse($passes(array(), 404));
        self::assertFalse($passes(array('track_id' => 'track-1')));
        self::assertFalse($passes(array('track_id' => '')));
    }

    public function test_an_unexpected_answer_is_reported_by_reason_without_an_identifier(): void {
        list($other) = $this->lookup(array('link' => 'https://sandbox.upayments.com?session_id=' . self::SESSION), array('reference' => 'reference-2'));
        list($error, $sent) = $this->lookup(array('link' => 'https://sandbox.upayments.com?session_id=' . self::SESSION), array(), 500);

        self::assertSame('mismatch:lookup_reference', $other['outcome']);
        self::assertSame('unavailable:unexpected_http_500', $error['outcome']);
        self::assertCount(1, $sent, 'no retry');
        self::assertStringNotContainsString(self::SESSION, json_encode(array($other, $error)));
    }
}
