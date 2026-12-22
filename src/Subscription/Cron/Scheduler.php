<?php

namespace Simplixi\SUPCheckout\Subscription\Cron;

use DateTime;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use WC_Order;
use WC_DateTime;
use DateTimeInterface;

defined('ABSPATH') || exit;

// Explicit dependency load. There is no repository-owned Composer/PSR-4
// autoloader for this namespace, so the journal class must be present in
// the same request that runs Scheduler::process(). Loading it explicitly
// here guarantees UPayments\Subscription\Cron\CycleClaim is defined before
// Scheduler references it, independent of any other plugin/theme/global
// autoloader.
require_once __DIR__ . '/CycleClaim.php';
require_once __DIR__ . '/CycleHistory.php';
require_once __DIR__ . '/OpenCycles.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/BillingDates.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/RenewalCardAuthority.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/CycleEconomics.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/AutoDeductPayload.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/AutoDeductResultVerifier.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/BillingStateDivergence.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/RenewalOrder.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/RenewalSettlement.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/RenewalReviewBox.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/ActionSchedulerBridge.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/HistoricalEnrollment.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/DueParentWorker.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/LifecycleScheduler.php';

use Simplixi\SUPCheckout\Provider\RequestSigner;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Subscription\AutoDeductPayload;
use Simplixi\SUPCheckout\Subscription\AutoDeductResultVerifier;
use Simplixi\SUPCheckout\Subscription\BillingDates;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\CycleEconomics;
use Simplixi\SUPCheckout\Subscription\RenewalCardAuthority;
use Simplixi\SUPCheckout\Subscription\RenewalOrder;
use Simplixi\SUPCheckout\Subscription\RenewalReviewBox;
use Simplixi\SUPCheckout\Subscription\RenewalSettlement;
use Simplixi\SUPCheckout\Subscription\Scheduling\ActionSchedulerBridge;
use Simplixi\SUPCheckout\Subscription\Scheduling\DueParentWorker;
use Simplixi\SUPCheckout\Subscription\Scheduling\HistoricalEnrollment;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;

class Scheduler
{
    const CRON_HOOK = 'upay_process_subscriptions';

    // Orchestration outcomes only. Never financial authority.
    const OUTCOME_RESOLVED = 'resolved';
    const OUTCOME_PRE_DISPATCH_NO_ATTEMPT = 'pre_dispatch_no_attempt';
    const OUTCOME_HELD = 'held';
    const OUTCOME_DISPATCHING_OR_AMBIGUOUS = 'dispatching_or_ambiguous';
    const OUTCOME_NOT_DUE = 'not_due';
    const OUTCOME_NOT_ELIGIBLE = 'not_eligible';

    /**
     * Seconds to wait for the auto-deduct answer. UPayments itself gives up after 25, so a
     * shorter wait would turn slow successes into unknown results.
     */
    private const AUTO_DEDUCT_TIMEOUT = 30;

    /** Seconds from the charge to its first status check. */
    private const FIRST_VERIFY_DELAY = 300;

    /** @var string */
    protected static $last_outcome = self::OUTCOME_NOT_ELIGIBLE;

    /**
     * Bootstraps scheduler.
     *
     * Becomes the sole canonical owner of upay_process_subscriptions.
     * Idempotently clears any legacy upay_hourly_cron_job events that may
     * still be in the WP-Cron array from prior releases.
     */
    public static function init()
    {
        // Idempotent legacy cleanup. The legacy wrapper callback no longer
        // exists; clearing the event prevents it from being dispatched.
        if (function_exists('wp_next_scheduled')
            && wp_next_scheduled('upay_hourly_cron_job')
        ) {
            wp_clear_scheduled_hook('upay_hourly_cron_job');
        }

        // The hourly tick exists only while subscriptions are enabled; a store that
        // never enabled them carries no event (and no table checks) at all.
        $settings = Keys::get_settings(array());
        $enabled = is_array($settings) && isset($settings['enable_subscriptions']) && $settings['enable_subscriptions'] === 'yes';
        // Takeover (0b Task 7): scheduled under the current name (the new one after
        // cutover); from `copying` on both names run process() and a disabled store clears
        // both, because the cutover keeps the legacy event until Finalize.
        $hooks = Keys::cron_hook_names(self::CRON_HOOK);
        $current_hook = Keys::cron_hook(self::CRON_HOOK);
        if (!$enabled) {
            foreach ($hooks as $hook) {
                if (wp_next_scheduled($hook)) {
                    wp_clear_scheduled_hook($hook);
                }
            }
        } elseif (!wp_next_scheduled($current_hook)) {
            wp_schedule_event(time(), 'hourly', $current_hook);
        }
        foreach ($hooks as $hook) {
            add_action($hook, [__CLASS__, 'process']);
        }
        DueParentWorker::register();
        LifecycleScheduler::register();
        RenewalOrder::register();
        RenewalSettlement::register();
        RenewalReviewBox::register();
    }

    /**
     * Public orchestration entry for Action Scheduler due-parent workers.
     * Charge authority remains inside process_one_order / CycleClaim.
     *
     * @return string One of the OUTCOME_* orchestration values.
     */
    public static function process_parent_order(WC_Order $order): string
    {
        $context = ['source' => 'upayments-cron'];
        self::$last_outcome = self::OUTCOME_NOT_ELIGIBLE;
        // A queue runner works many actions in one process: see a cutover or rollback
        // another process made since it started.
        TakeoverState::refresh();
        if (Quiesce::is_active()) {
            // A takeover cutover or rollback is switching the billing-attempts table:
            // defer before any work, so the worker queues its bounded retry.
            self::$last_outcome = self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT;
            return self::$last_outcome;
        }
        if (!AutoDeductResultVerifier::can_verify_success()) {
            // Fix A1-01 (owner decision 2026-10-22): no automatic renewal charge is sent
            // while its success cannot be verified. Stop before the billing table, the
            // renewal-card lookup and any cycle claim; not_eligible is never retried by the
            // worker. While the gateway has subscriptions enabled, the parent gets one note
            // so the merchant collects the renewal manually. The note can never change the
            // outcome.
            self::$last_outcome = self::OUTCOME_NOT_ELIGIBLE;
            try {
                $gateway = self::getGateway();
                if ($gateway && $gateway->get_option('enable_subscriptions') === 'yes') {
                    LifecycleScheduler::note_auto_renewal_paused($order);
                }
            } catch (\Throwable $e) {
                $context['order_id'] = $order->get_id();
                wc_get_logger()->warning('Paused-renewal note skipped.', $context);
            }
            return self::$last_outcome;
        }
        try {
            if (!CycleClaim::maybe_install()) {
                self::$last_outcome = self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT;
                return self::$last_outcome;
            }
            $gateway = self::getGateway();
            if (!$gateway || $gateway->get_option('enable_subscriptions') !== 'yes') {
                self::$last_outcome = self::OUTCOME_NOT_ELIGIBLE;
                return self::$last_outcome;
            }
            self::process_one_order($order, new DateTime('now', wp_timezone()), $context);
            if (self::$last_outcome === self::OUTCOME_NOT_ELIGIBLE && Quiesce::is_active()) {
                // A claim refused or released because a takeover lease started meanwhile
                // (CycleClaim): nothing was sent, so this cycle is retried later.
                self::$last_outcome = self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT;
            }
        } catch (\Throwable $e) {
            // Per-parent isolation: never crash the Action Scheduler runner.
            // @phpstan-ignore identical.alwaysTrue (process_one_order() can set self::$last_outcome and then throw; the throw-point scope predates that write)
            if (self::$last_outcome === self::OUTCOME_NOT_ELIGIBLE) {
                self::$last_outcome = self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT;
            }
        }
        return self::$last_outcome;
    }

    /**
     * Orchestration-only outcome marker. Not financial authority.
     */
    protected static function set_outcome(string $outcome): void
    {
        self::$last_outcome = $outcome;
    }

    /**
     * Main cron logic.
     */
    public static function process()
    {
        $logger  = wc_get_logger();
        $context = ['source' => 'upayments-cron'];

        TakeoverState::refresh();
        if (Quiesce::is_active()) {
            // A takeover cutover or rollback holds the lease: the enrollment feeder and
            // its cursor stay still until it is released (or expires).
            $logger->info('Subscription tick skipped: a takeover operation holds the quiesce lease.', $context);
            return;
        }

        // Table readiness (CycleClaim::maybe_install) and ALL subsequent
        // cron work executes INSIDE the outer try so that any Throwable
        // from get_option(), table_exists(), $wpdb, upgrade.php loading,
        // dbDelta(), DateTime/wp_timezone(), or any other step is caught
        // by the global Scheduler safety boundary. No charge POST may
        // occur before table readiness succeeds.
        try {
            $now = new DateTime('now', wp_timezone());

            // Fail closed if the persistent attempt journal is unavailable.
            // We will NOT dispatch an auto-deduct POST without a per-cycle claim.
            $gateway = self::getGateway();

            if (!$gateway || $gateway->get_option('enable_subscriptions') !== 'yes') {
                $logger->info('Subscriptions disabled or gateway unavailable', $context);
                return;
            }

            if (!CycleClaim::maybe_install()) {
                $logger->error(
                    'Subscription auto-deduction skipped: cycle claim table is not available.',
                    $context
                );
                return;
            }

            // R4: bounded historical enrollment feeder. This tick must not
            // enumerate the full historical order population. Action Scheduler
            // performs due-parent orchestration; CycleClaim remains the
            // provider-mutation authority.
            $enrollment = HistoricalEnrollment::run_batch();
            $logger->info(
                'Subscription enrollment batch complete.',
                $context + [
                    'scanned'   => $enrollment['scanned'],
                    'scheduled' => $enrollment['scheduled'],
                    'skipped'   => $enrollment['skipped'],
                    'unreadable' => $enrollment['unreadable'],
                    'complete'  => $enrollment['complete'] ? 1 : 0,
                    'cursor'    => $enrollment['cursor'],
                ]
            );

            // No charge is sent while the gate is closed, so there is nothing to look for.
            if (AutoDeductResultVerifier::can_verify_success()) {
                RenewalSettlement::queue_lost();
            }

            $logger->info('Cron execution finished successfully', $context);

        } catch (\Throwable $e) {
            $logger->error(
                'Cron failed.',
                $context + ['order_id' => 'n/a']
            );
        }
    }

    /**
     * Process a single matched parent order end-to-end inside the per-parent
     * Throwable isolation boundary.
     *
     * Local state tracked for safe claim cleanup across exceptions:
     *   $cycle_key        — current cycle identity, or null until computed
     *   $owner_token      — current owner token, or null until computed
     *   $claim_owned      — true once acquire()/reclaim_stale_claimed() has succeeded
     *   $dispatch_started — true once mark_dispatching() has succeeded
     *
     * Claim cleanup policy:
     *   - Pre-dispatch failure  : remove the renewal order that was never sent,
     *                             then release the CLAIMED row owned by THIS
     *                             token. An order that cannot be removed holds
     *                             the cycle instead.
     *   - Post-dispatch failure : NEVER release; mark_held() is the safest
     *                             fallback. If mark_held() itself fails the
     *                             row remains in `dispatching`, which is
     *                             NEVER auto-expired.
     *   - Unhandled throwable   : best-effort safe release before the renewal
     *                             order is begun, best-effort mark_held after.
     */
    protected static function process_one_order(
        WC_Order $order,
        DateTime $now,
        array $context
    ): void {
        $logger  = wc_get_logger();
        $gateway = self::getGateway();
        if (!$gateway) {
            return;
        }

        // The cleanup closures capture these by reference, so they read the
        // values assigned later in this method, not these initial ones.
        /** @var string|null $cycle_key */
        $cycle_key        = null;
        /** @var string|null $owner_token */
        $owner_token      = null;
        /** @var bool $claim_owned */
        $claim_owned      = false;
        $dispatch_started = false;
        /** @var string|null $provider_order_id */
        $provider_order_id = null;
        /** @var int|null $renewal_order_id */
        $renewal_order_id = null;

        // Helper: pre-dispatch safe cleanup. Removes this attempt's renewal
        // order and releases the CLAIMED row IF we still own it, or holds the
        // cycle when it must not be tried again. Use only before any provider
        // POST may have been sent.
        $release_pre_dispatch = function (bool $try_again = true) use ($order, &$cycle_key, &$owner_token, &$claim_owned, &$provider_order_id, &$renewal_order_id) {
            $order_gone = $provider_order_id === null
                || RenewalOrder::discard_unsent((int) $order->get_id(), $provider_order_id, $renewal_order_id);
            if ($claim_owned && null !== $cycle_key && null !== $owner_token) {
                if ($order_gone && $try_again) {
                    CycleClaim::release_claimed($cycle_key, $owner_token);
                } else {
                    self::set_outcome(self::OUTCOME_HELD);
                    OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::RENEWAL_ORDER);
                }
            }
            $claim_owned = false;
        };

        // Helper: post-dispatch safe cleanup. Marks the cycle HELD. Never
        // releases — leaving the row in `dispatching` is intentionally safe.
        $hold_post_dispatch = function () use ($order, &$cycle_key, &$owner_token, &$claim_owned) {
            if ($claim_owned && null !== $cycle_key && null !== $owner_token) {
                OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::RESULT_UNKNOWN);
            }
            $claim_owned = false;
        };

        try {
            // Before any other value is read: one of them may be missing here. No claim is made,
            // because the clean-up of the rollback names the order and moves the value.
            if (BillingStateDivergence::has_value_left_behind($order)) {
                self::set_outcome(self::OUTCOME_HELD);
                $logger->warning(
                    'The rollback could not finish this order yet, so no renewal is charged.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            $isAutoDeductionOrder = Keys::read_order_meta($order, 'UPayments_AutoDeduction') === 'yes' ? true : false;
            // Preserve historical empty status as 'active' for compatibility.
            $subscriptionStatus = Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active';
            $customerUnqToken = Keys::read_order_meta($order, '_upay_customer_unique_token');

            if ($customerUnqToken == null || empty($customerUnqToken)) {
                $logger->info(
                    'Customer Unique token not found.',
                    $context + ['order_id' => $order->get_id()]
                );
                return; // per-order failure; do not abort the loop
            }

            $subscriptionPlan = Keys::read_order_meta($order, '_upay_subscription_plan');
            $subscriptionInterval = (int) Keys::read_order_meta($order, '_upay_subscription_interval');
            if ($subscriptionPlan === 'daily') {
                $subscriptionInterval = 1;
            }

            if ((!$subscriptionPlan || $subscriptionInterval < 1) || $subscriptionPlan === 'one_time') {
                $logger->info(
                    'Invalid subscription configuration.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            // Billing gate, part 1:
            // - parent is initial subscription ('no'), not a renewal child ('yes');
            // - status is explicitly 'active' (empty defaults to 'active' for compatibility).
            if ($isAutoDeductionOrder || $subscriptionStatus !== 'active') {
                self::set_outcome(self::OUTCOME_NOT_DUE);
                return;
            }

            try {
                $next_billing_date = BillingDates::next_due($order, (string) $subscriptionPlan, $subscriptionInterval);
            } catch (\UnexpectedValueException $e) {
                $logger->warning(
                    'The billing dates or the plan cannot be read; no auto-deduct POST.',
                    $context + ['order_id' => $order->get_id(), 'reason' => $e->getMessage()]
                );
                LifecycleScheduler::note_unreadable($order);
                return;
            }
            if (!$next_billing_date) {
                $logger->info(
                    'No start date available.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            // ---- One open cycle per parent ----
            // Checked before the card lookup: a cycle that waits or is held must not
            // ask UPayments for the cards every hour.
            $history = null;
            try {
                $history = CycleHistory::of((int) $order->get_id());
            } catch (\RuntimeException $e) {
                self::set_outcome(self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT);
                $logger->error(
                    'The billing history cannot be read; no auto-deduct POST.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }
            // A new period never starts inside one that is paid. The dates of the parent can
            // be edited; the period that a claim recorded cannot.
            if ($history->paid_until !== null && $history->paid_until > $next_billing_date->getTimestamp()) {
                $next_billing_date = (new \DateTime('@' . $history->paid_until))->setTimezone($next_billing_date->getTimezone());
            }
            $cycle_due_gmt = CycleClaim::format_gmt_datetime($next_billing_date);
            // next_due() has proven that the plan moves a date forward.
            $period_end = BillingDates::after($next_billing_date, (string) $subscriptionPlan, $subscriptionInterval) ?: $next_billing_date;
            $period_end_gmt = CycleClaim::format_gmt_datetime($period_end);
            $cycle_key = CycleClaim::make_cycle_key((int) $order->get_id(), $history->charged + 1);
            $open_cycle = OpenCycles::blocking($order, $history, $cycle_key, $cycle_due_gmt, $period_end_gmt);
            if ($open_cycle !== null) {
                if ((string) $open_cycle['state'] === CycleClaim::STATE_HELD) {
                    self::set_outcome(self::OUTCOME_HELD);
                } elseif ((string) $open_cycle['state'] === CycleClaim::STATE_DISPATCHING) {
                    self::set_outcome(self::OUTCOME_DISPATCHING_OR_AMBIGUOUS);
                }
                $logger->info(
                    'The parent has an open cycle; no auto-deduct POST.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr((string) $open_cycle['cycle_key'], 0, 12),
                        'state'    => $open_cycle['state'],
                    ]
                );
                return;
            }

            // Billing gate, part 2: the period to pay for has started.
            if ($now < $next_billing_date) {
                self::set_outcome(self::OUTCOME_NOT_DUE);
                return;
            }

            if (!$history->is_clear) {
                self::hold_unsent_cycle(
                    $order,
                    $cycle_key,
                    $cycle_due_gmt,
                    $period_end_gmt,
                    OpenCycles::HISTORY_UNCLEAR,
                    'The period of an earlier charge cannot be read; cycle held for reconciliation.',
                    $context
                );
                return; // Zero POSTs: this period may already be paid.
            }

            // ---- BLOCKER 7: Legacy ambiguous attempt migration guard ----
            // Before PR 8B, Scheduler wrote _upay_last_attempt_at immediately
            // before attempting auto-deduct and deleted it only after the
            // renewal+parent success path completed. A due parent that still
            // has a non-empty _upay_last_attempt_at therefore represents an
            // UNRESOLVED historical attempt. We cannot prove that request did
            // not reach UPayments. Hold the cycle, send ZERO POSTs, and do
            // NOT clear _upay_last_attempt_at automatically.
            $legacy_last_attempt = (string) Keys::read_order_meta($order, '_upay_last_attempt_at');
            if ($legacy_last_attempt !== '') {
                self::hold_unsent_cycle(
                    $order,
                    $cycle_key,
                    $cycle_due_gmt,
                    $period_end_gmt,
                    OpenCycles::LEGACY_ATTEMPT,
                    'Legacy unresolved subscription attempt detected; cycle held for reconciliation.',
                    $context
                );
                return; // Zero POSTs. The legacy guard ends processing.
            }

            // ---- A5-01: the two takeover copies of the billing state must agree ----
            if (BillingStateDivergence::found($order)) {
                self::hold_unsent_cycle(
                    $order,
                    $cycle_key,
                    $cycle_due_gmt,
                    $period_end_gmt,
                    OpenCycles::COPIES_DIFFER,
                    'The takeover copies of the billing dates or status differ; cycle held for reconciliation.',
                    $context
                );
                return; // Zero POSTs: another plugin may have billed this cycle.
            }

            // ---- Missed periods are never collected ----
            // The whole period is over, so charges were off or the subscription was paused.
            // The merchant may have collected it, and the next ones, another way.
            if ($now >= $period_end) {
                self::hold_unsent_cycle(
                    $order,
                    $cycle_key,
                    $cycle_due_gmt,
                    $period_end_gmt,
                    OpenCycles::MISSED_PERIODS,
                    'At least one billing period has passed without a charge; cycle held.',
                    $context
                );
                return;
            }

            // UPayments refuses a charge without the customer's name, email or phone.
            if (AutoDeductPayload::missing_customer_details($order) !== []) {
                self::hold_unsent_cycle(
                    $order,
                    $cycle_key,
                    $cycle_due_gmt,
                    $period_end_gmt,
                    OpenCycles::CUSTOMER_DETAILS,
                    'Customer details that UPayments needs are missing; cycle held.',
                    $context
                );
                return;
            }

            // UPayments takes the customer token as an integer. One that does not
            // fit without loss would name another customer.
            if (!is_string($customerUnqToken) || AutoDeductPayload::customer_token($customerUnqToken) === null) {
                $logger->warning(
                    'Customer token cannot be sent as an integer; no auto-deduct POST.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            // R3: only an explicitly persisted renewal card token is eligible.
            // Never substitute cards[0] or any other returned card.
            $card_resolution = RenewalCardAuthority::resolve_explicit_token(
                $order,
                function ($customer_token) use ($gateway) {
                    return $gateway->getSavedCards($customer_token);
                }
            );

            if ($card_resolution['state'] !== RenewalCardAuthority::STATE_EXPLICIT
                || !is_string($card_resolution['token'])
                || $card_resolution['token'] === ''
            ) {
                // Missing/revoked/retrieval-failed card authorization must not
                // become a charge. Pre-dispatch return is safe (no POST yet).
                self::set_outcome(self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT);
                    $logger->warning(
                    'Renewal card authorization missing or not proven; no auto-deduct POST.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'state'    => $card_resolution['state'],
                    ]
                );
                return;
            }
            $credit_card_token = $card_resolution['token'];

            // Proposed economics are computed from the mutable order ONLY to
            // seed a newly created attempt. After persistence the journal
            // snapshot is the sole attempt/dispatch authority.
            $economics = CycleEconomics::snapshot_from_order($order);
            if ($economics === null || CycleEconomics::canonical_decimal($economics['amount']) === '0') {
                $logger->warning(
                    'Invalid or zero cycle economic snapshot; no auto-deduct POST.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }
            $proposed_currency = is_object($gateway) && method_exists($gateway, 'getCurrencyCode')
                ? $gateway->getCurrencyCode($order->get_currency())
                : $order->get_currency();
            $proposed_currency = CycleEconomics::canonical_currency($proposed_currency);
            if ($proposed_currency === null) {
                $logger->warning(
                    'Invalid cycle currency snapshot; no auto-deduct POST.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            // ---- Acquire the claim ----
            $owner_token = CycleClaim::new_owner_token();

            $acquired = CycleClaim::acquire_with_snapshot(
                $cycle_key,
                (int) $order->get_id(),
                $owner_token,
                $cycle_due_gmt,
                $economics['amount'],
                $proposed_currency,
                $period_end_gmt
            );

            $from_reclaim = false;
            if (!$acquired) {
                // Stale-claimed reclamation is the only allowed second chance.
                // Reclaim preserves immutable cycle/economic intent.
                $acquired = CycleClaim::reclaim_stale_claimed(
                    $cycle_key,
                    (int) $order->get_id(),
                    $owner_token
                );
                $from_reclaim = $acquired;
            }

            if (!$acquired) {
                $logger->info(
                    'Cycle claim already in flight or resolved; skipping.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }
            $claim_owned = true;

            // ---- Fresh-read the persisted journal snapshot ----
            // After persistence, journal snapshot = attempt authority. The
            // provider request is NEVER built from a mutable-order copy.
            $claim_row = CycleClaim::get($cycle_key);
            if (!is_array($claim_row)
                || !isset($claim_row['owner_token'], $claim_row['state'], $claim_row['cycle_key'], $claim_row['parent_order_id'])
                || !hash_equals((string) $claim_row['owner_token'], $owner_token)
                || (string) $claim_row['state'] !== CycleClaim::STATE_CLAIMED
                || (string) $claim_row['cycle_key'] !== $cycle_key
                || (int) $claim_row['parent_order_id'] !== (int) $order->get_id()
                || !CycleClaim::has_dispatchable_snapshot($claim_row)
            ) {
                // Do not "repair" the snapshot from the Woo order.
                if (is_array($claim_row)
                    && isset($claim_row['owner_token'])
                    && hash_equals((string) $claim_row['owner_token'], $owner_token)
                    && isset($claim_row['state'])
                    && (string) $claim_row['state'] === CycleClaim::STATE_CLAIMED
                ) {
                    // Preserve the claimed attempt for reconciliation when the
                    // snapshot is unusable (historical v1 / malformed economics).
                    self::set_outcome(self::OUTCOME_HELD); OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::CLAIM_INCOMPLETE);
                    $claim_owned = false;
                } else {
                    $release_pre_dispatch();
                }
                $logger->warning(
                    'Claim snapshot failed fresh-read ownership proof; zero provider POST.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }

            $dispatch_amount   = CycleClaim::canonical_snapshot_amount($claim_row['expected_amount']);
            $dispatch_currency = CycleClaim::canonical_snapshot_currency($claim_row['expected_currency']);
            if ($dispatch_amount === null || $dispatch_currency === null) {
                self::set_outcome(self::OUTCOME_HELD); OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::CLAIM_INCOMPLETE);
                $claim_owned = false;
                $logger->warning(
                    'Claim snapshot economics are not canonical; zero provider POST.',
                    $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
                );
                return;
            }

            // ---- An earlier attempt ended before its POST ----
            // The row is still `claimed`, so its renewal order was never sent.
            // Remove it; an order that changed since is held for a person.
            if (!OpenCycles::discard_order((int) $order->get_id(), $claim_row)) {
                self::set_outcome(self::OUTCOME_HELD); OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::RENEWAL_ORDER);
                $claim_owned = false;
                $logger->warning(
                    'The renewal order of an unfinished attempt could not be removed; cycle held. Zero provider POST.',
                    $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
                );
                return;
            }

            // Explicit policy: a reclaimed attempt whose immutable snapshot no
            // longer matches current parent economics is invalidated. ZERO POST
            // and HELD for reconciliation. Never silently send the new amount
            // and never charge a stale amount against a changed parent.
            if ($from_reclaim
                && (
                    !CycleEconomics::amounts_equal($economics['amount'], $dispatch_amount)
                    || !CycleEconomics::currencies_equal($proposed_currency, $dispatch_currency)
                )
            ) {
                self::set_outcome(self::OUTCOME_HELD); OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::PARENT_CHANGED);
                $claim_owned = false;
                $logger->warning(
                    'Parent economics diverged from immutable claim snapshot; attempt held. Zero provider POST.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr($cycle_key, 0, 12),
                        'snapshot_amount' => $dispatch_amount,
                        'parent_amount'   => $economics['amount'],
                    ]
                );
                return;
            }

            // ---- Build provider request ONLY from the persisted claim snapshot ----
            $provider_order_id = RenewalOrder::new_provider_order_id();
            $request_url = $gateway->getAPIUrl('auto-deduct');
            $prepare_request = static function (int $reference_id) use ($order, $gateway, $request_url, $provider_order_id, $dispatch_amount, $dispatch_currency, $customerUnqToken, $credit_card_token) {
                $params = AutoDeductPayload::build($order, $provider_order_id, $reference_id, $dispatch_amount, $dispatch_currency, $customerUnqToken, $credit_card_token);
                return $params === null ? 'invalid_payload' : self::auto_deduct_request_args($gateway, $request_url, $params);
            };
            $still_eligible = static function () use ($order, $dispatch_amount, $dispatch_currency, $customerUnqToken, $credit_card_token) {
                return self::parent_still_eligible_for_dispatch($order, $dispatch_amount, $dispatch_currency, $customerUnqToken, $credit_card_token);
            };

            // Everything that can refuse the request is tried once with the longest
            // possible reference, so a refusal creates no order.
            $request_args = $prepare_request(PHP_INT_MAX);
            $eligible = !is_string($request_args) && $still_eligible();

            if ($eligible) {
                // ---- The renewal order exists before the charge ----
                // The claim gets the provider order ID first, so an order whose
                // process ends here can still be found.
                if (!CycleClaim::record_renewal($cycle_key, $owner_token, $provider_order_id, null)) {
                    throw new \RuntimeException('claim_lost');
                }
                $created_id = RenewalOrder::create($order, $provider_order_id, $dispatch_amount, $dispatch_currency);
                if (!RenewalOrder::is_ready($created_id, $order, $provider_order_id, $dispatch_amount, $dispatch_currency)) {
                    // Trying again would create and remove an order every hour.
                    RenewalOrder::discard_unsent((int) $order->get_id(), $provider_order_id, null);
                    self::set_outcome(self::OUTCOME_HELD); OpenCycles::hold((int) $order->get_id(), $cycle_key, $owner_token, OpenCycles::RENEWAL_ORDER);
                    $claim_owned = false;
                    $logger->error(
                        'The renewal order was not stored as created; cycle held. Zero provider POST.',
                        $context + ['order_id' => $order->get_id(), 'renewal_order' => $created_id, 'cycle' => substr($cycle_key, 0, 12)]
                    );
                    return;
                }
                $renewal_order_id = $created_id;
                if (!CycleClaim::record_renewal($cycle_key, $owner_token, $provider_order_id, $renewal_order_id)) {
                    throw new \RuntimeException('claim_lost');
                }
                $request_args = $prepare_request($renewal_order_id);
                // ---- T7 final local eligibility revalidation immediately before dispatch ----
                // Protects races between initial qualification and dispatch. Does
                // not mutate persisted cycle economics.
                $eligible = !is_string($request_args) && $still_eligible();
            }

            if (is_string($request_args)) {
                if ($request_args !== 'invalid_payload') {
                    SigningDiagnostics::refused($request_args);
                }
                $logger->info(
                    'Auto-deduct request cannot be built or signed; zero provider POST.',
                    $context + ['order_id' => $order->get_id(), 'reason' => $request_args]
                );
                $release_pre_dispatch();
                return;
            }

            if (!$eligible) {
                // Still claimed and no POST has been sent: release is safe.
                $release_pre_dispatch();
                $logger->info(
                    'Parent failed final pre-dispatch revalidation; zero provider POST.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }

            // ---- Atomic claimed → dispatching transition BEFORE provider POST ----
            // If this fails, no POST was sent. Release and continue.
            $dispatching = CycleClaim::mark_dispatching($cycle_key, $owner_token);
            if (!$dispatching) {
                self::set_outcome(self::OUTCOME_PRE_DISPATCH_NO_ATTEMPT);
                $release_pre_dispatch();
                $logger->info(
                    'Cycle claimed→dispatching transition failed; skipping.',
                    $context + [
                        'order_id' => $order->get_id(),
                        'cycle'    => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }
            $dispatch_started = true;
            self::set_outcome(self::OUTCOME_DISPATCHING_OR_AMBIGUOUS);

            // ---- BLOCKER 3: NO write between mark_dispatching() and dispatch ----
            // The journal is the authoritative attempt record. There must be
            // no WC_Order save, metadata mutation, claim-journal mutation,
            // logging call, or external API call between the successful
            // claimed→dispatching transition above and this provider request.

            // ---- Dispatch (POST may have reached UPayments) ----
            $http_response = wp_remote_request($request_url, $request_args);
            if (is_wp_error($http_response)) {
                $response = false;
                // Preserve the historical diagnostic field shape. A nonzero
                // value means transport failure; raw error text is never
                // persisted or logged.
                $curl_errno = 1;
                $http_code = 0;
            } else {
                $response = wp_remote_retrieve_body($http_response);
                $curl_errno = 0;
                $http_code = (int) wp_remote_retrieve_response_code($http_response);
            }

            // ---- The track is saved before anything else ----
            // It is the only way to look this charge up again, so no log line,
            // order write or check may come first and fail.
            $answer = is_string($response) && $response !== '' && strlen($response) < 1048576
                ? json_decode($response, true, 512, JSON_BIGINT_AS_STRING)
                : null;
            $track_id = AutoDeductPayload::track_id($answer);
            $track_saved = $track_id !== null && CycleClaim::record_track(
                $cycle_key,
                $owner_token,
                $track_id,
                gmdate('Y-m-d H:i:s', time() + self::FIRST_VERIFY_DELAY)
            );

            $logger->info(
                'Auto-deduction HTTP response received.',
                $context + [
                    'order_id'    => $order->get_id(),
                    'http_status' => $http_code,
                    'curl_errno'  => $curl_errno,
                ]
            );

            // ---- Post-dispatch outcome handling ----
            self::handle_post_dispatch(
                (int) $order->get_id(),
                $renewal_order_id,
                $response,
                $answer,
                $track_saved,
                $http_code,
                $curl_errno,
                $cycle_key,
                $owner_token,
                $context
            );

            // After handle_post_dispatch returns the cycle is either held, or
            // `dispatching` with its track until the status check settles it.
            // Neither is ever sent again; we drop our ownership marker.
            $claim_owned = false;

            // A 401 INVALID_SIGNATURE was held above like every non-2xx answer
            // (never retried); record it for the admin only after the cycle state
            // is settled.
            if (!is_wp_error($http_response)) {
                SigningDiagnostics::observe($http_code, $response, SigningDiagnostics::response_date($http_response));
            }

        } catch (\Throwable $e) {
            // Per-parent Throwable isolation. Decide cleanup policy based
            // on whether we have crossed the dispatching boundary.
            if ($dispatch_started) {
                // Post-dispatch failure. NEVER release the claim.
                $hold_post_dispatch();
            } else {
                // Pre-dispatch failure (or never reached dispatching).
                // Release the claim if we owned it. Once the renewal order was
                // begun, another plugin or the database failed on it: trying
                // again would make and remove an order every hour.
                $release_pre_dispatch($provider_order_id === null);
            }
            $logger->error(
                'Unhandled per-parent error; continuing to next parent.',
                $context + [
                    'order_id' => $order->get_id(),
                    'cycle'    => null !== $cycle_key ? substr($cycle_key, 0, 12) : 'n/a',
                ]
            );
        }
    }

    /**
     * Holds a due cycle without a request: it may already have been charged somewhere else.
     * A cycle that already has a claim row keeps it.
     */
    private static function hold_unsent_cycle(
        WC_Order $order,
        string $cycle_key,
        string $cycle_due_gmt,
        string $period_end_gmt,
        string $reason,
        string $message,
        array $context
    ): void {
        $parent_id = (int) $order->get_id();
        $owner_token = CycleClaim::new_owner_token();
        // Stale reclaim is the only allowed second chance. Reclaim never
        // rewrites immutable cycle intent.
        if (CycleClaim::acquire($cycle_key, $parent_id, $owner_token, $cycle_due_gmt, $period_end_gmt)
            || CycleClaim::reclaim_stale_claimed($cycle_key, $parent_id, $owner_token)
        ) {
            // The documented claimed→held path.
            self::set_outcome(self::OUTCOME_HELD);
            OpenCycles::hold($parent_id, $cycle_key, $owner_token, $reason);
        }
        wc_get_logger()->warning(
            $message,
            $context + [
                'order_id' => $parent_id,
                'cycle'    => substr($cycle_key, 0, 12),
            ]
        );
    }

    /**
     * The WordPress HTTP arguments of one auto-deduct POST, signed (UPayments request
     * signing, HMAC): $params is the exact body sent, so it is exactly what is signed.
     * A reason code instead when the request cannot be signed: secret_missing (no Secret
     * Key (HMAC) resolves for the request URL's mode) or unsignable_request (the URL has
     * no /api/v1/ path); the caller then sends nothing. Pure
     * construction, so it adds no write before the dispatching marker; the timestamp is
     * taken here, moments before the request is sent.
     *
     * @param object $gateway     The gateway (apiKey, hmacSecret, getUserAgent()).
     * @param string $request_url Full auto-deduct URL.
     * @param string $params      Exact JSON body.
     * @return array<string, mixed>|string
     */
    private static function auto_deduct_request_args($gateway, $request_url, $params) {
        // A test or third-party gateway object may lack the property; a missing secret reads as none.
        $configured_secret = isset($gateway->hmacSecret) ? $gateway->hmacSecret : null;
        $secret = SigningSecret::resolve_for_url($configured_secret, $gateway->apiKey, $request_url);
        $signature = $secret === null ? null : RequestSigner::headers($request_url, 'POST', $params, $secret);
        if ($signature === null) {
            return SigningDiagnostics::refusal_reason($secret);
        }
        return [
            'method'      => 'POST',
            'timeout'             => self::AUTO_DEDUCT_TIMEOUT,
            'limit_response_size' => 1048576,
            'redirection'         => 0,
            'sslverify'   => true,
            'user-agent'  => $gateway->getUserAgent(),
            'headers'     => array_merge([
                'Authorization' => 'Bearer ' . $gateway->apiKey,
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ], $signature),
            'body'        => $params,
        ];
    }

    /**
     * Decides what an auto-deduct answer means for the cycle. It never decides that the
     * customer paid: only an authenticated status check may do that.
     *
     * An accepted charge whose track is saved stays `dispatching`, waiting for that check.
     * Everything else is `held`: the charge may exist and nothing can look it up, or the
     * answer is a refusal or about something else. Neither state is ever sent again, and the
     * renewal order stays on-hold and unpaid.
     *
     * @param int         $parent_id        Subscription parent ID.
     * @param int         $renewal_order_id Renewal order ID.
     * @param string|bool $response         Raw body; false after a transport failure.
     * @param mixed       $answer           Decoded body.
     * @param bool        $track_saved      Whether the claim holds the answer's track.
     */
    protected static function handle_post_dispatch(
        int $parent_id,
        int $renewal_order_id,
        $response,
        $answer,
        bool $track_saved,
        int $http_code,
        int $curl_errno,
        string $cycle_key,
        string $owner_token,
        array $context
    ): void {
        $claim_row = CycleClaim::get($cycle_key);
        $reason = '';
        if ($response === false
            || $response === ''
            || $curl_errno !== 0
            || (is_string($response) && strlen($response) >= 1048576)
        ) {
            $reason = 'transport_failure';
        } elseif ($http_code < 200 || $http_code >= 300) {
            $reason = 'http_status';
        } elseif (!is_array($answer)) {
            $reason = 'malformed_json';
        } elseif (!$track_saved) {
            $reason = 'no_track';
        } elseif (!is_array($claim_row) || !CycleClaim::has_dispatchable_snapshot($claim_row)) {
            $reason = 'snapshot_missing';
        } else {
            // The immutable claim snapshot is the economic authority. Do not
            // reconstruct financial intent from a mutable order.
            $verification = AutoDeductResultVerifier::verify($answer, array(
                'amount'       => (string) $claim_row['expected_amount'],
                'currency'     => (string) $claim_row['expected_currency'],
                'parent_id'    => $parent_id,
                'cycle_key'    => $cycle_key,
                'reference_id' => (string) $renewal_order_id,
            ));
            // A shape this version does not know is left to the status check: UPayments
            // documents the amount fields of this answer in two ways.
            if (in_array($verification['outcome'], array(AutoDeductResultVerifier::DEFINITIVE_FAILURE, AutoDeductResultVerifier::BINDING_MISMATCH), true)) {
                $reason = $verification['reason'];
            }
        }

        $context += [
            'order_id'      => $parent_id,
            'renewal_order' => $renewal_order_id,
            'cycle'         => substr($cycle_key, 0, 12),
            'http_status'   => $http_code,
        ];
        if ($reason === '') {
            RenewalSettlement::queue($cycle_key, self::FIRST_VERIFY_DELAY);
            wc_get_logger()->info('Auto-deduct accepted; the cycle waits for its status check.', $context);
            return;
        }
        self::set_outcome(self::OUTCOME_HELD);
        OpenCycles::hold($parent_id, $cycle_key, $owner_token, OpenCycles::RESULT_UNKNOWN, $curl_errno, $http_code);
        wc_get_logger()->warning('Auto-deduct result not proven; cycle held for reconciliation.', $context + ['reason' => $reason]);
    }

    /**
     * T7 final local parent-state revalidation immediately before mark_dispatching().
     *
     * Closes authorization races after initial discovery/claim:
     *   - Woo parent must remain in a paid status (WooCommerce paid-status API);
     *   - explicitly selected renewal card token must remain the selected token;
     *   - parent must still qualify as the supported subscription product;
     *   - existing payment-method / subscription-state / customer-token /
     *     plan-interval / immutable economics gates remain conjunctive.
     *
     * Never mutates cycle economics. Never substitutes another card.
     * Does not re-query provider cards (membership was proven earlier).
     */
    protected static function parent_still_eligible_for_dispatch(
        WC_Order $order,
        string $dispatch_amount,
        string $dispatch_currency,
        string $customerUnqToken,
        string $credit_card_token
    ): bool {
        $parent_id = (int) $order->get_id();
        if ($parent_id <= 0) {
            return false;
        }

        $fresh = wc_get_order($parent_id);
        if (!$fresh instanceof WC_Order) {
            return false;
        }

        // A. Parent must remain in a WooCommerce paid status.
        $paid_statuses = function_exists('wc_get_is_paid_statuses')
            ? wc_get_is_paid_statuses()
            : array('processing', 'completed');
        if (!$fresh->has_status($paid_statuses)) {
            return false;
        }

        if (BillingStateDivergence::has_value_left_behind($fresh)
            || Keys::read_order_meta($fresh, 'UPayments_AutoDeduction') === 'yes'
        ) {
            return false;
        }

        if (!Keys::is_our_gateway((string) $fresh->get_payment_method())) {
            return false;
        }

        $subscription_status = Keys::read_order_meta($fresh, '_upay_subscription_status') ?: 'active';
        if ($subscription_status !== 'active') {
            return false;
        }

        // A5-01: another plugin may have billed the parent since the claim.
        if (BillingStateDivergence::found($fresh)) {
            return false;
        }

        $fresh_customer_token = Keys::read_order_meta($fresh, '_upay_customer_unique_token');
        if (!is_string($fresh_customer_token)
            || $fresh_customer_token === ''
            || !hash_equals($fresh_customer_token, $customerUnqToken)
        ) {
            return false;
        }

        // B. Explicitly authorized card token must remain the selected token.
        // Never switch cards mid-attempt; never use cards[0].
        $fresh_card_token = Keys::read_order_meta($fresh, '_upay_credit_card_token');
        if (!is_string($fresh_card_token)
            || $fresh_card_token === ''
            || preg_match('/\s/', $fresh_card_token)
            || !hash_equals($fresh_card_token, $credit_card_token)
        ) {
            return false;
        }

        // C. Supported subscription product must remain on the fresh parent.
        $has_subscription_product = false;
        foreach ($fresh->get_items('line_item') as $item) {
            $product = $item->get_product();
            if ($product && method_exists($product, 'get_type') && Keys::is_subscription_product_type($product->get_type())) {
                $has_subscription_product = true;
                break;
            }
        }
        if (!$has_subscription_product) {
            return false;
        }

        $plan = Keys::read_order_meta($fresh, '_upay_subscription_plan');
        $interval = (int) Keys::read_order_meta($fresh, '_upay_subscription_interval');
        if ($plan === 'daily') {
            $interval = 1;
        }
        if ((!$plan || $interval < 1) || $plan === 'one_time') {
            return false;
        }

        // Snapshot remains attempt authority: a parent that no longer matches
        // the frozen cycle economics must not produce a provider POST.
        $fresh_amount = CycleEconomics::canonical_decimal($fresh->get_total());
        $fresh_currency_raw = is_object($gateway = self::getGateway()) && method_exists($gateway, 'getCurrencyCode')
            ? $gateway->getCurrencyCode($fresh->get_currency())
            : $fresh->get_currency();
        $fresh_currency = CycleEconomics::canonical_currency($fresh_currency_raw);
        if ($fresh_amount === null
            || $fresh_currency === null
            || !CycleEconomics::amounts_equal($fresh_amount, $dispatch_amount)
            || !CycleEconomics::currencies_equal($fresh_currency, $dispatch_currency)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Fetch UPayments gateway safely.
     */
    protected static function getGateway()
    {
        if (!function_exists('WC')) {
            return null;
        }

        WC()->payment_gateways();
        $gateways = WC()->payment_gateways->payment_gateways();

        return Keys::find_gateway($gateways);
    }

    public static function getNextBillingDate(?DateTime $start, string $plan, int $interval): ?DateTime
    {
        if (!$start) {
            return null;
        }
        $date = clone $start;

        switch ($plan) {
            case 'daily':
                $date->modify("+{$interval} day");
                break;
            case 'weekly':
                $date->modify("+{$interval} week");
                break;
            case 'monthly':
                $date->modify("+{$interval} month");
                break;
            case 'quarterly':
                $date->modify("+" . ($interval * 3) . " month");
                break;
            case 'yearly':
                $date->modify("+{$interval} year");
                break;
        }

        return $date;
    }

    /**
     * Backward-compatibility retained. NOT used by process(). The retry
     * counter is a diagnostic field only; it does not authorize another
     * POST for a held cycle.
     */
    public static function upayShouldAttemptRetry(WC_Order $order): bool
    {
        $status = Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active';
        if (in_array($status, ['paused', 'cancelled'], true)) {
            return false;
        }

        $retry_count = (int) Keys::read_order_meta($order, '_upay_retry_count');
        $last_attempt = Keys::read_order_meta($order, '_upay_last_attempt_at');

        if ($retry_count >= 3) {
            return false;
        }

        if (!$last_attempt) {
            return true;
        }

        $last_attempt_dt = new DateTime($last_attempt, wp_timezone());
        $now = new DateTime('now', wp_timezone());

        $delays = [1, 6, 24];
        $hours  = $delays[min($retry_count, count($delays) - 1)];

        $next_allowed = clone $last_attempt_dt;
        $next_allowed->modify("+{$hours} hour");

        return $now >= $next_allowed;
    }
}
