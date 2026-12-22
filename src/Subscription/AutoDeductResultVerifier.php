<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

/**
 * Auto-deduct response verifier.
 *
 * Never performs provider transport. Classifies a parsed provider response
 * against the immutable expected cycle snapshot.
 *
 * Capture-authority note: Phase 8C records that a truthy top-level `status`
 * is historical compatibility, not authenticated capture. Until first-party
 * UPayments auto-deduct capture semantics are proven, a success-shaped
 * response that cannot bind to the expected cycle is unresolved/HELD.
 */
final class AutoDeductResultVerifier
{
    public const VERIFIED_SUCCESS      = 'verified_success';
    public const DEFINITIVE_FAILURE    = 'definitive_failure';
    public const UNRESOLVED            = 'unresolved';
    public const MALFORMED             = 'malformed';
    public const BINDING_MISMATCH      = 'binding_mismatch';

    /**
     * The one switch for automatic renewal charges (fix A1-01, owner decision 2026-10-22,
     * "Block auto-charges").
     *
     * verify() never returns VERIFIED_SUCCESS: no first-party UPayments auto-deduct capture
     * contract is approved. While that holds, this returns false and SUPCheckout sends no
     * automatic renewal charge at all. The subscription engine stops before the renewal-card
     * lookup and before any cycle claim, queues no due-parent work, and the merchant collects
     * renewals manually or by payment link.
     *
     * It stays a literal: no filter, option, constant or setting may open it. Change it to true
     * only by an owner decision, and only when all of these hold.
     *
     * Still to be built:
     *
     * 1. Settlement. A job takes each `dispatching` claim that has a track and asks Get Payment
     *    Status. Success needs CAPTURED, isTerminalStatus strictly true, a payment ID that no
     *    other order has, and the track, provider order ID, reference, amount and currency of
     *    that one renewal order. The answer to the auto-deduct POST is never proof of payment.
     *    The job stops while a takeover is running (Quiesce), and reads the claim and its owner
     *    token from the table in use on every run, because a claim can change tables.
     * 2. The end of a cycle. Settlement marks the claim resolved and sets the last billed date
     *    of the parent to the START of the period that was paid (the claim's `cycle_due_gmt`).
     *    The next due date is one interval after the last billed date, so it is then the end of
     *    that period. The end itself would skip every second period. The date is in GMT, and a
     *    test must show that this keeps the next due date at `period_end_gmt` at a month end in
     *    a store timezone other than UTC. Then settlement schedules the next cycle. Until then
     *    nothing sets OUTCOME_RESOLVED, so DueParentWorker never schedules one.
     * 3. A `dispatching` claim without a track, left by a process that ended: it becomes held,
     *    and the merchant is told.
     * 4. A renewal order that was failed, cancelled or deleted before its capture arrives: the
     *    payment is recorded and the merchant is told. It is never charged again.
     * 5. A way for the merchant to settle a held cycle by hand, with what the UPayments dashboard
     *    says. It never sends the charge again. It is also the way out of a hold that sent
     *    nothing and does not end by itself: missed periods, copies that differed when a rollback
     *    or a new takeover dropped one (it removes BillingStateDivergence::RECORD_META, which
     *    keeps both values), copies of which one is gone after Finalize, a renewal
     *    order that could not be saved, a parent that changed, an incomplete claim, an unclear
     *    history, an unfinished old attempt.
     * 6. What the store sees: whether a paid renewal sends the "New order" email, and the old
     *    WooCommerce reports (WooCommerce > Reports), which count an unpaid renewal order as a
     *    sale because they have no filter for one order. WooCommerce Analytics leaves it out.
     *
     * To be decided by the owner:
     *
     * 7. Missed periods (charges were off, a pause, a store that was down). They are held and
     *    never collected. Collecting them, or skipping them and going on with the current
     *    period, is a separate decision. Without it every subscription that is a whole period
     *    behind on the day of the switch stays held until condition 5 settles it, and so does a
     *    daily plan after one day without a run.
     *
     * To be proven:
     *
     * 8. The renewal card is trustworthy (RenewalCardCapture), seen with real UPayments answers.
     * 9. The claim's SQL on MySQL and MariaDB with parallel workers
     *    (tests/integration/cycleclaim-concurrency.sh), and the takeover matrix.
     * 10. The owner's test in docs/project/RECURRING-LIVE-CERTIFICATION-PLAN.md has passed:
     *     UPayments enabled auto-deduct for the account, and a real charge returned a track
     *     whose status shows the reference, the amount and isTerminalStatus.
     *
     * Already in place, and to be kept:
     *
     * - One open cycle per parent, in the INSERT itself, under a key that no date, timezone or
     *   interval changes. A new period starts at the due date or at the end of the last period
     *   that was charged, whichever is later, so charged periods never overlap (CycleClaim,
     *   CycleHistory).
     * - One charge per run and per period, and never for a period that is already over.
     * - A renewal order that equals its parent before the charge and that the customer can never
     *   pay, cancel or re-order before it is paid (RenewalOrder).
     * - A held cycle has one merchant note, and is released by itself only when it certainly sent
     *   nothing (OpenCycles). Missing customer details hold until they are added. Differing
     *   takeover copies (A5-01) hold until both exist and are the same again. When a rollback
     *   runs first, due or not, it saves the difference on the order and reads it back before
     *   it removes the copy in a second save, and no takeover step ends that hold. A difference
     *   that arises after it read the order counts only when the copy it removes has the later
     *   billing date. A new takeover records only a later billing date that it writes an older
     *   one over (BillingStateDivergence).
     * - While the store is rolled back, a subscription that has a value only under its new name
     *   is not charged, because the engine reads the old names there and would miss it
     *   (BillingStateDivergence::has_value_left_behind).
     * - One subscription that cannot be read never stops the others, and the search for them is
     *   bounded (A3-04, HistoricalEnrollment).
     * - A takeover waits for a charge that has a track, and an answer that comes later is written
     *   to the table in use too.
     */
    public static function can_verify_success(): bool
    {
        return false;
    }

    /**
     * @param mixed  $response Decoded provider response body.
     * @param array  $expected {amount,currency,parent_id,cycle_key,reference_id}
     * @return array{outcome:string,reason:string,payment_id:?string,paid_amount:?string,paid_currency:?string}
     */
    public static function verify($response, array $expected)
    {
        if (!is_array($response)) {
            return self::result(self::MALFORMED, 'response_not_object');
        }

        // Definitive provider-negative top-level status (documented as falsy).
        if (array_key_exists('status', $response) && $response['status'] === false) {
            return self::result(self::DEFINITIVE_FAILURE, 'provider_status_false');
        }

        if (!isset($response['data']) || !is_array($response['data'])
            || !isset($response['data']['transaction']) || !is_array($response['data']['transaction'])
        ) {
            return self::result(self::MALFORMED, 'missing_transaction');
        }

        $transaction = $response['data']['transaction'];

        if (!array_key_exists('paymentId', $transaction) || !is_scalar($transaction['paymentId'])) {
            return self::result(self::MALFORMED, 'payment_id_invalid');
        }
        $payment_id = trim((string) $transaction['paymentId']);
        if ($payment_id === '') {
            return self::result(self::MALFORMED, 'payment_id_empty');
        }

        if (!array_key_exists('paid_amount', $transaction)) {
            return self::result(self::MALFORMED, 'paid_amount_missing');
        }
        $paid_amount = CycleEconomics::canonical_decimal($transaction['paid_amount']);
        if ($paid_amount === null) {
            return self::result(self::MALFORMED, 'paid_amount_invalid');
        }

        if (!array_key_exists('paid_currency', $transaction) || !is_string($transaction['paid_currency'])) {
            return self::result(self::MALFORMED, 'paid_currency_missing');
        }
        $paid_currency = CycleEconomics::canonical_currency($transaction['paid_currency']);
        if ($paid_currency === null) {
            return self::result(self::MALFORMED, 'paid_currency_invalid');
        }

        $expected_amount = isset($expected['amount']) ? CycleEconomics::canonical_decimal($expected['amount']) : null;
        $expected_currency = isset($expected['currency']) ? CycleEconomics::canonical_currency($expected['currency']) : null;
        if ($expected_amount === null || $expected_currency === null) {
            return self::result(self::MALFORMED, 'expected_snapshot_invalid');
        }

        if (!CycleEconomics::amounts_equal($paid_amount, $expected_amount)) {
            return self::result(self::BINDING_MISMATCH, 'amount', $payment_id, $paid_amount, $paid_currency);
        }
        if (!CycleEconomics::currencies_equal($paid_currency, $expected_currency)) {
            return self::result(self::BINDING_MISMATCH, 'currency', $payment_id, $paid_amount, $paid_currency);
        }

        // Expected local snapshot validation (not remote parent/cycle binding).
        if (isset($expected['parent_id']) && (int) $expected['parent_id'] <= 0) {
            return self::result(self::MALFORMED, 'expected_parent_invalid', $payment_id, $paid_amount, $paid_currency);
        }
        if (isset($expected['cycle_key']) && (!is_string($expected['cycle_key']) || $expected['cycle_key'] === '')) {
            return self::result(self::MALFORMED, 'expected_cycle_invalid', $payment_id, $paid_amount, $paid_currency);
        }

        // Optional merchant reference echo check. This is NOT proof of exact
        // remote cycle identity unless a cycle-unique merchant identifier is
        // documented as echoed by the auto-deduct endpoint.
        if (isset($transaction['reference']) && is_scalar($transaction['reference'])) {
            $reference = trim((string) $transaction['reference']);
            if ($reference !== ''
                && isset($expected['reference_id'])
                && is_string($expected['reference_id'])
                && $expected['reference_id'] !== ''
                && !hash_equals($expected['reference_id'], $reference)
            ) {
                return self::result(self::BINDING_MISMATCH, 'reference', $payment_id, $paid_amount, $paid_currency);
            }
        }

        // Capture authority remains unproven for auto-deduct from truthy status
        // alone (Phase 8C). Structural success + exact binding is still not an
        // authenticated CAPTURED proof. Classify as unresolved so the cycle is
        // HELD for reconciliation unless a future first-party capture contract
        // is approved.
        if (!array_key_exists('status', $response) || !$response['status']) {
            return self::result(self::UNRESOLVED, 'status_not_success', $payment_id, $paid_amount, $paid_currency);
        }

        return self::result(
            self::UNRESOLVED,
            'capture_authority_unproven_for_auto_deduct',
            $payment_id,
            $paid_amount,
            $paid_currency
        );
    }

    private static function result($outcome, $reason, $payment_id = null, $paid_amount = null, $paid_currency = null)
    {
        return array(
            'outcome'      => (string) $outcome,
            'reason'       => (string) $reason,
            'payment_id'   => $payment_id,
            'paid_amount'  => $paid_amount,
            'paid_currency' => $paid_currency,
        );
    }

    private function __construct()
    {
    }
}
