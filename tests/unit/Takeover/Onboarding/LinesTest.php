<?php

namespace Simplixi\SUPCheckout\Tests\Takeover\Onboarding;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Takeover\Keys;
use Simplixi\SUPCheckout\Takeover\Onboarding\Lines;

/** The reported-only Finalize items as the CLI and onboarding print them. */
final class LinesTest extends TestCase {
    public function test_reported_lines_name_every_kept_official_item_without_a_value(): void {
        $lines = Lines::reported_lines(array(
            'block_checkout_page' => array('page_id' => 12, 'status' => 'publish'),
            'official_tables' => array('upay_subscriptions'),
            'official_user_meta' => array('customer_unique_token' => 2),
            'shared_options' => array('your_gateway_version'),
            'callback_route' => Keys::CALLBACK_ROUTE_LEGACY,
        ));

        self::assertSame(array(
            'reported (never removed): the official "Checkout (Block)" page 12 (publish); delete it yourself if unused',
            'reported (never removed): table upay_subscriptions',
            'reported (never removed): user meta customer_unique_token (written by the official UPayments plugin 3.2+) on 2 user(s), counted network-wide on multisite; SUPCheckout reads it only for a shopper\'s personal data export, masked, and never changes or deletes it',
            'kept forever: the legacy callback route wc_upayments',
        ), $lines);
    }

    public function test_reported_lines_list_the_official_data_finalize_keeps_and_who_removes_it(): void {
        // S1 + R3 (WordPress.org readiness): Finalize never deletes the official plugin's own
        // data; it lists the names left so the merchant can remove them with that plugin's own
        // tools or leave them. It never claims another plugin removes them.
        $lines = Lines::reported_lines(array('official_data' => array(
            'options' => array('external_updates-woocommerce-upayments', 'upayments_block_checkout_page_id'),
            'transients' => array('upayments_cron_lock'),
            'cron_hooks' => array('upay_hourly_cron_job'),
            'network_options' => array('external_updates-woocommerce-upayments'),
        )));

        self::assertSame(array(
            'reported (never removed): data of the official UPayments plugin: options=external_updates-woocommerce-upayments,upayments_block_checkout_page_id transients=upayments_cron_lock cron=upay_hourly_cron_job network_options=external_updates-woocommerce-upayments; SUPCheckout never deletes another plugin\'s data: remove it with that plugin\'s own tools or leave it',
        ), $lines);
        self::assertSame(array(), Lines::reported_lines(array('official_data' => array('options' => array(), 'transients' => array(), 'cron_hooks' => array(), 'network_options' => array()))), 'nothing left, no line');
    }

    public function test_a_report_recorded_before_the_user_meta_count_existed_still_prints(): void {
        // A Finalize progress persisted by an earlier build has no official_user_meta key.
        self::assertSame(
            array('reported (never removed): table upay_subscriptions'),
            Lines::reported_lines(array('official_tables' => array('upay_subscriptions')))
        );
    }
}
