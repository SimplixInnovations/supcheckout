<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Payment\OrderMetaQuery;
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

    /** Action Scheduler hook; arguments: order ID, run number. */
    public const JOB = 'supcheckout_renewal_card_capture';

    /** Seconds from the capture, then from the run before. Each of these runs may read once. */
    private const READ_DELAYS = array(1 => 120, 2 => 1800, 3 => 21600);
    /** Later runs only settle the order; they never call UPayments. */
    private const CLOSING_DELAY = 300;
    private const LAST_RUN = 8;
    /** An order still open after this long lost its job. */
    private const OVERDUE_SECONDS = 86400;

    public static function register(): void
    {
        add_action(self::JOB, array(__CLASS__, 'run'), 10, 2);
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
        return __('Buy this subscription again to continue it. You were not charged for a renewal.', 'supcheckout');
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
            || $captured['at'] > time() - self::OVERDUE_SECONDS || !self::is_open($order)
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
     */
    public static function run($order_id = 0, $run = 1): void
    {
        $order_id = is_numeric($order_id) ? (int) $order_id : 0;
        $run = is_numeric($run) ? max(1, (int) $run) : self::closing_run();
        if ($order_id <= 0) {
            return;
        }
        try {
            TakeoverState::refresh();
            if (Quiesce::is_active()) {
                self::queue($order_id, $run, self::CLOSING_DELAY);
                return;
            }
            self::work($order_id, $run);
        } catch (\Throwable $e) {
            self::log('run_failed', $order_id, 'warning');
            self::retry($order_id, $run);
        }
    }

    private static function work(int $order_id, int $run): void
    {
        $order = self::load($order_id);
        if (!self::is_pending($order)) {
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
        if (self::has_overlapping_charge($order)) {
            self::require_card($order_id, $run, 'overlapping_charge');
            return;
        }
        self::record($order_id, $run, $gateway, $new[0]);
    }

    /** Store the one new card, after every check passed again on a fresh order. */
    private static function record(int $order_id, int $run, $gateway, string $card): void
    {
        $lock = OrderLock::acquire($order_id);
        if ($lock === null) {
            self::retry($order_id, $run);
            return;
        }
        try {
            $order = self::load($order_id);
            if (!self::is_pending($order)) {
                return;
            }
            $doubt = self::doubt($order, $gateway);
            if ($doubt === null) {
                $baseline = RenewalCardBaseline::read($order, $gateway);
                if ($baseline === null || RenewalCardBaseline::new_cards($gateway, $baseline, array($card)) !== array($card)) {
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
            self::queue($order_id, max(self::closing_run(), $run + 1), self::CLOSING_DELAY);
            return;
        }
        try {
            $order = self::load($order_id);
            if (self::is_pending($order)) {
                self::pause($order, $reason);
            }
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    /**
     * The state is saved before the note, under the order lock, so the note is written once.
     * `paused` is the existing status value: nothing is enrolled, and after a rollback the
     * official plugin does not charge the customer's first saved card.
     */
    private static function pause($order, string $reason): void
    {
        Keys::update_order_meta($order, '_upay_subscription_status', 'paused');
        $order->update_meta_data(self::STATE_META, self::NEEDS_REAUTH);
        $order->delete_meta_data(RenewalCardBaseline::META);
        $order->save();
        self::log($reason, (int) $order->get_id(), 'warning');
        $order->add_order_note(__('Card needed: SUPCheckout could not tell for certain which saved card belongs to this subscription, so it stored no renewal card and paused the subscription. No renewal was charged. To continue the subscription, the customer has to buy it again.', 'supcheckout'));
        if ($order instanceof \WC_Order) {
            LifecycleScheduler::cancel_after_state_change($order);
        }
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
        if ((Keys::read_order_meta($order, '_upay_subscription_status') ?: 'active') !== 'active') {
            return 'not_active';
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
     * Whether another Charge of this customer may have added the new card. Every order status
     * counts: a cancelled or trashed order's payment page can still be paid. The search must
     * find this order itself; any other answer counts as an overlap.
     */
    private static function has_overlapping_charge($order): bool
    {
        $charged = $order->get_meta(RenewalCardBaseline::CHARGE_META);
        if (!is_numeric($charged) || (int) $charged <= 0) {
            return true;
        }
        $since = array(array(
            'key'     => RenewalCardBaseline::CHARGE_META,
            'value'   => (int) $charged - RenewalCardBaseline::OPEN_PAGE_SECONDS,
            'compare' => '>=',
            'type'    => 'NUMERIC',
        ));
        try {
            $found = wc_get_orders(array(
                'type'        => 'shop_order',
                'customer_id' => (int) $order->get_customer_id(),
                'status'      => array_merge(array_keys(wc_get_order_statuses()), array('trash', 'auto-draft', 'checkout-draft')),
                'limit'       => 2,
                'return'      => 'ids',
                'meta_query'  => OrderMetaQuery::hpos($since),
                OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($since),
            ));
        } catch (\Throwable $e) {
            return true;
        }
        return !is_array($found) || array_map('intval', array_values($found)) !== array((int) $order->get_id());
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

    private static function queue(int $order_id, int $run, int $delay): void
    {
        try {
            if ($run <= self::LAST_RUN && ActionSchedulerBridge::is_ready()
                && as_schedule_single_action(time() + $delay, self::JOB, self::args($order_id, $run), ActionSchedulerBridge::GROUP) > 0
            ) {
                return;
            }
        } catch (\Throwable $e) {
            // Logged below; settle_overdue() finds the order.
            unset($e);
        }
        self::log('not_queued', $order_id, 'warning');
    }

    /** @return array{order_id: int, run: int} */
    private static function args(int $order_id, int $run): array
    {
        return array('order_id' => $order_id, 'run' => $run);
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
