<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Takeover\Keys;

/** When a subscription parent is due next, by its own dates. */
final class BillingDates {
    /** Earlier years are placeholders ("0000-00-00") or damaged data. */
    private const EARLIEST_YEAR = 2000;

    /**
     * @param \WC_Order $order    Subscription parent.
     * @param string    $plan     Plan.
     * @param int       $interval Interval.
     * @return \DateTime|null Null when the order has no date at all.
     * @throws \UnexpectedValueException When the saved date or the plan cannot be read: a
     *                                   guess could charge the customer early or twice.
     */
    public static function next_due($order, string $plan, int $interval): ?\DateTime {
        $start = Keys::read_order_meta($order, '_upay_last_billed_at')
            ?: $order->get_date_paid()
            ?: $order->get_date_completed()
            ?: $order->get_date_created();
        if (!$start) {
            return null;
        }
        $start = $start instanceof \DateTimeInterface
            ? new \DateTime($start->format('Y-m-d H:i:s'), $start->getTimezone())
            : self::parse($start);
        $due = self::after($start, $plan, $interval);
        if ($due === null) {
            throw new \UnexpectedValueException('unreadable_plan');
        }
        return $due;
    }

    /**
     * @param \DateTime $start    Start of a period.
     * @param string    $plan     Plan.
     * @param int       $interval Interval.
     * @return \DateTime|null Its end; null for a plan or interval that gives no later date.
     */
    public static function after(\DateTime $start, string $plan, int $interval): ?\DateTime {
        $end = $interval > 0 ? Scheduler::getNextBillingDate($start, $plan, $interval) : null;
        return $end !== null && $end > $start ? $end : null;
    }

    /**
     * @param mixed $date Stored date.
     * @return \DateTime
     * @throws \UnexpectedValueException When it is not one real calendar date.
     */
    private static function parse($date): \DateTime {
        $parts = is_string($date) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?![0-9])/', $date) === 1 ? date_parse($date) : null;
        if ($parts === null || $parts['error_count'] > 0 || $parts['warning_count'] > 0 || $parts['year'] < self::EARLIEST_YEAR) {
            throw new \UnexpectedValueException('unreadable_billing_date');
        }
        return new \DateTime($date);
    }

    private function __construct() {}
}
