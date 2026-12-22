<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\Cron\Scheduler;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * When a subscription parent is due next, by its own dates.
 *
 * All of it is in the time zone of the store. "One month later" depends on the zone at the end
 * of a month (22:00 on 31 January in UTC is 1 February in Kuwait), and the saved date of the
 * last billing is in the store's time, as the official UPayments plugin writes it.
 */
final class BillingDates {
    /** Earlier years are placeholders ("0000-00-00") or damaged data. */
    private const EARLIEST_YEAR = 2000;
    private const LAST_BILLED = '_upay_last_billed_at';

    /**
     * @param \WC_Order $order    Subscription parent.
     * @param string    $plan     Plan.
     * @param int       $interval Interval.
     * @return \DateTime|null Null when the order has no date at all.
     * @throws \UnexpectedValueException When the saved date or the plan cannot be read: a
     *                                   guess could charge the customer early or twice.
     */
    public static function next_due($order, string $plan, int $interval): ?\DateTime {
        $start = Keys::read_order_meta($order, self::LAST_BILLED)
            ?: $order->get_date_paid()
            ?: $order->get_date_completed()
            ?: $order->get_date_created();
        if (!$start) {
            return null;
        }
        $due = self::after($start instanceof \DateTimeInterface ? $start : self::parse($start), $plan, $interval);
        if ($due === null) {
            throw new \UnexpectedValueException('unreadable_plan');
        }
        return $due;
    }

    /**
     * @param \DateTimeInterface $start    Start of a period.
     * @param string             $plan     Plan.
     * @param int                $interval Interval.
     * @return \DateTime|null Its end; null for a plan or interval that gives no later date.
     */
    public static function after(\DateTimeInterface $start, string $plan, int $interval): ?\DateTime {
        $start = self::local($start->getTimestamp());
        $end = $interval > 0 ? Scheduler::getNextBillingDate($start, $plan, $interval) : null;
        return $end !== null && $end > $start ? $end : null;
    }

    /**
     * Records that a subscription is billed from a date on. Its next due date is then one
     * interval later. An earlier date never replaces a later one.
     *
     * @param \WC_Order $order  Subscription parent, under its lock. The caller saves it.
     * @param string    $from_gmt MySQL datetime, GMT.
     * @return bool Whether the order changed.
     */
    public static function set_billed_from($order, string $from_gmt): bool {
        if (self::is_billed_from($order, $from_gmt)) {
            return false;
        }
        Keys::update_order_meta($order, self::LAST_BILLED, self::local((int) strtotime($from_gmt . ' UTC'))->format('Y-m-d H:i:s'));
        return true;
    }

    /**
     * @param \WC_Order $order    Subscription parent.
     * @param string    $from_gmt MySQL datetime, GMT.
     * @return bool Whether the saved billing date is that one or a later one.
     */
    public static function is_billed_from($order, string $from_gmt): bool {
        try {
            $billed = self::parse(Keys::read_order_meta($order, self::LAST_BILLED))->getTimestamp();
        } catch (\UnexpectedValueException $e) {
            return false;
        }
        // The hour that a clock change repeats has one text and two times.
        $from = self::local((int) strtotime($from_gmt . ' UTC'))->format('Y-m-d H:i:s');
        return $billed >= self::parse($from)->getTimestamp();
    }

    private static function local(int $timestamp): \DateTime {
        return (new \DateTime('@' . $timestamp))->setTimezone(wp_timezone());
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
        return new \DateTime($date, wp_timezone());
    }

    private function __construct() {}
}
