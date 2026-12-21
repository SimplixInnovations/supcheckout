<?php

namespace Simplixi\SUPCheckout\Tests\Takeover;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\PluginsScreen;

/**
 * WordPress.org readiness B1 (review M-1): the Plugins screen link and the instructions must
 * single out the official UPayments plugin, never SUPCheckout itself.
 *
 * WordPress filters the Plugins list with WP_Plugins_List_Table::_search_callback(): a
 * plugin matches when stripos(strip_tags($value), $s) hits any of its raw header values
 * (get_plugins() reads them unformatted). SUPCheckout's own name, "SUPCheckout for
 * UPayments", contains "UPayments", so that word alone listed both plugins.
 */
final class PluginsScreenTest extends TestCase {
    /**
     * Raw header values of every official release the takeover supports, as get_plugins()
     * returns them (read from github.com/upaymentskwt/woocommerce at the matrix pins; the
     * 2.x and 3.0.0 Author lines carry an unclosed quote, which strip_tags() empties).
     *
     * @return array<string, array{0: array<string, string>}>
     */
    public static function official_headers(): array {
        $old_author = '<a href="https://upayments.com/>UPayments Company</a>';
        $author = '<a href="https://developers.upayments.com/reference/woocommerce" target="_blank">UPayments Company</a>';
        $two = 'UPayments Plugin allows merchants to accept KNET, Cards, Samsung Pay, Apple Pay, Google Pay Payments.';
        return array(
            '2.0.5' => array(array('Name' => 'UPayments', 'Description' => $two, 'Author' => $old_author, 'AuthorURI' => 'https://upayments.com/', 'Version' => '2.0.5')),
            '2.2.1' => array(array('Name' => 'UPayments', 'Description' => $two, 'Author' => $old_author, 'AuthorURI' => 'https://upayments.com/', 'Version' => '2.2.1')),
            '3.0.0' => array(array('Name' => 'UPayments', 'Description' => 'UPayments Plugin with Unified payment gateway supporting Old/New design, Save Card, and Multimerchant.', 'Author' => $old_author, 'Version' => '3.0.0')),
            '3.1.1' => array(array('Name' => 'UPayments', 'Description' => 'UPayments Plugin with Unified payment gateway supporting Old/New design, Save Card, and Multimerchant. Supports Block Checkout, Auto Deduction for Subscriptions, Bookable Products.', 'Author' => $author, 'Version' => '3.1.1')),
            '3.2.6' => array(array('Name' => 'UPayments', 'Description' => 'UPayments Plugin with Unified payment gateway supporting Old/New design, Save Card, and Multimerchant. Supports Block Checkout, Auto Deduction for Subscriptions, Bookable Products, KFAST, Default Checkout Language.', 'Author' => $author, 'Version' => '3.2.6')),
        );
    }

    /** @param array<string, string> $header */
    #[DataProvider('official_headers')]
    public function test_the_search_term_finds_every_supported_official_release(array $header): void {
        self::assertTrue(self::wordpress_search_matches($header, PluginsScreen::SEARCH));
    }

    public function test_the_search_term_never_matches_supcheckouts_own_plugin_header(): void {
        $own = self::own_header();
        self::assertSame('SUPCheckout for UPayments', $own['Plugin Name'], 'the real header was read');
        self::assertFalse(self::wordpress_search_matches($own, PluginsScreen::SEARCH), 'the filtered Plugins screen must not list SUPCheckout');
        self::assertTrue(self::wordpress_search_matches($own, 'UPayments'), 'the bare word would have listed SUPCheckout too');
    }

    public function test_the_url_carries_the_specific_search_term(): void {
        self::assertSame('https://example.test/wp-admin/plugins.php?plugin_status=active&s=UPayments%20Plugin', PluginsScreen::url('active'));
        self::assertSame('https://example.test/wp-admin/plugins.php?plugin_status=inactive&s=UPayments%20Plugin', PluginsScreen::url('inactive'));
        self::assertSame('https://example.test/wp-admin/network/plugins.php?plugin_status=active&s=UPayments%20Plugin', PluginsScreen::url('active', true));
    }

    /**
     * Review L-1: no "Continue" control exists yet; each message names the step to run again
     * and the WP-CLI command that runs it, and names the official plugin exactly.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function operations(): array {
        return array(
            'switch' => array('switch', 'Then run the switch again (wp supcheckout takeover run).'),
            'rollback' => array('rollback', 'Then run the rollback again (wp supcheckout takeover rollback).'),
            'abort' => array('abort', 'Then run the abort again (wp supcheckout takeover abort).'),
            'finalize' => array('finalize', 'Then run Finalize again (wp supcheckout takeover finalize).'),
        );
    }

    #[DataProvider('operations')]
    public function test_the_deactivate_message_names_the_official_plugin_and_the_step_to_run_again(string $operation, string $then): void {
        self::assertSame(
            'Deactivate the plugin named "UPayments" (by UPayments Company) on the Plugins screen, not "SUPCheckout for UPayments". ' . $then,
            PluginsScreen::deactivate_message($operation)
        );
        self::assertSame(
            'Ask an administrator to deactivate the plugin named "UPayments" (by UPayments Company) on the Plugins screen, not "SUPCheckout for UPayments". ' . $then,
            PluginsScreen::deactivate_message($operation, false),
            'a user without activate_plugins (a Shop Manager) cannot deactivate plugins'
        );
        self::assertStringNotContainsString('Continue', PluginsScreen::deactivate_message($operation));
    }

    public function test_an_unknown_operation_falls_back_to_the_switch(): void {
        self::assertSame(PluginsScreen::deactivate_message('switch'), PluginsScreen::deactivate_message('nonsense'));
    }

    public function test_the_activate_message_says_supcheckout_keeps_taking_payments_and_activation_is_optional(): void {
        self::assertSame(
            'The store is back on the UPayments gateway settings and SUPCheckout keeps taking payments. Activating the plugin named "UPayments" (by UPayments Company) is optional: an administrator can activate it on the Plugins screen if it should take payments instead. SUPCheckout then pauses, so do it only after the payments started before the rollback have completed.',
            PluginsScreen::activate_message()
        );
    }

    /**
     * WP_Plugins_List_Table::_search_callback(), verbatim in behavior.
     *
     * @param array<string, string> $plugin Raw header values.
     */
    private static function wordpress_search_matches(array $plugin, string $s): bool {
        foreach ($plugin as $value) {
            if (is_string($value) && false !== stripos(strip_tags($value), urldecode($s))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every header field of supcheckout/supcheckout.php, as get_file_data() reads them
     * (the first comment block, `Name: value` lines), so a later header rewrite is covered.
     *
     * @return array<string, string>
     */
    private static function own_header(): array {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/supcheckout.php', false, null, 0, 8192);
        preg_match_all('/^[ \t\/*#@]*([A-Za-z][A-Za-z ]*[A-Za-z]):(.*)$/mi', $source, $matches, PREG_SET_ORDER);
        $header = array();
        foreach ($matches as $match) {
            $header[trim($match[1])] = trim($match[2]);
        }
        return $header;
    }
}
