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
require_once dirname(__DIR__, 3) . '/src/Subscription/RenewalCardAuthority.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/CycleEconomics.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/AutoDeductResultVerifier.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/BillingStateDivergence.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/ActionSchedulerBridge.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/HistoricalEnrollment.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/DueParentWorker.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Scheduling/LifecycleScheduler.php';

use Simplixi\SUPCheckout\Provider\RequestSigner;
use Simplixi\SUPCheckout\Provider\SigningDiagnostics;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Subscription\AutoDeductResultVerifier;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\CycleEconomics;
use Simplixi\SUPCheckout\Subscription\RenewalCardAuthority;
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
                    'complete'  => $enrollment['complete'] ? 1 : 0,
                    'cursor'    => $enrollment['cursor'],
                ]
            );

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
     *   - Pre-dispatch failure  : release the CLAIMED row owned by THIS token.
     *   - Post-dispatch failure : NEVER release; mark_held() is the safest
     *                             fallback. If mark_held() itself fails the
     *                             row remains in `dispatching`, which is
     *                             NEVER auto-expired.
     *   - Unhandled throwable   : best-effort safe release if pre-dispatch,
     *                             best-effort mark_held if post-dispatch.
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

        // Helper: pre-dispatch safe cleanup. Releases the CLAIMED row IF we
        // still own it. Use only before any provider POST may have been sent.
        $release_pre_dispatch = function () use (&$cycle_key, &$owner_token, &$claim_owned) {
            if ($claim_owned && null !== $cycle_key && null !== $owner_token) {
                CycleClaim::release_claimed($cycle_key, $owner_token);
            }
            $claim_owned = false;
        };

        // Helper: post-dispatch safe cleanup. Marks the cycle HELD. Never
        // releases — leaving the row in `dispatching` is intentionally safe.
        $hold_post_dispatch = function (
            ?int $curl_errno,
            ?int $http_status
        ) use (&$cycle_key, &$owner_token, &$claim_owned) {
            if ($claim_owned && null !== $cycle_key && null !== $owner_token) {
                CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_status);
            }
            $claim_owned = false;
        };

        try {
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

            $order_date = $order->get_date_created();
            $order_paid_date = $order->get_date_paid();
            $order_completed_date = $order->get_date_completed();
            $order_last_billed_date = Keys::read_order_meta($order, '_upay_last_billed_at');

            $start_date = $order_last_billed_date
                ?: $order_paid_date
                ?: $order_completed_date
                ?: $order_date;

            if (!$start_date) {
                $logger->info(
                    'No start date available.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            if (is_string($start_date)) {
                $start_date = new DateTime($start_date);
            } elseif ($start_date instanceof DateTimeInterface) {
                $start_date = new DateTime($start_date->format('Y-m-d H:i:s'), $start_date->getTimezone());
            }

            $next_billing_date = self::getNextBillingDate(
                $start_date,
                $subscriptionPlan,
                $subscriptionInterval
            );
            if (!$next_billing_date) {
                $logger->info(
                    'Could not compute next billing date.',
                    $context + ['order_id' => $order->get_id()]
                );
                return;
            }

            // Billing gate:
            // - parent is initial subscription ('no'), not a renewal child ('yes');
            // - status is explicitly 'active' (empty defaults to 'active' for compatibility);
            // - billing date reached.
            if ($isAutoDeductionOrder
                || $subscriptionStatus !== 'active'
                || $now < $next_billing_date
            ) {
                self::set_outcome(self::OUTCOME_NOT_DUE);
                return;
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
                    $next_billing_date,
                    (string) $subscriptionPlan,
                    $subscriptionInterval,
                    'Legacy unresolved subscription attempt detected; cycle held for reconciliation.',
                    $context
                );
                return; // Zero POSTs. The legacy guard ends processing.
            }

            // ---- A5-01: the two takeover copies of the billing state must agree ----
            if (BillingStateDivergence::found($order)) {
                self::hold_unsent_cycle(
                    $order,
                    $next_billing_date,
                    (string) $subscriptionPlan,
                    $subscriptionInterval,
                    'The takeover copies of the billing dates or status differ; cycle held for reconciliation.',
                    $context
                );
                return; // Zero POSTs: another plugin may have billed this cycle.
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

            // ---- Compute per-cycle identity and acquire claim ----
            $cycle_due_gmt = CycleClaim::format_gmt_datetime($next_billing_date);
            $cycle_key = CycleClaim::make_cycle_key(
                (int) $order->get_id(),
                $next_billing_date->getTimestamp(),
                (string) $subscriptionPlan,
                (int) $subscriptionInterval
            );

            $owner_token = CycleClaim::new_owner_token();

            $acquired = CycleClaim::acquire_with_snapshot(
                $cycle_key,
                (int) $order->get_id(),
                $owner_token,
                $cycle_due_gmt,
                $economics['amount'],
                $proposed_currency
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
                    self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, null, null);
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
                self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, null, null);
                $claim_owned = false;
                $logger->warning(
                    'Claim snapshot economics are not canonical; zero provider POST.',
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
                self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, null, null);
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
            $unique_order_id = $order->get_id();
            $ref_id = Keys::read_order_meta($order, 'UPayments_Ref');
            $phone = preg_replace('/\D+/', '', $order->get_billing_phone());
            $firstName = $order->get_billing_first_name();
            $lastName = $order->get_billing_last_name();
            $fullName = $firstName . ' ' . $lastName;
            $email = $order->get_billing_email();

            $params = wp_json_encode([
                'order' => [
                    'id'          => (string) $unique_order_id,
                    'amount'      => $dispatch_amount,
                    'currency'    => $dispatch_currency,
                    'description' => 'Woocommerce Auto Deduction Order: ' . $unique_order_id,
                    'reference'   => 'Uniq Order ID: ' . $unique_order_id,
                ],
                'reference' => [
                    'id' => (string) $ref_id,
                ],
                'customer' => [
                    'name'        => $fullName,
                    'email'       => $email,
                    'mobile'      => $phone,
                    'uniqueToken' => $customerUnqToken,
                ],
                'language' => 'en',
                'card' => [
                    'token' => $credit_card_token,
                ],
            ]);

            if (!is_string($params) || $params === '') {
                $logger->info(
                    'Request payload encoding failed.',
                    $context + ['order_id' => $order->get_id()]
                );
                $release_pre_dispatch();
                return;
            }

            // ---- Pre-dispatch: fully prepare the WordPress HTTP request ----
            // This is pure local construction. No provider request occurs until
            // wp_remote_request() below, after the durable dispatching marker.
            $request_url = $gateway->getAPIUrl('auto-deduct');
            $request_args = self::auto_deduct_request_args($gateway, $request_url, $params);
            if (is_string($request_args)) {
                SigningDiagnostics::refused($request_args);
                $logger->info(
                    'Auto-deduct request cannot be signed; zero provider POST.',
                    $context + ['order_id' => $order->get_id(), 'reason' => $request_args]
                );
                $release_pre_dispatch();
                return;
            }

            // ---- T7 final local eligibility revalidation immediately before dispatch ----
            // Protects races between initial qualification and dispatch. Does
            // not mutate persisted cycle economics.
            if (!self::parent_still_eligible_for_dispatch(
                $order,
                $dispatch_amount,
                $dispatch_currency,
                $customerUnqToken,
                $credit_card_token
            )) {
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
                $order,
                $response,
                $http_code,
                $curl_errno,
                $cycle_key,
                $owner_token,
                $gateway,
                $credit_card_token,
                $customerUnqToken,
                $subscriptionPlan,
                $subscriptionInterval,
                $context
            );

            // After handle_post_dispatch returns the cycle is either
            // resolved (mark_resolved succeeded) or held. Either is safe;
            // we drop our ownership marker.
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
                $hold_post_dispatch(null, null);
            } else {
                // Pre-dispatch failure (or never reached dispatching).
                // Release the claim if we owned it.
                $release_pre_dispatch();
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
        DateTime $next_billing_date,
        string $plan,
        int $interval,
        string $reason,
        array $context
    ): void {
        $parent_id = (int) $order->get_id();
        $cycle_key = CycleClaim::make_cycle_key($parent_id, $next_billing_date->getTimestamp(), $plan, $interval);
        $owner_token = CycleClaim::new_owner_token();
        // Stale reclaim is the only allowed second chance. Reclaim never
        // rewrites immutable cycle intent.
        if (CycleClaim::acquire($cycle_key, $parent_id, $owner_token, CycleClaim::format_gmt_datetime($next_billing_date))
            || CycleClaim::reclaim_stale_claimed($cycle_key, $parent_id, $owner_token)
        ) {
            // The documented claimed→held path.
            self::set_outcome(self::OUTCOME_HELD);
            CycleClaim::mark_held($cycle_key, $owner_token, null, null);
        }
        wc_get_logger()->warning(
            $reason,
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
            'timeout'             => 15,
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
     * Handle the post-dispatch response, structural validation, dedupe,
     * renewal creation, and final cycle state transition.
     *
     * Any failure path that has crossed the dispatching boundary must
     * result in `held` (never a release). Pre-dispatch failures are not
     * possible here; this runs only after the provider HTTP request returns.
     */
    protected static function handle_post_dispatch(
        WC_Order $order,
        $response,
        int $http_code,
        int $curl_errno,
        string $cycle_key,
        string $owner_token,
        $gateway,
        string $credit_card_token,
        string $customerUnqToken,
        string $subscriptionPlan,
        int $subscriptionInterval,
        array $context
    ): void {
        $logger = wc_get_logger();

        // ---- 1. Transport-level outcome ----
        if ($response === false
            || $response === ''
            || $curl_errno !== 0
            || (is_string($response) && strlen($response) >= 1048576)
        ) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->info(
                'HTTP transport failure; cycle held.',
                $context + [
                    'order_id' => $order->get_id(),
                    'cycle'    => substr($cycle_key, 0, 12),
                ]
            );
            return;
        }

        // ---- 2. HTTP status gate (BLOCKER 2) ----
        // The auto-deduct success-code contract is undocumented. The maximum
        // safe assumption for this LOCAL transport PR is generic 2xx. Every
        // non-2xx code holds the cycle, regardless of body shape:
        //   0, 3xx, 400, 401, 403, 404, 409, 422, 429, 500, 502, 503, 504, ...
        // Non-2xx may NOT reach wc_create_order(), payment_complete(), or
        // the parent last_billed update.
        if ($http_code < 200 || $http_code >= 300) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->info(
                'Non-2xx HTTP response; cycle held.',
                $context + [
                    'order_id'    => $order->get_id(),
                    'cycle'       => substr($cycle_key, 0, 12),
                    'http_status' => $http_code,
                ]
            );
            return;
        }

        $result = json_decode((string) $response, true);
        if (!is_array($result)) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->info(
                'Malformed JSON response; cycle held.',
                $context + [
                    'order_id' => $order->get_id(),
                    'cycle'    => substr($cycle_key, 0, 12),
                ]
            );
            return;
        }

        // ---- R3 verifier: structural + economic/identity binding ----
        // HTTP 2xx is transport acceptance only. Truthy top-level status is
        // historical compatibility (Phase 8C), not authenticated capture.
        // AutoDeductResultVerifier classifies the response against the
        // expected cycle economics and never invents provider identity.
        //
        // Immutable dispatch-time snapshot from CycleClaim is the economic
        // authority. Do not reconstruct financial intent from a mutable order.
        $claim_row = CycleClaim::get($cycle_key);
        if (!CycleClaim::has_dispatchable_snapshot(is_array($claim_row) ? $claim_row : array())) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Missing immutable cycle economic snapshot; cycle held.',
                $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
            );
            return;
        }
        $expected_snapshot = array(
            'amount'       => (string) $claim_row['expected_amount'],
            'currency'     => (string) $claim_row['expected_currency'],
            'parent_id'    => (int) $order->get_id(),
            'cycle_key'    => $cycle_key,
            'reference_id' => (string) Keys::read_order_meta($order, 'UPayments_Ref'),
        );
        $verification = AutoDeductResultVerifier::verify($result, $expected_snapshot);

        if ($verification['outcome'] === AutoDeductResultVerifier::DEFINITIVE_FAILURE) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->info(
                'Provider returned definitive failure; cycle held for reconciliation.',
                $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
            );
            return;
        }

        if ($verification['outcome'] !== AutoDeductResultVerifier::UNRESOLVED
            && $verification['outcome'] !== AutoDeductResultVerifier::VERIFIED_SUCCESS
        ) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Auto-deduct response classification not safe for renewal completion; cycle held.',
                $context + [
                    'order_id' => $order->get_id(),
                    'cycle'    => substr($cycle_key, 0, 12),
                    'outcome'  => $verification['outcome'],
                    'reason'   => $verification['reason'],
                ]
            );
            return;
        }

        // Capture authority remains unproven for auto-deduct. Do not create or
        // complete a paid renewal from transport/status truth alone.
        if ($verification['outcome'] !== AutoDeductResultVerifier::VERIFIED_SUCCESS) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Auto-deduct capture authority unproven; cycle held for reconciliation.',
                $context + [
                    'order_id' => $order->get_id(),
                    'cycle'    => substr($cycle_key, 0, 12),
                    'reason'   => $verification['reason'],
                ]
            );
            return;
        }

        $payment_id = $verification['payment_id'];
        if (!is_string($payment_id) || $payment_id === '') {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            return;
        }

        $paid_amount = is_string($verification['paid_amount']) ? $verification['paid_amount'] : '';
        $paid_currency = is_string($verification['paid_currency']) ? $verification['paid_currency'] : '';
        if ($paid_amount === '' || $paid_currency === '') {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            return;
        }

        $transaction = isset($result['data']['transaction']) && is_array($result['data']['transaction'])
            ? $result['data']['transaction']
            : array();

        // Optional fields — guarded access only.
        $track_id        = isset($transaction['trackId'])        && is_scalar($transaction['trackId'])        ? (string) $transaction['trackId']        : '';
        $invoice_id      = isset($transaction['invoiceId'])      && is_scalar($transaction['invoiceId'])      ? (string) $transaction['invoiceId']      : '';
        $reference_value = isset($transaction['reference'])      && is_scalar($transaction['reference'])      ? (string) $transaction['reference']      : '';
        $transaction_dt  = isset($transaction['transactionDate']) && is_scalar($transaction['transactionDate']) ? (string) $transaction['transactionDate'] : '';
        $payment_type    = isset($transaction['paymentType'])    && is_scalar($transaction['paymentType'])    ? (string) $transaction['paymentType']    : '';

        // ---- 5. Local transaction_id dedupe via WooCommerce order query ----
        // Invariant: a NON-EMPTY transaction_id match is already duplicate /
        // reconciliation evidence. EVERY possible branch of
        // if (!empty($existing_order_ids)) MUST return BEFORE
        // wc_create_order(). Unknown / unloadable classification = HELD.
        $existing_order_ids = wc_get_orders([
            'limit'          => 1,
            'return'         => 'ids',
            'payment_method' => Keys::payment_method_query(),
            'transaction_id' => $payment_id,
        ]);

        if (!empty($existing_order_ids)) {
            $existing_order_id = absint($existing_order_ids[0]);
            $existing_order = $existing_order_id > 0
                ? wc_get_order($existing_order_id)
                : false;

            if (!$existing_order instanceof WC_Order) {
                // The matching id could not be loaded as a WC_Order (was
                // deleted between query and load, is corrupt, is unexpected
                // order type, has incomplete metadata, or wc_get_order
                // returned a non-object). Unknown classification = HELD /
                // reconciliation. Do NOT create a replacement renewal, do
                // NOT update parent last_billed, do NOT automatically retry.
                self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
                $logger->warning(
                    'Existing transaction match could not be loaded; cycle held.',
                    $context + [
                        'order_id'    => $order->get_id(),
                        'existing_id' => $existing_order_id,
                        'cycle'       => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }

            $existing_parent = (int) Keys::read_order_meta($existing_order, 'UPayments_ParentOrderID');
            $existing_is_auto = Keys::read_order_meta($existing_order, 'UPayments_AutoDeduction') === 'yes';

            if ($existing_is_auto && $existing_parent === (int) $order->get_id()) {
                // Same paymentId seen for the same parent+cycle. The
                // existing local renewal belongs to a previous attempt;
                // we cannot prove which billing cycle it belongs to
                // (Phase 8B explicitly does not implement reconciliation).
                // Hold the cycle for manual reconciliation, do NOT
                // mark_resolved, do NOT touch parent last_billed, do
                // NOT send another POST, do NOT create another renewal.
                self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
                $logger->warning(
                    'Existing renewal transaction requires reconciliation; cycle held.',
                    $context + [
                        'order_id'      => $order->get_id(),
                        'renewal_order' => $existing_order_id,
                        'cycle'         => substr($cycle_key, 0, 12),
                    ]
                );
                return;
            }

            // Transaction_id collision with a different parent/order.
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Transaction collision with a different order; cycle held.',
                $context + [
                    'order_id'      => $order->get_id(),
                    'existing_id'   => $existing_order_id,
                    'cycle'         => substr($cycle_key, 0, 12),
                ]
            );
            return;
        }

        // ---- 5. Create renewal order ----
        $renewal_order = wc_create_order([
            'customer_id' => $order->get_user_id(),
        ]);

        if (!$renewal_order instanceof WC_Order) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            return;
        }

        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }
            $renewal_order->add_product(
                $product,
                $item->get_quantity(),
                [
                    'subtotal' => $item->get_total(),
                    'total'    => $item->get_total(),
                ]
            );
        }

        $renewal_order->set_address($order->get_address('billing'), 'billing');
        $renewal_order->set_address($order->get_address('shipping'), 'shipping');
        $renewal_order->set_currency($paid_currency);
        // Decimal-safe: never cast provider amounts through binary float.
        $renewal_order->set_total($paid_amount);
        $renewal_order->set_payment_method(Keys::gateway_id());
        $renewal_order->set_payment_method_title('UPayments Auto Deduction');

        // UPayments_order_id is protected provider-order identity. Never
        // fabricate it from payment_id, Woo ids, or cycle keys. Hold closed
        // when the provider result does not supply a usable provider order id.
        if (!isset($transaction['orderId']) || !is_scalar($transaction['orderId'])) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Provider order identity missing; cycle held. UPayments_order_id is not fabricated.',
                $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
            );
            return;
        }
        $provider_order_identity = trim((string) $transaction['orderId']);
        if ($provider_order_identity === '') {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Provider order identity empty; cycle held. UPayments_order_id is not fabricated.',
                $context + ['order_id' => $order->get_id(), 'cycle' => substr($cycle_key, 0, 12)]
            );
            return;
        }
        Keys::update_order_meta($renewal_order, 'UPayments_order_id', $provider_order_identity);
        Keys::update_order_meta($renewal_order, 'UPayments_ParentOrderID', $order->get_id());
        Keys::update_order_meta($renewal_order, 'UPayments_AutoDeduction', 'yes');
        Keys::update_order_meta($renewal_order, 'UPayments_PaymentID', $payment_id);

        if ($track_id !== '') {
            Keys::update_order_meta($renewal_order, 'UPayments_TrackID', $track_id);
        }
        if ($invoice_id !== '') {
            Keys::update_order_meta($renewal_order, 'UPayments_InvoiceID', $invoice_id);
        }
        if ($reference_value !== '') {
            Keys::update_order_meta($renewal_order, 'UPayments_Ref', $reference_value);
        }
        if ($transaction_dt !== '') {
            Keys::update_order_meta($renewal_order, 'UPayments_TransactionDate', $transaction_dt);
        }
        if ($payment_type !== '') {
            Keys::update_order_meta($renewal_order, 'UPayments_payment_type', $payment_type);
        }

        Keys::update_order_meta($renewal_order, 'UPayments_Result', 'CAPTURED');
        Keys::update_order_meta($renewal_order, 'UPayments_PostDate', '');
        // BLOCKER 13: Preserve UPayments_GatewayStatus compatibility.
        // The legacy code stored $result['status'] directly. Do NOT
        // intentionally normalize this metadata type in PR 8B. Phase 8C
        // will replace this only after first-party protocol evidence
        // exists.
        Keys::update_order_meta($renewal_order, 'UPayments_GatewayStatus', $result['status']);
        Keys::update_order_meta($renewal_order, '_upay_credit_card_token', $credit_card_token);
        Keys::update_order_meta($renewal_order, '_upay_customer_unique_token', $customerUnqToken);
        Keys::update_order_meta($renewal_order, '_upay_subscription_plan', $subscriptionPlan);
        Keys::update_order_meta($renewal_order, '_upay_subscription_interval', $subscriptionInterval);

        $renewal_order->payment_complete($payment_id);
        $renewal_order->update_status(
            'completed',
            sprintf(
                /* translators: %s: UPayments payment ID. */
                __('Subscription renewal payment completed via UPayments Auto Deduction. PaymentID: %s', 'supcheckout'),
                $payment_id
            )
        );
        $renewal_order->save();

        // ---- 6. Renewal persistence verification (fresh WooCommerce read) ----
        // WC_Order::save() catches Exception internally, logs via
        // handle_exception(), and returns the order id. A normal return
        // therefore does NOT independently prove that the requested data
        // was persisted. The CycleClaim definition of RESOLVED requires:
        //   - renewal locally finalized; AND
        //   - parent _upay_last_billed_at durably advanced.
        // We must fresh-read BOTH via WooCommerce APIs and verify the
        // persisted values BEFORE mark_resolved() is permitted.
        $renewal_order_id = absint($renewal_order->get_id());
        if ($renewal_order_id <= 0) {
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Renewal persistence verification failed; cycle held for reconciliation.',
                $context + [
                    'order_id'    => $order->get_id(),
                    'renewal_id'  => 0,
                    'cycle'       => substr($cycle_key, 0, 12),
                    'http_status' => $http_code,
                ]
            );
            return;
        }

        $persisted_renewal              = wc_get_order($renewal_order_id);
        $persisted_renewal_txn_id       = $persisted_renewal instanceof WC_Order
            ? (string) $persisted_renewal->get_transaction_id()
            : '';
        $persisted_renewal_payment_mthd = $persisted_renewal instanceof WC_Order
            ? (string) $persisted_renewal->get_payment_method()
            : '';
        $persisted_renewal_auto         = $persisted_renewal instanceof WC_Order
            ? (string) Keys::read_order_meta($persisted_renewal, 'UPayments_AutoDeduction')
            : '';
        $persisted_renewal_parent       = $persisted_renewal instanceof WC_Order
            ? (int) Keys::read_order_meta($persisted_renewal, 'UPayments_ParentOrderID')
            : 0;
        $persisted_renewal_payment_id   = $persisted_renewal instanceof WC_Order
            ? (string) Keys::read_order_meta($persisted_renewal, 'UPayments_PaymentID')
            : '';
        $persisted_renewal_completed    = $persisted_renewal instanceof WC_Order
            ? $persisted_renewal->has_status('completed')
            : false;

        $renewal_verified = $persisted_renewal instanceof WC_Order
            && $persisted_renewal_txn_id === $payment_id
            && Keys::is_our_gateway((string) $persisted_renewal_payment_mthd)
            && $persisted_renewal_auto === 'yes'
            && $persisted_renewal_parent === (int) $order->get_id()
            && $persisted_renewal_payment_id === $payment_id
            && $persisted_renewal_completed;

        if (!$renewal_verified) {
            // Do NOT update parent _upay_last_billed_at.
            // Do NOT delete the claim.
            // Do NOT retry the gateway.
            // Do NOT create another renewal.
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->warning(
                'Renewal persistence verification failed; cycle held for reconciliation.',
                $context + [
                    'order_id'      => $order->get_id(),
                    'renewal_order' => $renewal_order_id,
                    'cycle'         => substr($cycle_key, 0, 12),
                    'http_status'   => $http_code,
                ]
            );
            return;
        }

        // ---- 7. Update parent subscription state ----
        // Capture the billed_at timestamp ONCE so the subsequent parent
        // persistence verification can compare against the exact value we
        // just wrote. The CycleClaim journal is the new authoritative
        // attempt record; the legacy metadata writes below are diagnostic/
        // backward-compatibility only and do NOT carry charge authority.
        $billed_at = current_time('mysql');
        Keys::update_order_meta($order, '_upay_last_billed_at', $billed_at);
        Keys::delete_order_meta($order, '_upay_retry_count');
        Keys::delete_order_meta($order, '_upay_last_attempt_at');
        Keys::delete_order_meta($order, '_upay_last_failed_reason');
        Keys::update_order_meta($order, '_upay_subscription_status', 'active');
        $order->save();

        // ---- 8. Parent persistence verification (fresh WooCommerce read) ----
        // Re-read the parent and verify the exact _upay_last_billed_at
        // value we just wrote. Any mismatch, missing meta, or inability
        // to reload the parent order ⇒ HELD. The remote payment / renewal
        // may already exist, so we MUST NOT automatically retry.
        $persisted_parent          = wc_get_order($order->get_id());
        $persisted_parent_billed   = $persisted_parent instanceof WC_Order
            ? (string) Keys::read_order_meta($persisted_parent, '_upay_last_billed_at')
            : '';
        $persisted_parent_status   = $persisted_parent instanceof WC_Order
            ? (string) (Keys::read_order_meta($persisted_parent, '_upay_subscription_status') ?: 'active')
            : '';

        $parent_verified = $persisted_parent instanceof WC_Order
            && $persisted_parent_billed !== ''
            && $persisted_parent_billed === (string) $billed_at
            && $persisted_parent_status === 'active';

        if (!$parent_verified) {
            // Do NOT call mark_resolved() — persistence state is unknown.
            self::set_outcome(self::OUTCOME_HELD); CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_code);
            $logger->error(
                'Parent billing-state persistence verification failed; cycle held for reconciliation.',
                $context + [
                    'order_id'      => $order->get_id(),
                    'renewal_order' => $renewal_order_id,
                    'cycle'         => substr($cycle_key, 0, 12),
                    'http_status'   => $http_code,
                ]
            );
            return;
        }

        // ---- 9. Finalize cycle ----
        // BLOCKER 11: Check the mark_resolved return value. A failed
        // journal update AFTER both fresh-read verifications succeeded is
        // a journal-consistency / observability problem, NOT authority to
        // recharge. We MUST NOT roll back the paid renewal, MUST NOT roll
        // back the parent last_billed, and MUST NOT issue another charge.
        $resolved_ok = CycleClaim::mark_resolved(
            $cycle_key,
            $owner_token,
            $renewal_order_id,
            $payment_id
        );
        if ($resolved_ok) {
            self::set_outcome(self::OUTCOME_RESOLVED);
        }
        if (!$resolved_ok) {
            $logger->error(
                'Cycle journal mark_resolved returned false after successful finalization; reconciliation gap.',
                $context + [
                    'order_id'      => $order->get_id(),
                    'renewal_order' => $renewal_order_id,
                    'cycle'         => substr($cycle_key, 0, 12),
                    'http_status'   => $http_code,
                ]
            );
        }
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

        if (Keys::read_order_meta($fresh, 'UPayments_AutoDeduction') === 'yes') {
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
