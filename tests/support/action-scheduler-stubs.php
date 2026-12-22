<?php
/**
 * Action Scheduler function stubs for R4 unit tests.
 * Mirrors bundled AS contracts: 5th unique flag, has_scheduled includes in-progress.
 */

if (!class_exists('ActionScheduler', false)) {
    // The real bundled class is ActionScheduler (classes/abstracts/ActionScheduler.php),
    // with is_initialized( $function_name = null ). There is no Action_Scheduler class.
    class ActionScheduler
    {
        public static $initialized = true;

        public static function is_initialized($function_name = null): bool
        {
            return self::$initialized;
        }
    }
}

if (!function_exists('did_action')) {
    function did_action($hook)
    {
        return empty($GLOBALS['supcheckout_as_calls']['did_action'][$hook])
            ? 0
            : (int) $GLOBALS['supcheckout_as_calls']['did_action'][$hook];
    }
}

if (!function_exists('as_schedule_single_action')) {
    function as_schedule_single_action($timestamp, $hook, $args = array(), $group = '', $unique = false)
    {
        if (!empty($GLOBALS['supcheckout_test_as_schedule_throws'])) {
            // Real Action Scheduler throws when its store cannot save the action.
            throw new RuntimeException('Error saving action');
        }
        $args = (array) $args;
        if ($unique) {
            // Real Action Scheduler compares only hook and group (functions.php); set
            // $GLOBALS['supcheckout_test_unique_hook_group_only'] to mirror that exactly.
            $hook_group_only = !empty($GLOBALS['supcheckout_test_unique_hook_group_only']);
            foreach ($GLOBALS['supcheckout_as_calls']['scheduled'] as $row) {
                if ($row['hook'] === $hook && ($hook_group_only || $row['args'] === $args) && $row['group'] === $group) {
                    return 0;
                }
            }
        }
        $GLOBALS['supcheckout_as_calls']['scheduled'][] = array(
            'timestamp' => (int) $timestamp,
            'hook' => (string) $hook,
            'args' => $args,
            'group' => (string) $group,
            'unique' => (bool) $unique,
        );
        return 1000 + count($GLOBALS['supcheckout_as_calls']['scheduled']);
    }
}

if (!function_exists('as_has_scheduled_action')) {
    function as_has_scheduled_action($hook, $args = null, $group = '')
    {
        foreach ($GLOBALS['supcheckout_as_calls']['scheduled'] as $row) {
            if ($row['hook'] !== $hook || $row['group'] !== $group) {
                continue;
            }
            if ($args === null || $row['args'] === (array) $args) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('as_unschedule_action')) {
    function as_unschedule_action($hook, $args = null, $group = '')
    {
        $GLOBALS['supcheckout_as_calls']['unscheduled'][] = array($hook, $args, $group);
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array_values(array_filter(
            $GLOBALS['supcheckout_as_calls']['scheduled'],
            static function ($row) use ($hook, $args, $group) {
                if ($row['hook'] !== $hook || $row['group'] !== $group) {
                    return true;
                }
                return $args !== null && $row['args'] !== (array) $args;
            }
        ));
    }
}

if (!function_exists('as_unschedule_all_actions')) {
    function as_unschedule_all_actions($hook, $args = null, $group = '')
    {
        if (!empty($GLOBALS['supcheckout_test_as_unschedule_throws'])) {
            // Real Action Scheduler throws when its store cannot cancel the action.
            throw new RuntimeException('Error canceling action');
        }
        $GLOBALS['supcheckout_as_calls']['unscheduled_all'][] = array($hook, $args, $group);
        $GLOBALS['supcheckout_as_calls']['scheduled'] = array_values(array_filter(
            $GLOBALS['supcheckout_as_calls']['scheduled'],
            static function ($row) use ($hook, $args, $group) {
                if ($row['hook'] !== $hook || $row['group'] !== $group) {
                    return true;
                }
                // Exact args match only. Null args would be group-wide — forbidden.
                return $args !== null && $row['args'] !== (array) $args;
            }
        ));
    }
}

if (!function_exists('supcheckout_test_enrollment_ids')) {
    /**
     * HistoricalEnrollment's search over the test orders. The SQL itself is certified on both
     * order storages by tests/integration/SchedulingEnrollmentRuntimeTest.php.
     *
     * @param array{query:string, args:array<mixed>} $statement
     * @return list<string>
     */
    function supcheckout_test_enrollment_ids(array $statement)
    {
        if (strpos($statement['query'], 'SELECT DISTINCT m.post_id FROM %i m ') !== 0) {
            throw new LogicException('Unexpected get_col: ' . $statement['query']);
        }
        $GLOBALS['supcheckout_test_enrollment_queries'][] = $statement;
        $args = is_array($statement['args'][0]) ? $statement['args'][0] : $statement['args'];
        $after = array_values(array_filter($args, 'is_int'))[0];
        $ids = array();
        foreach ($GLOBALS['supcheckout_test_status_orders'] ?? array() as $id => $order) {
            if ($id > $after && !in_array((string) $order->get_meta('_upay_subscription_plan'), array('', 'one_time'), true)
                && $order->get_meta('UPayments_AutoDeduction') !== 'yes') {
                $ids[] = (int) $id;
            }
        }
        sort($ids);
        return array_map('strval', array_slice($ids, 0, (int) end($args)));
    }
}

if (!function_exists('wc_get_orders')) {
    function wc_get_orders($args = array())
    {
        $orders = array_values($GLOBALS['supcheckout_test_status_orders'] ?? array());
        if (isset($args['post__in'])) {
            $orders = array_filter($orders, static function ($order) use ($args) {
                return in_array((int) $order->get_id(), $args['post__in'], true);
            });
        }
        // Stable ID ASC matching set (already filtered by test fixtures).
        usort($orders, static function ($a, $b) {
            return (int) $a->get_id() <=> (int) $b->get_id();
        });
        $limit = isset($args['limit']) ? (int) $args['limit'] : 10;
        $offset = isset($args['offset']) ? (int) $args['offset'] : 0;
        return array_slice($orders, $offset, $limit > 0 ? $limit : count($orders));
    }
}
