<?php

namespace Simplixi\SUPCheckout\Takeover;

defined('ABSPATH') || exit;

/**
 * Switch a store from the official UPayments plugin to SUPCheckout (Sub-project 0b).
 *
 * Registered as `wp supcheckout takeover` from Plugin::boot() and, while the official
 * plugin is active and SUPCheckout is paused, from PausedBoot::boot(). The behaviour and
 * the exit codes live in CliCommands; this class only binds them to WP-CLI.
 *
 * Exit codes: 0 ok, 1 error or declined, 2 blocked by preflight or an active official
 * plugin, 3 verification mismatch or refusal, 4 busy (retry later), 5 stale billing claims,
 * 6 state does not allow it (finalize: too early without --force-after-review), 7 already
 * cut over but the official plugin is active again, 8 rolled back or aborted with later
 * edits kept, or finalized with unequal legacy values kept (conflicts). 9 is retired: it
 * meant a consented reactivation failed, and SUPCheckout no longer activates anything.
 *
 * SUPCheckout never activates or deactivates the official UPayments plugin (WordPress.org
 * B1). A step that needs it inactive exits 2 (or 7) and says to deactivate it on the Plugins
 * screen or with `wp plugin deactivate`; rerunning the step continues. The former
 * `--deactivate-official` and `--reactivate-official` flags are accepted and ignored.
 */
final class Cli {
    public const COMMAND = 'supcheckout takeover';

    /**
     * Register the command when running under WP-CLI. Registers nothing otherwise.
     *
     * @return void
     */
    public static function register() {
        if (defined('WP_CLI') && constant('WP_CLI') && class_exists('WP_CLI')) {
            \WP_CLI::add_command(self::COMMAND, self::class);
        }
    }

    /**
     * Read-only preflight report.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function preflight($args, $assoc_args) {
        self::finish(self::commands()->preflight(self::is_json($assoc_args)));
    }

    /**
     * Copy, verify and cut over. Rerunnable after a crash at any step.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * [--deactivate-official]
     * : Ignored. Kept only so older scripts keep working: SUPCheckout never deactivates or activates the UPayments plugin. Do that on the Plugins screen (or with `wp plugin deactivate` / `wp plugin activate`), then rerun.
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function run($args, $assoc_args) {
        self::finish(self::commands()->run(isset($assoc_args['yes'])));
    }

    /**
     * Takeover state, progress, journal summary, warnings and stale billing claims.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function status($args, $assoc_args) {
        self::finish(self::commands()->status(self::is_json($assoc_args)));
    }

    /**
     * Release billing claims stuck in "claimed" for over 600 seconds (no provider request
     * was sent for them), so the cutover can proceed.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * @subcommand release-stale-claims
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function release_stale_claims($args, $assoc_args) {
        self::finish(self::commands()->release_stale_claims(isset($assoc_args['yes'])));
    }

    /**
     * Roll a cut-over store back to the UPayments identities: back-sync new to legacy,
     * replay the journal (later edits are kept and reported, exit 8), switch back, then
     * remove the SUPCheckout copies. Orders paid meanwhile stay paid. Rerunnable.
     *
     * An active official plugin refuses the rollback (exit 2): it writes the same legacy data
     * the rollback back-syncs. Once rolled back, an installed UPayments stays inactive until
     * you activate it on the Plugins screen.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * [--deactivate-official]
     * : Ignored. Kept only so older scripts keep working: SUPCheckout never deactivates or activates the UPayments plugin. Do that on the Plugins screen (or with `wp plugin deactivate` / `wp plugin activate`), then rerun.
     *
     * [--reactivate-official]
     * : Ignored. Kept only so older scripts keep working: SUPCheckout never deactivates or activates the UPayments plugin. Do that on the Plugins screen (or with `wp plugin deactivate` / `wp plugin activate`), then rerun.
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function rollback($args, $assoc_args) {
        self::finish(self::commands()->rollback(isset($assoc_args['yes'])));
    }

    /**
     * Abort a verified (not yet cut over) takeover: undo any partial cutover writes and
     * remove the SUPCheckout copies. The legacy data was authoritative throughout. Rerunnable.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * [--reactivate-official]
     * : Ignored. Kept only so older scripts keep working: SUPCheckout never deactivates or activates the UPayments plugin. Do that on the Plugins screen (or with `wp plugin deactivate` / `wp plugin activate`), then rerun.
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function abort($args, $assoc_args) {
        self::finish(self::commands()->abort(isset($assoc_args['yes'])));
    }

    /**
     * Finalize a cut-over store. IRREVERSIBLE: rollback is no longer possible afterwards.
     * Removes legacy UPayments names only where the SUPCheckout copy verifies equal (values
     * that differ are kept and reported, exit 8) and the legacy billing table once it
     * matches the new one. The official plugin's own data is only reported:
     * SUPCheckout never deletes another plugin's data. Never the legacy callback route,
     * other plugins' data or the official "Checkout (Block)" page. Allowed 30 days after the
     * cutover. Rerunnable.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask for confirmation.
     *
     * [--force-after-review]
     * : Finalize before the 30 days have passed (review `--dry-run` first).
     *
     * [--dry-run]
     * : Print what would be removed, kept and reported, and why a real run would refuse; write nothing. A dry run only reports and always exits 0.
     *
     * [--format=<format>]
     * : Dry-run output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * @param array<int, string>    $args       Positional arguments.
     * @param array<string, string> $assoc_args Options.
     * @return void
     */
    public function finalize($args, $assoc_args) {
        self::finish(self::commands()->finalize(isset($assoc_args['yes']), isset($assoc_args['force-after-review']), isset($assoc_args['dry-run']), self::is_json($assoc_args)));
    }

    /** @return CliCommands */
    private static function commands() {
        return new CliCommands(
            array(Preflight::class, 'run'),
            new WordPressCopyStore(),
            new WordPressCutoverSystem(),
            new WordPressStaleClaimStore(),
            static function ($line) {
                \WP_CLI::line($line);
            },
            static function ($question) {
                // Not WP_CLI::confirm(): it exits 0 on a decline or without a TTY, which
                // would report an aborted run as a success.
                return self::confirm($question, STDIN, STDOUT, self::stdin_is_terminal());
            }
        );
    }

    /**
     * Ask a yes/no question. Only an explicit "y" or "yes" typed on an interactive terminal
     * confirms; a decline, an empty answer, end of input or no terminal at all is a no
     * (WP-CLI never treats static methods as subcommands).
     *
     * @param string   $question    Question.
     * @param resource $input       Where the answer is read from.
     * @param resource $output      Where the prompt is written.
     * @param bool     $interactive The input is a terminal.
     * @return bool
     */
    public static function confirm($question, $input, $output, $interactive) {
        if (!$interactive) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP-CLI terminal prompt on STDOUT, not a file.
            fwrite($output, $question . ' No terminal to confirm on: rerun with --yes.' . PHP_EOL);
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP-CLI terminal prompt on STDOUT, not a file.
        fwrite($output, $question . ' [y/n] ');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- The operator's answer on STDIN, not a file.
        $answer = fgets($input);
        return is_string($answer) && in_array(strtolower(trim($answer)), array('y', 'yes'), true);
    }

    /** @return bool */
    private static function stdin_is_terminal() {
        if (function_exists('stream_isatty')) {
            return stream_isatty(STDIN);
        }
        return function_exists('posix_isatty') && posix_isatty(STDIN);
    }

    /**
     * @param array<string, string> $assoc_args Options.
     * @return bool
     */
    private static function is_json($assoc_args) {
        return isset($assoc_args['format']) && $assoc_args['format'] === 'json';
    }

    /**
     * @param int $code Exit code.
     * @return void
     */
    private static function finish($code) {
        if ($code !== CliCommands::OK) {
            \WP_CLI::halt($code);
        }
    }
}
