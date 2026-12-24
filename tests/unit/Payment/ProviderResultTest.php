<?php

namespace Simplixi\SUPCheckout\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\ProviderResult;

final class ProviderResultTest extends TestCase {
    public function test_only_exact_documented_results_are_classified(): void {
        self::assertSame(ProviderResult::CAPTURED, ProviderResult::classify('CAPTURED'));
        self::assertSame(ProviderResult::PENDING, ProviderResult::classify('AUTHORIZED'));
        self::assertSame(ProviderResult::FAILED, ProviderResult::classify('NOT CAPTURED'));
        self::assertSame(ProviderResult::CANCELLED, ProviderResult::classify('CANCELED'));
    }

    public function test_negative_spellings_used_by_the_official_plugin_are_negative(): void {
        // UPayments documents neither spelling; its official plugin 3.1.1 handles both.
        // They can only fail or cancel an order, never mark it paid. Like every other
        // negative result they are final only when the provider's flag says so (the
        // lifecycle harness, NT-10).
        self::assertSame(ProviderResult::CANCELLED, ProviderResult::classify('CANCELLED'));
        self::assertSame(ProviderResult::FAILED, ProviderResult::classify('FAILURE'));
    }

    public function test_success_is_never_treated_as_a_capture_without_provider_evidence(): void {
        // The official plugin marks SUCCESS paid; no UPayments status-API evidence shows
        // that value. Paid state needs evidence, so it stays indeterminate (retried,
        // then surfaced for manual review) until live acceptance proves its meaning.
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify('SUCCESS'));
    }

    public function test_only_the_two_documented_refund_results_are_refunds(): void {
        self::assertTrue(ProviderResult::is_refund('REFUND'));
        self::assertTrue(ProviderResult::is_refund('Partially Refunded'));
        foreach (array('REFUND CANCELLED', 'refund', 'REFUNDED', 'VOIDED', '', null, array('REFUND')) as $value) {
            self::assertFalse(ProviderResult::is_refund($value));
        }
    }

    public function test_only_the_documented_results_say_that_money_moved_without_a_capture(): void {
        foreach (array('Partially Captured', 'VOIDED', 'REFUND', 'Partially Refunded') as $result) {
            self::assertTrue(ProviderResult::has_moved_money($result), $result);
        }
        foreach (array('CAPTURED', 'NOT CAPTURED', 'CANCELED', 'PENDING', 'AUTHORIZED', 'APPROVED', 'Processing', 'a new result', 'voided', 'NULL', '', null, true, array('VOIDED')) as $result) {
            self::assertFalse(ProviderResult::has_moved_money($result), (string) json_encode($result));
        }
    }

    public function test_the_results_that_are_known_to_be_open(): void {
        foreach (array(null, 'Pending', 'Processing', 'PENDING', 'AUTHORIZED', 'APPROVED') as $result) {
            self::assertTrue(ProviderResult::is_open($result), (string) $result);
        }
        foreach (array('CAPTURED', 'NOT CAPTURED', 'VOIDED', 'a new result', '', false, 0) as $result) {
            self::assertFalse(ProviderResult::is_open($result), (string) $result);
        }
    }

    public function test_unknown_or_malformed_results_remain_indeterminate(): void {
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify('Processing'));
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify('REFUND'));
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify(''));
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify(null));
        self::assertSame(ProviderResult::INDETERMINATE, ProviderResult::classify(array('CAPTURED')));
    }
}
