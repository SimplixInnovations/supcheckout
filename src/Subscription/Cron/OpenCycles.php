<?php

namespace Simplixi\SUPCheckout\Subscription\Cron;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\AutoDeductPayload;
use Simplixi\SUPCheckout\Subscription\AutoDeductResultVerifier;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;
use Simplixi\SUPCheckout\Subscription\RenewalOrder;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * The cycles of a parent that are not settled: what may end them, and what the merchant is
 * told. A cycle whose request may have been sent ends only by a proven result or a person.
 */
final class OpenCycles {
    /** Why a cycle is held (the claim's hold_reason). */
    public const RESULT_UNKNOWN = 'result_unknown';
    public const LEGACY_ATTEMPT = 'legacy_attempt';
    public const COPIES_DIFFER = 'copies_differ';
    public const CUSTOMER_DETAILS = 'customer_details';
    public const MISSED_PERIODS = 'missed_periods';
    public const HISTORY_UNCLEAR = 'history_unclear';
    public const PARENT_CHANGED = 'parent_changed';
    public const RENEWAL_ORDER = 'renewal_order';
    public const CLAIM_INCOMPLETE = 'claim_incomplete';
    /** After the charge: UPayments answered about another payment. */
    public const OTHER_PAYMENT = 'other_payment';
    /** After the charge: UPayments took the money and the store could not record it. */
    public const NOT_SAVED = 'not_saved';

    /** Holds made before any request. Every other reason, and none, counts as maybe sent. */
    private const NEVER_SENT = array(
        self::COPIES_DIFFER,
        self::CUSTOMER_DETAILS,
        self::MISSED_PERIODS,
        self::HISTORY_UNCLEAR,
        self::PARENT_CHANGED,
        self::RENEWAL_ORDER,
        self::CLAIM_INCOMPLETE,
    );

    /**
     * The open cycle that stops this parent, if there is one.
     *
     * A claim left by a worker that ended before its request never charged anyone: it is kept
     * for reclaim_stale_claimed() when it is this same cycle, and removed otherwise, so the
     * claim that is charged always records the period the customer pays for.
     *
     * @param \WC_Order    $order          Subscription parent.
     * @param CycleHistory $history        Its claims.
     * @param string       $cycle_key      The cycle about to be charged.
     * @param string       $cycle_due_gmt  Its due date.
     * @param string       $period_end_gmt The end of its period.
     * @return array<string, mixed>|null The claim row.
     */
    public static function blocking($order, CycleHistory $history, string $cycle_key, string $cycle_due_gmt, string $period_end_gmt): ?array {
        foreach ($history->open as $row) {
            $state = (string) $row['state'];
            if ($state === CycleClaim::STATE_HELD) {
                if (self::reason_is_gone($order, $row) && self::close_held($order, $row)) {
                    continue;
                }
                self::tell_merchant((int) $order->get_id(), $row);
                return $row;
            }
            if ($state !== CycleClaim::STATE_CLAIMED || !CycleClaim::is_stale_claimed($row)) {
                return $row;
            }
            $is_this_cycle = (string) $row['cycle_key'] === $cycle_key
                && (string) $row['cycle_due_gmt'] === $cycle_due_gmt
                && (string) $row['period_end_gmt'] === $period_end_gmt;
            if (!$is_this_cycle && !self::remove_claimed((int) $order->get_id(), $row)) {
                return CycleClaim::get((string) $row['cycle_key']) ?: $row;
            }
        }
        return null;
    }

    /**
     * Holds a claim this worker owns and tells the merchant once.
     *
     * @param int      $parent_id   Subscription parent ID.
     * @param string   $cycle_key   Cycle.
     * @param string   $owner_token This worker's token.
     * @param string   $reason      One of the reasons above.
     * @param int|null $curl_errno  Transport result, after a request.
     * @param int|null $http_status HTTP status, after a request.
     * @return void
     */
    public static function hold(int $parent_id, string $cycle_key, string $owner_token, string $reason, ?int $curl_errno = null, ?int $http_status = null): void {
        CycleClaim::mark_held($cycle_key, $owner_token, $curl_errno, $http_status, $reason);
        $row = CycleClaim::get($cycle_key);
        if ($row !== null && (string) $row['state'] === CycleClaim::STATE_HELD) {
            self::tell_merchant($parent_id, $row);
        }
    }

    /**
     * Removes the renewal order a claim made before its request, if there is one.
     *
     * @param int                  $parent_id Subscription parent ID.
     * @param array<string, mixed> $row       A claim that was never sent.
     * @return bool True when the claim has no renewal order any more.
     */
    public static function discard_order(int $parent_id, array $row): bool {
        return empty($row['provider_order_id']) || RenewalOrder::discard_unsent(
            $parent_id,
            (string) $row['provider_order_id'],
            empty($row['renewal_order_id']) ? null : (int) $row['renewal_order_id']
        );
    }

    /**
     * The subscription ended: closes the claims that certainly never sent a request, with
     * their renewal orders. Does nothing while automatic renewal charges are switched off.
     *
     * @param \WC_Order $order Subscription parent.
     * @return void
     */
    public static function close_ended($order): void {
        if (AutoDeductResultVerifier::can_verify_success()) {
            self::close_unsent($order);
        }
    }

    /** @param \WC_Order $order Subscription parent. */
    private static function close_unsent($order): void {
        // A paused subscription goes on later, with the claim it has.
        if (Keys::read_order_meta($order, '_upay_subscription_status') !== 'cancelled'
            && !$order->has_status(array('cancelled', 'refunded', 'failed', 'trash'))
        ) {
            return;
        }
        try {
            foreach (CycleHistory::of((int) $order->get_id())->open as $row) {
                if (CycleClaim::is_stale_claimed($row)) {
                    self::remove_claimed((int) $order->get_id(), $row);
                } elseif (self::was_never_sent($row)) {
                    self::close_held($order, $row);
                }
            }
        } catch (\Throwable $e) {
            wc_get_logger()->warning(
                'The open renewal claims of an ended subscription could not be closed.',
                array('source' => 'upayments-cron', 'order_id' => $order->get_id())
            );
        }
    }

    /**
     * @param array<string, mixed> $row Claim row.
     * @return bool True only when this cycle certainly sent no request.
     */
    private static function was_never_sent(array $row): bool {
        return (string) $row['state'] === CycleClaim::STATE_HELD
            && empty($row['dispatched_gmt'])
            && empty($row['track_id'])
            && empty($row['payment_id'])
            && in_array($row['hold_reason'], self::NEVER_SENT, true);
    }

    /**
     * @param \WC_Order            $order Subscription parent.
     * @param array<string, mixed> $row   Held claim.
     * @return bool True when the cycle can go on without a person.
     */
    private static function reason_is_gone($order, array $row): bool {
        if (!self::was_never_sent($row)) {
            return false;
        }
        if ($row['hold_reason'] === self::COPIES_DIFFER) {
            return BillingStateDivergence::is_over($order, (string) $row['created_gmt']);
        }
        return $row['hold_reason'] === self::CUSTOMER_DETAILS && AutoDeductPayload::missing_customer_details($order) === array();
    }

    /**
     * @param \WC_Order            $order Subscription parent.
     * @param array<string, mixed> $row   A held claim that was never sent.
     * @return bool True when it is gone.
     */
    private static function close_held($order, array $row): bool {
        return self::discard_order((int) $order->get_id(), $row) && CycleClaim::release_unsent_hold($row);
    }

    /**
     * Removes a stale `claimed` row. A renewal order that cannot be removed holds the cycle.
     *
     * @param int                  $parent_id Subscription parent ID.
     * @param array<string, mixed> $row       Claim row.
     * @return bool True when nothing of the attempt is left.
     */
    private static function remove_claimed(int $parent_id, array $row): bool {
        $cycle_key = (string) $row['cycle_key'];
        $owner_token = CycleClaim::new_owner_token();
        if (!CycleClaim::reclaim_stale_claimed($cycle_key, $parent_id, $owner_token)) {
            return false;
        }
        // Read again: another worker may have reclaimed it and made an order since.
        $row = CycleClaim::get($cycle_key);
        if ($row !== null && self::discard_order($parent_id, $row)) {
            return CycleClaim::release_claimed($cycle_key, $owner_token);
        }
        self::hold($parent_id, $cycle_key, $owner_token, self::RENEWAL_ORDER);
        return false;
    }

    /**
     * One private order note per held cycle. The mark is written first, so two workers or a
     * failed note never give a second one. Never throws.
     *
     * @param int                  $parent_id Subscription parent ID.
     * @param array<string, mixed> $row       Held claim.
     * @return void
     */
    private static function tell_merchant(int $parent_id, array $row): void {
        try {
            if (!empty($row['noted_gmt']) || !CycleClaim::mark_noted((string) $row['cycle_key'])) {
                return;
            }
            $order = wc_get_order($parent_id);
            if ($order instanceof \WC_Order) {
                $order->add_order_note(self::note($order, $row));
            }
        } catch (\Throwable $e) {
            wc_get_logger()->warning(
                'The note about a held renewal could not be written.',
                array('source' => 'upayments-cron', 'order_id' => $parent_id)
            );
        }
    }

    /**
     * @param \WC_Order            $order Subscription parent.
     * @param array<string, mixed> $row   Held claim.
     * @return string
     */
    private static function note($order, array $row): string {
        $reason = (string) $row['hold_reason'];
        $is_sent = !self::was_never_sent($row);
        if ($is_sent && !in_array($reason, array(self::OTHER_PAYMENT, self::NOT_SAVED), true)) {
            $reason = self::RESULT_UNKNOWN;
        }
        if ($reason === self::COPIES_DIFFER && BillingStateDivergence::is_recorded($order)) {
            return __('This automatic renewal is on hold and no charge was sent. The billing dates or the status saved by SUPCheckout and by the official UPayments plugin were different during a switch or a rollback, so the customer may already have paid. Check the UPayments dashboard. SUPCheckout does not continue by itself.', 'supcheckout');
        }
        if ($reason === self::COPIES_DIFFER) {
            return __('This automatic renewal is on hold and no charge was sent. The billing dates or the status saved by SUPCheckout and by the official UPayments plugin differ, so the customer may already have paid. Check the UPayments dashboard. SUPCheckout continues by itself only if both copies are still there and are the same again before the next billing date.', 'supcheckout');
        }
        if ($reason === self::CUSTOMER_DETAILS) {
            return sprintf(
                /* translators: %s: list of the missing details, for example "name, phone number". */
                __('This automatic renewal is on hold and no charge was sent, because UPayments needs customer details that this order does not have: %s. Add them to the billing details of this order. If you do this before the next billing date, SUPCheckout continues by itself.', 'supcheckout'),
                self::missing_details($order)
            );
        }
        $sentences = array();
        if ($reason === self::RESULT_UNKNOWN) {
            $sentences[] = __('The result of an automatic renewal charge is not known, and SUPCheckout does not send it again. Before you collect this renewal, check the UPayments dashboard for the payment, so the customer is not charged twice.', 'supcheckout');
        } elseif ($reason === self::OTHER_PAYMENT) {
            $sentences[] = __('What UPayments says about an automatic renewal charge does not match this renewal, so SUPCheckout did not record a payment and does not send the charge again. Before you collect this renewal, check the UPayments dashboard for the payment, so the customer is not charged twice.', 'supcheckout');
        } elseif ($reason === self::NOT_SAVED) {
            $sentences[] = __('UPayments confirms that an automatic renewal was paid, but SUPCheckout could not save the payment. Do not collect this renewal again. Another plugin may have stopped the renewal order or this order from being saved.', 'supcheckout');
        } else {
            $sentences[] = __('This automatic renewal is on hold and no charge was sent. Collect it manually or send the customer a payment link.', 'supcheckout');
            $sentences[] = self::explanation($reason);
        }
        if (!empty($row['renewal_order_id']) && ($is_sent || wc_get_order((int) $row['renewal_order_id']) instanceof \WC_Order)) {
            /* translators: %s: order ID. */
            $sentences[] = sprintf(__('Renewal order: #%s.', 'supcheckout'), (string) $row['renewal_order_id']);
        }
        if (!empty($row['track_id'])) {
            /* translators: %s: track ID given by UPayments. */
            $sentences[] = sprintf(__('UPayments track ID: %s.', 'supcheckout'), (string) $row['track_id']);
        }
        return implode(' ', $sentences);
    }

    /** @param string $reason A reason with no note of its own. */
    private static function explanation(string $reason): string {
        switch ($reason) {
            case self::MISSED_PERIODS:
                return __('At least one whole billing period passed without an automatic charge. SUPCheckout does not collect missed renewals. Check first whether the customer already paid for them another way.', 'supcheckout');
            case self::HISTORY_UNCLEAR:
                return __('The period that the last automatic charge paid for cannot be read.', 'supcheckout');
            case self::PARENT_CHANGED:
                return __('The total or the currency of this order changed while the renewal was being prepared.', 'supcheckout');
            case self::RENEWAL_ORDER:
                return __('The renewal order could not be saved as it should be. Another plugin may have changed it.', 'supcheckout');
            default:
                return __('The saved data of this renewal is not complete.', 'supcheckout');
        }
    }

    /** @param \WC_Order $order Subscription parent. */
    private static function missing_details($order): string {
        $labels = array(
            'name' => __('name', 'supcheckout'),
            'email' => __('email address', 'supcheckout'),
            'mobile' => __('phone number', 'supcheckout'),
        );
        return implode(
            /* translators: Between the items of a list. */
            _x(', ', 'list separator', 'supcheckout'),
            array_intersect_key($labels, array_flip(AutoDeductPayload::missing_customer_details($order)))
        );
    }

    private function __construct() {}
}
