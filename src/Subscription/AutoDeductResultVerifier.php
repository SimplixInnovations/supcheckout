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
     * To be decided by the owner:
     *
     * 1. Missed periods (charges were off, a pause, a store that was down). They are held and
     *    never collected. The merchant can close them one subscription at a time
     *    (RenewalReview); no period that has begun by then is charged. Without another decision
     *    every subscription that is a whole period behind on the day of the switch waits for
     *    that, and so does a daily plan after one day without a run.
     *
     * To be proven:
     *
     * 2. The renewal card is trustworthy (RenewalCardCapture), seen with real UPayments answers.
     * 3. The claim's SQL on MySQL and MariaDB with parallel workers
     *    (tests/integration/cycleclaim-concurrency.sh), and the takeover matrix.
     * 4. The owner's test in docs/project/RECURRING-LIVE-CERTIFICATION-PLAN.md has passed:
     *    UPayments enabled auto-deduct for the account, and a real charge returned a track
     *    whose status shows the provider order ID, the reference, the amount and
     *    isTerminalStatus. The same for a declined card: the documentation sets
     *    isTerminalStatus only for captured, refunded and expired payments and for KNET. If a
     *    declined card is never final, every decline ends as a held cycle that the merchant
     *    closes by hand, and that must be acceptable.
     *
     * Not covered, because UPayments documents nothing that would allow it:
     *
     * 5. An HTTP 422 answer to a charge is held like a timeout. Its only documented example is an
     *    invalid card token, and nothing says that no payment was made. It may end the cycle as
     *    not charged only once UPayments documents that.
     * 6. A charge whose answer was lost, that no webhook reported and that the dashboard shows as
     *    paid: SUPCheckout has no track to verify it by, and a person never marks a renewal as
     *    paid. The merchant refunds it there and closes the renewal.
     *
     * When this is changed back to false after charges were sent:
     *
     * - No new charge is sent, and no next one is queued after a payment.
     * - A charge that was already sent is still followed to its end. The hourly tick looks for
     *   lost checks whatever this and the subscription setting say, and it stays scheduled until
     *   no sent charge waits for a result (Scheduler::init(), RenewalSettlement::queue_lost()).
     *   A webhook still pays the waiting renewal order and settles its cycle.
     * - The merchant can still check or close every cycle that this engine charged or held
     *   (RenewalReviewBox). Claims of an earlier version, which recorded neither the order of
     *   the charge nor a reason, are left alone (RenewalSettlement::is_followed()).
     * - WooCommerce > Reports counts a renewal order that still waits as a sale until it ends:
     *   its filter runs only while this returns true, so that no other store's reports change.
     *
     * Already in place, and to be kept:
     *
     * - Settlement (RenewalSettlement). The answer to the auto-deduct POST is never proof of
     *   payment. A job asks Get Payment Status about the track, five times in 24 hours. Success
     *   needs CAPTURED, isTerminalStatus strictly true, a payment ID that no other order has,
     *   and the track, provider order ID, reference, amount and currency of that one renewal
     *   order. The same holds for a webhook, a browser return and the sweep
     *   (RenewalOrder::capture_refusal()): with less, a renewal order that waits stays as it is
     *   and is asked about again. It works with a webhook that comes first, in between or after
     *   the hold, stops while a takeover is running, and follows a claim that changes tables.
     *   What is owed to the merchant and to the orders is written before the claim is closed, so
     *   a process that ends in between loses nothing. A check that this plugin's own request
     *   limit refused is made later and not counted, for as long as all checks may take. A track
     *   that only an unchecked notification brought is asked about first, never trusted. After
     *   the saved keys were corrected, ReconciliationSweep asks about those notifications.
     * - Every charge that was sent ends as paid, declined or held, also without a track or when
     *   its job was lost, so none blocks a takeover for good.
     * - After a payment the last billed date of the parent is the START of the period that was
     *   paid, in the time of the store as the official plugin writes it. The next due date is
     *   then the end of that period, also at month ends and clock changes. After a decline that
     *   date stays, and the claim's period keeps the next charge from starting earlier
     *   (BillingDates, CycleHistory).
     * - A renewal order that was failed, cancelled or deleted before its capture arrives: the
     *   payment is recorded and the merchant is told. It is never charged again.
     * - The merchant can ask about a charge again or close a held cycle without a payment, after
     *   a check of the UPayments dashboard. Neither marks a renewal as paid or sends a charge
     *   (RenewalReview, RenewalReviewBox).
     * - A paid renewal sends the store's "New order" email once. A renewal order is no sale in
     *   WooCommerce Analytics or WooCommerce > Reports before it is paid (RenewalOrder).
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
