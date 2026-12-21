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
            'reported (never removed): user meta customer_unique_token (written by the official UPayments plugin 3.2+) on 2 user(s), counted network-wide on multisite; SUPCheckout never reads or deletes it',
            'kept forever: the legacy callback route wc_upayments',
        ), $lines);
    }

    public function test_a_report_recorded_before_the_user_meta_count_existed_still_prints(): void {
        // A Finalize progress persisted by an earlier build has no official_user_meta key.
        self::assertSame(
            array('reported (never removed): table upay_subscriptions'),
            Lines::reported_lines(array('official_tables' => array('upay_subscriptions')))
        );
    }
}
