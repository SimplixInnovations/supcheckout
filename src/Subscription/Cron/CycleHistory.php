<?php

namespace Simplixi\SUPCheckout\Subscription\Cron;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\BillingDates;

/**
 * What the billing table already says about one parent: the cycles that are still open, how
 * many have ended, and until when those reach. A cycle that ended without a payment counts
 * too: its period is not charged again. Read-only.
 */
final class CycleHistory {
    private const PLANS = array('monthly', 'yearly', 'weekly', 'daily', 'quarterly');
    /** The longest interval looked for in an old key. */
    private const LONGEST_INTERVAL = 366;

    /** @var list<array<string, mixed>> Claims that are not resolved, oldest first. */
    public $open = array();
    /** @var int Resolved claims. */
    public $charged = 0;
    /** @var int|null The end of the last period that is paid or closed (Unix time). */
    public $paid_until = null;
    /** @var bool False when an earlier charge does not say which period it paid for. */
    public $is_clear = true;

    /**
     * @param int $parent_id Subscription parent ID.
     * @return self
     * @throws \RuntimeException When the table cannot be read.
     */
    public static function of(int $parent_id): self {
        global $wpdb;
        $table = CycleClaim::table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; the decision to charge needs the live claims.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE parent_order_id = %d AND (state <> %s OR period_end_gmt IS NULL) ORDER BY created_gmt ASC, cycle_key ASC',
            $table,
            $parent_id,
            CycleClaim::STATE_RESOLVED
        ), ARRAY_A);
        self::require_read(is_array($rows));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; the decision to charge needs the live claims.
        $charged = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS cycles, MAX(period_end_gmt) AS paid_until FROM %i WHERE parent_order_id = %d AND state = %s',
            $table,
            $parent_id,
            CycleClaim::STATE_RESOLVED
        ), ARRAY_A);
        self::require_read(is_array($charged) && isset($charged['cycles']));

        $history = new self();
        $history->charged = (int) $charged['cycles'];
        $history->extend(isset($charged['paid_until']) ? (string) $charged['paid_until'] : null);
        foreach ($rows as $row) {
            if ((string) $row['state'] === CycleClaim::STATE_RESOLVED) {
                $history->read_old_charge($row, $parent_id);
            } else {
                $history->open[] = $row;
            }
        }
        return $history;
    }

    /**
     * When the next period to charge starts. The engine charges by this date, and every date
     * that is shown to a person comes from here too.
     *
     * A new period never starts inside one that is paid or closed. The dates of the parent can
     * be edited; the period that a claim recorded cannot.
     *
     * @param \WC_Order $order    Subscription parent.
     * @param string    $plan     Plan.
     * @param int       $interval Interval.
     * @return \DateTime|null Null when the order has no date at all.
     * @throws \UnexpectedValueException When the saved date or the plan cannot be read.
     */
    public function next_due($order, string $plan, int $interval): ?\DateTime {
        $due = BillingDates::next_due($order, $plan, $interval);
        if ($due === null || $this->paid_until === null || $this->paid_until <= $due->getTimestamp()) {
            return $due;
        }
        return (new \DateTime('@' . $this->paid_until))->setTimezone($due->getTimezone());
    }

    /**
     * A charge recorded before the period was: its key was made from the due date, the plan
     * and the interval, so they can be found again.
     *
     * @param array<string, mixed> $row       Resolved row.
     * @param int                  $parent_id Subscription parent ID.
     * @return void
     */
    private function read_old_charge(array $row, int $parent_id): void {
        $due = strtotime((string) $row['cycle_due_gmt'] . ' UTC');
        foreach ($due === false ? array() : self::PLANS as $plan) {
            for ($interval = 1; $interval <= self::LONGEST_INTERVAL; $interval++) {
                if (hash_equals(CycleClaim::old_cycle_key($parent_id, $due, $plan, $interval), (string) $row['cycle_key'])) {
                    $end = BillingDates::after(new \DateTime('@' . $due), $plan, $interval);
                    $this->extend($end === null ? null : CycleClaim::format_gmt_datetime($end));
                    return;
                }
            }
        }
        $this->is_clear = false;
    }

    /** @param string|null $period_end_gmt MySQL datetime, GMT. */
    private function extend(?string $period_end_gmt): void {
        if ($period_end_gmt === null) {
            return;
        }
        $end = strtotime($period_end_gmt . ' UTC');
        if ($end === false) {
            $this->is_clear = false;
            return;
        }
        $this->paid_until = $this->paid_until === null ? $end : max($this->paid_until, $end);
    }

    /** @throws \RuntimeException When the last read failed. */
    private static function require_read(bool $has_result): void {
        global $wpdb;
        if (!$has_result || !empty($wpdb->last_error)) {
            throw new \RuntimeException('billing_history_unreadable');
        }
    }

    private function __construct() {}
}
