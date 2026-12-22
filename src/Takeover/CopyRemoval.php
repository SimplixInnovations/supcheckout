<?php

namespace Simplixi\SUPCheckout\Takeover;

use Simplixi\SUPCheckout\Payment\OrderLock;
use Simplixi\SUPCheckout\Subscription\BillingStateDivergence;

defined('ABSPATH') || exit;

/**
 * Removal of the takeover's new-name copies after a rollback or abort (Sub-project 0b
 * Task 10). It runs only after the transition (rolled_back, or preflight_ok for an abort):
 * reads are legacy-only and runtime writes reach the legacy names only, so the copies are
 * unreachable and nothing recreates them.
 *
 * One step() is one bounded unit of a phase; the caller persists `progress` after each, so
 * a killed process resumes where it stopped. Every unit is idempotent.
 *
 * Phases, in order:
 * - cron: every WP-Cron event under a Keys::cron_hooks() new name moves back to its legacy
 *   name: a legacy event with the same arguments (at any time) is kept, a missing one is
 *   recreated from the new event (same time, arguments and recurrence), then the new event
 *   is unscheduled. That covers the cutover's journaled twins and every reconcile the
 *   runtime scheduled under the new name while cut over; after preflight_ok only the legacy
 *   names have callbacks, so nothing scheduled is lost;
 * - orders (ORDER_BATCH per step, under the per-order lock): a `supcheckout` payment_method
 *   that an in-flight cut-over request still wrote becomes `upayments` (journaled), and every
 *   new Keys::order_meta() key and Keys::takeover_markers() meta is deleted, in one save().
 *   After a rollback, a value that is still only under its new name (its back-sync save was
 *   lost) is first moved to the legacy name, saved and read back: without that proof the
 *   order keeps its copies. An order in $differed gets its BillingStateDivergence record in
 *   the same way first, because without the copies nothing else shows the difference. An
 *   order that is not in it but has a later billing date under the new name is left alone and
 *   returned in `differed`: the caller saves it to its progress and calls again. An order
 *   that cannot be saved is reported (BlockedObjects) and the batch goes on;
 * - users: every new user key, including H12 provenance under the new prefix;
 * - products: new Keys::product_meta() keys and takeover markers, in the same way;
 * - options: every new-name option copy, except gateway settings kept for a
 *   `settings_diverged` conflict (the pre-transition back-sync filled or reported the rest);
 * - table: every row of the new billing-attempts table (the table itself stays).
 *
 * Records: per option and cron event, and one entry per object batch, all audit-only
 * (`none:rollback_removal`), so no rollback ever replays them.
 */
final class CopyRemoval {
    public const PHASE_CRON = 'cron';
    public const PHASE_ORDERS = 'orders';
    public const PHASE_USERS = 'users';
    public const PHASE_PRODUCTS = 'products';
    public const PHASE_OPTIONS = 'options';
    public const PHASE_TABLE = 'table';
    public const PHASE_DONE = 'done';

    public const CONTINUE_RUN = 'continue';
    public const DONE = 'done';
    public const LOCKED = 'locked';
    public const FAILED = 'failed';

    public const AUDIT = 'none:rollback_removal';

    /**
     * Seconds after the transition before a removal may be recorded complete. A request or
     * worker that read the cut-over (or verified) state before the transition can still
     * dual-write new names until it ends. 120 s outlasts PHP's default max_execution_time
     * (30 s), Action Scheduler's 30 s batch time limit, WP-Cron spawn requests and typical
     * proxy timeouts, and equals Cutover::DRAIN_TIMEOUT; Action Scheduler and the billing
     * claims re-read the state per claim anyway. After it, full rescans run until one finds
     * nothing (at most MAX_RESCANS). A process running longer that still writes later leaves
     * a copy the next copy run reports by name (fail closed, never silently used).
     */
    public const SETTLE_SECONDS = 120;
    /** Seconds between settle polls (each one a progress line in WP-CLI). */
    public const SETTLE_POLL = 10;
    /** Full rescans after the settle time before the removal reports `removal_unsettled`. */
    public const MAX_RESCANS = 3;

    /** Tries on one object: the second one covers a write by something else in between. */
    public const ATTEMPTS = 2;

    /** @var int Objects, keys, options, events and rows removed by the current step. */
    private static $removed = 0;

    private const ORDER = array(self::PHASE_CRON, self::PHASE_ORDERS, self::PHASE_USERS, self::PHASE_PRODUCTS, self::PHASE_OPTIONS, self::PHASE_TABLE, self::PHASE_DONE);

    /**
     * @return array{phase:string, cursor:int|string}
     */
    public static function start() {
        return array('phase' => self::PHASE_CRON, 'cursor' => 0);
    }

    /**
     * @param RollbackStore              $store    Store.
     * @param RollbackSystem             $system   Cron.
     * @param array<string, mixed>       $progress {phase, cursor}.
     * @param list<string>               $keep     Option copies kept (gateway settings with a `settings_diverged` conflict).
     * @param BlockedObjects|null        $blocked  Receives the orders and products that keep their copies.
     * @param bool                       $fill     A rollback (not an abort): move values that are only under the new name.
     * @param bool                       $verify   Read each changed object again (the rescans): WooCommerce hides
     *                                             an exception that kept it from being saved.
     * @param list<int>                  $differed Orders whose billing copies differed.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int, differed?:int}
     * @throws \RuntimeException When an audit entry cannot be stored.
     */
    public static function step(RollbackStore $store, RollbackSystem $system, array $progress, array $keep = array(), $blocked = null, $fill = false, $verify = false, array $differed = array()) {
        $blocked = $blocked instanceof BlockedObjects ? $blocked : new BlockedObjects();
        self::$removed = 0;
        $phase = isset($progress['phase']) && in_array($progress['phase'], self::ORDER, true) ? (string) $progress['phase'] : self::PHASE_CRON;
        $cursor = isset($progress['cursor']) ? $progress['cursor'] : 0;
        switch ($phase) {
            case self::PHASE_CRON:
                return self::cron($system);
            case self::PHASE_ORDERS:
                return self::flush_after_batch($store, $phase, self::orders($store, (int) $cursor, $blocked, $fill, $verify, $differed));
            case self::PHASE_USERS:
                return self::flush_after_batch($store, $phase, self::users($store, (int) $cursor));
            case self::PHASE_PRODUCTS:
                return self::flush_after_batch($store, $phase, self::products($store, (int) $cursor, $blocked, $fill, $verify));
            case self::PHASE_OPTIONS:
                return self::options($keep);
            case self::PHASE_TABLE:
                return self::table($store);
            default:
                return self::result(self::DONE, self::PHASE_DONE, 0);
        }
    }

    /**
     * A5-02: the removal walks every candidate within one request, and a rescan (pass 2 and
     * later) loads every order still on the gateway without saving it, so nothing else would
     * evict it. After each batch of an object phase, this request's object cache is flushed
     * (CopyStore::flush_runtime_cache()). A batch keeps its phase in the result; an empty
     * selection moves on to the next phase and holds nothing to drop.
     *
     * @param RollbackStore $store Store.
     * @param string        $phase The object phase that ran.
     * @param array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int} $out Its result.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int} $out, unchanged.
     */
    private static function flush_after_batch(RollbackStore $store, $phase, array $out) {
        if ($out['progress']['phase'] === $phase) {
            $store->flush_runtime_cache();
        }
        return $out;
    }

    /**
     * @param RollbackSystem $system Cron.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function cron(RollbackSystem $system) {
        $legacy_for = array_flip(Keys::cron_hooks());
        $events = $system->cron_events();
        $present = array();
        foreach ($events as $event) {
            $present[$event['hook'] . '#' . self::args_key($event['args'])] = true;
        }
        $moved = 0;
        foreach ($events as $event) {
            if (!isset($legacy_for[$event['hook']])) {
                continue;
            }
            $legacy = $legacy_for[$event['hook']];
            $args_key = self::args_key($event['args']);
            $shape = array('schedule' => $event['schedule'], 'args' => $event['args']);
            if (!isset($present[$legacy . '#' . $args_key])) {
                Journal::record('cron', $legacy . '@' . (int) $event['timestamp'] . '#' . $args_key, null, $shape, self::AUDIT);
                if (!$system->schedule_event((int) $event['timestamp'], $legacy, $event['args'], $event['schedule'])) {
                    return self::result(self::FAILED, self::PHASE_CRON, 0);
                }
                $present[$legacy . '#' . $args_key] = true;
            }
            Journal::record('cron', $event['hook'] . '@' . (int) $event['timestamp'] . '#' . $args_key, $shape, null, self::AUDIT);
            if (!$system->unschedule_event((int) $event['timestamp'], $event['hook'], $event['args'])) {
                return self::result(self::FAILED, self::PHASE_CRON, 0);
            }
            ++$moved;
            ++self::$removed;
        }
        $result = self::result(self::CONTINUE_RUN, self::PHASE_ORDERS, 0);
        $result['restored'] = $moved;
        return $result;
    }

    /**
     * @param RollbackStore  $store    Store.
     * @param int            $cursor   Last order done.
     * @param BlockedObjects $blocked  Receives the orders that keep their copies.
     * @param bool           $fill     See step().
     * @param bool           $verify   See step().
     * @param list<int>      $differed See step().
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int, differed?:int}
     */
    private static function orders(RollbackStore $store, $cursor, BlockedObjects $blocked, $fill, $verify, array $differed) {
        $ids = $store->rollback_order_ids_after($cursor, CopyRunner::ORDER_BATCH);
        if ($ids === array()) {
            return self::result(self::CONTINUE_RUN, self::PHASE_USERS, 0);
        }
        $done = $cursor;
        foreach ($ids as $order_id) {
            $token = OrderLock::acquire($order_id);
            if ($token === null) {
                $blocked->add(BlockedObjects::LOCKED_ORDERS, $order_id);
                self::audit('orders', $cursor, $done);
                return self::result(self::LOCKED, self::PHASE_ORDERS, $done);
            }
            try {
                $cleaned = self::clean(static function () use ($order_id) {
                    $order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
                    return is_object($order) && method_exists($order, 'get_payment_method') ? $order : null;
                }, $order_id, BlockedObjects::ORDERS, $blocked, $fill, $verify, in_array((int) $order_id, $differed, true));
            } finally {
                OrderLock::release($order_id, $token);
            }
            if (!$cleaned) {
                self::audit('orders', $cursor, $done);
                return array('differed' => (int) $order_id) + self::result(self::CONTINUE_RUN, self::PHASE_ORDERS, $done);
            }
            $done = $order_id;
        }
        self::audit('orders', $cursor, $done);
        return self::result(self::CONTINUE_RUN, self::PHASE_ORDERS, $done);
    }

    /**
     * Remove every copy of one order or product. One that cannot be saved is reported, and
     * keeps what was not removed.
     *
     * @param callable       $load    function (): object|null, the stored object, read again on every call.
     * @param int            $id      Object ID.
     * @param string         $group   BlockedObjects::ORDERS or BlockedObjects::PRODUCTS.
     * @param BlockedObjects $blocked Collector.
     * @param bool           $fill    See step().
     * @param bool           $verify  See step().
     * @param bool|null      $differed Whether the billing copies of this order differed; null for a product.
     * @return bool False when the order has a later billing date that the caller must list first (nothing written).
     * @throws \RuntimeException When a journal entry cannot be stored.
     */
    private static function clean($load, $id, $group, BlockedObjects $blocked, $fill, $verify, $differed = null) {
        $is_order = $group === BlockedObjects::ORDERS;
        $map = $is_order ? Keys::order_meta() : Keys::product_meta();
        $keys = array_merge(array_values($map), Keys::takeover_markers());
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $object = $load();
            if (!is_object($object)) {
                return true;
            }
            if ($differed === false && BillingStateDivergence::has_later_date($object)) {
                // Written after BackSync read this order.
                return false;
            }
            $recorded = $differed && BillingStateDivergence::add_record($object);
            $unfilled = $fill && BackSync::is_unfilled($object, $map);
            if ($recorded || $unfilled) {
                $readable = !$unfilled || BackSync::object_meta($object, $map, $is_order ? 'order_meta' : 'product_meta', (string) $id) !== null;
                $exception = $readable ? self::save($object) : null;
                if ($exception !== null) {
                    $blocked->add($group, $id, $exception);
                    return true;
                }
                $object = $load();
                if (!is_object($object) || ($differed && BillingStateDivergence::needs_record($object)) || ($fill && BackSync::is_unfilled($object, $map))) {
                    continue;
                }
            }
            $repointed = $is_order && BackSync::repoint_payment_method($object);
            if (!self::delete_keys($object, $keys) && !$repointed) {
                return true;
            }
            $exception = self::save($object);
            if ($exception !== null) {
                $blocked->add($group, $id, $exception);
                return true;
            }
            $stored = $verify ? $load() : null;
            if (!is_object($stored) || !(OrderCopier::holds_any($stored, $keys) || BackSync::has_new_payment_method($stored))) {
                ++self::$removed;
                return true;
            }
        }
        $blocked->add($group, $id);
        return true;
    }

    /**
     * @param RollbackStore $store  Store.
     * @param int           $cursor Last user done.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function users(RollbackStore $store, $cursor) {
        $ids = $store->rollback_user_ids_after($cursor, CopyRunner::USER_BATCH);
        if ($ids === array()) {
            return self::result(self::CONTINUE_RUN, self::PHASE_PRODUCTS, 0);
        }
        $done = $cursor;
        foreach ($ids as $user_id) {
            foreach ($store->new_user_meta_keys($user_id) as $key) {
                if (!$store->delete_user_meta_key($user_id, $key)) {
                    self::audit('users', $cursor, $done);
                    return self::result(self::FAILED, self::PHASE_USERS, $done);
                }
                ++self::$removed;
            }
            $done = $user_id;
        }
        self::audit('users', $cursor, $done);
        return self::result(self::CONTINUE_RUN, self::PHASE_USERS, $done);
    }

    /**
     * @param RollbackStore  $store   Store.
     * @param int            $cursor  Last product done.
     * @param BlockedObjects $blocked Receives the products that keep their copies.
     * @param bool           $fill    See step().
     * @param bool           $verify  See step().
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function products(RollbackStore $store, $cursor, BlockedObjects $blocked, $fill, $verify) {
        $ids = $store->rollback_product_ids_after($cursor, CopyRunner::PRODUCT_BATCH);
        if ($ids === array()) {
            return self::result(self::CONTINUE_RUN, self::PHASE_OPTIONS, 0);
        }
        $done = $cursor;
        foreach ($ids as $product_id) {
            self::clean(static function () use ($store, $product_id) {
                return $store->load_product($product_id);
            }, $product_id, BlockedObjects::PRODUCTS, $blocked, $fill, $verify);
            $done = $product_id;
        }
        self::audit('products', $cursor, $done);
        return self::result(self::CONTINUE_RUN, self::PHASE_PRODUCTS, $done);
    }

    /**
     * Every new-name option copy is deleted: after the transition reads are legacy-only, the
     * pre-transition back-sync already filled or reported each one, and a leftover copy would
     * block the next copy run. Only names in $keep (gateway settings the owner must reconcile,
     * `settings_diverged`) stay.
     *
     * @param list<string> $keep Option names kept.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function options(array $keep) {
        $result = self::result(self::CONTINUE_RUN, self::PHASE_TABLE, '');
        $missing = new \stdClass();
        foreach (array_merge(array(Keys::SETTINGS_OPTION), array_values(Keys::options())) as $name) {
            $current = get_option($name, $missing);
            if ($current === $missing || in_array($name, $keep, true)) {
                continue;
            }
            Journal::record('option', $name, $current, null, self::AUDIT);
            delete_option($name);
            if (get_option($name, $missing) !== $missing) {
                return self::result(self::FAILED, self::PHASE_OPTIONS, 0);
            }
            ++$result['restored'];
            ++self::$removed;
            ++$result['removed'];
        }
        return $result;
    }

    /**
     * @param RollbackStore $store Store.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function table(RollbackStore $store) {
        if (!$store->table_exists(CopyStore::TABLE_NEW)) {
            return self::result(self::DONE, self::PHASE_DONE, 0);
        }
        $keys = $store->table_keys_after(CopyStore::TABLE_NEW, '', BillingTableCopier::BATCH);
        if ($keys === array()) {
            return self::result(self::DONE, self::PHASE_DONE, 0);
        }
        Journal::record('removal', 'billing_attempts:' . count($keys), null, count($keys), self::AUDIT);
        if (!$store->table_delete_keys(CopyStore::TABLE_NEW, $keys)) {
            return self::result(self::FAILED, self::PHASE_TABLE, '');
        }
        self::$removed += count($keys);
        return self::result(self::CONTINUE_RUN, self::PHASE_TABLE, '');
    }

    /**
     * @param object       $object CRUD object.
     * @param list<string> $keys   Keys to delete.
     * @return bool Whether any was present.
     */
    private static function delete_keys($object, array $keys) {
        $changed = false;
        foreach ($keys as $key) {
            $values = OrderCopier::values($object, $key);
            if ($values === null || $values !== array()) {
                $object->delete_meta_data($key);
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * @param object $object CRUD object.
     * @return string|null The class of what save() threw, null when it returned.
     */
    public static function save($object) {
        try {
            $object->save();
        } catch (\Throwable $e) {
            return BlockedObjects::class_of($e);
        } finally {
            StoredObject::forget($object);
        }
        return null;
    }

    /**
     * @param string $kind  Object kind.
     * @param int    $after Exclusive lower bound of the batch.
     * @param int    $upto  Last object done.
     * @return void
     */
    private static function audit($kind, $after, $upto) {
        if ($upto > $after) {
            Journal::record('removal', $kind . ':' . (int) $after . '-' . (int) $upto, null, $upto, self::AUDIT);
        }
    }

    /**
     * @param array<mixed> $args Event arguments.
     * @return string WP-Cron's instance key.
     */
    private static function args_key(array $args) {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WP-Cron keys event instances by md5(serialize($args)); hashed only.
        return md5(serialize($args));
    }

    /**
     * @param string     $status Status.
     * @param string     $phase  Next phase.
     * @param int|string $cursor Next cursor.
     * @return array{status:string, progress:array{phase:string, cursor:int|string}, conflicts:list<array{seq:int, target:string, path:string}>, restored:int, removed:int}
     */
    private static function result($status, $phase, $cursor) {
        return array('status' => $status, 'progress' => array('phase' => $phase, 'cursor' => $cursor), 'conflicts' => array(), 'restored' => 0, 'removed' => self::$removed);
    }

    private function __construct() {}
}
