<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\StatusRateGate;
use Simplixi\SUPCheckout\Subscription\Scheduling\ActionSchedulerBridge;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;
use Simplixi\SUPCheckout\Token\CustomerTokenIdentity;

/**
 * The renewal card of a subscription bought with a new card (A1-08).
 *
 * UPayments saves the card but does not say which one it was. After the verified capture a
 * background job compares the customer's cards with the ones stored before the Charge
 * (RenewalCardBaseline). Exactly one new card, with every check passed, becomes the order's
 * explicit renewal card. In any other case nothing is stored: the subscription is paused and
 * shown as "Card needed". A card is never guessed, and no charge is ever sent from here.
 *
 * Only an order stamped by its own verified capture is looked at, so a subscription paid
 * before this existed stays as it is.
 */
final class RenewalCardCapture
{
    /** Order meta: RECORDED or NEEDS_REAUTH once the question is settled. */
    public const STATE_META = '_supcheckout_renewal_card_state_v1';
    public const RECORDED = 'recorded';
    public const NEEDS_REAUTH = 'needs_reauth';
    /** Order meta: the captured attempt, and whether UPayments denied that it saved the card. */
    public const CAPTURED_META = '_supcheckout_captured_attempt_v1';

    /** Action Scheduler hook; arguments: order ID, run number, earlier tries of that run. */
    public const JOB = 'supcheckout_renewal_card_capture';

    /** Seconds from the capture, then from the run before. Each of these runs may read once. */
    private const READ_DELAYS = array(1 => 120, 2 => 1800, 3 => 21600);
    /** Later runs only settle the order; they never call UPayments. */
    private const CLOSING_DELAY = 300;
    private const LAST_RUN = 8;
    /** A run that could not read the cards is tried again this soon, and at most this often. */
    private const WAIT_DELAY = 300;
    private const MAX_WAITS = 6;
    /** An order still open after this long lost its job. */
    private const OVERDUE_SECONDS = 86400;

    public static function register(): void
    {
        add_action(self::JOB, array(__CLASS__, 'run'), 10, 3);
    }

    /** Whether the merchant and the customer must be told that this subscription has no card. */
    public static function needs_card($order): bool
    {
        return is_object($order) && method_exists($order, 'get_meta')
            && $order->get_meta(self::STATE_META) === self::NEEDS_REAUTH
            && Keys::read_order_meta($order, '_upay_subscription_status') !== 'cancelled';
    }

    /** What the customer can do about it. */
    public static function customer_text(): string
    {
        return __('Your payment was received. We have no card on file to renew this subscription. To continue it later, buy it again and choose a saved card at checkout.', 'supcheckout');
    }

    /** What the merchant can do about it. */
    public static function merchant_text(): string
    {
        return __('The payment was received, but SUPCheckout could not tell for certain which card was used, so it stored no renewal card and paused the subscription. Collect the next renewal manually or send the customer a payment link. The customer can also buy the subscription again and choose a saved card at checkout.', 'supcheckout');
    }

    /**
     * Stage which attempt was captured, for a subscription without a renewal card. The caller
     * is recording the verified capture and saves the order.
     *
     * @param object $order       Order under its lock.
     * @param array  $transaction Verified UPayments transaction.
     * @return bool Whether the caller should queue_first() after its save.
     */
    public static function stamp($order, array $transaction): bool
    {
        if (!self::is_open($order)) {
            $order->delete_meta_data(RenewalCardBaseline::META);
            return false;
        }
        $requested = isset($transaction['merchant_requested_order_id']) ? $transaction['merchant_requested_order_id'] : '';
        $saved = isset($transaction['is_save_card']) ? $transaction['is_save_card'] : null;
        $order->update_meta_data(self::CAPTURED_META, array(
            'requested' => is_scalar($requested) ? (string) $requested : '',
            'saved'     => in_array($saved, array(null, true, 1, '1', 'true'), true),
            'at'        => time(),
        ));
        return true;
    }

    /** Queue the first run. A failure never reaches the payment; settle_overdue() finds the order. */
    public static function queue_first($order): void
    {
        self::queue((int) $order->get_id(), 1, self::READ_DELAYS[1]);
    }

    /**
     * Queue the settlement of an order whose job was lost. Called by the hourly enrollment.
     *
     * @param object $order Order.
     */
    public static function settle_overdue($order): void
    {
        $captured = $order->get_meta(self::CAPTURED_META);
        if (!is_array($captured) || !is_int($captured['at'] ?? null)
            || $captured['at'] > time() - self::OVERDUE_SECONDS
            || (!self::is_open($order) && !self::is_half_paused($order))
            || !ActionSchedulerBridge::is_ready()
        ) {
            return;
        }
        try {
            for ($run = 1; $run <= self::LAST_RUN; $run++) {
                if (as_has_scheduled_action(self::JOB, self::args((int) $order->get_id(), $run), ActionSchedulerBridge::GROUP)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            // The next hourly pass asks again.
            return;
        }
        self::queue((int) $order->get_id(), self::closing_run(), 0);
    }

    /**
     * Action Scheduler callback. Never throws.
     *
     * @param mixed $order_id Order ID.
     * @param mixed $run      1 to 3: read the cards once. Later: settle without a read.
     * @param mixed $wait     How often this run already found that it could not read the cards.
     */
    public static function run($order_id = 0, $run = 1, $wait = 0): void
    {
        $order_id = is_numeric($order_id) ? (int) $order_id : 0;
        $run = is_numeric($run) ? max(1, (int) $run) : self::closing_run();
        $wait = is_numeric($wait) ? max(0, (int) $wait) : self::MAX_WAITS;
        if ($order_id <= 0) {
            return;
        }
        try {
            TakeoverState::refresh();
            if (Quiesce::is_active()) {
                self::queue($order_id, $run, self::CLOSING_DELAY, $wait);
                return;
            }
            self::work($order_id, $run, $wait);
        } catch (\Throwable $e) {
            self::log('run_failed', $order_id, 'warning');
            self::retry($order_id, $run);
        }
    }

    private static function work(int $order_id, int $run, int $wait): void
    {
        $order = self::load($order_id);
        if (self::is_half_paused($order)) {
            self::require_card($order_id, $run, 'pause_finished');
            return;
        }
        if (!self::is_pending($order)) {
            self::clean_up($order_id, $run);
            return;
        }
        $gateway = self::gateway();
        if ($gateway !== null) {
            $doubt = self::doubt($order, $gateway);
            if ($doubt !== null) {
                self::require_card($order_id, $run, $doubt);
                return;
            }
        }
        if ($run >= self::closing_run()) {
            self::require_card($order_id, $run, 'no_new_card');
            return;
        }

        // The provider call happens outside the order lock; everything is checked again on a
        // fresh read under it.
        $cards = $gateway !== null && StatusRateGate::acquire($gateway, 'reconcile')
            ? RenewalCardBaseline::card_tokens($gateway, (string) Keys::read_order_meta($order, '_upay_customer_unique_token'))
            : null;
        if ($cards === null && self::wait($order, $run, $wait)) {
            return;
        }
        $baseline = $gateway !== null ? RenewalCardBaseline::read($order, $gateway) : null;
        $new = $cards !== null && $baseline !== null ? RenewalCardBaseline::new_cards($gateway, $baseline, $cards) : null;
        if ($new === null || $new === array()) {
            if ($run === count(self::READ_DELAYS)) {
                self::require_card($order_id, $run, 'no_new_card');
            } else {
                self::retry($order_id, $run);
            }
            return;
        }
        if (count($new) > 1) {
            self::require_card($order_id, $run, 'several_new_cards');
            return;
        }
        if (self::has_overlapping_charge($order_id, $baseline)) {
            self::require_card($order_id, $run, 'overlapping_charge');
            return;
        }
        self::record($order_id, $run, $wait, $gateway, $cards, $new[0]);
    }

    /**
     * Store the one new card, after every check passed again on a fresh order. A subscription
     * the customer paused stays paused; it can then be resumed.
     *
     * @param int          $order_id Order.
     * @param int          $run      This run.
     * @param int          $wait     Earlier tries of this run.
     * @param object       $gateway  Current gateway.
     * @param list<string> $cards    The cards just read.
     * @param string       $card     The only one that is not in the baseline.
     */
    private static function record(int $order_id, int $run, int $wait, $gateway, array $cards, string $card): void
    {
        $lock = OrderLock::acquire($order_id);
        if ($lock === null) {
            $order = self::load($order_id);
            if ($order === null || !self::wait($order, $run, $wait)) {
                self::retry($order_id, $run);
            }
            return;
        }
        try {
            $order = self::load($order_id);
            if (!self::is_pending($order)) {
                self::drop_digests($order);
                return;
            }
            $doubt = self::doubt($order, $gateway);
            if ($doubt === null) {
                $baseline = RenewalCardBaseline::read($order, $gateway);
                if ($baseline === null || RenewalCardBaseline::new_cards($gateway, $baseline, $cards) !== array($card)) {
                    $doubt = 'baseline_changed';
                }
            }
            if ($doubt !== null) {
                self::pause($order, $doubt);
                return;
            }
            Keys::add_order_meta($order, '_upay_credit_card_token', $card, true);
            $order->update_meta_data(self::STATE_META, self::RECORDED);
            $order->delete_meta_data(RenewalCardBaseline::META);
            $order->save();

            $stored = self::load($order_id);
            $row = $stored === null ? null : CustomerTokenIdentity::get_historical_meta_cardinality($stored, '_upay_credit_card_token');
            if ($row === null || $row['status'] !== CustomerTokenIdentity::META_EXACTLY_ONE || $row['value'] !== $card) {
                $order = $stored === null ? $order : $stored;
                Keys::delete_order_meta($order, '_upay_credit_card_token');
                self::pause($order, 'card_not_stored');
                return;
            }
            self::log('recorded', $order_id, 'info');
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    /** Pause the subscription until the customer gives a card, if it is still open. */
    private static function require_card(int $order_id, int $run, string $reason): void
    {
        $lock = OrderLock::acquire($order_id);
        if ($lock === null) {
            self::queue_closing($order_id, $run);
            return;
        }
        try {
            $order = self::load($order_id);
            if (self::is_pending($order) || self::is_half_paused($order)) {
                self::pause($order, $reason);
            } else {
                self::drop_digests($order);
            }
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    /** Drop the card digests of an order that closed before the check, in a later run if it is busy. */
    private static function clean_up(int $order_id, int $run): void
    {
        $lock = OrderLock::acquire($order_id);
        if ($lock === null) {
            self::queue_closing($order_id, $run);
            return;
        }
        try {
            $order = self::load($order_id);
            if (!self::is_pending($order)) {
                self::drop_digests($order);
            }
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    /**
     * An order cancelled or refunded before the check needs no card digests any more. Those
     * of a newer payment attempt stay.
     *
     * @param object|null $order Fresh order under its lock.
     */
    private static function drop_digests($order): void
    {
        if ($order === null) {
            return;
        }
        $captured = $order->get_meta(self::CAPTURED_META);
        $baseline = $order->get_meta(RenewalCardBaseline::META);
        if (is_array($captured) && is_array($baseline)
            && isset($captured['requested'], $baseline['requested']) && $captured['requested'] === $baseline['requested']
        ) {
            $order->delete_meta_data(RenewalCardBaseline::META);
            $order->save();
        }
    }

    /**
     * The state is saved first and the status last. A process that ends in between leaves an
     * order that already says "Card needed" and that is_half_paused() finds again, never one
     * that looks like the customer's own pause and could be resumed.
     *
     * The saved state also stands for the note: an order that already has it gets no second
     * one, also when somebody set the subscription back to `active` and it is paused again. A
     * process that ends just before the note loses it; the order screen shows the same text.
     *
     * `paused` is the existing status value: nothing is enrolled, and after a rollback the
     * official plugin does not charge the customer's first saved card.
     */
    private static function pause($order, string $reason): void
    {
        $decided = $order->get_meta(self::STATE_META) === self::NEEDS_REAUTH;
        $order->update_meta_data(self::STATE_META, self::NEEDS_REAUTH);
        $order->delete_meta_data(RenewalCardBaseline::META);
        $order->save();
        self::log($reason, (int) $order->get_id(), 'warning');
        if (!$decided) {
            /* translators: %s: explanation for the merchant. */
            $order->add_order_note(sprintf(__('Card needed: %s', 'supcheckout'), self::merchant_text()));
        }
        Keys::update_order_meta($order, '_upay_subscription_status', 'paused');
        $order->save();
        if ($order instanceof \WC_Order) {
            LifecycleScheduler::cancel_after_state_change($order);
        }
    }

    /** Whether pause() did not get to its last write, or somebody set the status back. */
    private static function is_half_paused($order): bool
    {
        return self::needs_card($order)
            && is_array($order->get_meta(self::CAPTURED_META))
            && Keys::read_order_meta($order, '_upay_subscription_status') !== 'paused';
    }

    /** A subscription parent whose renewal card is still an open question. */
    private static function is_open($order): bool
    {
        if (!is_object($order) || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data')
            || !self::is_empty($order->get_meta(self::STATE_META))
            || !self::is_empty(Keys::read_order_meta($order, '_upay_credit_card_token'))
            || Keys::read_order_meta($order, 'UPayments_AutoDeduction') === 'yes'
        ) {
            return false;
        }
        $plan = Keys::read_order_meta($order, '_upay_subscription_plan');
        return is_string($plan) && $plan !== '' && $plan !== 'one_time';
    }

    /** is_open(), captured and verified by SUPCheckout, still paid and not cancelled. */
    private static function is_pending($order): bool
    {
        return self::is_open($order)
            && is_array($order->get_meta(self::CAPTURED_META))
            && (string) Keys::read_order_meta($order, '_upay_verified_capture') === '1'
            && $order->is_paid()
            && Keys::is_our_gateway((string) $order->get_payment_method())
            && Keys::read_order_meta($order, '_upay_subscription_status') !== 'cancelled';
    }

    /**
     * Why the card can never be identified for this order, or null. No provider call.
     *
     * @param object $order   Fresh order.
     * @param object $gateway Current gateway.
     */
    private static function doubt($order, $gateway): ?string
    {
        if (!in_array(Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active', array('active', 'paused'), true)) {
            return 'unknown_status';
        }
        $baseline = RenewalCardBaseline::read($order, $gateway);
        if ($baseline === null) {
            return 'baseline_unavailable';
        }
        $captured = $order->get_meta(self::CAPTURED_META);
        if (!is_array($captured) || ($captured['requested'] ?? null) !== $baseline['requested']) {
            return 'other_attempt_captured';
        }
        if (($captured['saved'] ?? null) !== true) {
            return 'card_not_saved';
        }
        if ((int) $order->get_customer_id() !== $baseline['user']) {
            return 'other_customer';
        }
        // Another payment page of this order: a retry, or two submits at the same moment.
        $since = RenewalCardBaseline::window_start($baseline['charge']);
        if (RenewalCardBaseline::charges_since($order, $baseline['user'], $since) !== array($baseline['charge'])) {
            return 'several_charges';
        }

        $tuple = array();
        foreach (array('_upay_customer_unique_token', '_upay_customer_token_kind_v1', '_upay_customer_token_scope_v1', '_upay_customer_token_generation_v1') as $key) {
            $row = CustomerTokenIdentity::get_historical_meta_cardinality($order, $key);
            if ($row['status'] !== CustomerTokenIdentity::META_EXACTLY_ONE) {
                return 'customer_token_incomplete';
            }
            $tuple[] = (string) $row['value'];
        }
        list($token, $kind, $scope, $generation) = $tuple;
        $now = CustomerTokenIdentity::read_existing_identity_context($gateway->apiKey, (bool) $gateway->getMode());
        if ($now['state'] !== CustomerTokenIdentity::SECRET_VALID
            || !isset($now['scope'], $now['generation_id'])
            || !CustomerTokenIdentity::validate_token_runtime_context($token, $kind, $scope, $generation, $now['scope'], $now['generation_id'])
            || $scope !== $baseline['scope'] || $generation !== $baseline['generation']
            // A legacy phone-based token may be shared outside this store.
            || $kind !== CustomerTokenIdentity::KIND_CANONICAL
        ) {
            return 'customer_token_changed';
        }
        $record = CustomerTokenIdentity::read_provenance($baseline['user'], $scope, $generation);
        if ($record['state'] !== CustomerTokenIdentity::STATE_VALID || ($record['record']['token'] ?? null) !== $token) {
            return 'customer_token_changed';
        }
        return null;
    }

    /**
     * Whether another Charge with this customer's token may have added the new card. Every
     * order counts, whoever it belongs to now and whatever its status: a cancelled or trashed
     * order's payment page can still be paid. The search must find this order itself; any
     * other answer counts as an overlap.
     *
     * @param int                                $order_id Order.
     * @param array{user: int, charge: string} $baseline RenewalCardBaseline::read() result.
     */
    private static function has_overlapping_charge(int $order_id, array $baseline): bool
    {
        try {
            $found = RenewalCardBaseline::charged_order_ids($baseline['user'], '>=', RenewalCardBaseline::window_start($baseline['charge']), 2);
        } catch (\Throwable $e) {
            return true;
        }
        return $found !== array($order_id);
    }

    /** Queue the next run that only settles. */
    private static function queue_closing(int $order_id, int $run): void
    {
        self::queue($order_id, max(self::closing_run(), $run + 1), self::CLOSING_DELAY);
    }

    /** Queue the next run; the last one only settles. */
    private static function retry(int $order_id, int $run): void
    {
        $next = $run + 1;
        if ($next > self::LAST_RUN) {
            self::log('gave_up', $order_id, 'warning');
            return;
        }
        self::queue($order_id, $next, isset(self::READ_DELAYS[$next]) ? self::READ_DELAYS[$next] : self::CLOSING_DELAY);
    }

    /**
     * Queue this run again because it could not read the cards: the local rate limit was used
     * up, UPayments gave no usable answer or the order was busy. A long outage uses the run up.
     *
     * @param object $order Order.
     * @return bool Whether the run waits; false when it counts as used up.
     */
    private static function wait($order, int $run, int $wait): bool
    {
        $captured = $order->get_meta(self::CAPTURED_META);
        if ($wait >= self::MAX_WAITS || !is_array($captured) || !is_int($captured['at'] ?? null)
            || time() + self::WAIT_DELAY >= $captured['at'] + self::OVERDUE_SECONDS
        ) {
            return false;
        }
        return self::queue((int) $order->get_id(), $run, self::WAIT_DELAY, $wait + 1);
    }

    private static function queue(int $order_id, int $run, int $delay, int $wait = 0): bool
    {
        try {
            if ($run <= self::LAST_RUN && ActionSchedulerBridge::is_ready()
                && as_schedule_single_action(time() + $delay, self::JOB, self::args($order_id, $run, $wait), ActionSchedulerBridge::GROUP) > 0
            ) {
                return true;
            }
        } catch (\Throwable $e) {
            // Logged below; settle_overdue() finds the order.
            unset($e);
        }
        self::log('not_queued', $order_id, 'warning');
        return false;
    }

    /** @return array{order_id: int, run: int, wait: int} */
    private static function args(int $order_id, int $run, int $wait = 0): array
    {
        return array('order_id' => $order_id, 'run' => $run, 'wait' => $wait);
    }

    private static function closing_run(): int
    {
        return count(self::READ_DELAYS) + 1;
    }

    /** @return object|null The order with its meta read again from the database. */
    private static function load(int $order_id)
    {
        $order = wc_get_order($order_id);
        return is_object($order) && CustomerTokenIdentity::force_refresh_order_meta($order) ? $order : null;
    }

    /** @return object|null */
    private static function gateway()
    {
        $registry = WC()->payment_gateways();
        $gateway = is_object($registry) ? Keys::find_gateway($registry->payment_gateways()) : null;
        return is_object($gateway) ? $gateway : null;
    }

    /** @param mixed $value */
    private static function is_empty($value): bool
    {
        return $value === '' || $value === null || $value === false || $value === array();
    }

    /** A fixed code and the order ID only. */
    private static function log(string $code, int $order_id, string $level): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->{$level}('Renewal card: ' . $code, array('source' => 'supcheckout-renewal-card', 'order_id' => $order_id));
        }
    }

    private function __construct()
    {
    }
}
