<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Provider\WebhookDiagnostics;
use Simplixi\SUPCheckout\Provider\WebhookSignature;
use Simplixi\SUPCheckout\Security\PublicOrderStatus;
use Simplixi\SUPCheckout\Subscription\RenewalCardCapture;
use Simplixi\SUPCheckout\Subscription\RenewalOrder;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\LegacyCallbackListener;
use Simplixi\SUPCheckout\Takeover\StoredObject;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

require_once dirname(__DIR__) . '/Security/PublicOrderStatus.php';
require_once dirname(__DIR__) . '/Provider/WebhookSignature.php';
require_once dirname(__DIR__) . '/Provider/WebhookDiagnostics.php';
require_once dirname(__DIR__) . '/Takeover/LegacyCallbackListener.php';
require_once dirname(__DIR__) . '/Subscription/RenewalCardBaseline.php';
require_once dirname(__DIR__) . '/Subscription/RenewalCardCapture.php';
require_once dirname(__DIR__) . '/Subscription/RenewalOrder.php';
require_once __DIR__ . '/ProviderResult.php';
require_once __DIR__ . '/StatusRateGate.php';
require_once __DIR__ . '/OrderLock.php';
require_once __DIR__ . '/StatusVerifier.php';
require_once __DIR__ . '/ChargeLookup.php';
require_once __DIR__ . '/AttemptPlan.php';
require_once __DIR__ . '/ReconciliationSweep.php';
require_once __DIR__ . '/CredentialRecheck.php';
require_once __DIR__ . '/UnpaidOrderHold.php';

/**
 * Payment callback + reconciliation strangler for the historical wc_upayments route.
 *
 * The wc_upayments route is permanent (0b Task 8): bootstrap() registers it in every
 * takeover state, and Takeover\LegacyCallbackListener mirrors it onto the supcheckout
 * route that Charges use after cutover, both served by handle_callback().
 */
final class PaymentLifecycle {
    private const CALLBACK_HOOK = 'woocommerce_api_wc_upayments';
    private const RECONCILE_HOOK = 'simplixpay_upayments_reconcile_order';
    private const TRUSTED_TRACK_META = '_simplixpay_upayments_status_track_v1';
    private const TRUSTED_REQUESTED_META = '_simplixpay_upayments_status_requested_v1';
    private const UNVERIFIED_TRACK_META = '_simplixpay_upayments_unverified_track_v1';
    private const UNVERIFIED_REQUESTED_META = '_simplixpay_upayments_unverified_requested_v1';
    private const PROVIDER_RESULT_META = '_simplixpay_upayments_provider_result_v1';
    private const RECONCILE_ATTEMPT_META = '_simplixpay_upayments_reconcile_attempt_v1';
    private const RECONCILE_REASON_META = '_simplixpay_upayments_reconcile_reason_v1';
    private const RECONCILE_SCHEDULE_FAILED_META = '_supcheckout_reconcile_schedule_failed_v1';
    private const RECONCILE_EXHAUSTED_META = '_simplixpay_upayments_reconcile_exhausted_v1';
    private const MAX_RECONCILE_ATTEMPTS = 4;
    // Provider order identities of earlier Charge attempts on the same Woo order.
    // Written by CheckoutOrchestrator before it rotates UPayments_order_id.
    private const PRIOR_REQUESTED_META = '_simplixpay_upayments_prior_requested_v1';
    private const CALLBACK_LOOKUP_META = '_simplixpay_upayments_callback_lookups_v1';
    private const CALLBACK_LOOKUPS_PER_MINUTE = 3;
    private const CAPTURE_APPLY_FAILED_META = '_simplixpay_upayments_capture_apply_failed_v1';
    private const UNAPPLIED_CAPTURES_META = '_simplixpay_upayments_unapplied_captures_v1';
    private const SECONDARY_RECONCILE_HOOK = 'simplixpay_upayments_reconcile_secondary';
    private const SECONDARY_PENDING_META = '_simplixpay_upayments_secondary_pending_v1';
    private const SECONDARY_ATTEMPT_META = '_simplixpay_upayments_secondary_attempt_v1';
    private const SECONDARY_NOTED_META = '_simplixpay_upayments_secondary_noted_v1';
    // Tracks that already got a window-exhaustion note (once per track).
    private const SECONDARY_EXHAUSTED_NOTED_META = '_supcheckout_secondary_exhausted_noted_v1';
    // Evictions can happen at callback rate with caller-chosen tracks: one note per order.
    private const SECONDARY_EVICTED_NOTED_META = '_supcheckout_secondary_evicted_noted_v1';
    private const MAX_SECONDARY_PENDING = 3;
    // Each queued track gets MAX_RECONCILE_ATTEMPTS runs; a cycle stops at twice that.
    private const MAX_SECONDARY_CYCLE_RUNS = 2 * self::MAX_RECONCILE_ATTEMPTS;
    private const MAX_SECONDARY_NOTED = 10;
    // Historical public status-poll value read by PublicOrderStatus.
    private const PUBLIC_STATUS_META = 'UPayments_WHS';
    // Hourly sweep (ReconciliationSweep): when an order was last swept, the trusted
    // track whose transaction cannot bind (noted once, never re-swept), and the
    // once-per-order missing-callback note. NO_CALLBACK_NOTED_META is also set as soon
    // as a callback stores or resets a cursor: such an order never gets that note.
    // ChargeLookup::NOTE_PENDING there means the note waits for the order's lookups.
    public const SWEEP_CHECKED_META = '_supcheckout_sweep_checked_at_v1';
    private const SWEEP_PARKED_META = '_supcheckout_sweep_parked_v1';
    private const NO_CALLBACK_NOTED_META = ChargeLookup::NOTE_FLAG_META;
    // recover_lost_callback(): a request was sent; the order needed none; the local rate gate
    // is full; no lookup can work now (UPayments cannot be reached or refuses the
    // credentials, or the gateway is not loaded).
    public const LOOKUP_SENT = 'sent';
    public const LOOKUP_NONE = 'none';
    public const LOOKUP_LIMITED = 'limited';
    public const LOOKUP_DOWN = 'down';
    // A reconcile event overdue by more than this is treated as lost by the sweep.
    private const SWEEP_LOST_EVENT_SECONDS = 3600;
    // The track whose stored result is final: a verified CAPTURED, or a result UPayments
    // flagged as terminal. Missing, or any value but the current track (an older attempt's
    // marker that a downgrade left behind), means "not known to be final", so the order is
    // still re-checked.
    private const PROVIDER_TERMINAL_META = '_supcheckout_provider_terminal_v1';
    // Unix time of the attempt's first negative result that was not final.
    private const NEGATIVE_SINCE_META = '_supcheckout_provider_negative_since_v1';
    // A non-final negative result can still become CAPTURED until the payment link
    // expires (30 min by default) and a KNET result settles (about 13 min more). This
    // assumes the default link lifetime, which SUPCheckout never changes; if a link
    // lifetime is ever set, derive this from it.
    private const NEGATIVE_SETTLE_SECONDS = 2700;
    private const NEGATIVE_RECHECK_REASON = 'provider_negative_nonterminal';
    // The last re-check was refused by the local rate gate and scheduled again uncounted.
    private const RECHECK_REFUSED_REASON = 'recheck_rate_limited';
    // The hourly sweep's candidate groups in the order they take its slots, each with the
    // order status it selects (sweep_candidate_meta_query()).
    public const SWEEP_GROUPS = array(
        'pending' => 'pending',
        'failed_unverified' => 'failed',
        'failed_declined' => 'failed',
    );

    /** @var bool */
    private static $bootstrapped = false;

    public static function bootstrap() {
        if (self::$bootstrapped) {
            return;
        }
        self::$bootstrapped = true;

        add_action(self::CALLBACK_HOOK, array(__CLASS__, 'handle_callback'), 5);
        LegacyCallbackListener::register();
        // Takeover (0b Task 7): from `copying` on, both cron names run the callbacks; the
        // cutover keeps legacy events until Finalize and schedules new-name twins.
        foreach (Keys::cron_hook_names(self::RECONCILE_HOOK) as $hook) {
            add_action($hook, array(__CLASS__, 'reconcile_order'), 10, 1);
        }
        foreach (Keys::cron_hook_names(self::SECONDARY_RECONCILE_HOOK) as $hook) {
            add_action($hook, array(__CLASS__, 'reconcile_secondary'), 10, 1);
        }
        ReconciliationSweep::register();
        RenewalCardCapture::register();
    }

    /**
     * Orders still carrying a payment cursor (trusted or unverified).
     *
     * @return array wc_get_orders() meta_query.
     */
    public static function sweep_cursor_meta_query() {
        return Keys::meta_exists_any(array(self::UNVERIFIED_TRACK_META, self::TRUSTED_TRACK_META));
    }

    /**
     * Hourly-sweep candidates of one group (ReconciliationSweep).
     *
     * - 'pending': a pending order with any cursor.
     * - 'failed_unverified': a failed order whose callback was never verified. Nothing is
     *   known about its payment, so it comes before every decline.
     * - 'failed_declined': a failed order with a verified result that is not known to be
     *   final, once its payment link has settled (the scheduled re-checks cover the time
     *   before). Orders that failed before that time was stored are due at once.
     *
     * Orders whose trusted transaction cannot bind, final negative results and refunds, and
     * declines that were still negative after their link settled, are parked. A capture that
     * WooCommerce could not record yet is not. $checked_before null selects orders never
     * swept; otherwise orders last swept before that time.
     *
     * @param string   $group          Key of SWEEP_GROUPS.
     * @param int|null $checked_before Unix time, or null.
     * @return array wc_get_orders() meta_query.
     */
    public static function sweep_candidate_meta_query($group, $checked_before = null) {
        $query = array('relation' => 'AND');
        if ($group === 'failed_unverified') {
            $query[] = Keys::meta_exists_any(array(self::UNVERIFIED_TRACK_META));
        } elseif ($group === 'failed_declined') {
            $query[] = Keys::meta_exists_any(array(self::TRUSTED_TRACK_META));
            $query[] = array(
                'relation' => 'OR',
                array('key' => self::NEGATIVE_SINCE_META, 'compare' => 'NOT EXISTS'),
                array('key' => self::NEGATIVE_SINCE_META, 'value' => time() - self::NEGATIVE_SETTLE_SECONDS, 'compare' => '<=', 'type' => 'NUMERIC'),
            );
        } else {
            $query[] = self::sweep_cursor_meta_query();
        }
        $query[] = array('key' => self::SWEEP_PARKED_META, 'compare' => 'NOT EXISTS');
        $query[] = $checked_before === null
            ? array('key' => self::SWEEP_CHECKED_META, 'compare' => 'NOT EXISTS')
            : array('key' => self::SWEEP_CHECKED_META, 'value' => (int) $checked_before, 'compare' => '<', 'type' => 'NUMERIC');
        return $query;
    }

    /**
     * Charged orders with no cursor at all that have not had the missing-callback note
     * yet. A callback sets the flag when it first stores a cursor, and every cursor
     * reset sets it too, so an order whose cursor is gone after a callback is excluded.
     *
     * @return array wc_get_orders() meta_query.
     */
    public static function missing_callback_meta_query() {
        return array(
            'relation' => 'AND',
            Keys::meta_exists_any(array('UPayments_order_id')),
            self::meta_absent_clause(self::UNVERIFIED_TRACK_META),
            self::meta_absent_clause(self::TRUSTED_TRACK_META),
            array('key' => self::NO_CALLBACK_NOTED_META, 'compare' => 'NOT EXISTS'),
        );
    }

    /**
     * NOT EXISTS under every current name of a mapped meta key (both after cutover).
     * Each NOT EXISTS is a join on that one key, so it adds no rows.
     */
    private static function meta_absent_clause($legacy) {
        $absent = array('key' => $legacy, 'compare' => 'NOT EXISTS');
        if (!TakeoverState::is_cut_over()) {
            return $absent;
        }
        list($new_key) = Keys::meta_names($legacy);
        return array('relation' => 'AND', $absent, array('key' => $new_key, 'compare' => 'NOT EXISTS'));
    }

    /**
     * One hourly-sweep candidate. The sweep time is recorded before the check, so a
     * candidate that keeps failing still rotates out of the batch, and any failure is
     * isolated so one order cannot abort the run (A6-04). An order left to its scheduled
     * check keeps its slot: if WP-Cron loses that check, the next sweep takes over. A check
     * the credentials made impossible was none, so the earlier sweep time comes back.
     *
     * @param int $order_id WooCommerce order ID.
     * @return bool False when no other order can be checked now either.
     */
    public static function sweep_order($order_id) {
        $order_id = self::parse_order_id($order_id);
        if ($order_id === null) {
            return true;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order) || !method_exists($order, 'update_meta_data') || !method_exists($order, 'save')) {
                return true;
            }
            if (self::has_live_scheduled_check($order_id)) {
                return true;
            }
            $earlier = $order->get_meta(self::SWEEP_CHECKED_META);
            $now = time();
            $order->update_meta_data(self::SWEEP_CHECKED_META, $now);
            $order->save();
            if (self::has_scheduled_reconciliation($order_id)) {
                // U2 N-1: a lost event left scheduled makes schedule_reconciliation() answer
                // "already scheduled" forever, freezing the retry budget. Remove it, so the
                // order's normal bounded scheduling resumes from its stored attempt count.
                self::unschedule_lost_reconciliation($order_id);
            }
            $outcome = self::run_reconciliation($order_id);
            if (CredentialRecheck::is_blocked($outcome)) {
                CredentialRecheck::restore_sweep_time($order_id, self::SWEEP_CHECKED_META, $now, $earlier);
                return false;
            }
            self::park_settled_negative($order_id, $outcome);
        } catch (\Throwable $e) {
            self::log('sweep_order_exception', 'warning');
        }
        return true;
    }

    /**
     * Whether a payment can be checked at all now. WooCommerce loads every plugin's gateway for
     * this, and a broken one must not fail the scheduled action.
     *
     * @return bool
     */
    public static function can_ask() {
        try {
            return CredentialRecheck::gateway_can_ask(self::gateway());
        } catch (\Throwable $e) {
            self::log('sweep_gateway_exception', 'warning');
            return false;
        }
    }

    /**
     * The order's current payment attempt, when its notification is kept and UPayments has
     * given no answer bound to it (UnpaidOrderHold).
     *
     * @param mixed $order Order.
     * @return string|null Provider order identity.
     */
    public static function unanswered_attempt($order) {
        if (!self::basic_order_preflight($order, self::gateway())
            || self::is_verified_capture($order) || self::is_refunded($order) || self::trusted_cursor_present($order)
            || !self::unverified_cursor_matches($order, Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META))
        ) {
            return null;
        }
        return Keys::read_order_meta($order, 'UPayments_order_id');
    }

    /**
     * A scheduled check owns the order, unless it is overdue by more than an hour: WP-Cron
     * then lost it (no traffic, a failed run) and the sweep takes over.
     *
     * @param int $order_id WooCommerce order ID.
     * @return bool
     */
    public static function has_live_scheduled_check($order_id) {
        $scheduled = self::next_scheduled(self::RECONCILE_HOOK, array((int) $order_id));
        return $scheduled !== false && $scheduled[0] >= time() - self::SWEEP_LOST_EVENT_SECONDS;
    }

    /**
     * A decline the sweep still finds negative after its payment link has expired and
     * settled leaves the sweep: UPayments no longer turns it into a capture. An earlier
     * sweep, or one without an answer, keeps the order in the sweep.
     *
     * @param int        $order_id WooCommerce order ID.
     * @param array|null $outcome  Outcome of the re-check this sweep made.
     * @return void
     */
    private static function park_settled_negative($order_id, $outcome) {
        $reason = is_array($outcome) && isset($outcome['reason']) ? $outcome['reason'] : '';
        if (!in_array($reason, array('provider_failed', 'provider_cancelled', 'terminal_transition_blocked'), true)) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!is_object($order) || !method_exists($order, 'get_meta') || self::stored_result_is_final($order)) {
            return;
        }
        $since = (int) $order->get_meta(self::NEGATIVE_SINCE_META);
        if ($since > 0 && $since <= time() - self::NEGATIVE_SETTLE_SECONDS) {
            self::park_from_sweep($order, Keys::read_order_meta($order, self::TRUSTED_TRACK_META));
        }
    }

    /**
     * Unschedules only this order's reconcile events overdue by more than
     * SWEEP_LOST_EVENT_SECONDS; a pending event is never touched. A refused unschedule
     * (false or a WP_Error) ends the loop unlogged; the sweep still re-checks the order.
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    private static function unschedule_lost_reconciliation($order_id) {
        $args = array((int) $order_id);
        for ($i = 0; $i < 2 * (self::MAX_RECONCILE_ATTEMPTS + 2); $i++) {
            $next = self::next_scheduled(self::RECONCILE_HOOK, $args);
            if ($next === false || $next[0] >= time() - self::SWEEP_LOST_EVENT_SECONDS) {
                return;
            }
            if (wp_unschedule_event($next[0], $next[1], $args) !== true) {
                return;
            }
            self::log('reconcile_lost_event_unscheduled', 'info');
        }
    }

    /** Whether the stored result of the order's current trusted track is final. */
    private static function stored_result_is_final($order) {
        $marker = (string) $order->get_meta(self::PROVIDER_TERMINAL_META);
        $trusted = Keys::read_order_meta($order, self::TRUSTED_TRACK_META);
        return $marker !== '' && is_string($trusted) && hash_equals($trusted, $marker);
    }

    /**
     * A1-09: a charged pending order that never received a callback has no cursor, so
     * nothing can look it up. One neutral private note; no provider call. Most such
     * orders are abandoned payment sessions.
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public static function note_missing_callback($order_id) {
        $order_id = self::parse_order_id($order_id);
        if ($order_id === null) {
            return;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order)
                || !method_exists($order, 'get_status')
                || !method_exists($order, 'get_meta')
                || !method_exists($order, 'update_meta_data')
                || !method_exists($order, 'add_order_note')
                || !method_exists($order, 'save')
                || (string) $order->get_meta(self::NO_CALLBACK_NOTED_META) !== ''
            ) {
                return;
            }
            // The gateway missing from this run is transient (N-2): no note and no flag,
            // so a later run inside the 30 min to 48 h window still notes the order.
            $gateway = self::gateway();
            if (!is_object($gateway)) {
                return;
            }
            // Every other outcome is permanent and flagged, noted or not: a rejected
            // order would otherwise be selected again every run for 48 h.
            $order->update_meta_data(self::NO_CALLBACK_NOTED_META, 1);
            if (self::basic_order_preflight($order, $gateway)
                && (string) $order->get_status() === 'pending'
                && !self::is_verified_capture($order)
                && !self::trusted_cursor_present($order)
                && self::parse_track_id(Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META)) === null
            ) {
                self::add_missing_callback_note($order);
            }
            $order->save();
        } catch (\Throwable $e) {
            self::log('missing_callback_note_exception', 'warning');
        }
    }

    private static function add_missing_callback_note($order) {
        $order->add_order_note(
            __('SUPCheckout has not received a UPayments callback for this order. This is usual for an abandoned payment; if the customer reports paying, check the UPayments merchant dashboard before fulfilling the order.', 'supcheckout')
        );
    }

    /**
     * Looks up one accepted Charge of this order whose notification and browser return
     * never arrived (ChargeLookup), and hands the track it finds to the ordinary
     * authenticated check. At most one session lookup and one track check per call.
     *
     * The lookup itself never decides anything: an order is paid, failed or noted as paid
     * twice only by the same bound StatusVerifier::verify() answer a callback needs.
     *
     * @param int $order_id WooCommerce order ID.
     * @return string LOOKUP_SENT, LOOKUP_NONE, LOOKUP_LIMITED or LOOKUP_DOWN.
     */
    public static function recover_lost_callback($order_id) {
        $order_id = self::parse_order_id($order_id);
        if ($order_id === null) {
            return self::LOOKUP_NONE;
        }
        try {
            $gateway = self::gateway();
            if (!is_object($gateway)) {
                return self::LOOKUP_DOWN;
            }
            $claim = self::claim_lookup($order_id);
            return $claim === null ? self::LOOKUP_NONE : self::run_lookup($gateway, $order_id, $claim);
        } catch (\Throwable $e) {
            // The run was counted when the entry was claimed, so a repeat stays bounded.
            self::log('lost_callback_exception', 'warning');
            return self::LOOKUP_SENT;
        }
    }

    /**
     * The part of a lookup that needs no request, so it never waits for the lookups' limits:
     * removes the entries that have expired or need no lookup, and writes the owed
     * missing-callback note once the newest Charge has had time for its first lookup.
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public static function tidy_lookups($order_id) {
        $order_id = self::parse_order_id($order_id);
        $lock_token = $order_id === null ? null : OrderLock::acquire($order_id);
        if ($lock_token === null) {
            return;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order) || !method_exists($order, 'update_meta_data') || !method_exists($order, 'save')) {
                return;
            }
            $now = time();
            $needed = self::needed_lookups($order, $now);
            if ($needed !== array() && ChargeLookup::note_owed($order) && ChargeLookup::note_time($needed) <= $now) {
                self::write_missing_callback_note($order);
            }
            self::save_lookups($order, $needed);
        } catch (\Throwable $e) {
            self::log('lost_callback_upkeep_exception', 'warning');
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * Closes the attempts that need no lookup and claims the next due one, on a fresh read
     * under the order lock.
     *
     * @param int $order_id WooCommerce order ID.
     * @return array{entry:array<string,mixed>,note_owed:bool}|null The claimed entry as it was
     *               before the claim, and whether the missing-callback note was still owed.
     */
    private static function claim_lookup($order_id) {
        $lock_token = OrderLock::acquire($order_id);
        if ($lock_token === null) {
            return null;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order) || !method_exists($order, 'update_meta_data') || !method_exists($order, 'save')) {
                return null;
            }
            $now = time();
            list($entries, $claimed) = ChargeLookup::claim(self::needed_lookups($order, $now), $now);
            self::save_lookups($order, $entries);
            return $claimed === null ? null : array('entry' => $claimed, 'note_owed' => ChargeLookup::note_owed($order));
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * @param object $order Order.
     * @param int    $now   Unix time.
     * @return list<array<string,mixed>> The entries that may still be looked up.
     */
    private static function needed_lookups($order, $now) {
        if (self::is_refunded($order)) {
            return array();
        }
        return array_values(array_filter(ChargeLookup::entries($order), static function ($entry) use ($order, $now) {
            if (!self::is_known_attempt($order, $entry['requested'])) {
                return false;
            }
            return ChargeLookup::is_being_checked($entry, $now)
                || (ChargeLookup::is_open($entry, $now) && !self::attempt_has_track($order, $entry['requested']));
        }));
    }

    /** A callback already named this attempt's track; the checks that exist own it. */
    private static function attempt_has_track($order, $requested_order_id) {
        $owned = array(
            Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META),
            Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META),
        );
        return in_array($requested_order_id, array_merge($owned, array_column(self::secondary_pending($order), 'requested')), true);
    }

    /**
     * @param object $gateway  Gateway.
     * @param int    $order_id WooCommerce order ID.
     * @param array{entry:array<string,mixed>,note_owed:bool} $claim claim_lookup() result.
     * @return string See recover_lost_callback().
     */
    private static function run_lookup($gateway, $order_id, array $claim) {
        $entry = $claim['entry'];
        $track_id = $entry['track'];
        if ($track_id === null) {
            $answer = StatusVerifier::discover_track($gateway, wc_get_order($order_id), $entry['session'], $entry['requested']);
            if ($answer['state'] !== 'found') {
                self::log('lost_callback_' . $answer['reason']);
                self::settle_lookup($order_id, $claim, $answer['state'], $answer['reason'], null);
                return self::lookup_result($answer['reason']);
            }
            $track_id = $answer['track'];
        }
        $outcome = self::route_recovered_track($gateway, $order_id, $track_id, $entry['requested']);
        $state = self::recovered_track_state($outcome, ChargeLookup::can_fall_back($entry, time()));
        self::log('lost_callback_track_' . $outcome['reason']);
        if ($state === 'found') {
            self::queue_recovered_track($order_id, $track_id, $entry['requested'], $outcome);
        }
        self::settle_lookup($order_id, $claim, $state, $outcome['reason'], $track_id);
        return self::lookup_result($outcome['reason']);
    }

    /** What the reason of a lookup or check means for the other orders of the same run. */
    private static function lookup_result($reason) {
        if ($reason === 'status_rate_limited') {
            return self::LOOKUP_LIMITED;
        }
        $down = array_merge(array('network_error', 'unexpected_http_429', 'unexpected_http_401'), CredentialRecheck::REASONS);
        return in_array($reason, $down, true) ? self::LOOKUP_DOWN : self::LOOKUP_SENT;
    }

    /**
     * The same routes a callback takes. Only a pending or failed order lets this track own
     * its cursor; in every other status (WooCommerce cancels unpaid orders by itself) the
     * capture-only path may complete or note the order and a decline changes nothing.
     */
    private static function route_recovered_track($gateway, $order_id, $track_id, $requested_order_id) {
        // Another process may have kept a notification during the request that found this track.
        StoredObject::forget_order($order_id);
        $order = wc_get_order($order_id);
        return is_object($order) && in_array((string) $order->get_status(), array('pending', 'failed'), true)
            ? self::route_callback_unguarded($gateway, $order, $track_id, $requested_order_id, 'reconcile')
            : self::process_secondary_capture($gateway, $order, $track_id, $requested_order_id, 'reconcile');
    }

    /** The capture-only path queues its own retries only for callbacks. */
    private static function queue_recovered_track($order_id, $track_id, $requested_order_id, array $outcome) {
        $order = wc_get_order($order_id);
        if (self::is_secondary_retryable($outcome) && is_object($order) && !self::retry_cursor_matches($order, $track_id)) {
            self::enqueue_secondary($order, $track_id, $requested_order_id, self::secondary_kind($outcome));
        }
    }

    /**
     * What the check of a recovered track means for its entry:
     * - 'found': the check settled or noted it, or the bounded re-checks own it;
     * - 'closed': nothing to apply, and nothing was said about it;
     * - 'unusable': UPayments answered about this payment, but the answer cannot be applied;
     * - 'mismatch': it is another payment's;
     * - 'unavailable': UPayments did not say;
     * - 'fall_back', 'unanswered': the track came from the Charge response and the session is
     *   still there to ask, because the track is wrong or because it got no answer.
     *
     * @param array{state:string,reason:string} $outcome       Lifecycle outcome.
     * @param bool                              $can_fall_back ChargeLookup::can_fall_back().
     * @return string
     */
    private static function recovered_track_state(array $outcome, $can_fall_back) {
        $reason = $outcome['reason'];
        $mismatch = in_array($reason, array('binding_track_id', 'binding_merchant_requested_order_id', 'binding_reference'), true);
        if ($can_fall_back && ($mismatch || $reason === 'unexpected_http_404')) {
            return 'fall_back';
        }
        // An unreadable stored total comes after the identity checks: that track is right.
        if ($can_fall_back && $reason !== 'binding_persisted_total_unreadable' && self::is_retryable_verification_reason($reason)) {
            return 'unanswered';
        }
        if ($mismatch) {
            return 'mismatch';
        }
        if ($outcome['state'] !== 'unchanged' || $reason === 'provider_refunded'
            || self::is_secondary_retryable($outcome) || self::is_economics_mismatch($reason)
        ) {
            return 'found';
        }
        $unavailable = array_merge(array('callback_cursor_conflict', 'status_url_invalid'), CredentialRecheck::REASONS);
        if (in_array($reason, $unavailable, true) || strpos($reason, 'unexpected_http_') === 0) {
            return 'unavailable';
        }
        $closed = array(
            'secondary_not_captured', 'terminal_transition_blocked', 'final_result_kept', 'refunded',
            'local_preflight_failed', 'fresh_order_preflight_failed', 'fresh_requested_order_invalid',
            'unknown_attempt', 'invalid_request', 'invalid_track_id', 'trusted_cursor_requested_missing',
        );
        return in_array($reason, $closed, true) ? 'closed' : 'unusable';
    }

    /**
     * Records what a lookup learned about its entry, on a fresh read under the order lock.
     * A busy lock keeps the claimed entry; its run is already counted.
     *
     * @param int         $order_id WooCommerce order ID.
     * @param array{entry:array<string,mixed>,note_owed:bool} $claim claim_lookup() result.
     * @param string      $state    StatusVerifier::discover_track() or recovered_track_state().
     * @param string      $reason   Its reason.
     * @param string|null $track_id The track that was checked.
     * @return void
     */
    private static function settle_lookup($order_id, array $claim, $state, $reason, $track_id) {
        $lock_token = OrderLock::acquire($order_id);
        if ($lock_token === null) {
            return;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order)) {
                return;
            }
            $requested = $claim['entry']['requested'];
            $stored = ChargeLookup::entries($order);
            $entries = ChargeLookup::without($stored, $requested);
            if (count($entries) === count($stored)) {
                // A verified answer or the eraser has already removed it.
                return;
            }
            $now = time();
            foreach ($stored as $index => $entry) {
                $stored[$index] = $entry['requested'] === $requested
                    ? self::entry_after_lookup($entry, $claim['entry'], $state, $reason, $now)
                    : $entry;
            }
            self::settle_lookup_note($order, $claim, $state, $track_id);
            self::save_lookups($order, array_values(array_filter($stored)));
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * @param array<string,mixed> $entry   Stored entry, with this run counted.
     * @param array<string,mixed> $claimed The entry before the claim.
     * @param string              $state   See settle_lookup().
     * @param string              $reason  See settle_lookup().
     * @param int                 $now     Unix time.
     * @return array<string,mixed>|null The entry to keep, or null when it ends.
     */
    private static function entry_after_lookup(array $entry, array $claimed, $state, $reason, $now) {
        if (in_array($state, array('found', 'closed', 'unusable', 'mismatch'), true)) {
            return null;
        }
        if ($reason === 'status_rate_limited' || in_array($reason, CredentialRecheck::REASONS, true)) {
            // Nothing was asked, so nothing is used up.
            $entry = $claimed;
        } elseif ($state === 'awaiting') {
            $entry = ChargeLookup::answered_empty($entry, $now);
        } elseif ($state === 'fall_back') {
            $entry = ChargeLookup::fall_back($entry, $now);
        }
        return ChargeLookup::is_open($entry, $now) ? $entry : null;
    }

    /**
     * Leaves the merchant exactly one word about the lookup, unless the check already did.
     * Storing the track as the order's cursor marks the missing-callback note as settled; it
     * is still owed when that track then told us nothing. Caller holds the lock and saves.
     */
    private static function settle_lookup_note($order, array $claim, $state, $track_id) {
        if ($state === 'fall_back' || $state === 'unanswered') {
            // The session may name another track, so this one keeps no cursor or re-check.
            if (!self::trusted_cursor_present($order) && self::unverified_cursor_matches($order, $track_id)) {
                self::clear_reconciliation($order, $track_id);
            }
            if ($claim['note_owed'] && !self::callback_note_written($order) && self::no_callback_known($order)) {
                $order->update_meta_data(self::NO_CALLBACK_NOTED_META, ChargeLookup::NOTE_PENDING);
            }
        } elseif ($state === 'unusable' || $state === 'mismatch') {
            self::add_lookup_review_note($order, $state, $claim['entry']['requested']);
        } elseif ($state === 'found') {
            self::settle_callback_note($order);
        } elseif ($claim['note_owed'] && !ChargeLookup::note_owed($order)) {
            self::write_missing_callback_note($order, $track_id);
        }
    }

    private static function add_lookup_review_note($order, $state, $requested_order_id) {
        $order->update_meta_data(self::NO_CALLBACK_NOTED_META, ChargeLookup::NOTE_WRITTEN);
        if ($state === 'mismatch') {
            /* translators: %s: UPayments order ID of the payment request. */
            $message = __('SUPCheckout received no UPayments callback for a payment request on this order (order ID %s), and the automatic lookup returned a different payment. SUPCheckout did not use it and left the order status unchanged. Review this payment request in the UPayments merchant dashboard before fulfilling the order.', 'supcheckout');
        } else {
            /* translators: %s: UPayments order ID of the payment request. */
            $message = __('SUPCheckout received no UPayments callback for a payment request on this order (order ID %s). The automatic lookup found a payment, but the details UPayments returned could not be used, so SUPCheckout left the order status unchanged. Review this payment request in the UPayments merchant dashboard before fulfilling the order.', 'supcheckout');
        }
        $order->add_order_note(sprintf($message, esc_html($requested_order_id)));
    }

    /**
     * Stores the open lookups. When the last one ends without a track, the merchant gets
     * the missing-callback note the Charge postponed, if it is still owed. Caller holds the
     * order lock.
     */
    private static function save_lookups($order, array $entries) {
        if ($entries === array() && ChargeLookup::note_owed($order)) {
            self::write_missing_callback_note($order);
        }
        ChargeLookup::store($order, $entries);
        $order->save();
    }

    /**
     * Settles the owed note, and writes it only if no callback is known by now and no other
     * run has written it. The caller holds the order lock with a fresh read, and saves.
     *
     * @param object      $order     Order.
     * @param string|null $own_track A track the lookup itself stored; not a callback.
     * @return void
     */
    private static function write_missing_callback_note($order, $own_track = null) {
        if (self::callback_note_written($order)) {
            return;
        }
        $order->update_meta_data(self::NO_CALLBACK_NOTED_META, 1);
        if (Keys::is_our_gateway((string) $order->get_payment_method())
            && !$order->is_paid()
            && !self::is_refunded($order)
            && self::no_callback_known($order, $own_track)
        ) {
            $order->update_meta_data(self::NO_CALLBACK_NOTED_META, ChargeLookup::NOTE_WRITTEN);
            self::add_missing_callback_note($order);
        }
    }

    private static function callback_note_written($order) {
        return (string) $order->get_meta(self::NO_CALLBACK_NOTED_META) === ChargeLookup::NOTE_WRITTEN;
    }

    /** No missing-callback note is needed any more; the record of a written one stays. */
    private static function settle_callback_note($order) {
        if (!self::callback_note_written($order)) {
            $order->update_meta_data(self::NO_CALLBACK_NOTED_META, 1);
        }
    }

    private static function no_callback_known($order, $own_track = null) {
        $unverified = self::parse_track_id(Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META));
        return !self::trusted_cursor_present($order)
            && ($unverified === null || $unverified === $own_track)
            && self::secondary_pending($order) === array();
    }

    /**
     * @param int $order_id WooCommerce order ID.
     * @return bool
     */
    public static function has_scheduled_reconciliation($order_id) {
        return self::next_scheduled(self::RECONCILE_HOOK, array((int) $order_id)) !== false;
    }

    /**
     * The first pending event of a cron hook under any of its current names.
     *
     * @param string     $legacy Legacy hook name (Keys::cron_hooks()).
     * @param array<int> $args   Event arguments.
     * @return array{0:int,1:string}|false [timestamp, hook name], or false.
     */
    private static function next_scheduled($legacy, array $args) {
        foreach (Keys::cron_hook_names($legacy) as $hook) {
            $timestamp = wp_next_scheduled($hook, $args);
            if ($timestamp !== false) {
                return array((int) $timestamp, $hook);
            }
        }
        return false;
    }

    /**
     * WC-API entrypoint. The historical get_order_status poll is intercepted here before inherited priority 10.
     */
    public static function handle_callback() {
        // Provider callbacks cannot carry a WordPress nonce; authority comes only from authenticated status binding.
        $get = self::request_get();
        $post = self::request_post();

        if (array_key_exists('get_order_status', $get)) {
            PublicOrderStatus::handle();
            return;
        }

        // Normal WC-API route: infer mode from the historical GET page marker.
        $mode = array_key_exists('page', $get) ? 'browser' : 'webhook';
        self::handle_callback_mode($mode, $get, $post);
    }

    /**
     * Explicit compatibility-mode + request-bag entrypoint for legacy adapters.
     *
     * $primary is the historical source bag (browser: GET; webhook: REQUEST
     * callback keys). $secondary is optional. Never rewrites superglobals.
     * Only the three callback keys are honored from $primary/$secondary.
     */
    public static function handle_compat_callback($mode, array $primary, array $secondary = array()) {
        if ($mode !== 'browser' && $mode !== 'webhook') {
            self::log('callback_compat_mode_invalid', 'warning');
            self::finish_callback(false, false, null, null);
        }
        $primary = self::extract_callback_keys($primary);
        $secondary = self::extract_callback_keys($secondary);
        // Historical adapters use a single source bag; merge as primary+secondary
        // without inventing GET/POST conflict semantics that never applied.
        self::handle_callback_mode($mode, $primary, $secondary, true);
    }

    /**
     * Keep only canonical callback identity keys. Never forward cookies/PII bags.
     */
    private static function extract_callback_keys(array $bag) {
        $out = array();
        foreach (array('wc_order_id', 'track_id', 'requested_order_id') as $key) {
            if (array_key_exists($key, $bag)) {
                $out[$key] = $bag[$key];
            }
        }
        return $out;
    }

    /**
     * Single ambient GET read for callback routing hints. Never written.
     */
    private static function request_get() {
        return $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- Public callback values are untrusted routing hints only.
    }

    private static function request_post() {
        return $_POST; // phpcs:ignore WordPress.Security.NonceVerification -- Provider status verification supplies payment authority.
    }

    /**
     * Single canonical financial callback implementation.
     * Mode is explicit routing/termination policy only — never payment truth.
     */
    private static function handle_callback_mode($mode, array $get, array $post = array(), $compat_merge = false) {
        $is_browser = ($mode === 'browser');

        // Normal WC-API keeps GET/POST conflict detection. Compatibility
        // adapters pass one historical bag (+ optional secondary) and must not
        // invent conflicts that the original caller never had.
        if ($compat_merge) {
            $merged = array_merge($post, $get);
            $get = $merged;
            $post = array();
        }

        $order_field = self::merge_request_value($get, $post, 'wc_order_id');
        $track_field = self::merge_request_value($get, $post, 'track_id');
        $requested_field = self::merge_request_value($get, $post, 'requested_order_id');

        if (!$order_field['valid'] || !$track_field['valid'] || !$requested_field['valid']) {
            self::log('callback_request_conflict', 'warning');
            self::finish_callback($is_browser, false, null, null);
        }

        $order_id = self::parse_callback_order_id($order_field['value']);
        $track_id = self::parse_track_id($track_field['value']);
        $requested_order_id = self::parse_generic_identifier($requested_field['value'], 255);
        if ($order_id === null || $track_id === null || $requested_order_id === null) {
            self::log('callback_request_invalid', 'warning');
            self::finish_callback($is_browser, false, null, null);
        }

        $order = wc_get_order($order_id);
        $gateway = self::gateway();
        $source = $is_browser ? 'browser' : 'webhook';
        // Defense in depth on the notification route only: the signature never decides a payment
        // or the answer. A valid one may use more status-check slots (StatusRateGate).
        $signature = $is_browser || $compat_merge ? WebhookSignature::NOT_CHECKED : WebhookSignature::check_request($gateway, $order_id);
        if ($signature === WebhookSignature::VALID) {
            $source = StatusRateGate::SIGNED_WEBHOOK;
        }
        $outcome = self::route_callback($gateway, $order, $track_id, $requested_order_id, $source);
        WebhookDiagnostics::record($signature, $outcome);
        self::finish_callback($is_browser, self::outcome_captured($outcome), $gateway, $order, $outcome);
    }

    /**
     * Routes one locally parsed callback to the path that owns it. Never
     * terminates the request and never throws; the caller decides the response.
     * A failure (for example a third-party order-save hook that throws) becomes
     * lifecycle_exception, so the customer still gets the neutral page and the
     * webhook a normal answer (A6-04). Mutation semantics are unchanged.
     */
    public static function route_callback($gateway, $order, $track_id, $requested_order_id, $source) {
        try {
            return self::route_callback_unguarded($gateway, $order, $track_id, $requested_order_id, $source);
        } catch (\Throwable $e) {
            self::log('callback_exception', 'warning');
            return self::outcome('unchanged', 'lifecycle_exception');
        }
    }

    private static function route_callback_unguarded($gateway, $order, $track_id, $requested_order_id, $source) {
        if (!self::order_gateway_preflight($order, $gateway, $requested_order_id)) {
            // A late callback for an earlier Charge attempt on this order still
            // carries real money; route it to the capture-only secondary path.
            if ((self::basic_order_preflight($order, $gateway) && self::is_prior_attempt($order, $requested_order_id))
                || (self::is_gateway_switched_order($order, $gateway) && self::is_known_attempt($order, $requested_order_id))
            ) {
                return self::process_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source);
            }
            self::log('callback_local_preflight_failed', 'warning');
            return self::outcome('unchanged', 'local_preflight_failed');
        }

        // A paid order answers its own paid track locally. Any other track may be
        // a second real payment, so it is checked on the capture-only path and
        // never touches the paid order's cursors.
        if (self::is_verified_capture($order)) {
            if (self::is_paid_track($order, (string) $track_id)) {
                return self::outcome('captured', 'already_verified');
            }
            return self::process_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source);
        }

        // The callback cursor is routing evidence, never payment truth. Persisting
        // it separately lets a bounded reconciliation survive a transient failure
        // of the first authenticated status lookup. A provider-bound cursor, once
        // established, cannot be replaced by unverified callback input.
        if (!self::remember_unverified_cursor($order, $track_id, $requested_order_id, CredentialRecheck::gateway_can_ask($gateway))) {
            // A different track for an attempt that already has a trusted cursor
            // may still be a capture: a retry inside the same hosted session.
            // Only CAPTURED is ever applied on that path.
            if (self::trusted_cursor_present($order)) {
                return self::process_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source);
            }
            self::log('callback_cursor_conflict', 'warning');
            return self::outcome('unchanged', 'callback_cursor_conflict');
        }

        $outcome = self::process_order_status($gateway, $order, $track_id, $source);
        if (is_array($outcome) && isset($outcome['reason']) && $outcome['reason'] === 'trusted_cursor_conflict') {
            // Another track of this attempt became trusted between verification and
            // the lock (for example a retry inside the same hosted session). This
            // track may still be a capture; only CAPTURED has an effect there.
            return self::process_secondary_capture($gateway, wc_get_order((int) $order->get_id()), $track_id, $requested_order_id, $source);
        }
        return $outcome;
    }

    /**
     * Bounded WP-Cron reconciliation entrypoint. Cron args contain only order ID;
     * the cursor is read from order meta and never grants payment authority itself.
     */
    public static function reconcile_order($order_id) {
        return self::run_reconciliation($order_id);
    }

    /**
     * @param mixed $order_id WooCommerce order ID.
     * @return array|null The provider check's outcome, or null when none was made.
     */
    private static function run_reconciliation($order_id) {
        $order_id = self::parse_order_id($order_id);
        if ($order_id === null) {
            return null;
        }

        $order = wc_get_order($order_id);
        $gateway = self::gateway();
        if (!self::basic_order_preflight($order, $gateway)) {
            if (self::is_gateway_switched_order($order, $gateway)) {
                self::release_cursors($order);
                self::log('reconcile_gateway_changed');
            }
            return null;
        }

        if (self::is_verified_capture($order) || self::is_refunded($order)) {
            self::clear_reconciliation($order);
            return null;
        }

        $current_requested = self::parse_generic_identifier(Keys::read_order_meta($order, 'UPayments_order_id'), 255);
        if ($current_requested === null) {
            return null;
        }

        $track_id = self::parse_track_id(Keys::read_order_meta($order, self::TRUSTED_TRACK_META));
        if ($track_id !== null) {
            $trusted_requested = self::parse_generic_identifier(Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META), 255);
            if ($trusted_requested === null || !hash_equals($current_requested, $trusted_requested)) {
                if ($trusted_requested !== null) {
                    self::enqueue_replaced_attempt($order, $track_id, $trusted_requested);
                }
                self::reset_attempt_cursor_state($order);
                self::log('reconcile_stale_trusted_attempt', 'warning');
                return null;
            }
        } else {
            $track_id = self::parse_track_id(Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META));
            $unverified_requested = self::parse_generic_identifier(Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META), 255);
            if ($track_id !== null && $unverified_requested === null) {
                // The server stopped between the two rows of a kept notification. Only one for
                // the current attempt is kept, and the answer must still name that attempt.
                $unverified_requested = $current_requested;
                Keys::update_order_meta($order, self::UNVERIFIED_REQUESTED_META, $unverified_requested);
                $order->save();
            }
            if ($track_id === null
                || $unverified_requested === null
                || !hash_equals($current_requested, $unverified_requested)
            ) {
                if ($track_id !== null || $unverified_requested !== null) {
                    // The customer started a new attempt; the earlier one may still capture.
                    self::reset_attempt_cursor_state($order);
                }
                self::log('reconcile_missing_cursor', 'warning');
                return null;
            }
        }

        return self::process_order_status($gateway, $order, $track_id, 'reconcile');
    }

    /**
     * The order is now paid with another gateway, or the customer has started another attempt,
     * but the UPayments payment of its cursors can still be captured. The tracks move to the
     * capture-only check. After a change of the gateway it only records such a capture
     * (gateway_changed) and never changes the order's status or payment.
     *
     * @param object      $order         Order.
     * @param string|null $settled_track The track that needs no check of its own.
     * @return void
     */
    private static function release_cursors($order, $settled_track = null) {
        $trusted = self::parse_track_id(Keys::read_order_meta($order, self::TRUSTED_TRACK_META));
        if ($trusted !== null && $trusted !== $settled_track) {
            self::enqueue_replaced_attempt($order, $trusted, Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META));
        }
        self::reset_attempt_cursor_state($order, $settled_track);
    }

    /**
     * Provider-query + lock + deterministic state application seam.
     */
    public static function process_order_status($gateway, $order, $track_id, $source = 'reconcile') {
        if (!self::basic_order_preflight($order, $gateway)) {
            return self::outcome('unchanged', 'local_preflight_failed');
        }
        if (self::is_verified_capture($order)) {
            return self::outcome('captured', 'already_verified');
        }
        if (self::is_refunded($order)) {
            return self::outcome('unchanged', 'refunded');
        }

        $track_id = self::parse_track_id($track_id);
        if ($track_id === null) {
            return self::outcome('unchanged', 'invalid_track_id');
        }

        if ($source !== 'reconcile' && !self::callback_lookup_allowed($order)) {
            $verification = self::verification_refused('callback_rate_limited');
        } else {
            $verification = StatusVerifier::verify($gateway, $order, $track_id, $source);
        }
        $order_id = (int) $order->get_id();
        $requested = Keys::read_order_meta($order, 'UPayments_order_id');
        $outcome = self::outcome('unchanged', 'lifecycle_exception');
        try {
            $outcome = empty($verification['bound']) || !is_array($verification['transaction'])
                ? self::settle_unbound($order_id, $track_id, $verification)
                : self::apply_verification($gateway, $order, $track_id, $verification);
            return $outcome;
        } finally {
            // Also when another plugin's hook failed.
            if ($outcome['reason'] !== 'captured') {
                self::keep_asked_track($gateway, $order_id, $track_id, $requested, $verification, $outcome['reason']);
            }
        }
    }

    /**
     * What an answer changes that is not about this order's payment, or that never came.
     *
     * @return array{state:string,reason:string}
     */
    private static function settle_unbound($order_id, $track_id, array $verification) {
        $reason = isset($verification['reason']) ? (string) $verification['reason'] : 'verification_failed';
        // Another process may have changed the order during the request, or deleted it.
        $order = self::stored_order($order_id);
        if ($order === null) {
            return self::outcome('unchanged', $reason);
        }

        // Track, provider order identity and Woo reference bind before economics,
        // so an authenticated amount/currency mismatch on this order's own cursor
        // is this attempt's transaction. It stays unpaid; the merchant is told once.
        // A filtered order total (binding_total_filtered) is handled the same way:
        // the answer cannot change while the filtering plugin is active, so the
        // order leaves the sweep instead of repeating the lookup for 48 h.
        if (!empty($verification['authenticated']) && self::is_economics_mismatch($reason)) {
            if (self::retry_cursor_matches($order, $track_id)) {
                self::log('current_attempt_unbound_' . $reason, 'warning');
                self::note_unbound_current($order, $track_id, $reason);
                if (self::trusted_cursor_present($order)) {
                    // The trusted cursor stays (it cannot be replaced), but the hourly
                    // sweep would get the same answer every run for 48 h.
                    self::park_from_sweep($order, $track_id);
                }
            } elseif (!self::is_refunded($order) && !(self::is_verified_capture($order) && self::is_paid_track($order, $track_id))) {
                // Another attempt, or another gateway, is the order's current one now.
                self::note_unbound_secondary($order, $track_id, $reason);
            }
        }

        if (self::is_retryable_verification_reason($reason)
            && self::retry_cursor_matches($order, $track_id)
        ) {
            self::schedule_reconciliation($order, $reason, $track_id);
        } elseif (!empty($verification['authenticated'])
            && self::unverified_cursor_matches($order, $track_id)
            && !self::trusted_cursor_present($order)
        ) {
            // An authenticated provider response that cannot bind this cursor
            // is definitive negative evidence for using that unverified cursor.
            // A callback did arrive, so the hourly sweep must not later call
            // the order "no callback received" (saved by clear_reconciliation).
            if (method_exists($order, 'update_meta_data')) {
                self::settle_callback_note($order);
            }
            self::clear_reconciliation($order, $track_id);
        }

        // Another notification can have taken its place meanwhile. The hold is then about that one.
        if (self::unverified_cursor_matches($order, $track_id)) {
            UnpaidOrderHold::record($order, $reason);
        }
        self::log('status_' . self::safe_code($reason), 'warning');
        return self::outcome('unchanged', $reason);
    }

    /**
     * The one rule for a track that UPayments was asked about, at the end of every run. The
     * order can have changed during the request, so what the answer meant for it may not fit any
     * more. Unless the track is settled (recorded, noted, or no payment by a final answer), it is
     * - still the cursor of the current attempt, with its next check scheduled; or
     * - in the capture-only queue, with its check scheduled.
     * The hourly check does not count: it can be the one that asked, and WooCommerce cancels an
     * unpaid order before it asks again.
     *
     * A track that is not a cursor of the order any more was settled or queued by whoever took it
     * away. RenewalSettlement asks about a renewal order by itself.
     *
     * @param object               $gateway      Active gateway.
     * @param int                  $order_id     Order.
     * @param string               $track_id     The track asked about.
     * @param string               $requested    Its payment attempt, the current one at that time.
     * @param array<string, mixed> $verification StatusVerifier result.
     * @param string               $reason       What came of it.
     * @return void
     */
    private static function keep_asked_track($gateway, $order_id, $track_id, $requested, array $verification, $reason) {
        try {
            $order = self::stored_order($order_id);
            if ($order === null || RenewalOrder::is_renewal($order) || self::is_refunded($order)
                || !in_array($track_id, array(
                    Keys::read_order_meta($order, self::TRUSTED_TRACK_META),
                    Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META),
                ), true)
            ) {
                return;
            }
            $is_settled = self::is_no_payment($order, $track_id, $verification);
            if (self::is_verified_capture($order)) {
                $is_noted = self::note_unapplied_result($order, $track_id, $verification);
                self::clear_reconciliation($order, $is_settled || $is_noted ? $track_id : null);
                return;
            }
            if (!self::is_gateway_switched_order($order, $gateway) && self::retry_cursor_matches($order, $track_id)) {
                // UnpaidOrderHold keeps the order while the credentials are why there is no answer,
                // and the next check follows the new ones (CredentialRecheck).
                if ($is_settled || $reason === 'unexpected_http_401' || in_array($reason, CredentialRecheck::REASONS, true)) {
                    return;
                }
                // An order that was marked as paid by hand gets no check of its own any more, for
                // example after a decline. Only a capture still matters, so the queue asks.
                $is_closed = $order->is_paid() && !self::has_scheduled_reconciliation($order_id);
                $has_moved_money = self::verified_capture_payment_id($verification) !== null || self::is_unapplied_result($verification);
                if (!$has_moved_money && self::owns_open_final_result($order, $is_closed)) {
                    return;
                }
                if (!$is_closed && (self::schedule_reconciliation($order, $reason, $track_id)
                    || !$has_moved_money || (string) Keys::read_order_meta($order, self::CAPTURE_APPLY_FAILED_META) === '1')
                ) {
                    return;
                }
                self::note_or_queue($order, $track_id, $requested, $verification);
                return;
            }
            self::move_to_queue($gateway, $order, $track_id, $requested, $is_settled, $verification);
        } catch (\Throwable $e) {
            self::log('asked_track_exception', 'warning');
        }
    }

    /**
     * The track of an attempt that is not the current one any more, or of an order that is paid
     * with another gateway now. Its stale cursors leave the order as well, unless another process
     * is working on it: the next check of the order removes them then. A trusted track without its
     * attempt is not known to be stale, so it stays as it is.
     */
    private static function move_to_queue($gateway, $order, $track_id, $requested, $is_settled, array $verification) {
        $order_id = (int) $order->get_id();
        $lock_token = OrderLock::acquire($order_id);
        try {
            if (!$is_settled) {
                self::note_or_queue($order, $track_id, $requested, $verification);
            }
            $order = $lock_token === null ? null : self::stored_order($order_id);
            if ($order === null) {
                return;
            }
            $is_trusted = self::trusted_cursor_present($order);
            $cursor = $is_trusted ? self::TRUSTED_TRACK_META : self::UNVERIFIED_TRACK_META;
            $is_stale = !self::retry_cursor_matches($order, Keys::read_order_meta($order, $cursor))
                && (!$is_trusted || (string) Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META) !== '');
            if ($is_stale || self::is_gateway_switched_order($order, $gateway)) {
                self::release_cursors($order, $track_id);
            }
        } finally {
            if ($lock_token !== null) {
                OrderLock::release($order_id, $lock_token);
            }
        }
    }

    /** A final answer that money has moved is noted at once. After any other one the queue asks again. */
    private static function note_or_queue($order, $track_id, $requested, array $verification) {
        if (!self::note_unapplied_result($order, $track_id, $verification)) {
            self::enqueue_secondary($order, $track_id, $requested, self::queue_kind($verification));
        }
    }

    /**
     * Why a track goes to the queue: 'pending' after an answer that it is not completed, 'unknown'
     * after one that nobody knows, else 'retry'.
     */
    private static function queue_kind(array $verification) {
        if (empty($verification['bound']) || $verification['classification'] === ProviderResult::CAPTURED) {
            return 'retry';
        }
        return $verification['classification'] !== ProviderResult::INDETERMINATE || ProviderResult::is_open($verification['transaction']['result'])
            ? 'pending'
            : 'unknown';
    }

    /**
     * Whether UPayments has said for good that this track is no payment of this order: a final
     * decline or cancellation, another payment, or money that moved otherwise and is noted.
     * RenewalSettlement asks about a renewal order, so there every final result counts.
     */
    private static function is_no_payment($order, $track_id, array $verification) {
        if (!empty($verification['bound'])) {
            if ($verification['classification'] === ProviderResult::CAPTURED) {
                return false;
            }
            if (!empty($verification['terminal']) && (self::is_negative($verification['classification']) || RenewalOrder::is_renewal($order))) {
                return true;
            }
        } elseif (!empty($verification['authenticated']) && !self::is_retryable_verification_reason($verification['reason'])) {
            return true;
        }
        // An older answer can come after the final one.
        return Keys::read_order_meta($order, self::TRUSTED_TRACK_META) === $track_id && self::stored_result_is_settled($order);
    }

    /** Whether the stored result of the trusted track is final and leaves nothing to record or to note. */
    private static function stored_result_is_settled($order) {
        $result = Keys::read_order_meta($order, self::PROVIDER_RESULT_META);
        return self::stored_result_is_final($order) && $result !== 'CAPTURED'
            && (self::is_negative(ProviderResult::classify($result)) || RenewalOrder::is_renewal($order)
                || (ProviderResult::has_moved_money($result) && in_array(Keys::read_order_meta($order, self::TRUSTED_TRACK_META), self::claimed_tracks($order, self::SECONDARY_NOTED_META), true)));
    }

    /**
     * Whether the current attempt has stored a result that UPayments flags as final but that can
     * still become CAPTURED. Its own four checks and the hourly one go on, so it needs no other,
     * unless the order was marked as paid by hand before their note.
     */
    private static function owns_open_final_result($order, $is_closed) {
        $result = Keys::read_order_meta($order, self::PROVIDER_RESULT_META);
        return self::stored_result_is_final($order) && $result !== 'CAPTURED' && !ProviderResult::has_moved_money($result)
            && (!$is_closed || (string) $order->get_meta(self::SWEEP_PARKED_META) !== '');
    }

    private static function is_negative($classification) {
        return $classification === ProviderResult::FAILED || $classification === ProviderResult::CANCELLED;
    }

    /** Whether money has moved for good, but not as a capture. */
    private static function is_unapplied_result(array $verification) {
        return !empty($verification['bound']) && !empty($verification['terminal'])
            && ProviderResult::has_moved_money($verification['transaction']['result']);
    }

    /**
     * Records an answer that StatusVerifier authenticated and bound to this order. It takes
     * the order lock and checks everything again on a fresh order, so two workers with the
     * same answer record it once.
     *
     * @param mixed                $gateway      Active gateway.
     * @param object               $order        Order.
     * @param string               $track_id     The track asked about.
     * @param array<string, mixed> $verification A bound StatusVerifier result.
     * @return array{state:string,reason:string}
     */
    public static function apply_verification($gateway, $order, $track_id, array $verification) {
        $order_id = (int) $order->get_id();
        $lock_token = OrderLock::acquire($order_id);
        if ($lock_token === null) {
            // Another process may have changed the order during the request to UPayments.
            $order = wc_get_order($order_id);
            if (self::retry_cursor_matches($order, $track_id)) {
                self::schedule_reconciliation($order, 'order_lock_contention', $track_id);
            }
            // The provider has already confirmed this capture; another worker (usually
            // the webhook) holds the lock while it completes the order.
            $in_progress = isset($verification['classification'])
                && $verification['classification'] === ProviderResult::CAPTURED;
            return self::outcome($in_progress ? 'capture_in_progress' : 'unchanged', 'order_lock_contention');
        }

        $capture_attempted = false;
        try {
            // Re-read under the mutation lock to prevent a TOCTOU change between
            // provider verification and local state mutation.
            $fresh_order = wc_get_order($order_id);
            if (!self::basic_order_preflight($fresh_order, $gateway)) {
                return self::outcome('unchanged', 'fresh_order_preflight_failed');
            }
            if (self::is_verified_capture($fresh_order)) {
                // Paid by another track between verification and the lock. A different
                // verified capture is a second charge: record it for manual refund.
                $duplicate_payment_id = self::verified_capture_payment_id($verification);
                $is_noted = self::note_unapplied_result($fresh_order, $track_id, $verification);
                self::clear_reconciliation($fresh_order, $duplicate_payment_id !== null || $is_noted || self::is_no_payment($fresh_order, $track_id, $verification) ? $track_id : null);
                if ($duplicate_payment_id !== null
                    && !hash_equals((string) $fresh_order->get_transaction_id(), $duplicate_payment_id)
                ) {
                    self::record_unapplied_capture($fresh_order, $duplicate_payment_id, 'duplicate_capture');
                }
                return self::outcome('captured', 'already_verified');
            }
            if (self::is_refunded($fresh_order)) {
                self::clear_reconciliation($fresh_order);
                return self::outcome('unchanged', 'refunded');
            }

            $rebound = StatusVerifier::bind_transaction(
                $gateway,
                $fresh_order,
                $track_id,
                $verification['transaction']
            );
            if (empty($rebound['bound']) || !is_array($rebound['transaction'])) {
                if (isset($rebound['reason']) && $rebound['reason'] === 'binding_persisted_total_unreadable') {
                    // The rebind's own stored-total read failed (R-1): retried within
                    // MAX_RECONCILE_ATTEMPTS like the first read, never treated as a change.
                    self::schedule_reconciliation($fresh_order, 'binding_persisted_total_unreadable', $track_id);
                    return self::outcome('unchanged', 'binding_persisted_total_unreadable');
                }
                return self::outcome('unchanged', 'binding_changed_under_lock');
            }
            $refusal = RenewalOrder::capture_refusal($fresh_order, $rebound);
            if ($refusal !== null) {
                self::note_refused_renewal($fresh_order, $rebound['transaction'], $refusal);
                self::clear_reconciliation($fresh_order, $track_id);
                return self::outcome('unchanged', $refusal);
            }

            $current_requested = self::parse_generic_identifier(Keys::read_order_meta($fresh_order, 'UPayments_order_id'), 255);
            if ($current_requested === null) {
                return self::outcome('unchanged', 'fresh_requested_order_invalid');
            }
            $existing_track = Keys::read_order_meta($fresh_order, self::TRUSTED_TRACK_META);
            $existing_requested = Keys::read_order_meta($fresh_order, self::TRUSTED_REQUESTED_META);
            if (is_string($existing_track) && $existing_track !== '') {
                if (!is_string($existing_requested) || $existing_requested === '') {
                    self::log('trusted_cursor_requested_missing', 'warning');
                    return self::outcome('unchanged', 'trusted_cursor_requested_missing');
                }
                if (!hash_equals($existing_requested, $current_requested)) {
                    // process_payment() creates a new provider order identity for every
                    // successful Charge attempt on the same Woo order. Old unpaid
                    // reconciliation state must not pin the new attempt to its track. The
                    // earlier attempt may still capture, so its track is queued first
                    // (this worker already holds the order lock enqueue_secondary() asks for).
                    self::enqueue_replaced_attempt($fresh_order, $existing_track, $existing_requested);
                    self::reset_attempt_cursor_state($fresh_order, $track_id);
                    $existing_track = '';
                } elseif ($existing_track !== $track_id) {
                    self::log('trusted_cursor_conflict', 'warning');
                    return self::outcome('unchanged', 'trusted_cursor_conflict');
                }
            }

            // Another notification of this attempt was kept meanwhile. Before the payment is
            // recorded, because a server that stops then leaves a paid order nobody checks.
            $entry = self::queue_entry($track_id, $current_requested);
            if (self::queue_other_notification($fresh_order, $track_id, $entry)) {
                $fresh_order = wc_get_order($order_id);
            }

            $transaction = $rebound['transaction'];
            $classification = (string) $rebound['classification'];
            // UPayments documents a captured payment as final, so CAPTURED needs no flag:
            // an unexpected false must not leave real money on an unpaid order. (A renewal
            // order that waits for its settlement needs it: RenewalOrder::capture_refusal().)
            $is_final = $classification === ProviderResult::CAPTURED || !empty($rebound['terminal']);
            if (!$is_final && self::stored_result_is_final($fresh_order)) {
                return self::keep_final_result($fresh_order, $track_id);
            }

            // Promotion to trusted occurs only after authenticated status response
            // + exact fresh-order rebound. Pair the track with provider order identity
            // so a later Charge attempt on the same Woo order can be distinguished.
            if (RenewalOrder::is_renewal($fresh_order)) {
                if (!RenewalOrder::keep_track($fresh_order, $track_id)
                    && $classification === ProviderResult::CAPTURED && !empty($rebound['terminal'])
                ) {
                    // Another plugin stops this order from being saved. The payment is final,
                    // but it cannot be recorded, so no payment hook may run for it either.
                    return self::outcome('unchanged', 'renewal_not_saved');
                }
            }
            // WooCommerce writes an order row by row, and the server can stop between any two
            // rows. A track without its provider order ID is refused for good, so the ID is
            // added first. The unverified cursor leaves the order in a later save only, when
            // the trusted one is stored: with neither, no re-check finds the payment again.
            Keys::update_order_meta($fresh_order, self::TRUSTED_REQUESTED_META, $current_requested);
            Keys::update_order_meta($fresh_order, self::TRUSTED_TRACK_META, $track_id);
            ChargeLookup::resolve($fresh_order, $current_requested);
            Keys::update_order_meta($fresh_order, self::PROVIDER_RESULT_META,
                $transaction['result'] === null ? 'NULL' : (string) $transaction['result']
            );
            if ($is_final) {
                $fresh_order->update_meta_data(self::PROVIDER_TERMINAL_META, (string) $track_id);
            } else {
                $fresh_order->delete_meta_data(self::PROVIDER_TERMINAL_META);
            }

            if ($classification === ProviderResult::CAPTURED) {
                $capture_attempted = true;
                // A decline may have taken the order out of the sweep; a capture that
                // WooCommerce cannot record now must be swept.
                $fresh_order->delete_meta_data(self::SWEEP_PARKED_META);
                $captured = self::apply_captured($gateway, $fresh_order, $transaction);
                if ($captured) {
                    // A second notification can have taken the place of the kept one while the
                    // payment was recorded. This copy of the order does not know it.
                    self::queue_other_notification(self::stored_order($order_id), $track_id, $entry);
                    self::clear_reconciliation($fresh_order, $track_id);
                    self::log('captured');
                    return self::outcome('captured', 'captured');
                }
                self::handle_capture_apply_failure($fresh_order, $track_id);
                return self::outcome('unchanged', 'payment_complete_failed');
            }

            if (self::is_negative($classification)) {
                return self::settle_negative($fresh_order, $track_id, $classification, (string) $transaction['result'], $is_final);
            }

            if ($is_final && ProviderResult::is_refund($transaction['result'])) {
                return self::settle_refund($fresh_order, $track_id, $transaction);
            }

            // PENDING and INDETERMINATE remain unpaid.
            $fresh_order->save();
            self::recheck_trusted_cursor($fresh_order, strtolower($classification), $track_id);
            return self::outcome('pending', strtolower($classification));
        } catch (\Throwable $e) {
            self::log('lifecycle_exception', 'warning');
            try {
                $current = wc_get_order($order_id);
                if ($capture_attempted) {
                    self::handle_capture_apply_failure($current, $track_id);
                } else {
                    // The callback was already answered and a reconcile run consumed
                    // its attempt; retry within MAX_RECONCILE_ATTEMPTS when the cursor matches.
                    self::schedule_reconciliation($current, 'lifecycle_exception', $track_id);
                }
            } catch (\Throwable $nested) {
                self::log($capture_attempted ? 'capture_failure_handling_exception' : 'exception_retry_scheduling_exception', 'warning');
            }
            return self::outcome('unchanged', 'lifecycle_exception');
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * Conflict-safe GET/POST merge. Cookies are deliberately excluded.
     */
    public static function merge_request_value(array $get, array $post, $key) {
        $has_get = array_key_exists($key, $get);
        $has_post = array_key_exists($key, $post);
        if (!$has_get && !$has_post) {
            return array('valid' => true, 'present' => false, 'value' => null);
        }

        $get_value = null;
        $post_value = null;
        if ($has_get) {
            if (!is_string($get[$key])) {
                return array('valid' => false, 'present' => true, 'value' => null);
            }
            $get_value = function_exists('wp_unslash') ? wp_unslash($get[$key]) : $get[$key];
            if (!is_string($get_value)) {
                return array('valid' => false, 'present' => true, 'value' => null);
            }
        }
        if ($has_post) {
            if (!is_string($post[$key])) {
                return array('valid' => false, 'present' => true, 'value' => null);
            }
            $post_value = function_exists('wp_unslash') ? wp_unslash($post[$key]) : $post[$key];
            if (!is_string($post_value)) {
                return array('valid' => false, 'present' => true, 'value' => null);
            }
        }

        if ($has_get && $has_post && $get_value !== $post_value) {
            return array('valid' => false, 'present' => true, 'value' => null);
        }

        return array(
            'valid' => true,
            'present' => true,
            'value' => $has_get ? $get_value : $post_value,
        );
    }

    private static function order_gateway_preflight($order, $gateway, $requested_order_id) {
        if (!self::basic_order_preflight($order, $gateway)) {
            return false;
        }
        if (!is_string($requested_order_id) || $requested_order_id === '') {
            return false;
        }
        $local_requested = Keys::read_order_meta($order, 'UPayments_order_id');
        return is_string($local_requested)
            && $local_requested !== ''
            && hash_equals($local_requested, $requested_order_id);
    }

    private static function basic_order_preflight($order, $gateway) {
        if (!is_object($order)
            || !method_exists($order, 'get_id')
            || !method_exists($order, 'get_payment_method')
            || !method_exists($order, 'get_meta')
            || !is_object($gateway)
        ) {
            return false;
        }
        if (!Keys::is_our_gateway((string) $order->get_payment_method())) {
            return false;
        }
        $local_requested = Keys::read_order_meta($order, 'UPayments_order_id');
        return is_string($local_requested) && $local_requested !== '';
    }

    private static function remember_unverified_cursor($order, $track_id, $requested_order_id, $can_ask = true) {
        if (!is_object($order)
            || !method_exists($order, 'get_meta')
            || !method_exists($order, 'update_meta_data')
            || !method_exists($order, 'delete_meta_data')
            || !method_exists($order, 'save')
        ) {
            return false;
        }
        $track_id = self::parse_track_id($track_id);
        $requested_order_id = self::parse_generic_identifier($requested_order_id, 255);
        $current_requested = self::parse_generic_identifier(Keys::read_order_meta($order, 'UPayments_order_id'), 255);
        if ($track_id === null || $requested_order_id === null || $current_requested === null
            || !hash_equals($current_requested, $requested_order_id)
        ) {
            return false;
        }

        $trusted = Keys::read_order_meta($order, self::TRUSTED_TRACK_META);
        if (is_string($trusted) && $trusted !== '') {
            $trusted_requested = Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META);
            if (!is_string($trusted_requested) || $trusted_requested === '') {
                return false;
            }
            if (hash_equals($trusted_requested, $current_requested)) {
                return hash_equals($trusted, $track_id);
            }

            // A new successful Charge attempt rewrote UPayments_order_id. The old
            // trusted cursor was authoritative only for that prior unpaid attempt.
            self::enqueue_replaced_attempt($order, $trusted, $trusted_requested);
            self::reset_attempt_cursor_state($order, $track_id);
        } else {
            $unverified_requested = Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META);
            if (is_string($unverified_requested) && $unverified_requested !== ''
                && !hash_equals($unverified_requested, $current_requested)
            ) {
                self::reset_attempt_cursor_state($order, $track_id);
            }
        }

        // Unverified callback routing evidence is replaceable by a later locally
        // preflighted callback for the same current provider order identity, and then checked
        // from the queue. It can never overwrite a trusted cursor for that same attempt.
        self::queue_other_notification($order, $track_id, self::queue_entry($track_id, $current_requested));
        Keys::update_order_meta($order, self::UNVERIFIED_TRACK_META, $track_id);
        Keys::update_order_meta($order, self::UNVERIFIED_REQUESTED_META, $current_requested);
        // A callback has arrived for this order: the sweep's "no callback received"
        // note must never be added later, even after the cursor is reset or cleared.
        self::settle_callback_note($order);
        if (!$can_ask) {
            UnpaidOrderHold::mark($order, $current_requested);
        }
        $saved = $order->save();
        if ($saved === false || $saved === null || $saved === 0) {
            return false;
        }
        $readback_track = Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META);
        $readback_requested = Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META);
        return is_string($readback_track)
            && is_string($readback_requested)
            && hash_equals($readback_track, $track_id)
            && hash_equals($readback_requested, $current_requested);
    }

    /**
     * Capture-only path for a track that the primary cursor flow cannot own:
     * an earlier Charge attempt on this order, a second track inside an attempt
     * that already has a trusted cursor, or any track on an already-paid order.
     *
     * Only an authenticated, bound CAPTURED result has an effect. It completes a
     * still-unpaid UPayments order, or is recorded for manual refund when the
     * order is already paid or was switched to another gateway. Non-captured
     * results never change the order; a final one after which money has moved is noted.
     */
    public static function process_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source = 'webhook') {
        $outcome = self::attempt_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source);
        // Webhooks are always acknowledged with HTTP 200, so the provider will
        // not resend. A deferred or transiently failed lookup is retried here.
        if ($source !== 'reconcile' && self::is_secondary_open($outcome)) {
            self::enqueue_secondary($order, $track_id, $requested_order_id, self::secondary_kind($outcome));
        }
        return $outcome;
    }

    /**
     * Why a queued secondary track is retried: 'pending' when the provider bound it
     * as not yet completed, 'unknown' when it answered with a result nobody knows, 'retry'
     * when its state is unknown (transport, lock or apply failure, or never looked up).
     * Drives eviction order and the exhaustion note.
     */
    private static function secondary_kind($outcome) {
        $kinds = array('secondary_pending' => 'pending', 'secondary_unknown_result' => 'unknown');
        return is_array($outcome) && isset($outcome['reason'], $kinds[$outcome['reason']]) ? $kinds[$outcome['reason']] : 'retry';
    }

    /**
     * Bounded WP-Cron retry for deferred secondary captures. Cron args contain
     * only the order ID; the queued cursors grant no payment authority.
     */
    public static function reconcile_secondary($order_id) {
        $order_id = self::parse_order_id($order_id);
        if ($order_id === null) {
            return;
        }
        $order = wc_get_order($order_id);
        $gateway = self::gateway();
        if (!is_object($order) || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data')) {
            return;
        }
        $pending = self::secondary_pending($order);
        if (empty($pending)) {
            return;
        }
        try {
            self::run_secondary_checks($gateway, $order, $order_id, $pending);
        } catch (\Throwable $e) {
            // Another plugin's hook failed, so the queue is as it was and has no check any more.
            self::log('secondary_run_exception', 'warning');
            self::resume_secondary_checks($order_id);
        }
    }

    /** Asks UPayments about every queued track once and stores what is left of the queue. */
    private static function run_secondary_checks($gateway, $order, $order_id, array $pending) {
        // $attempt counts this cycle's runs (order level, hard cap); each entry
        // counts its own runs, so a track queued late still gets its full window.
        $attempt = (int) Keys::read_order_meta($order, self::SECONDARY_ATTEMPT_META) + 1;
        $remaining = array();
        $expired = array();
        foreach ($pending as $entry) {
            $current = wc_get_order($order_id);
            if (!is_object($current)) {
                return;
            }
            $outcome = self::attempt_secondary_capture($gateway, $current, $entry['track'], $entry['requested'], 'reconcile');
            $blocked = CredentialRecheck::is_blocked($outcome);
            if (!self::is_secondary_open($outcome)) {
                continue;
            }
            // A check that the local rate gate or the credentials stopped asked nothing; the
            // cycle cap still ends it.
            if (!$blocked && $outcome['reason'] !== 'status_rate_limited') {
                $entry['runs'] = $entry['runs'] + 1;
            }
            $entry['kind'] = self::secondary_kind($outcome);
            if ($entry['runs'] >= self::MAX_RECONCILE_ATTEMPTS) {
                $expired[] = $entry;
            } else {
                $remaining[] = $entry;
            }
        }

        // Lookups can take seconds; a webhook may have queued another track meanwhile.
        // Re-read under the order lock and keep anything not in this run's snapshot.
        $lock_token = OrderLock::acquire($order_id);
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order)) {
                return;
            }
            $stored = self::secondary_pending($order);
            // A track that another process has settled meanwhile does not come back.
            $is_stored = static function (array $entry) use ($stored) {
                return self::secondary_entry_in($entry, $stored);
            };
            $remaining = array_values(array_filter($remaining, $is_stored));
            $expired = array_values(array_filter($expired, $is_stored));
            foreach ($stored as $fresh_entry) {
                if (!self::secondary_entry_in($fresh_entry, $pending) && !self::secondary_entry_in($fresh_entry, $remaining)) {
                    $remaining[] = $fresh_entry;
                }
            }
            self::finish_secondary_run($order, $order_id, $remaining, $expired, $attempt);
        } finally {
            if ($lock_token !== null) {
                OrderLock::release($order_id, $lock_token);
            }
        }
    }

    /** A track that enters the queue. */
    private static function queue_entry($track_id, $requested_order_id, $kind = 'retry') {
        return array(
            'track' => $track_id,
            'requested' => $requested_order_id,
            'runs' => 0,
            'kind' => in_array($kind, array('pending', 'unknown'), true) ? $kind : 'retry',
        );
    }

    private static function secondary_entry_in(array $entry, array $list) {
        foreach ($list as $candidate) {
            if (hash_equals($candidate['track'], $entry['track']) && hash_equals($candidate['requested'], $entry['requested'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs under the order lock on a fresh read. Ends the cycle at the order-level
     * hard cap, trims the queue to MAX_SECONDARY_PENDING, tells the merchant about
     * every track that left the queue unresolved, then saves and reschedules.
     */
    private static function finish_secondary_run($order, $order_id, array $remaining, array $expired, $attempt) {
        if ($attempt >= self::MAX_SECONDARY_CYCLE_RUNS) {
            $expired = array_merge($expired, $remaining);
            $remaining = array();
        }
        list($remaining, $evicted) = self::trim_secondary_queue($remaining);
        self::notify_expired_secondary($order, $expired);
        self::notify_evicted_secondary($order, $evicted);
        if (empty($remaining)) {
            Keys::delete_order_meta($order, self::SECONDARY_PENDING_META);
            Keys::delete_order_meta($order, self::SECONDARY_ATTEMPT_META);
            $order->save();
            return;
        }
        Keys::update_order_meta($order, self::SECONDARY_PENDING_META, $remaining);
        Keys::update_order_meta($order, self::SECONDARY_ATTEMPT_META, $attempt);
        $order->save();
        self::schedule_secondary($order, $order_id, $attempt);
    }

    /**
     * Hard queue cap. Evicts the oldest provider-pending entry first, then the
     * oldest entry of unknown state. The track whose payment is being recorded is
     * never evicted and does not count: it leaves the queue once that is done.
     *
     * @param array      $entries   Queue.
     * @param array|null $recording The entry whose payment is being recorded.
     * @return array{0: array, 1: array} [kept entries, evicted entries]
     */
    private static function trim_secondary_queue(array $entries, $recording = null) {
        $entries = array_values($entries);
        $evicted = array();
        $is_recording = static function (array $entry) use ($recording) {
            return $recording !== null && self::secondary_entry_in($entry, array($recording));
        };
        while (count($entries) - count(array_filter($entries, $is_recording)) > self::MAX_SECONDARY_PENDING) {
            $victim = null;
            foreach ($entries as $index => $entry) {
                if ($is_recording($entry)) {
                    continue;
                }
                $victim = $victim === null ? $index : $victim;
                if ($entry['kind'] === 'pending') {
                    $victim = $index;
                    break;
                }
            }
            $evicted[] = $entries[$victim];
            // Tracks come from callbacks; log() reduces them to a safe code.
            self::log('secondary_evicted_' . $entries[$victim]['track'], 'warning');
            array_splice($entries, $victim, 1);
        }
        return array($entries, $evicted);
    }

    /**
     * Tracks evicted by the queue cap. Evictions can be driven at callback rate with
     * caller-chosen tracks, so each track is only logged (trim_secondary_queue) and
     * the order gets one generic note, ever. Caller holds the order lock on a fresh
     * read and saves. A paid order whose evicted tracks were all still pending at the
     * provider has nothing to act on.
     */
    private static function notify_evicted_secondary($order, array $entries) {
        if (empty($entries) || !is_object($order) || !method_exists($order, 'add_order_note')) {
            return;
        }
        $paid = self::is_verified_capture($order) || (method_exists($order, 'is_paid') && $order->is_paid());
        if ($paid && count(array_filter($entries, function ($entry) { return $entry['kind'] !== 'pending'; })) === 0) {
            return;
        }
        if ((string) $order->get_meta(self::SECONDARY_EVICTED_NOTED_META) !== '') {
            return;
        }
        $order->update_meta_data(self::SECONDARY_EVICTED_NOTED_META, 1);
        $order->add_order_note(
            __('SUPCheckout dropped some queued UPayments payment checks for this order; review the UPayments merchant dashboard.', 'supcheckout')
        );
    }

    /**
     * Tracks that leave the secondary queue unresolved because their window or the
     * cycle cap ran out (evictions: notify_evicted_secondary). Caller holds the order
     * lock on a fresh read and saves. Each track is noted at most once:
     * - state unknown: the merchant must check the dashboard for a capture;
     * - provider still reports it not completed: a calmer note on an unpaid order,
     *   and only a log entry on a paid one, where there is nothing to act on;
     * - a result nobody knows: the calmer note on both, unless the order was paid with this
     *   track, or this is the current attempt and its own checks ended with a note.
     */
    private static function notify_expired_secondary($order, array $entries) {
        if (empty($entries) || !is_object($order)) {
            return;
        }
        $paid = self::is_verified_capture($order) || (method_exists($order, 'is_paid') && $order->is_paid());
        $unverified = array();
        $not_completed = array();
        foreach ($entries as $entry) {
            $is_told = $entry['kind'] === 'unknown' && (self::is_verified_capture($order)
                ? self::is_paid_track($order, $entry['track'])
                : self::retry_cursor_matches($order, $entry['track']) && (string) Keys::read_order_meta($order, self::RECONCILE_EXHAUSTED_META) === '1');
            if ($is_told || ($entry['kind'] === 'pending' && $paid)) {
                self::log('secondary_pending_exhausted');
                continue;
            }
            if (!self::claim_track_once($order, self::SECONDARY_EXHAUSTED_NOTED_META, $entry['track'])) {
                continue;
            }
            // Tracks come from untrusted callbacks; WooCommerce renders notes through
            // wp_kses_post, so they are escaped to stay inert text.
            if ($entry['kind'] !== 'retry') {
                $not_completed[] = esc_html($entry['track']);
            } else {
                $unverified[] = esc_html($entry['track']);
            }
        }
        if (!empty($unverified)) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: comma-separated UPayments track IDs. */
                    __('SUPCheckout for UPayments could not verify a callback for another payment attempt on this order (track %s). Check the UPayments merchant dashboard for a captured payment.', 'supcheckout'),
                    implode(', ', $unverified)
                )
            );
        }
        if (!empty($not_completed)) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: comma-separated UPayments track IDs. */
                    __('UPayments still reports another payment attempt on this order (track %s) as not completed. SUPCheckout stopped checking it automatically; if the UPayments dashboard later shows it captured, review this order.', 'supcheckout'),
                    implode(', ', $not_completed)
                )
            );
        }
    }

    private static function attempt_secondary_capture($gateway, $order, $track_id, $requested_order_id, $source) {
        if (!self::basic_order_preflight($order, $gateway) && !self::is_gateway_switched_order($order, $gateway)) {
            return self::outcome('unchanged', 'local_preflight_failed');
        }
        if (self::is_refunded($order)) {
            return self::outcome('unchanged', 'refunded');
        }
        $track_id = self::parse_track_id($track_id);
        $requested_order_id = self::parse_generic_identifier($requested_order_id, 255);
        if ($track_id === null || $requested_order_id === null) {
            return self::outcome('unchanged', 'invalid_request');
        }
        if (!self::is_known_attempt($order, $requested_order_id)) {
            self::log('secondary_unknown_attempt', 'warning');
            return self::outcome('unchanged', 'unknown_attempt');
        }
        if ($source !== 'reconcile' && !self::callback_lookup_allowed($order)) {
            return self::outcome('unchanged', 'callback_rate_limited');
        }

        $verification = StatusVerifier::verify($gateway, $order, $track_id, $source, $requested_order_id);
        if (empty($verification['bound']) || !is_array($verification['transaction'])) {
            $reason = isset($verification['reason']) ? (string) $verification['reason'] : 'verification_failed';
            self::log('secondary_status_' . self::safe_code($reason), 'warning');
            // Track, provider order identity and Woo reference are checked before
            // economics, so a currency/amount mismatch is this order's transaction.
            if (!empty($verification['authenticated']) && self::is_economics_mismatch($reason)) {
                self::note_unbound_secondary($order, $track_id, $reason);
            }
            return self::outcome('unchanged', $reason);
        }
        $classification = (string) $verification['classification'];
        // Nothing is left to say about a payment that the merchant was already told to refund.
        $is_known = $classification !== ProviderResult::CAPTURED && !RenewalOrder::is_renewal($order)
            && self::is_noted_capture($order, $verification['transaction']);
        if ($is_known || self::note_unapplied_result($order, $track_id, $verification)) {
            return self::outcome('unchanged', 'secondary_not_captured');
        }
        if ($classification === ProviderResult::PENDING || $classification === ProviderResult::INDETERMINATE
            || (self::is_negative($classification) && empty($verification['terminal']))
        ) {
            // The provider can still flip a NULL/pending result (KNET cron, ~13 min), also when
            // it flags it as final, or a decline or cancellation that is not final, to CAPTURED;
            // keep it for the bounded secondary retry.
            $is_pending = self::queue_kind($verification) === 'pending' || RenewalOrder::is_renewal($order);
            $reason = $is_pending ? 'secondary_pending' : 'secondary_unknown_result';
            self::log($reason);
            return self::outcome('unchanged', $reason);
        }
        if ($classification !== ProviderResult::CAPTURED) {
            self::log('secondary_not_captured');
            return self::outcome('unchanged', 'secondary_not_captured');
        }

        $order_id = (int) $order->get_id();
        $lock_token = OrderLock::acquire($order_id);
        if ($lock_token === null) {
            return self::outcome('unchanged', 'order_lock_contention');
        }

        try {
            $fresh_order = wc_get_order($order_id);
            if (self::is_refunded($fresh_order)) {
                return self::outcome('unchanged', 'refunded');
            }
            $gateway_switched = self::is_gateway_switched_order($fresh_order, $gateway);
            if ((!$gateway_switched && !self::basic_order_preflight($fresh_order, $gateway))
                || !self::is_known_attempt($fresh_order, $requested_order_id)
            ) {
                return self::outcome('unchanged', 'fresh_order_preflight_failed');
            }
            $rebound = StatusVerifier::bind_transaction(
                $gateway,
                $fresh_order,
                $track_id,
                $verification['transaction'],
                $requested_order_id
            );
            if (empty($rebound['bound']) || (string) $rebound['classification'] !== ProviderResult::CAPTURED) {
                // An unreadable stored total (R-1) keeps its own, retryable reason, so the
                // track stays in its bounded window and is noted if that window runs out.
                $unreadable = isset($rebound['reason']) && $rebound['reason'] === 'binding_persisted_total_unreadable';
                return self::outcome('unchanged', $unreadable ? 'binding_persisted_total_unreadable' : 'binding_changed_under_lock');
            }
            $refusal = RenewalOrder::capture_refusal($fresh_order, $rebound);
            if ($refusal !== null) {
                self::note_refused_renewal($fresh_order, $rebound['transaction'], $refusal);
                return self::outcome('unchanged', $refusal);
            }
            $transaction = $rebound['transaction'];
            $payment_id = (string) $transaction['payment_id'];
            $existing_payment_id = (string) $fresh_order->get_transaction_id();
            $is_payable = !$gateway_switched && !self::is_verified_capture($fresh_order)
                && ($existing_payment_id === '' || hash_equals($existing_payment_id, $payment_id));
            $entry = self::queue_entry($track_id, $requested_order_id);
            if ($is_payable) {
                self::queue_proven_track($fresh_order, $entry);
                if (self::queue_current_attempt($fresh_order, $entry)) {
                    $fresh_order = wc_get_order($order_id);
                }
            }
            // Saved together with the capture that is recorded below.
            ChargeLookup::resolve($fresh_order, $requested_order_id);

            if ($gateway_switched) {
                self::record_unapplied_capture($fresh_order, $payment_id, 'gateway_changed');
                return self::outcome('unapplied_capture', 'gateway_changed');
            }

            if (self::is_verified_capture($fresh_order)) {
                if ($existing_payment_id !== '' && hash_equals($existing_payment_id, $payment_id)) {
                    return self::outcome('captured', 'already_verified');
                }
                self::record_unapplied_capture($fresh_order, $payment_id, 'duplicate_capture');
                return self::outcome('duplicate_capture', 'duplicate_capture');
            }

            if ($existing_payment_id !== '' && !hash_equals($existing_payment_id, $payment_id)) {
                self::record_unapplied_capture($fresh_order, $payment_id, 'duplicate_capture');
                return self::outcome('duplicate_capture', 'duplicate_capture');
            }

            if (!self::apply_captured($gateway, $fresh_order, $transaction)) {
                self::handle_capture_apply_failure($fresh_order, '');
                return self::outcome('unchanged', 'payment_complete_failed');
            }
            // The capturing track now owns the order's trusted cursor.
            Keys::update_order_meta($fresh_order, self::TRUSTED_TRACK_META, $track_id);
            Keys::update_order_meta($fresh_order, self::TRUSTED_REQUESTED_META, $requested_order_id);
            Keys::update_order_meta($fresh_order, self::PROVIDER_RESULT_META, 'CAPTURED');
            // A notification of the current attempt can have arrived while the payment was recorded.
            self::queue_other_notification(self::stored_order($order_id), $track_id, $entry);
            self::clear_reconciliation($fresh_order, $track_id);
            self::unqueue_track($fresh_order, $entry);
            self::log('secondary_captured');
            return self::outcome('captured', 'secondary_captured');
        } catch (\Throwable $e) {
            self::log('secondary_lifecycle_exception', 'warning');
            return self::outcome('unchanged', 'lifecycle_exception');
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * Nothing on the order names a track of the capture-only path before its payment is
     * recorded, so a server that stops while it is recorded would lose it. The proven track is
     * saved in the queue first, also in a full one (trim_secondary_queue()); the hourly sweep
     * resumes a queue that has no check scheduled. unqueue_track() takes it out again.
     * Runs under the order lock on a fresh read.
     */
    private static function queue_proven_track($order, array $entry) {
        $pending = self::secondary_pending($order);
        if (self::secondary_entry_in($entry, $pending)) {
            return;
        }
        $pending[] = $entry;
        Keys::update_order_meta($order, self::SECONDARY_PENDING_META, $pending);
        try {
            $order->save();
        } catch (\Throwable $e) {
            // Another plugin's hook failed. The payment is recorded all the same.
            self::log('proven_track_not_saved', 'warning');
        }
    }

    /**
     * Takes a recorded payment out of the queue. Another process can queue a track at any time,
     * so the queue is read again and nothing else is written before it. The payment also
     * leaves when another plugin refused the save with the paid status: WooCommerce has sent its
     * emails all the same, so the payment is not run a second time. save_meta_data() runs no
     * woocommerce_before_order_object_save, so a plugin that refuses every save from then on
     * does not keep it in the queue either.
     */
    private static function unqueue_track($order, array $entry) {
        $stored = self::stored_order((int) $order->get_id());
        $pending = $stored === null ? array() : self::secondary_pending($stored);
        if (!self::secondary_entry_in($entry, $pending)) {
            return;
        }
        $left = array_values(array_filter($pending, static function (array $queued) use ($entry) {
            return !self::secondary_entry_in($queued, array($entry));
        }));
        if ($left === array()) {
            Keys::delete_order_meta($stored, self::SECONDARY_PENDING_META);
            Keys::delete_order_meta($stored, self::SECONDARY_ATTEMPT_META);
        } else {
            Keys::update_order_meta($stored, self::SECONDARY_PENDING_META, $left);
        }
        $stored->save_meta_data();
    }

    /**
     * Orders with queued tracks (ReconciliationSweep).
     *
     * @return array wc_get_orders() meta_query.
     */
    public static function secondary_queue_meta_query() {
        return array(Keys::meta_exists_any(array(self::SECONDARY_PENDING_META)));
    }

    /**
     * Schedules the check of an order's queued tracks when none is scheduled: the server
     * stopped before it was, or while it ran (WP-Cron removes an event before it runs it).
     *
     * The lost check counts as a run of the queue's cycle and must be stored first. So checks
     * that are always cut off end at the cycle cap, and an order that another plugin stops from
     * being saved gets none: its payment may send its emails although it is not recorded. When
     * the paid status was refused, unqueue_track() has emptied the queue.
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public static function resume_secondary_checks($order_id) {
        // Busy: another process works on this order. The next hourly sweep comes back.
        $lock_token = OrderLock::acquire($order_id);
        if ($lock_token === null) {
            return;
        }
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order) || !method_exists($order, 'get_meta') || self::secondary_pending($order) === array()
                || self::next_scheduled(self::SECONDARY_RECONCILE_HOOK, array((int) $order_id)) !== false
            ) {
                return;
            }
            $runs = (int) Keys::read_order_meta($order, self::SECONDARY_ATTEMPT_META);
            if ($runs >= self::MAX_SECONDARY_CYCLE_RUNS) {
                self::finish_secondary_run($order, $order_id, self::secondary_pending($order), array(), $runs);
                return;
            }
            Keys::update_order_meta($order, self::SECONDARY_ATTEMPT_META, $runs + 1);
            $order->save();
            StoredObject::forget($order);
            $stored = wc_get_order($order_id);
            if (is_object($stored) && (int) Keys::read_order_meta($stored, self::SECONDARY_ATTEMPT_META) === $runs + 1) {
                self::schedule_secondary($stored, $order_id, $runs);
            }
        } catch (\Throwable $e) {
            self::log('resume_secondary_exception', 'warning');
        } finally {
            OrderLock::release($order_id, $lock_token);
        }
    }

    /**
     * Whether a track that was asked about on the capture-only path stays in its queue: nothing
     * was recorded or noted, and UPayments has not said that it is no payment. Its runs are
     * limited, and the merchant gets a note when they are used up.
     */
    private static function is_secondary_open($outcome) {
        $reason = is_array($outcome) && isset($outcome['reason']) ? (string) $outcome['reason'] : '';
        return self::is_secondary_retryable($outcome) || CredentialRecheck::is_blocked($outcome)
            || strpos($reason, 'unexpected_http_') === 0
            || in_array($reason, array('local_preflight_failed', 'unknown_attempt', 'status_url_invalid'), true);
    }

    private static function is_secondary_retryable($outcome) {
        $reason = is_array($outcome) && isset($outcome['reason']) ? (string) $outcome['reason'] : '';
        // A verified capture that WooCommerce could not record (a failing or throwing
        // payment_complete hook) is retried like a transient lookup failure.
        // A bound result that is not final is retried too; reconcile_secondary() caps each
        // queued track at MAX_RECONCILE_ATTEMPTS runs (and a cycle at
        // MAX_SECONDARY_CYCLE_RUNS), then notes the merchant once per track.
        return $reason === 'order_lock_contention'
            || $reason === 'secondary_pending'
            || $reason === 'secondary_unknown_result'
            || $reason === 'renewal_not_final'
            || $reason === 'payment_complete_failed'
            || $reason === 'binding_changed_under_lock'
            || $reason === 'fresh_order_preflight_failed'
            || $reason === 'lifecycle_exception'
            || self::is_retryable_verification_reason($reason);
    }

    private static function secondary_pending($order) {
        $raw = Keys::read_order_meta($order, self::SECONDARY_PENDING_META);
        $pending = array();
        if (!is_array($raw)) {
            return $pending;
        }
        foreach ($raw as $entry) {
            if (is_array($entry) && isset($entry['track'], $entry['requested'])
                && self::parse_track_id($entry['track']) !== null
                && self::parse_generic_identifier($entry['requested'], 255) !== null
            ) {
                // Entries written before per-entry state existed start a fresh window.
                $runs = isset($entry['runs']) && is_int($entry['runs']) ? $entry['runs'] : 0;
                $pending[] = array(
                    'track' => (string) $entry['track'],
                    'requested' => (string) $entry['requested'],
                    'runs' => max(0, min($runs, self::MAX_RECONCILE_ATTEMPTS)),
                    'kind' => isset($entry['kind']) && in_array($entry['kind'], array('pending', 'unknown'), true) ? $entry['kind'] : 'retry',
                );
            }
        }
        return $pending;
    }

    /**
     * This transaction already has a final result, and the provider's answer is older than
     * it (a lookup that was in flight): keep the stored result and start no re-checks. A
     * stored capture is only seen here when WooCommerce could not record it yet; it keeps
     * the retries it has left.
     *
     * @return array{state:string,reason:string}
     */
    private static function keep_final_result($order, $track_id) {
        self::log('final_result_kept');
        switch (ProviderResult::classify(Keys::read_order_meta($order, self::PROVIDER_RESULT_META))) {
            case ProviderResult::CAPTURED:
                self::schedule_reconciliation($order, 'capture_apply_failed', $track_id);
                return self::outcome('unchanged', 'final_result_kept');
            case ProviderResult::FAILED:
                return self::outcome('failed', 'final_result_kept');
            case ProviderResult::CANCELLED:
                return self::outcome('cancelled', 'final_result_kept');
            default:
                return self::outcome('unchanged', 'final_result_kept');
        }
    }

    /**
     * A new Charge attempt is about to replace this trusted cursor. The earlier attempt
     * may still capture, so its track moves to the bounded capture-only queue, unless
     * UPayments has already said for good that it never will. A stored result that money has
     * moved otherwise is noted here, so it takes no place in the queue.
     */
    private static function enqueue_replaced_attempt($order, $track_id, $requested_order_id, $recording = null) {
        if (self::stored_result_is_settled($order)) {
            return;
        }
        $result = Keys::read_order_meta($order, self::PROVIDER_RESULT_META);
        $stored = array(
            'bound' => true,
            'terminal' => self::stored_result_is_final($order),
            'classification' => ProviderResult::classify($result),
            'transaction' => array('result' => $result === 'NULL' || $result === '' ? null : $result),
        );
        if (!self::note_unapplied_result($order, $track_id, $stored)) {
            self::enqueue_secondary($order, $track_id, $requested_order_id, self::queue_kind($stored), $recording);
        }
    }

    /**
     * A payment of an earlier attempt is about to be recorded and takes over the cursors. The
     * customer may have paid the current attempt too, so its tracks go to the queue first.
     * Runs under the order lock.
     *
     * @param object $order     Order.
     * @param array  $recording The queue entry of the payment.
     * @return bool Whether the queue changed. It was saved on another copy of the order.
     */
    private static function queue_current_attempt($order, array $recording) {
        $trusted = self::parse_track_id(Keys::read_order_meta($order, self::TRUSTED_TRACK_META));
        $has_trusted = $trusted !== null && !hash_equals($recording['track'], $trusted);
        if ($has_trusted) {
            try {
                self::enqueue_replaced_attempt($order, $trusted, Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META), $recording);
            } catch (\Throwable $e) {
                // Another plugin's hook failed. The payment is recorded all the same.
                self::log('current_attempt_not_queued', 'warning');
            }
        }
        return self::queue_other_notification($order, $recording['track'], $recording) || $has_trusted;
    }

    /**
     * Moves the track of a kept notification to the capture-only queue, before something else
     * takes its place or its cursor is deleted. UPayments gave no answer about it, so it can
     * be a second real payment, which the merchant must hear about. Nothing is recorded on a
     * refunded order, so nothing is queued for it.
     *
     * @param object      $order         Order.
     * @param string|null $settled_track The track that is being settled, which needs no check.
     * @param array|null  $recording     The queue entry whose payment is being recorded.
     * @return bool Whether there was such a track.
     */
    private static function queue_other_notification($order, $settled_track, $recording = null) {
        $track_id = is_object($order) ? self::parse_track_id(Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META)) : null;
        if ($track_id === null || $track_id === $settled_track || self::is_refunded($order)
            || (self::is_verified_capture($order) && self::is_paid_track($order, $track_id))
        ) {
            return false;
        }
        $requested = self::parse_generic_identifier(Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META), 255);
        // A server that stopped between the two rows: only one of the current attempt is kept.
        $requested = $requested === null ? Keys::read_order_meta($order, 'UPayments_order_id') : $requested;
        try {
            self::enqueue_secondary($order, $track_id, $requested, 'retry', $recording);
        } catch (\Throwable $e) {
            // Another plugin's hook failed. What the caller records is recorded all the same.
            self::log('notification_not_queued', 'warning');
        }
        return true;
    }

    /** The order as it is stored now, or null when it was deleted: another process may have changed it meanwhile. */
    private static function stored_order($order_id) {
        StoredObject::forget_order($order_id);
        $stored = wc_get_order($order_id);
        return is_object($stored) ? $stored : null;
    }

    private static function is_paid_track($order, $track_id) {
        foreach (array('UPayments_TrackID', self::TRUSTED_TRACK_META) as $key) {
            $paid_track = Keys::read_order_meta($order, $key);
            if (is_string($paid_track) && $paid_track !== '' && hash_equals($paid_track, $track_id)) {
                return true;
            }
        }
        return false;
    }

    private static function enqueue_secondary($order, $track_id, $requested_order_id, $kind = 'retry', $recording = null) {
        try {
            self::store_secondary($order, $track_id, $requested_order_id, $kind, $recording);
        } catch (\Throwable $e) {
            // Another plugin's hook failed. Nothing else may name this track, so once more.
            self::log('secondary_not_queued', 'warning');
            self::store_secondary($order, $track_id, $requested_order_id, $kind, $recording);
        }
    }

    private static function store_secondary($order, $track_id, $requested_order_id, $kind, $recording) {
        $track_id = self::parse_track_id($track_id);
        $requested_order_id = self::parse_generic_identifier($requested_order_id, 255);
        if ($track_id === null || $requested_order_id === null
            || !is_object($order) || !method_exists($order, 'get_id') || !method_exists($order, 'update_meta_data')
            || !self::is_known_attempt($order, $requested_order_id)
        ) {
            return;
        }
        // Read-modify-write on a fresh read under the order lock, so concurrent
        // callbacks never overwrite each other's queued tracks. A busy lock still
        // writes the fresh read: no worse than the unlocked path.
        $order_id = (int) $order->get_id();
        $lock_token = OrderLock::acquire($order_id);
        try {
            $order = wc_get_order($order_id);
            if (!is_object($order)) {
                return;
            }
            $pending = self::secondary_pending($order);
            if (self::secondary_entry_in(array('track' => $track_id, 'requested' => $requested_order_id), $pending)) {
                self::schedule_secondary($order, $order_id, (int) Keys::read_order_meta($order, self::SECONDARY_ATTEMPT_META));
                return;
            }
            $pending[] = self::queue_entry($track_id, $requested_order_id, $kind);
            list($pending, $evicted) = self::trim_secondary_queue($pending, $recording);
            self::notify_evicted_secondary($order, $evicted);
            Keys::update_order_meta($order, self::SECONDARY_PENDING_META, $pending);
            $order->save();
            self::schedule_secondary($order, $order_id, (int) Keys::read_order_meta($order, self::SECONDARY_ATTEMPT_META));
        } finally {
            if ($lock_token !== null) {
                OrderLock::release($order_id, $lock_token);
            }
        }
    }

    private static function schedule_secondary($order, $order_id, $attempt) {
        $args = array((int) $order_id);
        if ((int) $order_id <= 0 || self::next_scheduled(self::SECONDARY_RECONCILE_HOOK, $args) !== false) {
            return;
        }
        $delays = array(60, 120, 240, 480);
        $delay = $delays[max(0, min((int) $attempt, count($delays) - 1))];
        if (wp_schedule_single_event(time() + $delay, Keys::cron_hook(self::SECONDARY_RECONCILE_HOOK), $args) === false) {
            self::log('secondary_schedule_failed', 'warning');
            // Nothing re-checks the queued track now; tell the merchant once, like the primary path.
            if (is_object($order) && method_exists($order, 'get_meta') && method_exists($order, 'update_meta_data')) {
                self::note_reconciliation_unschedulable($order);
            }
        }
    }

    /**
     * Claims $track_id in the per-track list $meta_key on $order. The caller writes
     * the note only when the claim succeeds, so each track is noted once.
     *
     * @return bool True when this call claimed the track and must write the note.
     */
    private static function claim_track_once($order, $meta_key, $track_id) {
        if (!is_object($order) || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data') || !method_exists($order, 'add_order_note')) {
            return false;
        }
        $noted = self::claimed_tracks($order, $meta_key);
        if (in_array((string) $track_id, $noted, true)) {
            return false;
        }
        $noted[] = (string) $track_id;
        $noted = array_slice($noted, -self::MAX_SECONDARY_NOTED);
        if (strpos($meta_key, '_supcheckout_') === 0) {
            $order->update_meta_data($meta_key, $noted);
        } else {
            Keys::update_order_meta($order, $meta_key, $noted);
        }
        return true;
    }

    /** @return array<int, string> The tracks in the per-track list $meta_key. */
    private static function claimed_tracks($order, $meta_key) {
        // _supcheckout_* names are already canonical; legacy names go through Keys.
        $noted = strpos($meta_key, '_supcheckout_') === 0 ? $order->get_meta($meta_key) : Keys::read_order_meta($order, $meta_key);
        return is_array($noted) ? array_values(array_filter($noted, 'is_string')) : array();
    }

    /**
     * Adds $message once per track. The claim is taken on a fresh read under the
     * order lock (a fresh read without it when another worker holds the lock), so a
     * webhook and a browser return holding stale order objects cannot both note it.
     * Callers must not hold the order lock.
     */
    private static function note_track_once($order, $meta_key, $track_id, $message) {
        if (!is_object($order) || !method_exists($order, 'get_id')) {
            return;
        }
        $order_id = (int) $order->get_id();
        $lock_token = OrderLock::acquire($order_id);
        try {
            $target = wc_get_order($order_id);
            if (self::claim_track_once($target, $meta_key, $track_id)) {
                $target->add_order_note($message);
                $target->save();
            }
        } finally {
            if ($lock_token !== null) {
                OrderLock::release($order_id, $lock_token);
            }
        }
    }

    /**
     * An authenticated transaction that bound on identity but not on amount or currency.
     * binding_total_filtered (StatusVerifier, review M-2) is an amount the order total
     * filter hides, not a changed order, so it gets its own wording.
     */
    private static function is_economics_mismatch($reason) {
        return $reason === 'binding_amount' || $reason === 'binding_currency' || $reason === 'binding_total_filtered';
    }

    private static function note_unbound_secondary($order, $track_id, $reason) {
        if ($reason === 'binding_total_filtered') {
            /* translators: %s: UPayments track ID. */
            $message = __('UPayments reported a transaction for another payment attempt on this order (track %s), but a plugin changes the order total WooCommerce reports, so SUPCheckout could not confirm the payment amount and did not apply it. Review the order against the UPayments merchant dashboard.', 'supcheckout');
        } else {
            /* translators: %s: UPayments track ID. */
            $message = __('UPayments reported a transaction for another payment attempt on this order (track %s) whose amount or currency no longer matches the order. SUPCheckout did not apply it. Review it in the UPayments merchant dashboard.', 'supcheckout');
        }
        self::note_track_once($order, self::SECONDARY_NOTED_META, $track_id, sprintf($message, esc_html((string) $track_id)));
    }

    /**
     * Settles an is_unapplied_result() answer for a track that is not the current one any more, or
     * on an order of another gateway. Private note, once per track, unless the order names the
     * payment already. The caller may hold the order lock. Not for a renewal order, see
     * RenewalSettlement.
     *
     * @return bool Whether it was such an answer.
     */
    private static function note_unapplied_result($order, $track_id, array $verification) {
        if (!self::is_unapplied_result($verification) || RenewalOrder::is_renewal($order)) {
            return false;
        }
        $stored = self::stored_order((int) $order->get_id());
        if ($stored === null || self::is_refunded($stored) || self::is_noted_capture($stored, $verification['transaction'])
            || (self::is_verified_capture($stored) && self::is_paid_track($stored, $track_id))
        ) {
            return true;
        }
        self::log('secondary_unapplied_result', 'warning');
        $result = $verification['transaction']['result'];
        $message = ProviderResult::is_refund($result) ? self::refund_message($track_id) : sprintf(
            /* translators: 1: UPayments track ID. 2: UPayments payment result, for example Partially Captured. */
            __('UPayments reports a final result for another payment attempt on this order (track %1$s): %2$s. SUPCheckout does not apply it automatically and left the order unchanged. Review it in the UPayments merchant dashboard.', 'supcheckout'),
            esc_html((string) $track_id),
            esc_html((string) $result)
        );
        self::note_track_once($stored, self::SECONDARY_NOTED_META, $track_id, $message);
        return true;
    }

    /** Whether the merchant was already told to refund this payment (record_unapplied_capture()). */
    private static function is_noted_capture($order, array $transaction) {
        $payment_id = isset($transaction['payment_id']) && is_scalar($transaction['payment_id']) ? (string) $transaction['payment_id'] : '';
        return $payment_id !== '' && in_array($payment_id, self::claimed_tracks($order, self::UNAPPLIED_CAPTURES_META), true);
    }

    private static function refund_message($track_id) {
        return sprintf(
            /* translators: %s: UPayments track ID. */
            __('UPayments reports this payment (track %s) as refunded, but SUPCheckout never recorded it as paid. SUPCheckout left the order status unchanged and stopped checking this payment. Review it in the UPayments merchant dashboard.', 'supcheckout'),
            // WooCommerce renders notes through wp_kses_post; keep the track inert text.
            esc_html((string) $track_id)
        );
    }

    /**
     * The current attempt's own transaction did not bind on amount or currency, so
     * the order stays unpaid. Private note, once per track (shared with the secondary
     * path); names only the track and which value did not match, or that a plugin
     * filters the order total (no amounts, secrets or customer data).
     */
    private static function note_unbound_current($order, $track_id, $reason) {
        if ($reason === 'binding_total_filtered') {
            /* translators: %s: UPayments track ID. */
            $message = __('UPayments reported a transaction for this order (track %s), but a plugin changes the order total WooCommerce reports, so SUPCheckout could not confirm the payment amount and did not mark the order paid. Review the order against the UPayments merchant dashboard before fulfilling it or refunding the payment.', 'supcheckout');
        } elseif ($reason === 'binding_currency') {
            /* translators: %s: UPayments track ID. */
            $message = __('UPayments reported a transaction for this order (track %s) whose currency does not match the order currency. SUPCheckout did not mark the order paid. Check it in the UPayments merchant dashboard; if it shows as captured, review this order before fulfilling it or refunding the payment.', 'supcheckout');
        } else {
            /* translators: %s: UPayments track ID. */
            $message = __('UPayments reported a transaction for this order (track %s) whose amount does not match the order total. SUPCheckout did not mark the order paid. Check it in the UPayments merchant dashboard; if it shows as captured, review this order before fulfilling it or refunding the payment.', 'supcheckout');
        }
        // Tracks come from callbacks; escaped so the note stays inert text.
        self::note_track_once($order, self::SECONDARY_NOTED_META, $track_id, sprintf($message, esc_html((string) $track_id)));
    }

    private static function outcome_captured($outcome) {
        return is_array($outcome) && isset($outcome['state']) && $outcome['state'] === 'captured';
    }

    private static function verification_refused($reason) {
        return array(
            'authenticated' => false,
            'bound' => false,
            'transaction' => null,
            'reason' => (string) $reason,
        );
    }

    private static function prior_attempts($order) {
        $prior = Keys::read_order_meta($order, self::PRIOR_REQUESTED_META);
        return is_array($prior) ? array_values(array_filter($prior, 'is_string')) : array();
    }

    private static function is_prior_attempt($order, $requested_order_id) {
        if (!is_string($requested_order_id) || $requested_order_id === '') {
            return false;
        }
        foreach (self::prior_attempts($order) as $prior) {
            if ($prior !== '' && hash_equals($prior, $requested_order_id)) {
                return true;
            }
        }
        return false;
    }

    private static function is_known_attempt($order, $requested_order_id) {
        $current = Keys::read_order_meta($order, 'UPayments_order_id');
        if (is_string($current) && $current !== '' && is_string($requested_order_id)
            && hash_equals($current, $requested_order_id)
        ) {
            return true;
        }
        return self::is_prior_attempt($order, $requested_order_id);
    }

    /**
     * Per-order throttle for callback-triggered provider lookups. Approximate
     * under concurrency by design: the global StatusRateGate stays authoritative.
     */
    private static function callback_lookup_allowed($order) {
        if (!is_object($order) || !method_exists($order, 'update_meta_data') || !method_exists($order, 'save')) {
            return false;
        }
        $bucket = gmdate('YmdHi');
        $count = 0;
        $raw = Keys::read_order_meta($order, self::CALLBACK_LOOKUP_META);
        if (is_string($raw) && preg_match('/^([0-9]{12}):([0-9]{1,4})$/', $raw, $m) && $m[1] === $bucket) {
            $count = (int) $m[2];
        }
        if ($count >= self::CALLBACK_LOOKUPS_PER_MINUTE) {
            self::log('callback_lookup_throttled', 'warning');
            return false;
        }
        Keys::update_order_meta($order, self::CALLBACK_LOOKUP_META, $bucket . ':' . ($count + 1));
        $order->save();
        return true;
    }

    /**
     * An authenticated CAPTURED could not be recorded by WooCommerce. Retry
     * through bounded reconciliation and tell the merchant once.
     */
    private static function handle_capture_apply_failure($order, $track_id) {
        if (!is_object($order) || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data')) {
            return;
        }
        if ($track_id !== '') {
            self::schedule_reconciliation($order, 'capture_apply_failed', $track_id);
        }
        if ((string) Keys::read_order_meta($order, self::CAPTURE_APPLY_FAILED_META) === '1') {
            return;
        }
        Keys::update_order_meta($order, self::CAPTURE_APPLY_FAILED_META, 1);
        if (method_exists($order, 'add_order_note')) {
            $order->add_order_note(
                __('UPayments confirmed a captured payment for this order, but WooCommerce could not record it. SUPCheckout for UPayments will retry; if the order stays unpaid, review it manually.', 'supcheckout')
            );
        }
        $order->save();
    }

    /**
     * The order is no longer a UPayments order, but it still carries the provider
     * identity of a Charge attempt that can be paid until its link expires.
     */
    private static function is_gateway_switched_order($order, $gateway) {
        if (!is_object($order)
            || !method_exists($order, 'get_id')
            || !method_exists($order, 'get_payment_method')
            || !method_exists($order, 'get_meta')
            || !is_object($gateway)
            || Keys::is_our_gateway((string) $order->get_payment_method())
        ) {
            return false;
        }
        $requested = Keys::read_order_meta($order, 'UPayments_order_id');
        return is_string($requested) && $requested !== '';
    }

    /**
     * @param mixed $verification StatusVerifier::verify() result.
     * @return string|null Payment ID of an authenticated CAPTURED result.
     */
    private static function verified_capture_payment_id($verification) {
        if (!is_array($verification)
            || !isset($verification['classification'], $verification['transaction'])
            || $verification['classification'] !== ProviderResult::CAPTURED
            || !is_array($verification['transaction'])
        ) {
            return null;
        }
        $payment_id = isset($verification['transaction']['payment_id']) ? $verification['transaction']['payment_id'] : null;
        return is_scalar($payment_id) && (string) $payment_id !== '' ? self::parse_generic_identifier((string) $payment_id, 255) : null;
    }

    /**
     * What is left of a capture that RenewalOrder::capture_refusal() refused: the track to ask
     * about again, or the ID of the payment that belongs to another order.
     */
    private static function note_refused_renewal($order, array $transaction, $refusal) {
        if ($refusal === 'renewal_other_payment') {
            self::record_unapplied_capture($order, (string) $transaction['payment_id'], $refusal);
            return;
        }
        RenewalOrder::keep_track($order, (string) $transaction['track_id']);
    }

    /**
     * Record an authenticated capture that SUPCheckout must not apply, once per
     * payment ID, and tell the merchant how to resolve it.
     */
    private static function record_unapplied_capture($order, $payment_id, $reason) {
        $recorded = Keys::read_order_meta($order, self::UNAPPLIED_CAPTURES_META);
        $recorded = is_array($recorded) ? array_values(array_filter($recorded, 'is_string')) : array();
        if (in_array($payment_id, $recorded, true)) {
            return;
        }
        $recorded[] = $payment_id;
        Keys::update_order_meta($order, self::UNAPPLIED_CAPTURES_META, $recorded);
        if (method_exists($order, 'add_order_note')) {
            if ($reason === 'gateway_changed') {
                /* translators: %s: UPayments payment ID. */
                $message = __('UPayments captured a payment (payment ID %s) for this order after its payment method was changed. SUPCheckout did not mark the order paid. Check whether the customer also paid another way, and refund in the UPayments merchant dashboard if so.', 'supcheckout');
            } elseif ($reason === 'renewal_other_payment') {
                /* translators: %s: UPayments payment ID. */
                $message = __('UPayments captured a payment (payment ID %s) for this renewal order, but another order already has this payment. SUPCheckout did not mark this renewal order paid. Compare both orders with the UPayments merchant dashboard.', 'supcheckout');
            } else {
                /* translators: %s: UPayments payment ID of the extra capture. */
                $message = __('UPayments captured an additional payment (payment ID %s) for this already-paid order. The customer may have been charged twice. Refund it in the UPayments merchant dashboard; SUPCheckout does not refund automatically.', 'supcheckout');
            }
            $order->add_order_note(sprintf($message, $payment_id));
        }
        $order->save();
        self::log('unapplied_capture_' . self::safe_code($reason), 'warning');
    }

    private static function apply_captured($gateway, $order, array $transaction) {
        if (!is_object($order)
            || !method_exists($order, 'get_id')
            || !method_exists($order, 'get_transaction_id')
            || !method_exists($order, 'is_paid')
            || !method_exists($order, 'get_meta')
            || !method_exists($order, 'update_meta_data')
            || !method_exists($order, 'delete_meta_data')
            || !method_exists($order, 'save')
        ) {
            return false;
        }

        $payment_id = isset($transaction['payment_id']) && is_scalar($transaction['payment_id'])
            ? (string) $transaction['payment_id']
            : '';
        if ($payment_id === '') {
            return false;
        }

        if (self::is_refunded($order) || self::is_verified_capture($order)) {
            return false;
        }

        $existing_transaction_id = (string) $order->get_transaction_id();
        if ($existing_transaction_id !== '' && !hash_equals($existing_transaction_id, $payment_id)) {
            self::log('transaction_id_conflict', 'warning');
            return false;
        }

        $legacy_capture_meta = array(
            'UPayments_Result' => 'CAPTURED',
            'UPayments_PaymentID' => $payment_id,
            'UPayments_TrackID' => (string) $transaction['track_id'],
            'UPayments_Ref' => (string) $transaction['reference'],
        );
        // The payment method title is left alone: WooCommerce already stored the
        // merchant-configured (and WPML/WCML-translated) title at checkout.
        if (isset($transaction['payment_type']) && is_scalar($transaction['payment_type'])) {
            $legacy_capture_meta['UPayments_payment_type'] = (string) $transaction['payment_type'];
        }

        $already_paid = (bool) $order->is_paid();
        $was_closed_renewal = RenewalOrder::is_closed($order);
        $legacy_capture_snapshot = array();
        $captured_attempt = isset($transaction['merchant_requested_order_id']) ? $transaction['merchant_requested_order_id'] : null;
        AttemptPlan::apply($order, $captured_attempt);

        if ($already_paid) {
            if ($existing_transaction_id === '' && method_exists($order, 'set_transaction_id')) {
                $order->set_transaction_id($payment_id);
            }
        } else {
            if (!method_exists($order, 'payment_complete')) {
                return false;
            }

            // WooCommerce saves the order and fires payment-completion/status hooks
            // inside payment_complete(). Stage legacy provider metadata first so
            // those hooks observe the authenticated provider result. Do not stage
            // Simplix verified-capture truth until the Woo paid-state postcondition
            // succeeds. If completion fails or throws, restore the exact prior
            // legacy metadata so false CAPTURED evidence cannot survive durably.
            foreach ($legacy_capture_meta as $legacy_key => $value) {
                // Snapshot and restore exactly the names being written (Keys::write_keys():
                // the legacy name before the takeover window, both names inside it).
                foreach (Keys::write_keys($legacy_key) as $key) {
                    $exists = method_exists($order, 'meta_exists')
                        ? (bool) $order->meta_exists($key)
                        : (string) $order->get_meta($key) !== '';
                    $legacy_capture_snapshot[$key] = array(
                        'exists' => $exists,
                        'value' => $exists ? $order->get_meta($key) : null,
                    );
                    $order->update_meta_data($key, $value);
                }
            }

            $force_completed = method_exists($gateway, 'getIsOrderComplete') && $gateway->getIsOrderComplete();
            $filter = null;
            if ($force_completed) {
                $target_order_id = (int) $order->get_id();
                $filter = function ($status, $order_id) use ($target_order_id) {
                    return ((int) $order_id === $target_order_id) ? 'completed' : $status;
                };
                add_filter('woocommerce_payment_complete_order_status', $filter, PHP_INT_MAX, 3);
            }

            try {
                $order->payment_complete($payment_id);
            } catch (\Throwable $e) {
                foreach ($legacy_capture_snapshot as $key => $snapshot) {
                    if (!empty($snapshot['exists'])) {
                        $order->update_meta_data($key, $snapshot['value']);
                    } else {
                        $order->delete_meta_data($key);
                    }
                }
                $order->save();
                throw $e;
            } finally {
                if ($filter !== null) {
                    remove_filter('woocommerce_payment_complete_order_status', $filter, PHP_INT_MAX);
                }
            }
        }

        $transaction_after = (string) $order->get_transaction_id();
        $paid_after = (bool) $order->is_paid();
        if (!$paid_after || $transaction_after !== $payment_id) {
            if (!$already_paid) {
                foreach ($legacy_capture_snapshot as $key => $snapshot) {
                    if (!empty($snapshot['exists'])) {
                        $order->update_meta_data($key, $snapshot['value']);
                    } else {
                        $order->delete_meta_data($key);
                    }
                }
                $order->save();
            }
            self::log('payment_complete_postcondition_failed', 'warning');
            return false;
        }

        // Re-assert canonical legacy metadata after completion hooks, then persist
        // Simplix payment truth only after Woo confirms paid state + transaction ID.
        foreach ($legacy_capture_meta as $key => $value) {
            Keys::update_order_meta($order, $key, $value);
        }
        Keys::update_order_meta($order, '_upay_verified_capture', 1);
        Keys::update_order_meta($order, 'UPayments_webhook_triggered', 1);
        Keys::update_order_meta($order, self::PUBLIC_STATUS_META, 'completed');
        Keys::delete_order_meta($order, self::CAPTURE_APPLY_FAILED_META);
        AttemptPlan::forget($order);
        $asks_for_card = RenewalCardCapture::stamp($order, $transaction);
        $order->save();
        if ($was_closed_renewal) {
            $order->add_order_note(__('UPayments took this automatic renewal payment although the order was already failed or cancelled, so the order is now paid. Check whether the customer also paid another way, and refund one of the payments if so.', 'supcheckout'));
        }
        if ($asks_for_card) {
            RenewalCardCapture::queue_first($order);
        }
        return true;
    }

    /**
     * A bound negative result. The order is failed or cancelled at once, so the customer
     * can pay again. Only a final result ends the re-checks: any other one can still
     * become CAPTURED, and UPayments does not resend a webhook that was lost.
     *
     * Only a final cancellation cancels the WooCommerce order. One that can still become
     * CAPTURED fails it: the customer can pay a failed order again, and the hourly sweep
     * still covers it, neither of which holds for a cancelled one. (payment_complete()
     * accepts both, and WooCommerce's _order_stock_reduced flag protects stock on both, so
     * those are not the reason.) What the customer sees stays "cancelled".
     *
     * @param object $order           Fresh order, under the order lock.
     * @param string $track_id        The attempt's trusted track.
     * @param string $classification  ProviderResult::FAILED or ProviderResult::CANCELLED.
     * @param string $provider_result Exact provider result.
     * @param bool   $is_final        Whether UPayments flagged the result as final.
     * @return array Lifecycle outcome.
     */
    private static function settle_negative($order, $track_id, $classification, $provider_result, $is_final) {
        if (!$is_final && RenewalOrder::is_waiting($order)) {
            // The saved card was charged without the customer, so nobody waits for an answer.
            // RenewalSettlement asks again; the order stays as it is until the result is final.
            $order->save();
            self::clear_reconciliation($order, $track_id);
            return self::outcome('unchanged', 'renewal_not_final');
        }
        $shown = $classification === ProviderResult::CANCELLED ? 'cancelled' : 'failed';
        // An order that is already cancelled stays cancelled when the customer cancels.
        $target = $is_final || (string) $order->get_status() === $shown ? $shown : 'failed';
        $seen_before = (string) $order->get_meta(self::NEGATIVE_SINCE_META) !== '';
        if (!$is_final && !$seen_before) {
            $order->update_meta_data(self::NEGATIVE_SINCE_META, time());
        }
        if ($seen_before && (string) $order->get_status() !== 'failed') {
            // The decline was already applied and the order has been moved on since
            // (cancelled, on hold, or pending for a new payment): leave its status alone.
            // A repeated callback still shows the customer the state the order already has.
            $applied = (string) $order->get_status() === $target;
            $order->save();
        } else {
            $applied = self::apply_terminal($order, $target, $provider_result, $is_final, $shown);
        }

        if ($is_final) {
            self::park_from_sweep($order, $track_id);
        }
        if ($is_final || (method_exists($order, 'is_paid') && $order->is_paid())) {
            self::clear_reconciliation($order, $track_id);
        } else {
            self::recheck_trusted_cursor($order, self::NEGATIVE_RECHECK_REASON, $track_id);
        }
        return self::outcome($applied ? $shown : 'unchanged', $applied ? 'provider_' . $shown : 'terminal_transition_blocked');
    }

    /**
     * A final refund of a payment this order never recorded. There is nothing left to
     * check and no safe status to choose, so the order keeps its status, leaves the
     * re-checks and the sweep, and the merchant is told once.
     *
     * @return array{state:string,reason:string}
     */
    private static function settle_refund($order, $track_id, array $transaction) {
        // Before the saves: when one fails, the note is written a second time rather than never.
        if (!self::is_noted_capture($order, $transaction) && self::claim_track_once($order, self::SECONDARY_NOTED_META, $track_id)) {
            $order->add_order_note(self::refund_message($track_id));
        }
        self::park_from_sweep($order, $track_id);
        self::clear_reconciliation($order, $track_id);
        self::log('provider_refunded', 'warning');
        return self::outcome('unchanged', 'provider_refunded');
    }

    private static function apply_terminal($order, $target_status, $provider_result, $is_final, $public_status) {
        if (self::is_verified_capture($order) || self::is_refunded($order)) {
            return false;
        }
        if (method_exists($order, 'is_paid') && $order->is_paid()) {
            self::log('terminal_ignored_for_paid_order', 'warning');
            return false;
        }
        if ($target_status !== 'failed' && $target_status !== 'cancelled') {
            return false;
        }

        Keys::update_order_meta($order, 'UPayments_Result', (string) $provider_result);
        Keys::update_order_meta($order, self::PUBLIC_STATUS_META, $public_status);
        if ((string) $order->get_status() !== $target_status) {
            if (!$is_final && $public_status === 'cancelled') {
                $note = __('UPayments reports this payment as cancelled. The result is not final, so the order is marked as failed and SUPCheckout checks it again for a limited time.', 'supcheckout');
            } elseif (!$is_final) {
                $note = __('UPayments reports this payment as not completed. The result is not final, so SUPCheckout checks it again for a limited time.', 'supcheckout');
            } elseif ($target_status === 'failed') {
                $note = __('UPayments authenticated payment result is terminal failure.', 'supcheckout');
            } else {
                $note = __('UPayments authenticated payment result is cancelled.', 'supcheckout');
            }
            $order->update_status($target_status, $note);
        } else {
            $order->save();
        }

        return (string) $order->get_status() === $target_status;
    }

    /**
     * Schedules the next re-check of a track whose trusted cursor has just been saved. Only now
     * its unverified cursor leaves the order, in the save that counts the re-check, or in one
     * of its own when nothing new is scheduled.
     */
    private static function recheck_trusted_cursor($order, $reason, $track_id) {
        $has_unverified = false;
        foreach (array(self::UNVERIFIED_TRACK_META, self::UNVERIFIED_REQUESTED_META) as $key) {
            $has_unverified = $has_unverified || Keys::read_order_meta($order, $key) !== '';
            Keys::delete_order_meta($order, $key);
        }
        $is_waiting = self::has_scheduled_reconciliation((int) $order->get_id());
        $is_saved = self::schedule_reconciliation($order, $reason, $track_id) && !$is_waiting;
        if ($has_unverified && !$is_saved) {
            $order->save();
        }
    }

    private static function schedule_reconciliation($order, $reason, $track_id) {
        if (!is_object($order) || !method_exists($order, 'get_id') || !method_exists($order, 'get_meta')) {
            return false;
        }
        if (self::is_verified_capture($order) || self::is_refunded($order)) {
            return false;
        }

        $track_id = self::parse_track_id($track_id);
        $order_id = (int) $order->get_id();
        if ($order_id <= 0 || $track_id === null || !self::retry_cursor_matches($order, $track_id)) {
            return false;
        }

        $args = array($order_id);
        if (self::next_scheduled(self::RECONCILE_HOOK, $args) !== false) {
            return true;
        }

        $attempt = (int) Keys::read_order_meta($order, self::RECONCILE_ATTEMPT_META);
        // A re-check the local rate gate refused asked UPayments nothing, so its attempt is
        // still unused. Not twice in a row, so a gate that stays full still ends the re-checks.
        $unused = $reason === 'status_rate_limited' && $attempt > 0
            && Keys::read_order_meta($order, self::RECONCILE_REASON_META) !== self::RECHECK_REFUSED_REASON
            && (string) Keys::read_order_meta($order, self::RECONCILE_EXHAUSTED_META) !== '1';
        if ($unused) {
            $attempt = min($attempt, self::MAX_RECONCILE_ATTEMPTS) - 1;
            $reason = self::RECHECK_REFUSED_REASON;
        }
        if ($attempt >= self::MAX_RECONCILE_ATTEMPTS) {
            self::mark_reconciliation_exhausted($order, $reason);
            return false;
        }

        $delays = array(60, 120, 240, 480);
        $delay = $delays[$attempt];
        $next_attempt = $attempt + 1;

        // Schedule first: an attempt is consumed only once WP-Cron has accepted it.
        $scheduled = wp_schedule_single_event(time() + $delay, Keys::cron_hook(self::RECONCILE_HOOK), $args);
        if ($scheduled === false) {
            self::log('reconcile_schedule_failed', 'warning');
            self::note_reconciliation_unschedulable($order);
            return false;
        }
        try {
            Keys::update_order_meta($order, self::RECONCILE_ATTEMPT_META, $next_attempt);
            Keys::update_order_meta($order, self::RECONCILE_REASON_META, self::safe_code($reason));
            $order->save();
        } catch (\Throwable $e) {
            // An attempt that cannot be counted must not stay scheduled, or every run
            // would schedule the next one without ever reaching MAX_RECONCILE_ATTEMPTS.
            // This removes every reconcile event of this order; none existed before this
            // call (checked above), so normally that is only the one just scheduled.
            self::unschedule_reconciliation($order);
            throw $e;
        }
        return true;
    }

    /**
     * WP-Cron refused the event (a pre_schedule_event filter or a failed cron option
     * write). Without it nothing re-checks the payment, so the merchant is told once.
     * The primary and the capture-only check share the flag (review M-4): the note
     * names neither path, so an order gets it once, whichever is refused first.
     */
    private static function note_reconciliation_unschedulable($order) {
        if ((string) $order->get_meta(self::RECONCILE_SCHEDULE_FAILED_META) === '1') {
            return;
        }
        $order->update_meta_data(self::RECONCILE_SCHEDULE_FAILED_META, 1);
        if (method_exists($order, 'add_order_note')) {
            $order->add_order_note(
                __('SUPCheckout could not schedule the automatic UPayments payment check for this order. Verify the payment in the UPayments merchant dashboard before fulfilling it.', 'supcheckout')
            );
        }
        $order->save();
    }

    private static function mark_reconciliation_exhausted($order, $reason) {
        $result = (string) Keys::read_order_meta($order, self::PROVIDER_RESULT_META);
        $final_unapplied = self::stored_result_is_final($order) && $result !== 'CAPTURED';
        $has_moved_money = $final_unapplied && ProviderResult::has_moved_money($result);
        // Such a result can come after the note that there was none yet.
        if ((string) Keys::read_order_meta($order, self::RECONCILE_EXHAUSTED_META) === '1'
            && (!$has_moved_money || self::stored_result_is_settled($order))
        ) {
            return;
        }
        Keys::update_order_meta($order, self::RECONCILE_EXHAUSTED_META, 1);
        Keys::update_order_meta($order, self::RECONCILE_REASON_META, self::safe_code($reason));
        if ($final_unapplied) {
            // The answer will not change, so the hourly sweep has nothing to wait for.
            $order->update_meta_data(self::SWEEP_PARKED_META, (string) $order->get_meta(self::PROVIDER_TERMINAL_META));
        }
        $still_checked = self::sweep_still_checks($order);
        // A decline has its own note, whether or not the order is still young enough for the
        // sweep, and so has a capture that WooCommerce could not record.
        $already_noted = $reason === self::NEGATIVE_RECHECK_REASON
            || ($still_checked && $reason === 'capture_apply_failed')
            || ($has_moved_money && !self::claim_track_once($order, self::SECONDARY_NOTED_META, $order->get_meta(self::PROVIDER_TERMINAL_META)));
        if (!$already_noted && method_exists($order, 'add_order_note')) {
            if ($final_unapplied) {
                $note = sprintf(
                    /* translators: %s: UPayments payment result, for example Partially Captured. */
                    __('UPayments reports a final result for this payment (%s) that SUPCheckout does not apply automatically. The order was not marked as paid. Review it in the UPayments merchant dashboard.', 'supcheckout'),
                    esc_html($result)
                );
            } elseif ($still_checked) {
                $note = __('UPayments has not confirmed a final result for this payment yet. SUPCheckout keeps checking it automatically until 48 hours after the order was created, but only while the order is still pending or failed. If the order is not paid by then, or its status changes first, review it in the UPayments merchant dashboard.', 'supcheckout');
            } else {
                $note = __('SUPCheckout for UPayments reconciliation exhausted without authoritative terminal payment state. Manual review is required.', 'supcheckout');
            }
            $order->add_order_note($note);
        }
        $order->save();
    }

    /**
     * Whether the hourly sweep will look this order up again: the same rules as its query
     * (ReconciliationSweep, sweep_candidate_meta_query()).
     */
    private static function sweep_still_checks($order) {
        $status = (string) $order->get_status();
        if (($status !== 'pending' && $status !== 'failed')
            || (string) $order->get_meta(self::SWEEP_PARKED_META) !== ''
        ) {
            return false;
        }
        // A decline is due only once its link has settled.
        $since = $status === 'failed' ? (int) $order->get_meta(self::NEGATIVE_SINCE_META) : 0;
        $due = max(time(), $since > 0 ? $since + self::NEGATIVE_SETTLE_SECONDS : 0);
        $created = method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
        return $created instanceof \DateTimeInterface
            && $created->getTimestamp() > $due - ReconciliationSweep::LOOKBACK_SECONDS;
    }

    /**
     * Ends the checks of the current attempt.
     *
     * @param mixed       $order         Order.
     * @param string|null $settled_track The track that needs no further check. Any other kept one is queued.
     * @return void
     */
    private static function clear_reconciliation($order, $settled_track = null) {
        if (!is_object($order) || !method_exists($order, 'get_id')) {
            return;
        }
        self::queue_other_notification($order, $settled_track);
        self::unschedule_reconciliation($order);
        if (method_exists($order, 'delete_meta_data')) {
            Keys::delete_order_meta($order, self::UNVERIFIED_TRACK_META);
            Keys::delete_order_meta($order, self::UNVERIFIED_REQUESTED_META);
            Keys::delete_order_meta($order, self::RECONCILE_ATTEMPT_META);
            Keys::delete_order_meta($order, self::RECONCILE_REASON_META);
            Keys::delete_order_meta($order, self::RECONCILE_EXHAUSTED_META);
            // Batch 2 final review R1-1: the shared "could not schedule" flag belongs to one
            // failure episode. A cleared reconciliation ends it, so a later and independent
            // refused schedule (a late second-attempt track) is reported again.
            $order->delete_meta_data(self::RECONCILE_SCHEDULE_FAILED_META);
            $order->save();
        }
    }

    /**
     * Forgets the cursors of an attempt the customer has replaced. The caller has queued the
     * trusted track, if it had one.
     *
     * @param mixed       $order         Order.
     * @param string|null $settled_track The track that needs no check of its own.
     * @return void
     */
    private static function reset_attempt_cursor_state($order, $settled_track = null) {
        if (!is_object($order) || !method_exists($order, 'get_id') || !method_exists($order, 'delete_meta_data')) {
            return;
        }
        self::queue_other_notification($order, $settled_track);
        self::unschedule_reconciliation($order);
        Keys::delete_order_meta($order, self::TRUSTED_TRACK_META);
        Keys::delete_order_meta($order, self::TRUSTED_REQUESTED_META);
        Keys::delete_order_meta($order, self::UNVERIFIED_TRACK_META);
        Keys::delete_order_meta($order, self::UNVERIFIED_REQUESTED_META);
        Keys::delete_order_meta($order, self::PROVIDER_RESULT_META);
        Keys::delete_order_meta($order, self::RECONCILE_ATTEMPT_META);
        Keys::delete_order_meta($order, self::RECONCILE_REASON_META);
        Keys::delete_order_meta($order, self::RECONCILE_EXHAUSTED_META);
        $order->delete_meta_data(self::SWEEP_PARKED_META);
        $order->delete_meta_data(self::PROVIDER_TERMINAL_META);
        $order->delete_meta_data(self::NEGATIVE_SINCE_META);
        // Every caller resets a cursor that a callback created. Without the flag the
        // order would look like "no callback received" to the sweep's missing-callback
        // query, possibly in the same run that just queued that callback's track.
        if (method_exists($order, 'update_meta_data')) {
            self::settle_callback_note($order);
        }
        $order->save();
    }

    /**
     * Takes an order out of the hourly sweep until its next payment attempt: the next
     * Charge (CheckoutOrchestrator::record_new_attempt()) or a cursor reset for a new
     * attempt (reset_attempt_cursor_state()) unparks it.
     */
    private static function park_from_sweep($order, $track_id) {
        if (!is_object($order) || !method_exists($order, 'update_meta_data') || !method_exists($order, 'save')) {
            return;
        }
        $order->update_meta_data(self::SWEEP_PARKED_META, (string) $track_id);
        $order->save();
    }

    private static function unschedule_reconciliation($order) {
        $args = array((int) $order->get_id());
        for ($i = 0; $i < 2 * (self::MAX_RECONCILE_ATTEMPTS + 2); $i++) {
            $next = self::next_scheduled(self::RECONCILE_HOOK, $args);
            if ($next === false) {
                break;
            }
            wp_unschedule_event($next[0], $next[1], $args);
        }
    }

    private static function trusted_cursor_present($order) {
        if (!is_object($order) || !method_exists($order, 'get_meta')) {
            return false;
        }
        $trusted = Keys::read_order_meta($order, self::TRUSTED_TRACK_META);
        return is_string($trusted) && self::parse_track_id($trusted) !== null;
    }

    private static function trusted_cursor_matches($order, $track_id) {
        $track_id = self::parse_track_id($track_id);
        if ($track_id === null || !is_object($order) || !method_exists($order, 'get_meta')) {
            return false;
        }
        $trusted = Keys::read_order_meta($order, self::TRUSTED_TRACK_META);
        $trusted_requested = self::parse_generic_identifier(Keys::read_order_meta($order, self::TRUSTED_REQUESTED_META), 255);
        $current_requested = self::parse_generic_identifier(Keys::read_order_meta($order, 'UPayments_order_id'), 255);
        return is_string($trusted)
            && $trusted !== ''
            && $trusted_requested !== null
            && $current_requested !== null
            && hash_equals($trusted, $track_id)
            && hash_equals($trusted_requested, $current_requested);
    }

    private static function unverified_cursor_matches($order, $track_id) {
        $track_id = self::parse_track_id($track_id);
        if ($track_id === null || !is_object($order) || !method_exists($order, 'get_meta')) {
            return false;
        }
        $unverified = Keys::read_order_meta($order, self::UNVERIFIED_TRACK_META);
        $unverified_requested = self::parse_generic_identifier(Keys::read_order_meta($order, self::UNVERIFIED_REQUESTED_META), 255);
        $current_requested = self::parse_generic_identifier(Keys::read_order_meta($order, 'UPayments_order_id'), 255);
        return is_string($unverified)
            && $unverified !== ''
            && $unverified_requested !== null
            && $current_requested !== null
            && hash_equals($unverified, $track_id)
            && hash_equals($unverified_requested, $current_requested);
    }

    private static function retry_cursor_matches($order, $track_id) {
        if (self::trusted_cursor_present($order)) {
            return self::trusted_cursor_matches($order, $track_id);
        }
        return self::unverified_cursor_matches($order, $track_id);
    }

    private static function is_retryable_verification_reason($reason) {
        if (!is_string($reason)) {
            return false;
        }
        if (in_array($reason, array(
            'network_error',
            'status_rate_limited',
            'callback_rate_limited',
            'empty_response',
            'invalid_status_response',
            // The stored order total could not be read (R-1): possibly a passing
            // database error, never proof of a mismatch.
            'binding_persisted_total_unreadable',
        ), true)) {
            return true;
        }
        if (preg_match('/^unexpected_http_([0-9]{3})$/', $reason, $matches)) {
            $status = (int) $matches[1];
            return $status === 404 || $status === 408 || $status === 425 || $status === 429 || $status >= 500;
        }
        return false;
    }

    private static function is_verified_capture($order) {
        return is_object($order)
            && method_exists($order, 'get_meta')
            && (string) Keys::read_order_meta($order, '_upay_verified_capture') === '1';
    }

    private static function is_refunded($order) {
        return is_object($order)
            && method_exists($order, 'has_status')
            && $order->has_status('refunded');
    }

    /**
     * Order ID from a provider callback. UPayments appends its return query with "?"
     * to a return URL that already has one, so wc_order_id arrives as
     * "<id>?payment_id=...". Keep the leading ID only in that exact shape; anything
     * else stays strict. The ID is a routing hint: preflight still binds it to the
     * order's provider identity, and paid state still needs verified provider status.
     *
     * @param mixed $value Raw wc_order_id boundary value.
     * @return int|null
     */
    public static function parse_callback_order_id($value) {
        if (is_string($value) && preg_match('/^([1-9][0-9]{0,17})\?/', $value, $matches)) {
            return self::parse_order_id($matches[1]);
        }
        return self::parse_order_id($value);
    }

    private static function parse_order_id($value) {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || strlen($value) > 18 || !preg_match('/^[1-9][0-9]*\\z/', $value)) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    /**
     * A track ID is accepted only in the form StatusVerifier can ask UPayments about
     * (StatusVerifier::TRACK_ID_PATTERN, I-6). Anything else, such as a dot segment, is
     * refused here, before a callback writes the limiter meta or the sweep cursor.
     *
     * @param mixed $value Candidate track ID.
     * @return string|null
     */
    private static function parse_track_id($value) {
        if (!is_string($value) || preg_match(StatusVerifier::TRACK_ID_PATTERN, $value) !== 1) {
            return null;
        }
        return $value;
    }

    private static function parse_generic_identifier($value, $max_length) {
        if (!is_string($value) || $value === '' || strlen($value) > (int) $max_length) {
            return null;
        }
        if (preg_match('/[\x00-\x20\x7F]/', $value)) {
            return null;
        }
        return $value;
    }

    private static function gateway() {
        $woocommerce = WC();
        if (!is_object($woocommerce) || !method_exists($woocommerce, 'payment_gateways')) {
            return null;
        }
        $registry = $woocommerce->payment_gateways();
        if (!is_object($registry) || !method_exists($registry, 'payment_gateways')) {
            return null;
        }
        $gateways = $registry->payment_gateways();
        return Keys::find_gateway($gateways);
    }

    /**
     * Where a returning browser goes, and which notice it sees. Paid orders reach
     * order-received. A failure or cancellation verified with the provider sends the
     * customer back to pay the same order, with a message. Everything else stays on
     * the neutral page and reveals nothing.
     *
     * @return array{url: string, notice: array{type: string, message: string}|null}
     */
    public static function browser_redirect($captured, $outcome, $gateway, $order) {
        $state = is_array($outcome) && isset($outcome['state']) ? (string) $outcome['state'] : '';
        // A capture the provider confirmed but another worker is still completing lands
        // on order-received too, so the customer is not sent away after paying.
        if (($captured || $state === 'capture_in_progress')
            && is_object($gateway) && is_object($order) && method_exists($gateway, 'get_return_url')
        ) {
            $candidate = $gateway->get_return_url($order);
            if (is_string($candidate) && $candidate !== '') {
                return array('url' => $candidate, 'notice' => null);
            }
        }
        // Like official 3.1.1, a cancellation returns to checkout, where the cart remains.
        if ($state === 'cancelled' && function_exists('wc_get_checkout_url')) {
            return array(
                'url' => wc_get_checkout_url(),
                'notice' => array(
                    'type' => 'notice',
                    'message' => __('Your payment was cancelled. You can try again when you are ready.', 'supcheckout'),
                ),
            );
        }
        if ($state === 'pending') {
            return array(
                'url' => self::neutral_url(),
                'notice' => array(
                    'type' => 'notice',
                    'message' => __('We are confirming your payment with UPayments. You will receive your order confirmation once it is verified.', 'supcheckout'),
                ),
            );
        }
        if (($state === 'failed' || $state === 'cancelled')
            && is_object($order)
            && method_exists($order, 'needs_payment') && $order->needs_payment()
            && method_exists($order, 'get_checkout_payment_url')
        ) {
            $pay_url = $order->get_checkout_payment_url();
            if (is_string($pay_url) && $pay_url !== '') {
                return array(
                    'url' => $pay_url,
                    'notice' => array(
                        'type' => 'error',
                        'message' => __('Your payment was not completed. Please try again or choose another payment method.', 'supcheckout'),
                    ),
                );
            }
        }
        return array('url' => self::neutral_url(), 'notice' => null);
    }

    private static function finish_callback($is_browser, $captured, $gateway, $order, $outcome = null) {
        self::send_nocache_headers();

        if ($is_browser) {
            $target = self::browser_redirect($captured, $outcome, $gateway, $order);
            $redirect = $target['url'];
            $woocommerce = function_exists('WC') ? WC() : null;
            // A notice needs the customer's WooCommerce session; without one, skip it.
            if (is_array($target['notice']) && function_exists('wc_add_notice')
                && is_object($woocommerce) && isset($woocommerce->session) && is_object($woocommerce->session)
            ) {
                wc_add_notice($target['notice']['message'], $target['notice']['type']);
            }
            $paid = $captured || (is_array($outcome) && isset($outcome['state']) && $outcome['state'] === 'capture_in_progress');
            if ($paid && $redirect !== self::neutral_url()) {
                if (is_object($woocommerce) && isset($woocommerce->cart) && is_object($woocommerce->cart)
                    && method_exists($woocommerce->cart, 'empty_cart')
                ) {
                    $woocommerce->cart->empty_cart();
                }
            }
            wp_safe_redirect($redirect);
            exit();
        }

        if (function_exists('status_header')) {
            status_header(200);
        }
        exit();
    }

    /**
     * Public callback responses must never be stored by shared caches.
     * Prefer WooCommerce's public no-cache wrapper when available.
     */
    private static function send_nocache_headers() {
        if (function_exists('wc_nocache_headers')) {
            wc_nocache_headers();
            return;
        }
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
    }

    private static function neutral_url() {
        $base = function_exists('is_user_logged_in') && is_user_logged_in()
            ? wc_get_page_permalink('myaccount')
            : home_url('/');
        return add_query_arg('upayments_verification', 'pending', $base);
    }

    private static function log($code, $level = 'info') {
        if (!function_exists('wc_get_logger')) {
            return;
        }
        $logger = wc_get_logger();
        if (!is_object($logger)) {
            return;
        }
        $message = 'Payment lifecycle: ' . self::safe_code($code);
        $context = array('source' => 'supcheckout-lifecycle');
        if ($level === 'warning' && method_exists($logger, 'warning')) {
            $logger->warning($message, $context);
        } elseif (method_exists($logger, 'info')) {
            $logger->info($message, $context);
        }
    }

    private static function safe_code($value) {
        $value = is_scalar($value) ? strtolower((string) $value) : 'invalid';
        $value = preg_replace('/[^a-z0-9_\-]/', '_', $value);
        return is_string($value) && $value !== '' ? substr($value, 0, 80) : 'invalid';
    }

    private static function outcome($state, $reason) {
        return array(
            'state' => (string) $state,
            'reason' => self::safe_code($reason),
        );
    }

    private function __construct() {}
}
