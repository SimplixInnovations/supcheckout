<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * The orders (and products) a takeover step could not save, or that a payment holds, so the
 * step can say which ones stopped it: in its report (WP-CLI, REST, the admin operation) and in
 * the WooCommerce log. IDs and exception class names only: an exception message can hold
 * personal data.
 *
 * WooCommerce's order save() catches an \Exception from another plugin's hook, logs it and
 * returns as if it had saved; a PHP \Error leaves it. The first kind has no exception class
 * here: the engines find it by reading the object again.
 */
final class BlockedObjects {
    public const ORDERS = 'orders';
    public const PRODUCTS = 'products';
    public const LOCKED_ORDERS = 'locked_orders';

    /** IDs listed per group; `count` is always the total. */
    public const LIST_LIMIT = 10;
    public const LOG_SOURCE = 'supcheckout-takeover';

    /** @var array<string, array{count:int, ids:list<int>, exceptions:list<string>}> */
    private $groups;

    /** @param array<string, array{count:int, ids:list<int>, exceptions:list<string>}>|null $groups groups() of an earlier step. */
    public function __construct($groups = null) {
        $this->groups = ($groups === null ? array() : $groups) + self::none();
    }

    /** @return array<string, array{count:int, ids:list<int>, exceptions:list<string>}> Every group, empty. */
    public static function none() {
        return array_fill_keys(array(self::ORDERS, self::PRODUCTS, self::LOCKED_ORDERS), array('count' => 0, 'ids' => array(), 'exceptions' => array()));
    }

    /**
     * @param string      $group     A group constant.
     * @param int         $id        Object ID.
     * @param string|null $exception class_of() what the save threw, null when it threw nothing.
     * @return void
     */
    public function add($group, $id, $exception = null) {
        $entry = $this->groups[$group];
        ++$entry['count'];
        if (count($entry['ids']) < self::LIST_LIMIT) {
            $entry['ids'][] = (int) $id;
        }
        if ($exception !== null && !in_array($exception, $entry['exceptions'], true) && count($entry['exceptions']) < self::LIST_LIMIT) {
            $entry['exceptions'][] = $exception;
        }
        $this->groups[$group] = $entry;
    }

    /** Forget the locked orders: the step tries them again. */
    public function retry_locked() {
        $this->groups[self::LOCKED_ORDERS] = self::none()[self::LOCKED_ORDERS];
    }

    /** @return bool Whether an order or product could not be saved. */
    public function has_unsaved() {
        return $this->groups[self::ORDERS]['count'] + $this->groups[self::PRODUCTS]['count'] > 0;
    }

    /**
     * @param bool $counted Whether the clean-up has tried every order, so their number is known.
     * @return string The switch back is done and only the clean-up is open: said before anything else.
     */
    public function switched_back($counted) {
        $orders = $counted ? $this->groups[self::ORDERS]['count'] : 0;
        if ($orders === 0) {
            return __('The store is back on the UPayments gateway settings; only the clean-up is still open.', 'supcheckout');
        }
        /* translators: %d: how many orders. */
        return sprintf(_n('The store is back on the UPayments gateway settings; %d order still needs cleaning up.', 'The store is back on the UPayments gateway settings; %d orders still need cleaning up.', $orders, 'supcheckout'), $orders);
    }

    /** @return string|null The first group where a save threw an error WooCommerce did not catch. */
    public function thrown() {
        foreach (array(self::ORDERS, self::PRODUCTS) as $group) {
            if ($this->groups[$group]['exceptions'] !== array()) {
                return $group;
            }
        }
        return null;
    }

    /**
     * @param \Throwable $e Exception.
     * @return string Its class name, without the file path PHP adds to an anonymous class.
     */
    public static function class_of(\Throwable $e) {
        return explode("\0", get_class($e))[0];
    }

    /** @return array<string, array{count:int, ids:list<int>, exceptions:list<string>}> */
    public function groups() {
        return $this->groups;
    }

    /**
     * Log the stop and return what the engine puts in its report as `blocked`.
     *
     * @param string $step  Takeover step (rollback, abort, cutover, copy, finalize).
     * @param string $error Its error code.
     * @return array<string, mixed> The groups that have an entry, plus `hint`; empty when nothing blocked.
     */
    public function stopped($step, $error) {
        $report = $this->report();
        if ($report === array() || !function_exists('wc_get_logger')) {
            return $report;
        }
        $parts = array();
        foreach ($this->groups as $group => $entry) {
            if ($entry['count'] > 0) {
                $parts[] = $group . ' ' . self::ids($entry) . ' (' . $entry['count'] . ' in total)' . ($entry['exceptions'] === array() ? '' : ' ' . implode(', ', $entry['exceptions']));
            }
        }
        try {
            wc_get_logger()->warning('Takeover ' . $step . ' stopped (' . $error . '): ' . implode('; ', $parts), array('source' => self::LOG_SOURCE));
        } catch (\Throwable $e) {
            // The report already says it; a failing logger must not change the step's result.
            return $report;
        }
        return $report;
    }

    /** @return array<string, mixed> The groups that have an entry, plus `hint`; empty when there is none. */
    public function report() {
        $report = array_filter($this->groups, static function ($entry) {
            return $entry['count'] > 0;
        });
        return $report === array() ? array() : $report + array('hint' => $this->hint());
    }

    /**
     * @param mixed $report An engine report.
     * @return string|null The hint of its `blocked` entry.
     */
    public static function hint_of($report) {
        return is_array($report) && isset($report['blocked']['hint']) ? (string) $report['blocked']['hint'] : null;
    }

    /** @return string What stopped the step and what to do. */
    private function hint() {
        $orders = $this->groups[self::ORDERS];
        $products = $this->groups[self::PRODUCTS];
        $locked = $this->groups[self::LOCKED_ORDERS];
        $text = array();
        if ($orders['count'] > 0) {
            /* translators: 1: list of order IDs, 2: how many orders. */
            $text[] = sprintf(__('Orders that could not be saved: %1$s (%2$d in total).', 'supcheckout'), self::ids($orders), $orders['count']);
        }
        if ($products['count'] > 0) {
            /* translators: 1: list of product IDs, 2: how many products. */
            $text[] = sprintf(__('Products that could not be saved: %1$s (%2$d in total).', 'supcheckout'), self::ids($products), $products['count']);
        }
        if ($text !== array()) {
            $exceptions = array_unique(array_merge($orders['exceptions'], $products['exceptions']));
            $text[] = $exceptions === array()
                ? __('The order notes and WooCommerce > Status > Logs show the error.', 'supcheckout')
                /* translators: %s: PHP error class names, for example TypeError. */
                : sprintf(__('Error type: %s.', 'supcheckout'), implode(', ', array_slice($exceptions, 0, 3)));
            $text[] = __('Another plugin is the usual cause: fix or deactivate it, then run this step again. The store keeps working meanwhile.', 'supcheckout');
        }
        if ($locked['count'] > 0) {
            /* translators: 1: list of order IDs, 2: how many orders. */
            $text[] = sprintf(__('Orders held by a payment in progress: %1$s (%2$d in total). Let the payment finish, then run this step again.', 'supcheckout'), self::ids($locked), $locked['count']);
        }
        return implode(' ', $text);
    }

    /**
     * @param array{count:int, ids:list<int>, exceptions:list<string>} $entry Group.
     * @return string
     */
    private static function ids(array $entry) {
        return implode(', ', $entry['ids']) . ($entry['count'] > count($entry['ids']) ? ', ...' : '');
    }
}
