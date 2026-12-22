<?php

namespace Simplixi\SUPCheckout\Takeover\Onboarding;

use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\PluginsScreen;
use Simplixi\SUPCheckout\Takeover\Rollback;

defined('ABSPATH') || exit;

/**
 * The onboarding driver's operator hints and its pure cooldown predicates (Sub-project 0c),
 * kept apart from DriverStep's decision table. Nothing here reads or writes state.
 */
final class DriverHints {
    public const ERROR = 'restart the operation; every step resumes from the saved state';
    public const STATE = 'the takeover state changed meanwhile; check the status, then start again';
    public const BUSY = 'another takeover step holds the store; wait until it ends (at most 15 minutes), then start again';
    public const PREFLIGHT = 'fix the blocking preflight findings, then start again';
    public const MISMATCH = 'review the mismatches; the store was not switched';
    /** A5-04: the gateway settings copy kept by a `settings_diverged` rollback (preflight or rollback). */
    public const SETTINGS_KEPT = Rollback::SETTINGS_DIVERGED_HINT;
    /** A5-04: any other settings_target_foreign shape (a copied option, an unreadable journal). */
    public const SETTINGS_TARGET_FOREIGN = 'follow the settings_target_foreign preflight finding: delete each SUPCheckout option it names once its value is reconciled, or, when it says the takeover journal is unreadable, restore the journal options (supcheckout_takeover_journal_v1*) from a backup; then start again';

    /**
     * WordPress.org B1: SUPCheckout never deactivates the official plugin; the administrator
     * does, on the Plugins screen, and then runs the operation again. Stored in the
     * administrator's wording; the REST view rewords it for a viewer without
     * `activate_plugins` (OnboardingController::operation_view()).
     *
     * @param string $kind Operation kind.
     * @return string PluginsScreen::deactivate_message() for the step to run again.
     */
    public static function official($kind) {
        return PluginsScreen::deactivate_message(self::official_operation($kind));
    }

    /**
     * @param string $kind Operation kind.
     * @return string The PluginsScreen operation: finalize (and its dry run), rollback, abort, else switch.
     */
    public static function official_operation($kind) {
        switch ($kind) {
            case Operation::KIND_ROLLBACK:
                return 'rollback';
            case Operation::KIND_ABORT:
                return 'abort';
            case Operation::KIND_FINALIZE:
            case Operation::KIND_FINALIZE_DRY_RUN:
                return 'finalize';
        }
        return 'switch';
    }

    /**
     * @param array<string, mixed> $report Preflight report with a blocking finding.
     * @return string SETTINGS_KEPT when only the kept gateway settings block, SETTINGS_TARGET_FOREIGN
     *                for any other settings_target_foreign finding, otherwise PREFLIGHT.
     */
    public static function preflight(array $report) {
        foreach (isset($report['blocking']) && is_array($report['blocking']) ? $report['blocking'] : array() as $finding) {
            if (!is_array($finding) || !isset($finding['code']) || $finding['code'] !== 'settings_target_foreign') {
                continue;
            }
            $data = isset($finding['data']) && is_array($finding['data']) ? $finding['data'] : array();
            $settings_only = isset($data['journal_unreadable'], $data['targets'])
                && $data['journal_unreadable'] === false
                && $data['targets'] === array(Keys::SETTINGS_OPTION);
            return $settings_only ? self::SETTINGS_KEPT : self::SETTINGS_TARGET_FOREIGN;
        }
        return self::PREFLIGHT;
    }

    /**
     * @param string $kind  Operation kind.
     * @param bool   $force The finalize was started with force_after_review.
     * @return string The WP-CLI command that finishes an operation out of long attempts.
     */
    public static function exhausted($kind, $force) {
        switch ($kind) {
            case Operation::KIND_ROLLBACK:
                return 'run "wp supcheckout takeover rollback" on the server';
            case Operation::KIND_ABORT:
                return 'run "wp supcheckout takeover abort" on the server';
            case Operation::KIND_FINALIZE:
                return 'run "wp supcheckout takeover finalize' . ($force ? ' --force-after-review' : '') . '" on the server';
            case Operation::KIND_FINALIZE_DRY_RUN:
                return 'run "wp supcheckout takeover finalize --dry-run" on the server';
        }
        return 'run "wp supcheckout takeover run" on the server';
    }

    /**
     * A5-05: the copy stopped at an order whose payment lock stayed genuinely held through
     * every busy retry (a live lease its holder kept renewing, for example a payment in a
     * slow provider call, or a lease written by a node whose clock runs ahead). A damaged
     * lock record is never this case: OrderLock recovers expired, unparseable and
     * implausible-expiry records itself by compare-and-swap (OL-1), so the hint never
     * blames one and never asks the merchant to delete a lock.
     *
     * @param int $order_id The locked order.
     * @return string
     */
    public static function order_locked($order_id) {
        $order_id = (int) $order_id;
        return 'A payment for order ' . $order_id . ' kept its payment lock through ' . DriverStep::MAX_BUSY_RETRIES . ' checks about a minute apart. Let that payment finish (check the order in WooCommerce and the UPayments dashboard), then start the switch again.';
    }

    /**
     * @param string $kind Operation kind.
     * @return string
     */
    public static function stale_claims($kind) {
        return 'release stale claims (POST /onboarding/stale-claims/release), then start the ' . (string) $kind . ' again';
    }

    /**
     * @param array<string, mixed> $report Preflight report.
     * @return bool Every blocking finding is the provider cooldown (and there is one).
     */
    public static function only_cooldown(array $report) {
        $blocking = isset($report['blocking']) && is_array($report['blocking']) ? $report['blocking'] : array();
        foreach ($blocking as $finding) {
            if (!self::is_cooldown_finding($finding)) {
                return false;
            }
        }
        return $blocking !== array();
    }

    /**
     * @param array<string, mixed> $report Preflight report.
     * @return bool Some blocking finding is the provider cooldown.
     */
    public static function has_cooldown(array $report) {
        foreach (isset($report['blocking']) && is_array($report['blocking']) ? $report['blocking'] : array() as $finding) {
            if (self::is_cooldown_finding($finding)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $report SelfTest / SetupChecks report.
     * @return bool The credential check is the provider cooldown warning.
     */
    public static function check_cooldown(array $report) {
        foreach (isset($report['checks']) && is_array($report['checks']) ? $report['checks'] : array() as $check) {
            if (is_array($check) && isset($check['id'], $check['result'], $check['code'])
                && $check['id'] === 'credential' && $check['result'] === Checks::WARN && $check['code'] === 'cooldown'
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param mixed $finding Preflight finding.
     * @return bool
     */
    private static function is_cooldown_finding($finding) {
        return is_array($finding) && isset($finding['code'], $finding['data']['reason'])
            && $finding['code'] === 'credential_unverified' && $finding['data']['reason'] === 'cooldown';
    }

    private function __construct() {}
}
