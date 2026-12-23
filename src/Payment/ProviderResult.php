<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

/**
 * Deterministic UPayments transaction-result classifier.
 *
 * Only exact known values are classified. Unknown values remain indeterminate so a
 * future provider result can never be guessed into paid/failed state. A class says
 * nothing about finality: a FAILED or CANCELLED result can still become CAPTURED until
 * UPayments flags it as final (StatusVerifier's 'terminal').
 */
final class ProviderResult {
    public const CAPTURED = 'CAPTURED';
    public const PENDING = 'PENDING';
    public const FAILED = 'FAILED';
    public const CANCELLED = 'CANCELLED';
    public const INDETERMINATE = 'INDETERMINATE';

    /**
     * @param mixed $result Provider transaction result.
     * @return string One of this class's local classification constants.
     */
    public static function classify($result) {
        if (!is_string($result) || $result === '') {
            return self::INDETERMINATE;
        }

        switch ($result) {
            case 'CAPTURED':
                return self::CAPTURED;

            case 'PENDING':
            case 'AUTHORIZED':
            case 'APPROVED':
                return self::PENDING;

            case 'NOT CAPTURED':
            case 'FAILED':
            case 'FAILURE':
            case 'ERROR':
                return self::FAILED;

            // Both spellings, as handled by the official UPayments plugin.
            case 'CANCELED':
            case 'CANCELLED':
                return self::CANCELLED;

            case 'REFUND':
            case 'VOIDED':
            default:
                return self::INDETERMINATE;
        }
    }

    /**
     * Whether a NOT CAPTURED transaction was never processed: the customer opened the
     * payment page, and perhaps chose a method, but did not pay. UPayments then answers
     * status PENDING ("Not Processed") and documents it as pending, not failed. Without
     * that status NOT CAPTURED stays a decline, and so does a final one: the caller
     * (StatusVerifier, the only reader of that flag) checks it first.
     *
     * The result must match exactly, as in classify(). The status is compared without case
     * or surrounding space: reading it too widely only keeps an order unpaid and re-checked.
     *
     * @param array<mixed> $transaction Provider transaction.
     * @return bool
     */
    public static function is_not_processed(array $transaction) {
        return isset($transaction['result'], $transaction['status'])
            && $transaction['result'] === 'NOT CAPTURED'
            && is_string($transaction['status'])
            && strtoupper(trim($transaction['status'])) === 'PENDING';
    }

    /**
     * Whether the provider says the payment was refunded, in full or in part.
     *
     * @param mixed $result Provider transaction result.
     * @return bool
     */
    public static function is_refund($result) {
        return $result === 'REFUND' || $result === 'Partially Refunded';
    }

    /**
     * Whether a final result of this class says that no money has moved. The one list of them:
     * an INDETERMINATE one (Partially Captured, voided, refunded, unknown) says that it has.
     *
     * @param mixed $classification classify() result.
     * @return bool
     */
    public static function is_no_payment($classification) {
        return in_array($classification, array(self::PENDING, self::FAILED, self::CANCELLED), true);
    }

    private function __construct() {
    }
}
