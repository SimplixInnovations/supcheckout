<?php
/**
 * An in-memory billing-attempts table behind $wpdb, for the CycleClaim and renewal tests.
 * Load it from a test that runs in a separate process.
 *
 * It runs the journal's own statements (INSERT IGNORE, UPDATE and DELETE with compare-and-set
 * conditions, SELECT by key or parent) against real rows, and it knows which columns the table has: a
 * statement that names a missing column fails, as it does in MySQL. dbDelta() adds missing
 * columns and never drops one, as WordPress does. Any other statement goes to the option-row
 * store.
 */

final class SUPCheckout_Test_Billing_WPDB {
    /** @var string */
    public $prefix = 'wp_';
    /** @var string */
    public $options = 'wp_options';
    /** @var string */
    public $posts = 'wp_posts';
    /** @var string */
    public $postmeta = 'wp_postmeta';
    /** @var string */
    public $last_error = '';
    /** @var array<string, array{columns: array<string, mixed>, rows: array<string, array<string, mixed>>}> Column => default. */
    public $tables = array();
    /** @var list<string> Every statement, white space normalised. */
    public $log = array();
    /** @var int|null dbDelta() stops after this many added columns: the process ended. */
    public $interrupt_after = null;
    /** @var int dbDelta() runs. */
    public $deltas = 0;
    /** @var callable|null function (string $sql, array $args): void, before a journal write. */
    public $before_write = null;
    /** @var callable|null function (string $sql): void, after a journal write that changed a row. */
    public $after_write = null;
    /** @var bool A read of the parent's rows fails, as wpdb reports it. */
    public $fail_reads = false;
    /** @var SUPCheckout_Test_WPDB */
    public $store;

    public function __construct() {
        $this->store = new SUPCheckout_Test_WPDB();
    }

    public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
    public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }

    public function prepare($query, ...$args) {
        return serialize(array('query' => (string) $query, 'args' => isset($args[0]) && is_array($args[0]) ? $args[0] : $args));
    }

    /** @param array<string, mixed> $columns Column => default. */
    public function add_table($table, array $columns, array $rows = array()) {
        $this->tables[$table] = array('columns' => $columns, 'rows' => array());
        foreach ($rows as $row) {
            $this->tables[$table]['rows'][$row['cycle_key']] = $row + $columns;
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function rows($table) { return isset($this->tables[$table]) ? $this->tables[$table]['rows'] : array(); }

    public function get_var($prepared) {
        list($sql, $args) = $this->read($prepared);
        if (strpos($sql, 'SHOW TABLES') === 0) {
            $table = stripslashes((string) $args[0]);
            return isset($this->tables[$table]) ? $table : null;
        }
        if (strpos($sql, 'information_schema.COLUMNS') !== false) {
            return isset($this->tables[$args[0]]) && array_key_exists($args[1], $this->tables[$args[0]]['columns']) ? $args[1] : null;
        }
        return strpos($sql, 'SELECT COUNT') === 0 ? '0' : null;
    }

    public function get_col($prepared) {
        list($sql, $args) = $this->read($prepared);
        if ($sql === 'SELECT cycle_key FROM %i WHERE state = %s AND COALESCE(next_verify_gmt, updated_gmt) < %s AND (%d = 1 OR provider_order_id IS NOT NULL) ORDER BY updated_gmt ASC LIMIT %d') {
            $rows = array_filter($this->rows($args[0]), static function ($row) use ($args) {
                return $row['state'] === $args[1] && strcmp($row['next_verify_gmt'] === null ? $row['updated_gmt'] : $row['next_verify_gmt'], $args[2]) < 0
                    && ($args[3] === 1 || $row['provider_order_id'] !== null);
            });
            uasort($rows, static function ($a, $b) { return $a['updated_gmt'] <=> $b['updated_gmt']; });
            return array_slice(array_keys($rows), 0, $args[4]);
        }
        if (strpos($sql, 'information_schema.COLUMNS') === false) {
            throw new LogicException('Unexpected get_col: ' . $sql);
        }
        return isset($this->tables[$args[0]]) ? array_keys($this->tables[$args[0]]['columns']) : array();
    }

    /** The rows of one parent that are not resolved, or that recorded no period. */
    public function get_results($prepared, $output = null) {
        $this->last_error = $this->fail_reads ? 'gone away' : '';
        if ($this->fail_reads) {
            return array();
        }
        list($sql, $args) = $this->read($prepared);
        if (preg_match('/^SELECT \* FROM %i WHERE parent_order_id = %d AND \(state <> %s OR period_end_gmt IS NULL\) ORDER BY created_gmt ASC, cycle_key ASC$/', $sql) !== 1) {
            throw new LogicException('Unexpected get_results: ' . $sql);
        }
        $rows = array_filter($this->rows($args[0]), static function ($row) use ($args) {
            return (int) $row['parent_order_id'] === $args[1] && ($row['state'] !== $args[2] || $row['period_end_gmt'] === null);
        });
        uasort($rows, static function ($a, $b) {
            return array($a['created_gmt'], $a['cycle_key']) <=> array($b['created_gmt'], $b['cycle_key']);
        });
        return array_values($rows);
    }

    public function get_row($prepared, $output = null) {
        list($sql, $args) = $this->read($prepared);
        if ($sql === 'SELECT COUNT(*) AS cycles, MAX(period_end_gmt) AS paid_until FROM %i WHERE parent_order_id = %d AND state = %s') {
            $rows = array_filter($this->rows($args[0]), static function ($row) use ($args) {
                return (int) $row['parent_order_id'] === $args[1] && $row['state'] === $args[2];
            });
            $ends = array_filter(array_column($rows, 'period_end_gmt'));
            return array('cycles' => (string) count($rows), 'paid_until' => $ends === array() ? null : max($ends));
        }
        if (preg_match('/^SELECT \* FROM %i WHERE cycle_key = %s$/', $sql) !== 1) {
            throw new LogicException('Unexpected get_row: ' . $sql);
        }
        return isset($this->tables[$args[0]]['rows'][$args[1]]) ? $this->tables[$args[0]]['rows'][$args[1]] : null;
    }

    public function query($prepared) {
        list($sql, $args) = $this->read($prepared);
        if (preg_match('/^(INSERT IGNORE INTO|UPDATE|DELETE FROM) %i/', $sql) !== 1) {
            return $this->store->query($prepared);
        }
        if ($this->before_write !== null) {
            ($this->before_write)($sql, $args);
        }
        $table = array_shift($args);
        if (!isset($this->tables[$table])) {
            return false;
        }
        if (strpos($sql, 'INSERT') === 0) {
            return $this->insert($table, $sql, $args);
        }
        $is_update = strpos($sql, 'UPDATE') === 0;
        list($head, $where) = explode(' WHERE ', $sql, 2);
        $set = $is_update ? $this->assignments($table, substr($head, strlen('UPDATE %i SET ')), $args) : array();
        $matches = $this->matching($table, $where, $args);
        if ($set === null || $matches === null) {
            return false;
        }
        foreach ($matches as $key) {
            if ($is_update) {
                $this->tables[$table]['rows'][$key] = array_merge($this->tables[$table]['rows'][$key], $set);
            } else {
                unset($this->tables[$table]['rows'][$key]);
            }
        }
        if ($this->after_write !== null && $matches !== array()) {
            ($this->after_write)($sql);
        }
        return count($matches);
    }

    /** What dbDelta() does with CycleClaim::schema_sql(). */
    public function delta($sql) {
        ++$this->deltas;
        if (preg_match('/CREATE TABLE (\S+) \(\s*(.*)\)\s*DEFAULT/s', $sql, $parts) !== 1) {
            throw new LogicException('Unreadable schema.');
        }
        $table = $parts[1];
        if (!isset($this->tables[$table])) {
            $this->tables[$table] = array('columns' => array(), 'rows' => array());
        }
        $added = 0;
        foreach (preg_split('/,\s*\n/', trim($parts[2])) as $line) {
            if (preg_match('/^\s*(PRIMARY KEY|KEY)\b/', $line) === 1) {
                continue;
            }
            preg_match('/^\s*(\w+)\s+(.*)$/s', $line, $column);
            if (array_key_exists($column[1], $this->tables[$table]['columns'])) {
                continue;
            }
            if ($this->interrupt_after !== null && $added >= $this->interrupt_after) {
                throw new RuntimeException('the process ends here');
            }
            $default = preg_match('/DEFAULT (\d+)/', $column[2], $value) === 1 ? $value[1] : null;
            $this->tables[$table]['columns'][$column[1]] = $default;
            foreach ($this->tables[$table]['rows'] as $key => $row) {
                $this->tables[$table]['rows'][$key] = $row + array($column[1] => $default);
            }
            ++$added;
        }
    }

    private function insert($table, $sql, array $args) {
        if (preg_match('/^INSERT IGNORE INTO %i \(([^)]*)\) SELECT (.*) FROM DUAL WHERE NOT EXISTS \(SELECT 1 FROM %i WHERE parent_order_id = %d AND state <> %s\)$/', $sql, $names) === 1) {
            $guard = array_splice($args, -3);
            foreach ($this->rows($guard[0]) as $other) {
                if ((int) $other['parent_order_id'] === $guard[1] && $other['state'] !== $guard[2]) {
                    return 0;
                }
            }
        } else {
            preg_match('/\(([^)]*)\) VALUES/', $sql, $names);
        }
        $columns = array_map('trim', explode(',', $names[1]));
        $row = array_combine($columns, $args);
        // NULLIF(%s, ''): only the end of the period may be missing.
        if (array_key_exists('period_end_gmt', $row) && $row['period_end_gmt'] === '') {
            $row['period_end_gmt'] = null;
        }
        if (array_diff_key($row, $this->tables[$table]['columns']) !== array()) {
            return false;
        }
        if (isset($this->tables[$table]['rows'][$row['cycle_key']])) {
            return 0;
        }
        $this->tables[$table]['rows'][$row['cycle_key']] = array_map(static function ($value) {
            return $value === null ? null : (string) $value;
        }, $row + $this->tables[$table]['columns']);
        return 1;
    }

    private function assignments($table, $sql, array &$args) {
        $set = array();
        foreach (explode(',', $sql) as $part) {
            preg_match('/^\s*(\w+) = (%s|%d|NULL)\s*$/', $part, $found);
            if (!array_key_exists($found[1], $this->tables[$table]['columns'])) {
                return null;
            }
            $set[$found[1]] = $found[2] === 'NULL' ? null : (string) array_shift($args);
        }
        return $set;
    }

    private function matching($table, $sql, array $args) {
        $keys = array_keys($this->tables[$table]['rows']);
        foreach (explode(' AND ', $sql) as $condition) {
            preg_match('/^\s*(\w+) (=|<>|<|IN|IS NULL|IS NOT NULL)/', $condition, $found);
            if (!array_key_exists($found[1], $this->tables[$table]['columns'])) {
                return null;
            }
            $values = array_map('strval', array_splice($args, 0, preg_match_all('/%[sd]/', $condition)));
            $keys = array_filter($keys, function ($key) use ($table, $found, $values) {
                $value = $this->tables[$table]['rows'][$key][$found[1]];
                switch ($found[2]) {
                    case 'IS NULL': return $value === null;
                    case 'IS NOT NULL': return $value !== null;
                    case '<>': return $value !== null && (string) $value !== $values[0];
                    case '<': return $value !== null && strcmp((string) $value, $values[0]) < 0;
                    default: return $value !== null && in_array((string) $value, $values, true);
                }
            });
        }
        return array_values($keys);
    }

    private function read($prepared) {
        $statement = unserialize($prepared);
        $sql = trim((string) preg_replace('/\s+/', ' ', $statement['query']));
        $this->log[] = $sql;
        return array($sql, $statement['args']);
    }
}

if (!function_exists('dbDelta')) {
    function dbDelta($sql) {
        $GLOBALS['wpdb']->delta($sql);
        return array();
    }
}

if (!function_exists('current_time')) {
    function current_time($type, $gmt = 0) {
        return $type === 'mysql' ? gmdate('Y-m-d H:i:s') : time();
    }
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
