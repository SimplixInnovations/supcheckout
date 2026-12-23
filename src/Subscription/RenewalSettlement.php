<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\CredentialRecheck;
use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\PaymentLifecycle;
use Simplixi\SUPCheckout\Payment\ProviderResult;
use Simplixi\SUPCheckout\Payment\StatusVerifier;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\CycleHistory;
use Simplixi\SUPCheckout\Subscription\Cron\OpenCycles;
use Simplixi\SUPCheckout\Subscription\Scheduling\ActionSchedulerBridge;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * Finds out what became of an automatic renewal charge that was sent (A1-01). It never sends
 * a charge.
 *
 * The answer to the charge itself proves nothing. A job asks UPayments for the status of the
 * charge's track 5, 15 and 45 minutes, 6 and 24 hours after it. The renewal order is paid only
 * by a final capture of exactly this charge: its track, provider order ID, reference, amount
 * and currency, with a payment ID that no other order has. A final decline ends the cycle
 * without a payment. Anything else is held for the merchant after the last check, so every
 * charge reaches an end and never blocks a takeover for good.
 *
 * It can run at any moment and more than once: a webhook may have paid the order first, and a
 * process may have ended after any step. Each check repeats only what is not done yet. The
 * claim is closed last, because a closed claim is never looked at again: the orders are saved
 * and the merchant's note is written before it. So a process that ends in between can give a
 * second note, and never leaves one out.
 */
final class RenewalSettlement {
    /** Action Scheduler hook; argument: the cycle key. */
    public const JOB = 'supcheckout_renewal_settlement';

    /** Seconds from each check to the next one. The first comes 5 minutes after the charge. */
    private const NEXT_CHECK = array(1 => 600, 2 => 1800, 3 => 18900, 4 => 64800);
    private const LAST_CHECK = 5;
    /** Wait for a takeover, and for the job that ends a claim whose last check was cut off. */
    private const SHORT_DELAY = 300;
    /** A charge without a saved answer after this long belongs to a worker that ended. */
    private const ANSWER_LOST_SECONDS = 600;
    /** A check that is this late lost its job. */
    private const OVERDUE_SECONDS = 900;
    private const LOST_JOBS_PER_RUN = 25;
    /** After this long all five checks are over. */
    private const ALL_CHECKS_SECONDS = 90000;
    /** Reasons of a notification that is not about this charge: its track is made up. */
    private const MADE_UP_TRACK = array('binding_track_id', 'binding_merchant_requested_order_id', 'binding_reference');
    /** Reasons of an answer about this charge that does not match the renewal. */
    private const OTHER_PAYMENT = array('renewal_other_payment', 'binding_amount', 'binding_currency', 'binding_total_filtered');

    /** What one look at a charge found; a hold reason of OpenCycles otherwise. */
    public const ENDED = 'ended';
    public const NOT_FINAL = 'not_final';
    /** There is no track to ask about, or the saved settings do not let SUPCheckout ask. */
    public const NOT_ASKED = 'not_asked';
    /** UPayments was not asked: this plugin's own limit of requests in a minute was used up. */
    public const ASK_LATER = 'ask_later';
    /** Another process works on the renewal order, so the answer could not be recorded now. */
    public const BUSY = 'busy';

    /** Set on a claim that a person asked about. Not a column. */
    public const BY_HAND = 'is_checked_by_hand';

    /** @return void */
    public static function register(): void {
        add_action(self::JOB, array(self::class, 'run'), 10, 1);
        add_action('woocommerce_payment_complete', array(self::class, 'after_payment'), 20, 1);
    }

    /**
     * While automatic charges are blocked, only what this engine itself charged or held is
     * worked on. A claim of an earlier version stays as it is until the switch: it recorded
     * neither the order it was charged with nor a reason.
     *
     * @param array<string, mixed> $claim Claim.
     */
    public static function is_followed(array $claim): bool {
        return AutoDeductResultVerifier::can_verify_success() || !empty($claim['provider_order_id']) || !empty($claim['hold_reason']);
    }

    /** A charge was sent and has no result yet: the hourly tick is still needed. */
    public static function has_open_charge(): bool {
        return CycleClaim::schema_ready() && self::sent_charges('9999-12-31 00:00:00', 1) !== array();
    }

    /** @return list<string> */
    private static function sent_charges(string $before_gmt, int $limit): array {
        return CycleClaim::overdue_charges($before_gmt, $limit, AutoDeductResultVerifier::can_verify_success());
    }

    /**
     * A webhook paid a renewal order whose cycle is already held, because the answer to the
     * charge never came: settle the cycle too. A cycle that is not held has its own job.
     *
     * @param mixed $order_id Order ID.
     * @return void
     */
    public static function after_payment($order_id = 0): void {
        try {
            $order = is_scalar($order_id) ? self::order((int) $order_id) : null;
            if ($order === null || !RenewalOrder::is_renewal($order)) {
                return;
            }
            foreach (CycleHistory::of((int) Keys::read_order_meta($order, 'UPayments_ParentOrderID'))->open as $claim) {
                if ((string) $claim['state'] === CycleClaim::STATE_HELD && (int) $claim['renewal_order_id'] === (int) $order->get_id() && self::is_followed($claim)) {
                    self::queue((string) $claim['cycle_key'], self::SHORT_DELAY);
                }
            }
        } catch (\Throwable $e) {
            // The payment itself is saved. The merchant can still check the held cycle.
            wc_get_logger()->warning('Renewal settlement: held_cycle_not_queued', array('source' => 'upayments-cron'));
        }
    }

    /**
     * Queue a check. A failure changes nothing else: queue_lost() finds the claim.
     *
     * @param string $cycle_key Cycle.
     * @param int    $delay     Seconds from now.
     * @return void
     */
    public static function queue(string $cycle_key, int $delay): void {
        try {
            if (ActionSchedulerBridge::is_ready()
                && as_schedule_single_action(time() + $delay, self::JOB, self::args($cycle_key), ActionSchedulerBridge::GROUP) > 0
            ) {
                return;
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        self::log('not_queued', $cycle_key);
    }

    /**
     * Queue the checks whose job was lost. Called by the hourly tick, also while automatic
     * charges or subscriptions are switched off: it follows charges that were sent before, and
     * never sends one. Never throws.
     *
     * @return void
     */
    public static function queue_lost(): void {
        try {
            foreach (self::sent_charges(gmdate('Y-m-d H:i:s', time() - self::OVERDUE_SECONDS), self::LOST_JOBS_PER_RUN) as $cycle_key) {
                if (ActionSchedulerBridge::is_ready()
                    && !as_has_scheduled_action(self::JOB, self::args($cycle_key), ActionSchedulerBridge::GROUP)
                ) {
                    self::queue($cycle_key, 0);
                }
            }
        } catch (\Throwable $e) {
            // The next tick looks again.
            self::log('lost_checks_not_read', '');
        }
    }

    /**
     * Action Scheduler callback. Never throws.
     *
     * @param mixed $cycle_key Cycle.
     * @return void
     */
    public static function run($cycle_key = ''): void {
        if (!is_string($cycle_key) || $cycle_key === '') {
            return;
        }
        try {
            // A queue runner works many jobs in one process: see a cutover or a rollback that
            // another process made since it started.
            TakeoverState::refresh();
            if (Quiesce::is_active()) {
                self::queue($cycle_key, self::SHORT_DELAY);
                return;
            }
            $claim = CycleClaim::get($cycle_key);
            if ($claim === null) {
                return;
            }
            if ((string) $claim['state'] === CycleClaim::STATE_DISPATCHING) {
                self::check($claim);
            } elseif ((string) $claim['state'] === CycleClaim::STATE_HELD && self::is_order_paid($claim)) {
                self::check_now($claim);
            }
        } catch (\Throwable $e) {
            // The next check was queued before this one began.
            self::log('check_failed', $cycle_key);
        }
    }

    /**
     * @param array<string, mixed> $claim A claim whose charge was sent.
     * @return void
     */
    private static function check(array $claim): void {
        $cycle_key = (string) $claim['cycle_key'];
        list($webhook_track, $problem) = empty($claim['track_id']) ? self::find_track($claim) : array('', '');
        if ($webhook_track !== ''
            && CycleClaim::record_track($cycle_key, (string) $claim['owner_token'], $webhook_track, gmdate('Y-m-d H:i:s'))
        ) {
            $claim = array('track_id' => $webhook_track, 'next_verify_gmt' => gmdate('Y-m-d H:i:s')) + $claim;
        }
        if (empty($claim['track_id'])) {
            $age = self::seconds_since((string) $claim['dispatched_gmt']);
            if ($age < self::ANSWER_LOST_SECONDS) {
                self::queue($cycle_key, self::ANSWER_LOST_SECONDS);
                return;
            }
            if ($problem === self::ASK_LATER && $age < self::ALL_CHECKS_SECONDS) {
                self::queue($cycle_key, self::SHORT_DELAY);
                return;
            }
            self::hold($claim, self::reason_without_track($problem));
            return;
        }
        $wait = -self::seconds_since((string) $claim['next_verify_gmt']);
        if ($wait > 0) {
            self::queue($cycle_key, $wait);
            return;
        }
        $number = (int) $claim['verify_runs'] + 1;
        if ($number > self::LAST_CHECK) {
            self::hold($claim, OpenCycles::RESULT_UNKNOWN);
            return;
        }
        $delay = isset(self::NEXT_CHECK[$number]) ? self::NEXT_CHECK[$number] : self::SHORT_DELAY;
        if (!CycleClaim::begin_check($cycle_key, (string) $claim['owner_token'], $number - 1, gmdate('Y-m-d H:i:s', time() + $delay))) {
            return; // Another worker has this check.
        }
        self::queue($cycle_key, $delay);

        $found = self::look($claim);
        // Counted like any other check, so that it ends.
        $found = $found === self::NOT_ASKED ? self::NOT_FINAL : $found;
        if ($found === self::ASK_LATER) {
            // Not counted, but not for ever: once all five checks should be over it is.
            if (self::seconds_since((string) $claim['dispatched_gmt']) < self::ALL_CHECKS_SECONDS) {
                self::postpone($claim, $number);
                return;
            }
            $found = self::NOT_FINAL;
        }
        if ($found === self::ENDED || ($number < self::LAST_CHECK && in_array($found, array(self::NOT_FINAL, OpenCycles::NOT_SAVED), true))) {
            return;
        }
        self::hold($claim, $found === self::NOT_FINAL ? OpenCycles::RESULT_UNKNOWN : $found);
    }

    /**
     * Gives back a check that was used up although UPayments was not asked.
     *
     * @param array<string, mixed> $claim  Claim.
     * @param int                  $number The check.
     * @return void
     */
    private static function postpone(array $claim, int $number): void {
        $cycle_key = (string) $claim['cycle_key'];
        if (!CycleClaim::postpone_check($cycle_key, (string) $claim['owner_token'], $number, gmdate('Y-m-d H:i:s', time() + self::SHORT_DELAY))) {
            return;
        }
        // The job for the check after this one comes too late now, and a second job each time
        // would add up.
        as_unschedule_action(self::JOB, self::args($cycle_key), ActionSchedulerBridge::GROUP);
        self::queue($cycle_key, self::SHORT_DELAY);
    }

    /**
     * A check a person asked for, besides the five. A charge that is still open although its
     * checks are over (Action Scheduler does not run, for example) is held here, so it stops
     * blocking a takeover.
     *
     * @param array<string, mixed> $claim A `dispatching` or `held` claim.
     * @return string ENDED, NOT_FINAL, NOT_ASKED, ASK_LATER, BUSY, or why it cannot be settled.
     */
    public static function check_now(array $claim): string {
        list($claim['track_id'], $problem) = self::find_track($claim);
        $has_track = $claim['track_id'] !== '';
        $found = $has_track ? self::look($claim) : $problem;
        if (in_array($found, array(self::ENDED, self::ASK_LATER, self::BUSY), true) || (string) $claim['state'] !== CycleClaim::STATE_DISPATCHING) {
            return $found;
        }
        $is_over = self::seconds_since((string) $claim['dispatched_gmt']) > ($has_track ? self::ALL_CHECKS_SECONDS : self::ANSWER_LOST_SECONDS);
        if ($is_over && !$has_track) {
            self::hold($claim, self::reason_without_track($found));
        } elseif ($is_over) {
            self::hold($claim, in_array($found, array(self::NOT_FINAL, self::NOT_ASKED), true) ? OpenCycles::RESULT_UNKNOWN : $found);
        }
        return $found;
    }

    /**
     * NOT_SAVED says that the renewal was paid, and a cycle held for it can never be closed by
     * hand. So it is never the reason without a track that is proven to be this charge's.
     *
     * @param string $problem From find_track().
     * @return string Hold reason.
     */
    private static function reason_without_track(string $problem): string {
        return $problem === OpenCycles::OTHER_PAYMENT ? $problem : OpenCycles::RESULT_UNKNOWN;
    }

    /**
     * Asks UPayments once about a charge and records a final answer.
     *
     * @param array<string, mixed> $claim A claim with a track.
     * @return string ENDED, NOT_FINAL, NOT_ASKED, ASK_LATER, or why the cycle must be held.
     */
    private static function look(array $claim): string {
        $gateway = self::gateway();
        if ($gateway === null) {
            return self::NOT_ASKED;
        }
        $track_id = (string) $claim['track_id'];
        $answer = StatusVerifier::lookup($gateway, $track_id, 'reconcile');
        if (!is_array($answer['transaction'])) {
            return self::no_answer((string) $answer['reason']);
        }
        $result = StatusVerifier::bind_charge(
            $answer['transaction'],
            $track_id,
            (string) $claim['provider_order_id'],
            (string) $claim['renewal_order_id'],
            (string) $claim['expected_amount'],
            (string) $claim['expected_currency']
        );
        if (!$result['bound']) {
            return self::is_other_payment($result) ? OpenCycles::OTHER_PAYMENT : self::NOT_FINAL;
        }
        if (!$result['terminal']) {
            return self::NOT_FINAL;
        }
        if ($result['classification'] === ProviderResult::CAPTURED) {
            return self::record_payment($claim, $gateway, $result['transaction']);
        }
        if (in_array($result['classification'], array(ProviderResult::FAILED, ProviderResult::CANCELLED), true)) {
            return self::record_decline($claim, $gateway, $result['transaction']);
        }
        // Final, but neither a payment nor a decline: the money was given back, for example.
        return OpenCycles::RESULT_UNKNOWN;
    }

    /**
     * @param array<string, mixed> $claim       Claim.
     * @param object               $gateway     Active gateway.
     * @param array<string, mixed> $transaction A final capture of this charge.
     * @return string See look().
     */
    private static function record_payment(array $claim, $gateway, array $transaction): string {
        $payment_id = (string) $transaction['payment_id'];
        $order_id = (int) $claim['renewal_order_id'];
        $is_used = RenewalOrder::is_payment_used($payment_id, $order_id);
        if ($is_used !== false) {
            return $is_used === null ? self::NOT_FINAL : OpenCycles::OTHER_PAYMENT;
        }

        $order = self::order($order_id);
        $has_order = $order !== null && (self::has_payment($order, $payment_id) || RenewalOrder::can_be_paid($order));
        if ($has_order && !self::has_payment($order, $payment_id)) {
            $problem = self::apply($order, $gateway, (string) $claim['track_id'], $transaction);
            if ($problem !== null) {
                return $problem;
            }
            $order = self::order($order_id);
            if ($order === null || !self::has_payment($order, $payment_id)) {
                return OpenCycles::NOT_SAVED;
            }
        }
        return self::end_paid($claim, $payment_id, $has_order ? '' : sprintf(
            /* translators: 1: amount, 2: currency code, 3: UPayments payment ID, 4: UPayments track ID, 5: order ID. */
            __('UPayments took an automatic renewal payment of %1$s %2$s (payment ID %3$s, track ID %4$s), but SUPCheckout could not record it completely on renewal order #%5$s. The period counts as paid and is not charged again. If that order still exists, check it and do not create a second one. If it was deleted, create an order for it yourself, or refund the payment in the UPayments dashboard.', 'supcheckout'),
            (string) $claim['expected_amount'],
            (string) $claim['expected_currency'],
            esc_html($payment_id),
            esc_html((string) $claim['track_id']),
            (string) $order_id
        ));
    }

    /**
     * Ends a cycle whose renewal order already has a payment that PaymentLifecycle verified
     * with UPayments: a webhook was faster than the question, for example.
     *
     * @param array<string, mixed> $claim Claim whose charge was sent.
     * @return string|null ENDED or NOT_SAVED. Null when the order has no such payment.
     */
    public static function record_paid_order(array $claim): ?string {
        $order = self::order((int) $claim['renewal_order_id']);
        if ($order === null || (string) Keys::read_order_meta($order, '_upay_verified_capture') !== '1') {
            return null;
        }
        $payment_id = (string) $order->get_transaction_id();
        return $payment_id !== '' && self::has_payment($order, $payment_id) ? self::end_paid($claim, $payment_id, '') : null;
    }

    /**
     * @param array<string, mixed> $claim      Claim.
     * @param string               $payment_id UPayments payment ID.
     * @param string               $note       What the merchant has to know; empty for nothing.
     * @return string ENDED or NOT_SAVED.
     */
    private static function end_paid(array $claim, string $payment_id, string $note): string {
        if (!self::bill_parent($claim)) {
            return OpenCycles::NOT_SAVED;
        }
        if ($note !== '') {
            self::tell_parent($claim, $note);
        }
        self::note_check_by_hand($claim, true);
        if (!CycleClaim::mark_resolved((string) $claim['cycle_key'], (string) $claim['owner_token'], (int) $claim['renewal_order_id'], $payment_id)) {
            return OpenCycles::NOT_SAVED;
        }
        self::schedule_next($claim);
        return self::ENDED;
    }

    /**
     * @param array<string, mixed> $claim       Claim.
     * @param object               $gateway     Active gateway.
     * @param array<string, mixed> $transaction A final decline of this charge.
     * @return string See look().
     */
    private static function record_decline(array $claim, $gateway, array $transaction): string {
        $order = self::order((int) $claim['renewal_order_id']);
        if ($order !== null && RenewalOrder::is_waiting($order)) {
            $problem = self::apply($order, $gateway, (string) $claim['track_id'], $transaction);
            if ($problem !== null) {
                return $problem;
            }
            $order = self::order((int) $claim['renewal_order_id']);
            if ($order !== null && RenewalOrder::is_waiting($order)) {
                return self::NOT_FINAL;
            }
        }
        // A merchant who collected it another way said so on the order, and needs no note.
        if ($order === null || !$order->is_paid()) {
            self::tell_parent($claim, sprintf(
                /* translators: %s: UPayments track ID. */
                __('UPayments did not take an automatic renewal payment (track ID %s), so this period is not paid. SUPCheckout does not charge it again. Collect it manually or send the customer a payment link. The next automatic renewal is for the next period.', 'supcheckout'),
                esc_html((string) $claim['track_id'])
            ));
        }
        self::note_check_by_hand($claim, false);
        if (!CycleClaim::mark_not_charged((string) $claim['cycle_key'], (string) $claim['owner_token'])) {
            return self::NOT_FINAL;
        }
        self::schedule_next($claim);
        return self::ENDED;
    }

    /**
     * Moves the last billing date of the subscription to the start of the period that was paid.
     * The next one is due one interval later, exactly where this period ends.
     *
     * @param array<string, mixed> $claim Claim.
     * @return bool False when it could not be saved now.
     */
    private static function bill_parent(array $claim): bool {
        $parent_id = (int) $claim['parent_order_id'];
        $from_gmt = (string) $claim['cycle_due_gmt'];
        $lock = OrderLock::acquire($parent_id);
        if ($lock === null) {
            return false;
        }
        try {
            $parent = self::order($parent_id);
            if ($parent === null) {
                return true; // Deleted: there is nothing to renew any more.
            }
            if (BillingDates::set_billed_from($parent, $from_gmt)) {
                $parent->save();
                $parent = self::order($parent_id);
            }
            return $parent === null || BillingDates::is_billed_from($parent, $from_gmt);
        } catch (\Throwable $e) {
            self::log('parent_not_saved', (string) $claim['cycle_key']);
            return false;
        } finally {
            OrderLock::release($parent_id, $lock);
        }
    }

    /**
     * Queues the next charge at its due date. The hourly enrollment does it too, so a failure
     * only delays it.
     *
     * @param array<string, mixed> $claim Claim that has ended.
     * @return void
     */
    private static function schedule_next(array $claim): void {
        // While charges are blocked nothing is queued; the gate is asked again before a charge.
        $parent = AutoDeductResultVerifier::can_verify_success() ? self::order((int) $claim['parent_order_id']) : null;
        if ($parent !== null) {
            LifecycleScheduler::schedule_resume($parent);
        }
    }

    /**
     * Records the answer on the renewal order as a webhook would, after the order itself was
     * bound to it too.
     *
     * @param \WC_Order            $order       Renewal order.
     * @param object               $gateway     Active gateway.
     * @param string               $track_id    Track.
     * @param array<string, mixed> $transaction Final answer.
     * @return string|null Why it could not be tried; null otherwise. Read the order again.
     */
    private static function apply($order, $gateway, string $track_id, array $transaction): ?string {
        $bound = StatusVerifier::bind_transaction($gateway, $order, $track_id, $transaction);
        if (!$bound['bound']) {
            return self::is_other_payment($bound) ? OpenCycles::OTHER_PAYMENT : self::NOT_FINAL;
        }
        PaymentLifecycle::apply_verification($gateway, $order, $track_id, $bound);
        return null;
    }

    /**
     * @param array<string, mixed> $result A StatusVerifier result that is not bound.
     * @return bool True when the answer is about something else, not merely unusable.
     */
    private static function is_other_payment(array $result): bool {
        return $result['reason'] !== 'binding_persisted_total_unreadable' && strpos((string) $result['reason'], 'binding_') === 0;
    }

    /**
     * Whatever its status is now: a merchant may have refunded or completed it since.
     *
     * @param \WC_Order $order      Renewal order.
     * @param string    $payment_id UPayments payment ID.
     * @return bool
     */
    private static function has_payment($order, string $payment_id): bool {
        return $order->get_date_paid() !== null && (string) $order->get_transaction_id() === $payment_id;
    }

    /**
     * @param array<string, mixed> $claim  Claim.
     * @param string               $reason One of OpenCycles' reasons.
     * @return void
     */
    private static function hold(array $claim, string $reason): void {
        OpenCycles::hold((int) $claim['parent_order_id'], (string) $claim['cycle_key'], (string) $claim['owner_token'], $reason);
    }

    /**
     * What came of a check that a person asked for, in that person's name.
     *
     * @param array<string, mixed> $claim   Claim; BY_HAND is set by RenewalReview.
     * @param bool                 $is_paid What UPayments says.
     * @return void
     */
    private static function note_check_by_hand(array $claim, bool $is_paid): void {
        if (empty($claim[self::BY_HAND])) {
            return;
        }
        self::tell_parent($claim, sprintf(
            $is_paid
                /* translators: %s: order ID. */
                ? __('An automatic renewal charge was checked by hand (renewal order #%s). UPayments confirms that it was paid.', 'supcheckout')
                /* translators: %s: order ID. */
                : __('An automatic renewal charge was checked by hand (renewal order #%s). UPayments confirms that it was not paid.', 'supcheckout'),
            (string) $claim['renewal_order_id']
        ), true);
    }

    /**
     * One private note on the subscription. A note that cannot be written is only logged: it
     * must not keep the cycle open.
     *
     * @param array<string, mixed> $claim   Claim.
     * @param string               $note    Note, safe as HTML.
     * @param bool                 $by_user In the name of the person who is logged in.
     * @return void
     */
    public static function tell_parent(array $claim, string $note, bool $by_user = false): void {
        try {
            $parent = self::order((int) $claim['parent_order_id']);
            if ($parent !== null) {
                $parent->add_order_note($note, 0, $by_user);
            }
        } catch (\Throwable $e) {
            self::log('note_not_written', (string) $claim['cycle_key']);
        }
    }

    /**
     * @param string $reason StatusVerifier reason of a question without an answer.
     * @return string NOT_FINAL, NOT_ASKED or ASK_LATER.
     */
    private static function no_answer(string $reason): string {
        if ($reason === 'status_rate_limited') {
            return self::ASK_LATER;
        }
        return $reason === 'status_url_invalid' || in_array($reason, CredentialRecheck::REASONS, true) ? self::NOT_ASKED : self::NOT_FINAL;
    }

    /**
     * The track of a charge, or why there is none. When the answer to the charge was lost and
     * UPayments could not be asked about its notification either, the renewal order still has
     * an unverified copy of the track. PaymentLifecycle asks with that copy, and keeps it as
     * the track only when it belongs to this order. The copy itself is never used here: anyone
     * can send a notification with a made-up track.
     *
     * @param array<string, mixed> $claim Claim.
     * @return array{0: string, 1: string} The track, or an empty text; and what a check
     *                                     without a track found (see check_now()).
     */
    private static function find_track(array $claim): array {
        $track_id = self::track($claim);
        if ($track_id !== '') {
            return array($track_id, '');
        }
        $outcome = PaymentLifecycle::reconcile_order((int) $claim['renewal_order_id']);
        return array(self::track($claim), $outcome === null ? self::NOT_ASKED : self::problem_without_track($outcome['reason']));
    }

    /**
     * @param string $reason PaymentLifecycle reason of a check that left no track.
     * @return string See check_now().
     */
    private static function problem_without_track(string $reason): string {
        if (in_array($reason, self::MADE_UP_TRACK, true)) {
            return self::NOT_ASKED;
        }
        if (in_array($reason, self::OTHER_PAYMENT, true)) {
            return OpenCycles::OTHER_PAYMENT;
        }
        if ($reason === 'renewal_not_saved') {
            return OpenCycles::NOT_SAVED;
        }
        // It does not say whether the answer was final.
        return $reason === 'order_lock_contention' ? self::BUSY : self::no_answer($reason);
    }

    /**
     * The track that is proven to belong to a charge. When the answer to it was lost, a webhook
     * may have left the track on the renewal order; UPayments is asked about it as about any
     * other.
     *
     * @param array<string, mixed> $claim Claim.
     * @return string Empty when there is none.
     */
    private static function track(array $claim): string {
        if (!empty($claim['track_id'])) {
            return (string) $claim['track_id'];
        }
        $order = self::order((int) $claim['renewal_order_id']);
        $track_id = $order === null ? '' : Keys::read_order_meta($order, 'UPayments_TrackID');
        return is_string($track_id) && preg_match(StatusVerifier::TRACK_ID_PATTERN, $track_id) === 1 ? $track_id : '';
    }

    /** @param array<string, mixed> $claim Claim. */
    private static function is_order_paid(array $claim): bool {
        $order = self::order((int) $claim['renewal_order_id']);
        return $order !== null && $order->get_date_paid() !== null;
    }

    /** @param string $gmt MySQL datetime, GMT. An unreadable one counts as long ago. */
    private static function seconds_since(string $gmt): int {
        return time() - (int) strtotime($gmt . ' UTC');
    }

    private static function order(int $order_id): ?\WC_Order {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        return $order instanceof \WC_Order ? $order : null;
    }

    /** @return object|null */
    private static function gateway() {
        $registry = WC()->payment_gateways();
        $gateway = is_object($registry) ? Keys::find_gateway($registry->payment_gateways()) : null;
        return is_object($gateway) ? $gateway : null;
    }

    /** @return array{cycle_key: string} */
    private static function args(string $cycle_key): array {
        return array('cycle_key' => $cycle_key);
    }

    /** A fixed code and the start of the cycle key only. */
    private static function log(string $code, string $cycle_key): void {
        wc_get_logger()->warning('Renewal settlement: ' . $code, array('source' => 'upayments-cron', 'cycle' => substr($cycle_key, 0, 12)));
    }

    private function __construct() {}
}
