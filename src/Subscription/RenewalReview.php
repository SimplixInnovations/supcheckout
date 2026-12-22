<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\OpenCycles;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * What a merchant decides about an automatic renewal that cannot go on by itself.
 *
 * check() asks UPayments about the charge again; only its proven answer marks a renewal as
 * paid. close() ends the cycle without a payment, after the merchant looked in the UPayments
 * dashboard. Neither sends a charge. After close() the next automatic charge is never for a
 * period that has already begun: what is owed until then is the merchant's to collect.
 */
final class RenewalReview {
    /** What came of it. */
    public const PAID = 'paid';
    public const DECLINED = 'declined';
    public const NOT_FINAL = 'not_final';
    public const OTHER_PAYMENT = 'other_payment';
    public const NOT_SAVED = 'not_saved';
    /** Final, but neither paid nor declined: given back, for example. */
    public const NO_PAYMENT_NOW = 'no_payment_now';
    /** UPayments was not asked: this plugin's own limit of requests in a minute was used up. */
    public const ASK_LATER = 'ask_later';
    public const CLOSED = 'closed';
    /** Closed, but the reason is still saved on an order, so the next renewal is held too. */
    public const PARTLY_CLOSED = 'partly_closed';
    /** Nothing to do: it is settled, or it cannot be closed in this state. */
    public const GONE = 'gone';
    public const BUSY = 'busy';
    public const ROLLBACK_OPEN = 'rollback_open';
    public const UNREADABLE = 'unreadable';

    /**
     * @param int    $parent_id Subscription parent ID.
     * @param string $cycle_key Cycle.
     * @return string One of the results above.
     */
    public static function check(int $parent_id, string $cycle_key): string {
        $claim = self::claim($parent_id, $cycle_key, array(CycleClaim::STATE_HELD, CycleClaim::STATE_DISPATCHING));
        return is_string($claim) ? $claim : self::ask($claim);
    }

    /**
     * @param int    $parent_id Subscription parent ID.
     * @param string $cycle_key Cycle.
     * @return string One of the results above.
     */
    public static function close(int $parent_id, string $cycle_key): string {
        $claim = self::claim($parent_id, $cycle_key, array(CycleClaim::STATE_HELD));
        if (is_string($claim)) {
            return $claim;
        }
        // A payment the merchant overlooked is recorded, not closed.
        $found = self::ask($claim);
        if (in_array($found, array(self::PAID, self::DECLINED, self::BUSY, self::ASK_LATER), true)) {
            return $found;
        }
        if ($found === self::NOT_SAVED || $claim['hold_reason'] === OpenCycles::NOT_SAVED) {
            return self::NOT_SAVED;
        }
        $parent = self::order($parent_id);
        if ($parent !== null
            && (in_array($parent_id, TakeoverState::rollback_differed(), true) || BillingStateDivergence::has_value_left_behind($parent))
        ) {
            return self::ROLLBACK_OPEN;
        }
        $until = $parent === null ? null : self::closed_until($parent, $claim);
        if ($parent === null || $until === null) {
            return self::UNREADABLE;
        }
        // The period first: a process that ends in between leaves the cycle held.
        $until_gmt = CycleClaim::format_gmt_datetime($until);
        $owner_token = (string) $claim['owner_token'];
        if (!CycleClaim::extend_held_period($cycle_key, $owner_token, $until_gmt) || !CycleClaim::mark_not_charged($cycle_key, $owner_token)) {
            return self::GONE;
        }
        // Closed from here on. What fails below holds the next renewal again, and never
        // charges it.
        $is_done = self::close_renewal_order($claim) && self::remove_reason($claim, $until_gmt);
        self::note($claim, sprintf(
            /* translators: 1: start of the billing period, 2: date before which there is no automatic charge. */
            __('An automatic renewal (billing period from %1$s) was closed by hand without a payment, after a check of the UPayments dashboard. SUPCheckout sends no automatic charge before %2$s.', 'supcheckout'),
            self::date((string) $claim['cycle_due_gmt']),
            self::date($until_gmt)
        ));
        $parent = self::order($parent_id);
        if ($parent !== null && AutoDeductResultVerifier::can_verify_success()) {
            LifecycleScheduler::schedule_resume($parent);
        }
        return $is_done ? self::CLOSED : self::PARTLY_CLOSED;
    }

    /**
     * @param \WC_Order            $parent Subscription parent.
     * @param array<string, mixed> $claim  Held claim.
     * @return \DateTime|null The first due date that is still to come. Null when the plan or
     *                        the dates cannot be read.
     */
    public static function closed_until($parent, array $claim): ?\DateTime {
        $plan = Keys::read_order_meta($parent, '_upay_subscription_plan');
        $interval = Keys::read_order_meta($parent, '_upay_subscription_interval');
        $has_period = !empty($claim['period_end_gmt']);
        $from = strtotime((string) ($has_period ? $claim['period_end_gmt'] : $claim['cycle_due_gmt']) . ' UTC');
        if (!is_string($plan) || !is_scalar($interval) || $from === false || $from <= 0) {
            return null;
        }
        $end = $has_period ? new \DateTime('@' . $from) : BillingDates::after(new \DateTime('@' . $from), $plan, (int) $interval);
        while ($end !== null && $end->getTimestamp() <= time()) {
            $end = BillingDates::after($end, $plan, (int) $interval);
        }
        return $end;
    }

    /** @param string $gmt MySQL datetime, GMT. @return string The date in the store. */
    public static function date(string $gmt): string {
        $time = strtotime($gmt . ' UTC');
        return $time === false ? $gmt : (string) wp_date((string) get_option('date_format', 'Y-m-d'), $time);
    }

    /**
     * @param int          $parent_id Subscription parent ID.
     * @param string       $cycle_key Cycle.
     * @param list<string> $states    States in which it can be worked on.
     * @return array<string, mixed>|string The claim, or the result.
     */
    private static function claim(int $parent_id, string $cycle_key, array $states) {
        TakeoverState::refresh();
        if (Quiesce::is_active()) {
            return self::BUSY;
        }
        $claim = CycleClaim::get($cycle_key);
        return $claim !== null && (int) $claim['parent_order_id'] === $parent_id && in_array((string) $claim['state'], $states, true)
            ? $claim
            : self::GONE;
    }

    /**
     * @param array<string, mixed> $claim Claim.
     * @return string One of the results above.
     */
    private static function ask(array $claim): string {
        $found = RenewalSettlement::check_now($claim);
        if ($found === RenewalSettlement::ENDED) {
            $ended = CycleClaim::get((string) $claim['cycle_key']);
            $is_paid = $ended !== null && !empty($ended['payment_id']);
            self::note($claim, sprintf(
                $is_paid
                    /* translators: %s: order ID. */
                    ? __('An automatic renewal charge was checked by hand (renewal order #%s). UPayments confirms that it was paid.', 'supcheckout')
                    /* translators: %s: order ID. */
                    : __('An automatic renewal charge was checked by hand (renewal order #%s). UPayments confirms that it was not paid.', 'supcheckout'),
                (string) $claim['renewal_order_id']
            ));
            return $is_paid ? self::PAID : self::DECLINED;
        }
        $results = array(RenewalSettlement::ASK_LATER => self::ASK_LATER, OpenCycles::OTHER_PAYMENT => self::OTHER_PAYMENT, OpenCycles::NOT_SAVED => self::NOT_SAVED, OpenCycles::RESULT_UNKNOWN => self::NO_PAYMENT_NOW);
        return isset($results[$found]) ? $results[$found] : self::NOT_FINAL;
    }

    /**
     * A renewal order without a charge is removed. One that was charged ends as failed, as
     * after a decline: if UPayments reports a payment later, it is still recorded there.
     *
     * @param array<string, mixed> $claim Claim, as it was held.
     * @return bool
     */
    private static function close_renewal_order(array $claim): bool {
        $order_id = (int) $claim['renewal_order_id'];
        if (OpenCycles::was_never_sent($claim) && OpenCycles::discard_order((int) $claim['parent_order_id'], $claim)) {
            return true;
        }
        return self::change($order_id, static function ($order) {
            if (RenewalOrder::is_waiting($order)) {
                $order->update_status('failed', __('Closed by hand without a payment.', 'supcheckout'));
            }
        }, static function ($order) {
            return !RenewalOrder::is_waiting($order);
        });
    }

    /**
     * Some reasons are saved outside the claim and would hold every later renewal as well.
     *
     * @param array<string, mixed> $claim     Claim, as it was held.
     * @param string               $until_gmt Nothing before this date is charged any more.
     * @return bool
     */
    private static function remove_reason(array $claim, string $until_gmt): bool {
        $parent_id = (int) $claim['parent_order_id'];
        switch ($claim['hold_reason']) {
            case OpenCycles::HISTORY_UNCLEAR:
                return CycleClaim::end_unreadable_periods($parent_id, $until_gmt);
            case OpenCycles::LEGACY_ATTEMPT:
                return self::change($parent_id, static function ($parent) {
                    Keys::delete_order_meta($parent, '_upay_last_attempt_at');
                    $parent->save();
                }, static function ($parent) {
                    return (string) Keys::read_order_meta($parent, '_upay_last_attempt_at') === '';
                });
            case OpenCycles::COPIES_DIFFER:
                return self::change($parent_id, static function ($parent) {
                    BillingStateDivergence::settle($parent);
                    $parent->save();
                }, static function ($parent) {
                    return !BillingStateDivergence::found($parent);
                });
            default:
                return true;
        }
    }

    /**
     * Changes an order under its lock and proves it on the saved order.
     *
     * @param int                      $order_id Order ID.
     * @param callable(\WC_Order):void $change   Changes and saves it.
     * @param callable(\WC_Order):bool $is_done  Asked of the order as it is saved.
     * @return bool True when it is done, or the order does not exist.
     */
    private static function change(int $order_id, callable $change, callable $is_done): bool {
        if (self::order($order_id) === null) {
            return true;
        }
        $lock = OrderLock::acquire($order_id);
        if ($lock === null) {
            return false;
        }
        try {
            $order = self::order($order_id);
            if ($order !== null) {
                $change($order);
                $order = self::order($order_id);
            }
            return $order === null || $is_done($order);
        } catch (\Throwable $e) {
            self::log('order_not_saved', $order_id);
            return false;
        } finally {
            OrderLock::release($order_id, $lock);
        }
    }

    /** One private note on the subscription, in the name of the person who is logged in. */
    private static function note(array $claim, string $note): void {
        $parent_id = (int) $claim['parent_order_id'];
        try {
            $parent = self::order($parent_id);
            if ($parent !== null) {
                $parent->add_order_note(esc_html($note), 0, true);
                return;
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        self::log('note_not_written', $parent_id);
    }

    /** @phpstan-impure Another process may have saved or deleted it since. */
    private static function order(int $order_id): ?\WC_Order {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        return $order instanceof \WC_Order ? $order : null;
    }

    private static function log(string $code, int $order_id): void {
        wc_get_logger()->warning('Renewal closed by hand: ' . $code, array('source' => 'upayments-cron', 'order_id' => $order_id, 'user_id' => get_current_user_id()));
    }

    private function __construct() {}
}
