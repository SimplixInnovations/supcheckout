<?php

namespace Simplixi\SUPCheckout\Subscription\Cron;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Quiesce;
use Simplixi\SUPCheckout\Takeover\TakeoverState;

/**
 * Per-billing-cycle atomic attempt journal.
 *
 * This is a durable LOCAL record of dispatch attempts for a single
 * (parent_order_id, billing_cycle) pair. It is NOT a payment lease, NOT a
 * provider idempotency key, and NOT an expiring lock.
 *
 * A cycle is the parent's next one after its resolved cycles, counted, never
 * its due date: a due date moves with the site timezone, an edited paid date
 * or a changed interval, and the same period would then get a second claim.
 * A parent has at most one claim that is not resolved; the INSERT itself
 * refuses a second one.
 *
 * The journal enforces the rule:
 *
 *   AT MOST ONE automatic POST /auto-deduct may BEGIN until that billing
 *   attempt has been explicitly resolved/reconciled.
 *
 * States (high-level):
 *   claimed       — INSERT-only winner; no network dispatch has begun.
 *   dispatching   — This worker has crossed the point where an auto-deduct
 *                   POST may have reached UPayments. Never auto-released.
 *   held          — Post-dispatch outcome is ambiguous or unsafe for
 *                   automatic retry. Never auto-released, except a hold that
 *                   certainly sent nothing (release_unsent_hold()).
 *   resolved      — The cycle has ended: with a payment_id it was paid, and
 *                   without one it was not and is not charged again. Never
 *                   auto-released.
 *
 * Only `claimed` may be stale-reclaimed after a conservative threshold.
 * `dispatching`, `held`, and `resolved` never auto-expire.
 */
class CycleClaim
{
    const SCHEMA_VERSION = '3';
    const OPTION_KEY     = 'upay_billing_cycle_schema_version';

    const STALE_CLAIMED_THRESHOLD_SECONDS = 600; // 10 minutes — conservative

    /** Width of the provider_order_id column, and UPayments' limit for order.id. */
    const PROVIDER_ORDER_ID_LENGTH = 50;

    const STATE_CLAIMED     = 'claimed';
    const STATE_DISPATCHING = 'dispatching';
    const STATE_HELD        = 'held';
    const STATE_RESOLVED    = 'resolved';

    /**
     * Columns that MUST exist for the currently declared SCHEMA_VERSION.
     *
     * `expected_amount` / `expected_currency` are the v2 immutable economic
     * snapshot. `provider_order_id`, `track_id`, `verify_runs` and
     * `next_verify_gmt` (v3) tie one charge to its own renewal order and say
     * when UPayments is asked about it; `period_end_gmt` (v3) is the end of
     * the period it pays for, `hold_reason` (v3) says why a cycle is held and
     * `noted_gmt` (v3) when the merchant was told. The remaining columns are the durable
     * claim identity and state machine required by every journal mutation.
     *
     * @return string[]
     */
    public static function required_columns(): array
    {
        return array(
            'cycle_key',
            'parent_order_id',
            'owner_token',
            'state',
            'cycle_due_gmt',
            'created_gmt',
            'updated_gmt',
            'expected_amount',
            'expected_currency',
            'renewal_order_id',
            'provider_order_id',
            'track_id',
            'verify_runs',
            'next_verify_gmt',
            'period_end_gmt',
            'hold_reason',
            'noted_gmt',
        );
    }

    /**
     * True iff every column required by SCHEMA_VERSION exists on the live table.
     *
     * The schema-version option is an optimization/coordinate only. It is
     * NEVER proof of database reality: a table can exist while one or more
     * its columns are absent after a partial restore or failed dbDelta.
     *
     * One query for all columns: the hourly tick asks this on every store
     * with subscriptions. A missing table has no columns.
     */
    public static function schema_ready(): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema-existence probe for the plugin-owned billing-attempt journal; caching would make migration/runtime readiness stale.
        $found = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = %s',
                self::table_name()
            )
        );

        return is_array($found) && array_diff(self::required_columns(), $found) === array();
    }

    /**
     * True iff the named column exists on the live journal table.
     */
    public static function column_exists(string $column): bool
    {
        global $wpdb;
        $table = self::table_name();

        if ($column === '' || !self::table_exists()) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema-existence probe for the plugin-owned billing-attempt journal; caching would make migration/runtime readiness stale.
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = %s
                   AND COLUMN_NAME = %s',
                $table,
                $column
            )
        );

        return is_string($found) && $found !== '';
    }

    /**
     * Idempotent schema installer / readiness verifier.
     *
     * Behavior:
     *   - If the schema-version option matches AND schema_ready() proves every
     *     mandatory column exists, return true immediately. No dbDelta.
     *   - Otherwise, (re)load upgrade.php, run dbDelta().
     *   - If schema_ready() is still false after dbDelta(), return false
     *     WITHOUT bumping the version flag. The caller must fail closed.
     *   - Only a proven-ready database advances the option to SCHEMA_VERSION.
     *
     * The option value is never treated as proof of column reality.
     *
     * Self-heals against:
     *   - accidental table deletion;
     *   - partial DB restore;
     *   - partial migration (the option is current but a required column is missing);
     *   - failed migration state where the version flag is set but the
     *     table or columns are missing.
     */
    public static function maybe_install(): bool
    {
        $current = (string) Keys::get_option(self::OPTION_KEY, '');
        if ($current === self::SCHEMA_VERSION && self::schema_ready()) {
            return true;
        }

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        global $wpdb;
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();

        $sql = self::schema_sql($table, $charset);

        dbDelta($sql);

        // Confirm the live schema is actually ready before advancing the
        // version coordinate. Missing columns must not produce false readiness.
        if (!self::schema_ready()) {
            return false;
        }

        Keys::update_copied_option(self::OPTION_KEY, self::SCHEMA_VERSION, false);
        return true;
    }

    /**
     * The journal's one schema definition (dbDelta() input). maybe_install() uses it for
     * the table in use, and the takeover copier (Takeover\WordPressCopyStore) creates the
     * new-name table from it, so there is never a second copy of this DDL.
     *
     * Only ever add columns, each nullable or with a default: an older SUPCheckout must
     * still be able to insert into a newer table (dbDelta() never drops a column).
     *
     * @param string $table   Prefixed table name.
     * @param string $charset $wpdb->get_charset_collate().
     */
    public static function schema_sql(string $table, string $charset): string
    {
        return "CREATE TABLE {$table} (
            cycle_key        char(64)        NOT NULL,
            parent_order_id  bigint unsigned NOT NULL,
            owner_token      varchar(64)     NOT NULL,
            state            varchar(20)     NOT NULL,
            cycle_due_gmt    datetime        NOT NULL,
            created_gmt      datetime        NOT NULL,
            updated_gmt      datetime        NOT NULL,
            dispatched_gmt   datetime        NULL,
            resolved_gmt     datetime        NULL,
            renewal_order_id bigint unsigned NULL,
            payment_id       varchar(255)    NULL,
            curl_errno       int             NULL,
            http_status      int             NULL,
            expected_amount  varchar(24)     NULL,
            expected_currency char(3)        NULL,
            provider_order_id varchar(50)    NULL,
            track_id         varchar(255)    NULL,
            verify_runs      int             NOT NULL DEFAULT 0,
            next_verify_gmt  datetime        NULL,
            period_end_gmt   datetime        NULL,
            hold_reason      varchar(40)     NULL,
            noted_gmt        datetime        NULL,
            PRIMARY KEY  (cycle_key),
            KEY idx_parent (parent_order_id),
            KEY idx_state  (state)
        ) {$charset};";
    }

    /**
     * True iff the journal table actually exists in the live database.
     * Uses $wpdb->esc_like() so the table prefix (which may contain
     * underscores or other LIKE wildcards) is treated literally.
     */
    public static function table_exists(): bool
    {
        return self::is_table(self::table_name());
    }

    private static function is_table(string $table): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema-existence probe for the plugin-owned billing-attempt journal; caching would make migration/runtime readiness stale.
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $wpdb->esc_like($table)
            )
        );
        return $found === $table;
    }

    public static function table_name(): string
    {
        // The table in use right now (the legacy table until cutover).
        return Keys::table('upayments_billing_attempts');
    }

    /**
     * Claims pinned to the table they were taken in: cycle_key => [owner_token, table].
     *
     * A takeover cutover may flip the table in use while a worker holds a claim (this
     * process's state cache only refreshes on the next claim). Every later step of that
     * claim (get, mark_*, release_claimed) stays on the claim's own table, so the
     * owner-token compare-and-swap never moves to a copy another worker could reclaim.
     *
     * @var array<string, array{0:string, 1:string}>
     */
    private static $pinned = [];

    private static function pin(string $cycle_key, string $owner_token, string $table): void
    {
        self::$pinned[$cycle_key] = [$owner_token, $table];
    }

    private static function unpin(string $cycle_key, string $owner_token): void
    {
        if (isset(self::$pinned[$cycle_key]) && hash_equals(self::$pinned[$cycle_key][0], $owner_token)) {
            unset(self::$pinned[$cycle_key]);
        }
    }

    /**
     * The table a claim step runs against: the claim's pinned table when this process
     * holds that claim (any owner for a read), otherwise the table in use.
     */
    private static function table_for(string $cycle_key, ?string $owner_token = null): string
    {
        if (isset(self::$pinned[$cycle_key])
            && (null === $owner_token || hash_equals(self::$pinned[$cycle_key][0], $owner_token))
        ) {
            return self::$pinned[$cycle_key][1];
        }
        return self::table_name();
    }

    /**
     * Deterministic LOCAL cycle identity. NEVER sent to UPayments.
     *
     * @param int $number 1 for the first automatic renewal of the parent, and one more for
     *                    every resolved cycle.
     */
    public static function make_cycle_key(int $parent_order_id, int $number): string
    {
        return hash('sha256', implode('|', ['upay-cycle-v2', (string) $parent_order_id, (string) $number]));
    }

    /**
     * The key an earlier version gave a cycle. Only to read what such a row was charged for.
     */
    public static function old_cycle_key(
        int $parent_order_id,
        int $next_billing_utc_timestamp,
        string $subscription_plan,
        int $subscription_interval
    ): string {
        $material = implode('|', [
            'upay-cycle-v1',
            (string) $parent_order_id,
            (string) $next_billing_utc_timestamp,
            (string) $subscription_plan,
            (string) $subscription_interval,
        ]);
        return hash('sha256', $material);
    }

    /**
     * Atomic INSERT-ONLY acquisition. Uses INSERT IGNORE so the UNIQUE
     * (primary) cycle_key rejects a duplicate, and inserts nothing while the
     * parent has another claim that is not resolved.
     *
     * IMPORTANT: this method does NOT use INSERT ... ON DUPLICATE KEY UPDATE.
     * Re-acquisition after a stale `claimed` is performed by reclaim_stale_claimed()
     * under a CAS pattern.
     *
     * Return contract (strict):
     *   true  iff $wpdb->query() returned exactly integer 1.
     *   false for any other return: 0 (duplicate ignored), false (SQL error),
     *         or any non-1 value.
     *
     * The follow-up owner-token re-read is defense in depth, NOT the primary
     * acceptance signal. WordPress wpdb::query() returns the affected-rows
     * count for INSERT/UPDATE/DELETE and false on error.
     */
    public static function acquire(
        string $cycle_key,
        int $parent_order_id,
        string $owner_token,
        string $cycle_due_gmt,
        string $period_end_gmt = ''
    ): bool {
        global $wpdb;
        // A claim starts a cycle: re-read the takeover state so a long-running queue
        // worker never claims in the table it saw before a cutover or rollback.
        TakeoverState::refresh();
        if (Quiesce::is_active()) {
            return false;
        }
        $table = self::table_name();

        $now_gmt = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic INSERT IGNORE is the concurrency primitive for the plugin-owned billing-attempt journal; result caching is invalid for claim ownership.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO %i (
                    cycle_key, parent_order_id, owner_token, state,
                    cycle_due_gmt, created_gmt, updated_gmt, period_end_gmt
                ) SELECT %s, %d, %s, %s, %s, %s, %s, NULLIF(%s, '') FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM %i WHERE parent_order_id = %d AND state <> %s)",
                $table,
                $cycle_key,
                $parent_order_id,
                $owner_token,
                self::STATE_CLAIMED,
                $cycle_due_gmt,
                $now_gmt,
                $now_gmt,
                $period_end_gmt,
                $table,
                $parent_order_id,
                self::STATE_RESOLVED
            )
        );

        // Strict acceptance: exactly one row inserted. Anything else
        // (0 = duplicate, false = SQL error, anything non-1) loses.
        if ($inserted !== 1) {
            return false;
        }
        self::pin($cycle_key, $owner_token, $table);

        // Defense in depth: confirm we actually own the row we just wrote.
        $row = self::get($cycle_key);
        $owned = is_array($row)
            && isset($row['owner_token'])
            && hash_equals((string) $row['owner_token'], $owner_token)
            && isset($row['state'])
            && (string) $row['state'] === self::STATE_CLAIMED;
        return self::won($owned, $cycle_key, $owner_token);
    }

    /**
     * Final claim verdict: a claim not owned, or given up for a quiesce, is unpinned.
     */
    private static function won(bool $owned, string $cycle_key, string $owner_token): bool
    {
        $won = $owned
            && !self::released_for_quiesce($cycle_key, $owner_token)
            && !self::released_for_table_switch($cycle_key, $owner_token);
        if (!$won) {
            self::unpin($cycle_key, $owner_token);
        }
        return $won;
    }

    /**
     * A takeover cutover or rollback may have switched the table in use between the claim
     * and this verdict, its lease already released. The claim (still `claimed`, so no
     * provider POST was sent) is then released on the table it was taken in and reported
     * lost: no worker ever proceeds with a claim in the table no longer in use.
     *
     * @return bool True when the claim was given up.
     */
    private static function released_for_table_switch(string $cycle_key, string $owner_token): bool
    {
        TakeoverState::refresh();
        if (self::table_for($cycle_key, $owner_token) === self::table_name()) {
            return false;
        }
        self::release_claimed($cycle_key, $owner_token);
        return true;
    }

    /**
     * A takeover cutover or rollback (Takeover\Quiesce) may have started between the
     * pre-claim check and the claim: then the claim, still `claimed` (no provider POST
     * can have been sent), is released at once and the caller sees a lost claim, so the
     * cutover's drain never races a claim it could not see.
     *
     * @return bool True when the claim was given up.
     */
    private static function released_for_quiesce(string $cycle_key, string $owner_token): bool
    {
        if (!Quiesce::is_active()) {
            return false;
        }
        self::release_claimed($cycle_key, $owner_token);
        return true;
    }

    /**
     * Atomic claim + immutable economic snapshot for charge-authoritative cycles.
     *
     * The snapshot is persisted in the same INSERT as claim ownership so a
     * provider dispatch can never race a later unguarded economics update.
     */
    public static function acquire_with_snapshot(
        string $cycle_key,
        int $parent_order_id,
        string $owner_token,
        string $cycle_due_gmt,
        string $expected_amount,
        string $expected_currency,
        string $period_end_gmt = ''
    ): bool {
        global $wpdb;
        // A claim starts a cycle: re-read the takeover state so a long-running queue
        // worker never claims in the table it saw before a cutover or rollback.
        TakeoverState::refresh();
        if (Quiesce::is_active()) {
            return false;
        }
        $table = self::table_name();

        if ($parent_order_id <= 0
            || $cycle_key === ''
            || $cycle_due_gmt === ''
            || $expected_amount === ''
            || $expected_currency === ''
        ) {
            return false;
        }

        $now_gmt = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic INSERT IGNORE is the concurrency primitive for the plugin-owned billing-attempt journal.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO %i (
                    cycle_key, parent_order_id, owner_token, state,
                    cycle_due_gmt, created_gmt, updated_gmt,
                    expected_amount, expected_currency, period_end_gmt
                ) SELECT %s, %d, %s, %s, %s, %s, %s, %s, %s, NULLIF(%s, '') FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM %i WHERE parent_order_id = %d AND state <> %s)",
                $table,
                $cycle_key,
                $parent_order_id,
                $owner_token,
                self::STATE_CLAIMED,
                $cycle_due_gmt,
                $now_gmt,
                $now_gmt,
                $expected_amount,
                $expected_currency,
                $period_end_gmt,
                $table,
                $parent_order_id,
                self::STATE_RESOLVED
            )
        );

        if ($inserted !== 1) {
            return false;
        }
        self::pin($cycle_key, $owner_token, $table);

        $row = self::get($cycle_key);
        $owned = is_array($row)
            && isset($row['owner_token'])
            && hash_equals((string) $row['owner_token'], $owner_token)
            && isset($row['state'])
            && (string) $row['state'] === self::STATE_CLAIMED
            && isset($row['expected_amount'])
            && hash_equals((string) $row['expected_amount'], $expected_amount)
            && isset($row['expected_currency'])
            && hash_equals((string) $row['expected_currency'], $expected_currency);
        return self::won($owned, $cycle_key, $owner_token);
    }

    /**
     * True iff the claim row carries a complete immutable v2 economic snapshot
     * and durable claim identity required before an automatic provider dispatch.
     *
     * Malformed persisted economics must never authorize a provider POST.
     * Validation is intentionally a narrow journal-local primitive consistent
     * with CycleEconomics, not a dependency on a high-level service.
     */
    public static function has_dispatchable_snapshot(array $row): bool
    {
        if (!isset(
                $row['expected_amount'],
                $row['expected_currency'],
                $row['cycle_key'],
                $row['parent_order_id'],
                $row['state'],
                $row['owner_token']
            )
        ) {
            return false;
        }

        if (!is_string($row['cycle_key']) || $row['cycle_key'] === '') {
            return false;
        }

        if (!is_numeric($row['parent_order_id']) || (int) $row['parent_order_id'] <= 0) {
            return false;
        }

        if (!is_string($row['state'])
            || !in_array(
                $row['state'],
                array(self::STATE_CLAIMED, self::STATE_DISPATCHING, self::STATE_HELD, self::STATE_RESOLVED),
                true
            )
        ) {
            return false;
        }

        if (!is_string($row['owner_token']) || $row['owner_token'] === '') {
            return false;
        }

        return self::canonical_snapshot_amount($row['expected_amount']) !== null
            && self::canonical_snapshot_currency($row['expected_currency']) !== null;
    }

    /**
     * Journal-local canonical non-negative plain decimal. Rejects floats,
     * exponents, leading-zero malformation, signs, and whitespace. Consistent
     * with CycleEconomics::canonical_decimal() without coupling the journal
     * to a high-level service.
     *
     * @param mixed $value Raw stored amount.
     * @return string|null Canonical amount or null when not dispatchable.
     */
    public static function canonical_snapshot_amount($value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (is_float($value) || !is_string($value)) {
            return null;
        }
        if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/', $value)) {
            return null;
        }
        if (strlen($value) > 22) {
            return null;
        }
        if (strpos($value, '.') === false) {
            return $value;
        }
        $trimmed = rtrim($value, '0');
        $canonical = rtrim($trimmed, '.');
        return $canonical === '' ? '0' : $canonical;
    }

    /**
     * Journal-local canonical 3-letter currency. Consistent with
     * CycleEconomics::canonical_currency().
     *
     * @param mixed $value Raw stored currency.
     * @return string|null Canonical currency or null when not dispatchable.
     */
    public static function canonical_snapshot_currency($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtoupper(trim($value));
        return preg_match('/^[A-Z]{3}$/', $value) === 1 ? $value : null;
    }

    /**
     * Whether a claimed row is old enough for reclaim_stale_claimed(). Before that, its
     * worker may still be running.
     *
     * @param array<string, mixed> $row Claim row.
     */
    public static function is_stale_claimed(array $row): bool
    {
        return (string) $row['state'] === self::STATE_CLAIMED
            && strcmp((string) $row['updated_gmt'], gmdate('Y-m-d H:i:s', time() - self::STALE_CLAIMED_THRESHOLD_SECONDS)) < 0;
    }

    /**
     * Stale-CLAIMED recovery. CAS-protected: only reclaims if the row is
     * still in `claimed` state, owned by a different token, belongs to
     * the same parent_order_id, AND is older than the stale threshold.
     *
     * The old owner, when it later attempts `claimed → dispatching`,
     * will see zero rows affected and MUST abort without POSTing.
     *
     * The `parent_order_id` predicate is critical: it prevents a stale
     * reclaim that would silently re-bind a cycle_key to a different
     * subscription's renewal pipeline.
     *
     * IMMUTABLE CYCLE INTENT: reclaim rewrites ownership/housekeeping only
     * (`owner_token`, `updated_gmt`). It MUST NOT rewrite `cycle_key`,
     * `parent_order_id`, `cycle_due_gmt`, `expected_amount`, or
     * `expected_currency`. The reclaimed row is an already-created attempt
     * identity; economic/cycle intent is frozen at first acquisition.
     */
    public static function reclaim_stale_claimed(
        string $cycle_key,
        int $parent_order_id,
        string $new_owner_token
    ): bool {
        global $wpdb;
        if (Quiesce::is_active()) {
            return false;
        }
        $table   = self::table_name();
        $now_gmt = current_time('mysql', true);

        if ($cycle_key === '' || $parent_order_id <= 0 || $new_owner_token === '') {
            return false;
        }

        $threshold_gmt = gmdate(
            'Y-m-d H:i:s',
            time() - self::STALE_CLAIMED_THRESHOLD_SECONDS
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set update on the plugin-owned billing-attempt journal; caching would violate owner-token concurrency semantics.
        $updated = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i
                    SET owner_token = %s,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND parent_order_id = %d
                      AND state = %s
                      AND updated_gmt < %s",
                $table,
                $new_owner_token,
                $now_gmt,
                $cycle_key,
                $parent_order_id,
                self::STATE_CLAIMED,
                $threshold_gmt
            )
        );

        if ($updated !== 1) {
            return false;
        }
        self::pin($cycle_key, $new_owner_token, $table);

        // Fresh-read ownership proof after the CAS update. Callers must also
        // re-read and validate the immutable snapshot before any provider POST.
        $row = self::get($cycle_key);
        $owned = is_array($row)
            && isset($row['owner_token'])
            && hash_equals((string) $row['owner_token'], $new_owner_token)
            && isset($row['parent_order_id'])
            && (int) $row['parent_order_id'] === $parent_order_id
            && isset($row['state'])
            && (string) $row['state'] === self::STATE_CLAIMED;
        return self::won($owned, $cycle_key, $new_owner_token);
    }

    /**
     * Records the renewal order this claim is about to charge. First the provider order id
     * alone, then, once the order exists, the same id with the order: a claim whose worker
     * died in between still names the order it may have created. Only while `claimed`, so a
     * request that may have been sent always matches the recorded order.
     *
     * @param string   $provider_order_id The order.id the request will carry.
     * @param int|null $renewal_order_id  The renewal order, null before it exists.
     */
    public static function record_renewal(string $cycle_key, string $owner_token, string $provider_order_id, ?int $renewal_order_id): bool
    {
        if ($provider_order_id === ''
            || strlen($provider_order_id) > self::PROVIDER_ORDER_ID_LENGTH
            || ($renewal_order_id !== null && $renewal_order_id <= 0)
        ) {
            return false;
        }
        global $wpdb;
        $table   = self::table_for($cycle_key, $owner_token);
        $now_gmt = current_time('mysql', true);
        if ($renewal_order_id === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded write to the plugin-owned billing-attempt journal.
            return (int) $wpdb->query($wpdb->prepare(
                "UPDATE %i
                    SET provider_order_id = %s,
                        renewal_order_id = NULL,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s",
                $table, $provider_order_id, $now_gmt, $cycle_key, $owner_token, self::STATE_CLAIMED
            )) === 1;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded write to the plugin-owned billing-attempt journal.
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE %i
                    SET renewal_order_id = %d,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s
                      AND provider_order_id = %s",
            $table, $renewal_order_id, $now_gmt, $cycle_key, $owner_token, self::STATE_CLAIMED, $provider_order_id
        )) === 1;
    }

    /**
     * A write that may follow the provider request. A takeover waits for a worker for a
     * limited time only, and an answer can take longer: the claim's own table is then no
     * longer the one in use, and the copy there would miss the answer. So the copy gets the
     * same guarded write.
     *
     * @param callable(string):int $write Runs the write on a table and gives the changed rows.
     * @return bool True when a table took it.
     */
    private static function write_after_charge(string $cycle_key, string $owner_token, callable $write): bool
    {
        $table   = self::table_for($cycle_key, $owner_token);
        $written = $write($table) === 1;
        TakeoverState::refresh();
        if (self::table_name() !== $table) {
            $written = $write(self::table_name()) === 1 || $written;
        }
        return $written;
    }

    /**
     * Records the track ID UPayments gave the charge, and when to ask about it first. Written
     * once, only after the request was sent and before anything else is done with the answer:
     * without it a charge can only be found by hand.
     *
     * @param string $track_id        A valid track ID (StatusVerifier::TRACK_ID_PATTERN).
     * @param string $next_verify_gmt MySQL datetime, GMT.
     */
    public static function record_track(string $cycle_key, string $owner_token, string $track_id, string $next_verify_gmt): bool
    {
        if ($track_id === '') {
            return false;
        }
        return self::write_after_charge($cycle_key, $owner_token, static function (string $table) use ($track_id, $next_verify_gmt, $cycle_key, $owner_token): int {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Owner-token-guarded write to the plugin-owned billing-attempt journal; cached state is unsafe.
            return (int) $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i
                        SET track_id = %s,
                            next_verify_gmt = %s,
                            updated_gmt = %s
                        WHERE cycle_key = %s
                          AND owner_token = %s
                          AND state = %s
                          AND track_id IS NULL",
                    $table,
                    $track_id,
                    $next_verify_gmt,
                    current_time('mysql', true),
                    $cycle_key,
                    $owner_token,
                    self::STATE_DISPATCHING
                )
            );
        });
    }

    /**
     * Uses up one status check before UPayments is asked, so a process that ends in between
     * can never ask without end, and two jobs never ask for the same check.
     *
     * @param int    $runs            Checks used up so far, as read.
     * @param string $next_verify_gmt When to ask again if this check settles nothing.
     */
    public static function begin_check(string $cycle_key, string $owner_token, int $runs, string $next_verify_gmt): bool
    {
        return self::count_checks($cycle_key, $owner_token, $runs, $runs + 1, $next_verify_gmt);
    }

    /**
     * Gives back a check from begin_check() for which UPayments was not asked.
     *
     * @param int    $runs            Checks used up, with this one.
     * @param string $next_verify_gmt When to try it again.
     */
    public static function postpone_check(string $cycle_key, string $owner_token, int $runs, string $next_verify_gmt): bool
    {
        return self::count_checks($cycle_key, $owner_token, $runs, $runs - 1, $next_verify_gmt);
    }

    private static function count_checks(string $cycle_key, string $owner_token, int $from, int $to, string $next_verify_gmt): bool
    {
        return self::write_after_charge($cycle_key, $owner_token, static function (string $table) use ($from, $to, $next_verify_gmt, $cycle_key, $owner_token): int {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; a compare-and-set in the plugin-owned billing-attempt journal.
            return (int) $wpdb->query($wpdb->prepare(
                "UPDATE %i
                    SET verify_runs = %d,
                        next_verify_gmt = %s,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s
                      AND verify_runs = %d",
                $table, $to, $next_verify_gmt, current_time('mysql', true), $cycle_key, $owner_token, self::STATE_DISPATCHING, $from
            ));
        });
    }

    /**
     * Charges that should have been settled or held by now: their job was lost, or the worker
     * ended before it could save the answer.
     *
     * @param string $before_gmt  MySQL datetime, GMT.
     * @param int    $limit       Most rows to return.
     * @param bool   $include_old Also charges of a version that did not record their order.
     * @return list<string> Cycle keys, the oldest first.
     */
    public static function overdue_charges(string $before_gmt, int $limit, bool $include_old = true): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; a bounded search of the plugin-owned billing-attempt journal for live state.
        $keys = $wpdb->get_col($wpdb->prepare(
            'SELECT cycle_key FROM %i WHERE state = %s AND COALESCE(next_verify_gmt, updated_gmt) < %s AND (%d = 1 OR provider_order_id IS NOT NULL) ORDER BY updated_gmt ASC LIMIT %d',
            self::table_name(),
            self::STATE_DISPATCHING,
            $before_gmt,
            $include_old ? 1 : 0,
            $limit
        ));
        return array_values(array_map('strval', $keys));
    }

    /**
     * CAS transition: claimed → dispatching. Requires owner_token.
     * MUST be invoked BEFORE curl_exec().
     *
     * Returns true if THIS worker now owns the dispatching state.
     */
    public static function mark_dispatching(string $cycle_key, string $owner_token): bool
    {
        global $wpdb;
        $table   = self::table_for($cycle_key, $owner_token);
        $now_gmt = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state transition on the plugin-owned billing-attempt journal; cached state is unsafe.
        $updated = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i
                    SET state = %s,
                        dispatched_gmt = %s,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s",
                $table,
                self::STATE_DISPATCHING,
                $now_gmt,
                $now_gmt,
                $cycle_key,
                $owner_token,
                self::STATE_CLAIMED
            )
        );

        return $updated === 1;
    }

    /**
     * Mark post-dispatch outcome as held. CAS-protected by owner_token.
     *
     * Acceptable from:
     *   - `dispatching` — NORMAL new-flow post-dispatch hold.
     *   - `claimed`     — a cycle that must not be charged and must not be
     *                     tried again either, held before any POST: a
     *                     historical `_upay_last_attempt_at`, takeover copies
     *                     that differ (A5-01), or a claim whose snapshot or
     *                     renewal order cannot be trusted.
     *
     * @param string $reason One of OpenCycles' reasons.
     */
    public static function mark_held(
        string $cycle_key,
        string $owner_token,
        ?int $curl_errno = null,
        ?int $http_status = null,
        string $reason = ''
    ): bool {
        $now_gmt = current_time('mysql', true);

        return self::write_after_charge($cycle_key, $owner_token, static function (string $table) use ($now_gmt, $curl_errno, $http_status, $reason, $cycle_key, $owner_token): int {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic held-state transition on the plugin-owned billing-attempt journal; cached state is unsafe.
            return (int) $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i
                        SET state = %s,
                            updated_gmt = %s,
                            curl_errno = %d,
                            http_status = %d,
                            hold_reason = %s
                        WHERE cycle_key = %s
                          AND owner_token = %s
                          AND state IN (%s, %s)",
                    $table,
                    self::STATE_HELD,
                    $now_gmt,
                    null === $curl_errno ? 0 : $curl_errno,
                    null === $http_status ? 0 : $http_status,
                    $reason,
                    $cycle_key,
                    $owner_token,
                    self::STATE_CLAIMED,
                    self::STATE_DISPATCHING
                )
            );
        });
    }

    /**
     * Mark cycle as resolved. Records the renewal order id and payment id.
     * Owner-token protected.
     *
     * Acceptable from:
     *   - `dispatching` — NORMAL automatic resolution after the renewal is
     *                     saved AND parent `_upay_last_billed_at` is saved.
     *                     Only RenewalSettlement does this, with the
     *                     authenticated final status of the charge.
     *   - `held`        — The same proof, found when a merchant asks for
     *                     another check (RenewalReview).
     *
     * `claimed` is NOT in the source-state set. A normal automatic resolution
     * MUST originate from `dispatching`; resolution from `claimed` would
     * imply a payment event without an attempted POST, which is impossible
     * in the new flow.
     */
    public static function mark_resolved(
        string $cycle_key,
        string $owner_token,
        int $renewal_order_id,
        string $payment_id
    ): bool {
        $now_gmt = current_time('mysql', true);

        $updated = self::write_after_charge($cycle_key, $owner_token, static function (string $table) use ($now_gmt, $renewal_order_id, $payment_id, $cycle_key, $owner_token): int {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic resolved-state transition on the plugin-owned billing-attempt journal; cached state is unsafe.
            return (int) $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i
                        SET state = %s,
                            resolved_gmt = %s,
                            updated_gmt = %s,
                            renewal_order_id = %d,
                            payment_id = %s
                        WHERE cycle_key = %s
                          AND owner_token = %s
                          AND state IN (%s, %s)",
                    $table,
                    self::STATE_RESOLVED,
                    $now_gmt,
                    $now_gmt,
                    $renewal_order_id,
                    $payment_id,
                    $cycle_key,
                    $owner_token,
                    self::STATE_DISPATCHING,
                    self::STATE_HELD
                )
            );
        });

        if ($updated) {
            self::unpin($cycle_key, $owner_token);
        }
        return $updated;
    }

    /**
     * Ends a cycle that took no money: UPayments refused the charge for good, or a person
     * checked it. The row stays, `resolved` without a payment ID, so the cycle and its period
     * are never charged again and the next one starts at the end of the period.
     */
    public static function mark_not_charged(string $cycle_key, string $owner_token): bool
    {
        $ended = self::write_after_charge($cycle_key, $owner_token, static function (string $table) use ($cycle_key, $owner_token): int {
            global $wpdb;
            $now_gmt = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded transition of the plugin-owned billing-attempt journal.
            return (int) $wpdb->query($wpdb->prepare(
                "UPDATE %i
                    SET state = %s,
                        resolved_gmt = %s,
                        updated_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state IN (%s, %s)
                      AND payment_id IS NULL",
                $table, self::STATE_RESOLVED, $now_gmt, $now_gmt, $cycle_key, $owner_token, self::STATE_DISPATCHING, self::STATE_HELD
            ));
        });
        if ($ended) {
            self::unpin($cycle_key, $owner_token);
        }
        return $ended;
    }

    /**
     * A person closes a held cycle: its period then ends at the first due date to come, so
     * nothing before that date is charged. Call it before mark_not_charged().
     *
     * @param string $period_end_gmt MySQL datetime, GMT.
     */
    public static function extend_held_period(string $cycle_key, string $owner_token, string $period_end_gmt): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded write to the plugin-owned billing-attempt journal.
        return $wpdb->query($wpdb->prepare(
            "UPDATE %i
                    SET period_end_gmt = %s
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s",
            self::table_for($cycle_key), $period_end_gmt, $cycle_key, $owner_token, self::STATE_HELD
        )) !== false;
    }

    /**
     * A person settled a history in which the period of an old charge cannot be read: such a
     * charge counts as paid until this date.
     *
     * @param string $period_end_gmt MySQL datetime, GMT.
     * @return bool False when the table could not be written.
     */
    public static function end_unreadable_periods(int $parent_id, string $period_end_gmt): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; a write to the plugin-owned billing-attempt journal.
        return $wpdb->query($wpdb->prepare(
            "UPDATE %i
                    SET period_end_gmt = %s
                    WHERE parent_order_id = %d
                      AND state = %s
                      AND period_end_gmt IS NULL",
            self::table_name(), $period_end_gmt, $parent_id, self::STATE_RESOLVED
        )) !== false;
    }

    /**
     * Release a still-claimed row. Only allowed when state is `claimed`
     * AND owner_token matches. Never releases dispatching/held/resolved.
     */
    public static function release_claimed(string $cycle_key, string $owner_token): bool
    {
        global $wpdb;
        $table = self::table_for($cycle_key, $owner_token);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic owner-token-guarded release from the plugin-owned billing-attempt journal; caching is invalid.
        $deleted = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM %i
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s",
                $table,
                $cycle_key,
                $owner_token,
                self::STATE_CLAIMED
            )
        );

        if ($deleted === 1) {
            self::unpin($cycle_key, $owner_token);
        }
        return $deleted === 1;
    }

    /**
     * Deletes a held row that certainly sent no request: it has no dispatch time, no track
     * and no payment, and its hold_reason still is the one the caller judged.
     *
     * During and after a takeover the other table may hold a copy of the row. The copy goes
     * first: a rollback never removes a held row, so one that stayed would stop it.
     *
     * @param array<string, mixed> $row The held row, as read.
     */
    public static function release_unsent_hold(array $row): bool
    {
        global $wpdb;
        if (Quiesce::is_active()) {
            return false;
        }
        $cycle_key = (string) $row['cycle_key'];
        $table     = self::table_for($cycle_key);
        $copy      = self::other_table($table);
        if ($copy !== null) {
            // Only columns of the first schema: that table may be an old one.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded delete in the plugin-owned billing-attempt journal.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM %i
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s
                      AND dispatched_gmt IS NULL",
                $copy, $cycle_key, (string) $row['owner_token'], self::STATE_HELD
            ));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; an owner-token-guarded delete in the plugin-owned billing-attempt journal.
        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM %i
                    WHERE cycle_key = %s
                      AND owner_token = %s
                      AND state = %s
                      AND hold_reason = %s
                      AND dispatched_gmt IS NULL
                      AND track_id IS NULL
                      AND payment_id IS NULL",
            $table, $cycle_key, (string) $row['owner_token'], self::STATE_HELD, (string) $row['hold_reason']
        )) === 1;
    }

    /**
     * Marks that the merchant is told about a held cycle.
     *
     * @return bool True for the one caller that writes the note.
     */
    public static function mark_noted(string $cycle_key): bool
    {
        global $wpdb;
        if (Quiesce::is_active()) {
            // The table is being copied. The next pass over the parent writes the note.
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared inline; a compare-and-set in the plugin-owned billing-attempt journal.
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE %i
                    SET noted_gmt = %s
                    WHERE cycle_key = %s
                      AND state = %s
                      AND noted_gmt IS NULL",
            self::table_for($cycle_key), current_time('mysql', true), $cycle_key, self::STATE_HELD
        )) === 1;
    }

    /**
     * The billing table of the other name, when a takeover may have copied rows between them.
     */
    private static function other_table(string $table): ?string
    {
        global $wpdb;
        if (TakeoverState::get()['status'] === TakeoverState::IDLE) {
            return null;
        }
        foreach (Keys::tables() as $legacy => $new) {
            foreach ([$wpdb->prefix . $legacy, $wpdb->prefix . $new] as $name) {
                if ($name !== $table && self::is_table($name)) {
                    return $name;
                }
            }
        }
        return null;
    }

    /**
     * Read the current row for a cycle key. Returns null if absent.
     */
    public static function get(string $cycle_key): ?array
    {
        global $wpdb;
        $table = self::table_for($cycle_key);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh journal ownership/state is required immediately after atomic mutations.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE cycle_key = %s",
                $table,
                $cycle_key
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Generate a fresh owner token for this worker.
     */
    public static function new_owner_token(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }
        // Fallback: 32 hex chars from random_bytes.
        try {
            return bin2hex(random_bytes(16));
        } catch (\Exception $e) {
            return sha1(uniqid('upay_', true) . microtime(true));
        }
    }

    /**
     * Format a PHP DateTime as a MySQL DATETIME string in UTC.
     */
    public static function format_gmt_datetime(\DateTimeInterface $dt): string
    {
        $utc = new \DateTime('@' . $dt->getTimestamp());
        return $utc->format('Y-m-d H:i:s');
    }
}
