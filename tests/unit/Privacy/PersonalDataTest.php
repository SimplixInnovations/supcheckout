<?php

namespace Simplixi\SUPCheckout\Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Privacy\PersonalData;
use Simplixi\SUPCheckout\Privacy\PersonalDataStore;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * WordPress.org readiness (Privacy): the personal data exporter and eraser for what
 * SUPCheckout itself stores. Tokens are exported masked; the eraser keeps what an active
 * subscription still needs and an order's payment references, and says why; it never
 * touches WooCommerce's own order records.
 */
final class PersonalDataTest extends TestCase {
    private const EMAIL = 'shopper@example.test';
    private const CARD = 'card-token-9f3a7c21';
    private const CUSTOMER = '45871236';

    protected function setUp(): void {
        $GLOBALS['supcheckout_test_filter_calls'] = array();
    }

    public function test_register_adds_one_exporter_and_one_eraser_through_the_core_filters(): void {
        PersonalData::register();

        $filters = array();
        foreach ($GLOBALS['supcheckout_test_filter_calls'] as $call) {
            $filters[$call[0]] = $call[1];
        }
        self::assertSame(array('wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers'), array_keys($filters));
        $exporters = call_user_func($filters['wp_privacy_personal_data_exporters'], array('other' => array()));
        $erasers = call_user_func($filters['wp_privacy_personal_data_erasers'], array());

        self::assertArrayHasKey('other', $exporters, 'other exporters are kept');
        self::assertSame(array(PersonalData::class, 'export'), $exporters[PersonalData::ID]['callback']);
        self::assertNotSame('', $exporters[PersonalData::ID]['exporter_friendly_name']);
        self::assertSame(array(PersonalData::class, 'erase'), $erasers[PersonalData::ID]['callback']);
        self::assertNotSame('', $erasers[PersonalData::ID]['eraser_friendly_name']);
    }

    public function test_export_masks_tokens_and_lists_the_customer_token_record_and_orders(): void {
        $store = self::store();
        $store->user_meta[7]['_upay_customer_token_v2_b1_' . str_repeat('a', 32)] = array(self::record('11112222'));
        $store->user_meta[7]['_supcheckout_customer_token_v2_b2_' . str_repeat('b', 32)] = array(self::record('99998888'));
        $store->user_meta[7]['billing_phone'] = array('+96500000000');
        $store->orders[101] = new FakeOrder(101, array('_upay_credit_card_token' => self::CARD, '_upay_customer_unique_token' => self::CUSTOMER));
        $store->orders[102] = new FakeOrder(102, array('UPayments_order_id' => 'provider-102'));
        $store->orders[103] = new FakeOrder(103, array('_supcheckout_card_token' => self::CARD, '_supcheckout_customer_token' => self::CUSTOMER, '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1'));

        $result = PersonalData::export_with($store, self::EMAIL, 1);

        self::assertTrue($result['done']);
        $flat = json_encode($result['data']);
        self::assertStringNotContainsString(self::CARD, $flat, 'the card token never leaves unmasked');
        self::assertStringNotContainsString(self::CUSTOMER, $flat, 'the customer token never leaves unmasked');
        self::assertStringNotContainsString('11112222', $flat);
        self::assertStringNotContainsString('99998888', $flat, 'another site\'s record is not exported from this site');
        self::assertStringNotContainsString('+965', $flat, 'WooCommerce\'s own customer data is WooCommerce\'s to export');
        self::assertStringNotContainsString('provider-102', $flat, 'orders without a token add nothing');

        $items = self::by_item($result['data']);
        self::assertSame(array('supcheckout-customer-token-1', 'supcheckout-order-101', 'supcheckout-order-103'), array_keys($items));
        foreach ($items as $item) {
            self::assertSame(PersonalData::GROUP_ID, $item['group_id']);
        }
        self::assertContains('****2222', array_column($items['supcheckout-customer-token-1']['data'], 'value'));
        self::assertContains('2026-01-02 03:04:05', array_column($items['supcheckout-customer-token-1']['data'], 'value'));
        self::assertContains('****1236', array_column($items['supcheckout-order-101']['data'], 'value'));
        self::assertContains('****7c21', array_column($items['supcheckout-order-101']['data'], 'value'));
        self::assertContains('****7c21', array_column($items['supcheckout-order-103']['data'], 'value'), 'SUPCheckout names are read too');
    }

    public function test_export_and_erase_paginate_orders_and_read_the_user_only_on_page_one(): void {
        $store = self::store();
        $store->user_meta[7]['_upay_customer_token_v2_b1_' . str_repeat('a', 32)] = array(self::record('11112222'));
        for ($id = 1; $id <= PersonalData::PAGE_SIZE + 3; $id++) {
            $store->orders[$id] = new FakeOrder($id, array('_upay_credit_card_token' => self::CARD . $id));
        }

        $first = PersonalData::export_with($store, self::EMAIL, 1);
        $second = PersonalData::export_with($store, self::EMAIL, 2);

        self::assertFalse($first['done']);
        self::assertCount(PersonalData::PAGE_SIZE + 1, $first['data'], 'the user record and one page of orders');
        self::assertTrue($second['done']);
        self::assertCount(3, $second['data'], 'page two carries no user record');
        self::assertSame(array(array(1, PersonalData::PAGE_SIZE), array(2, PersonalData::PAGE_SIZE)), array_slice($store->page_calls, 0, 2));

        $erased = PersonalData::erase_with($store, self::EMAIL, 2);
        self::assertTrue($erased['done']);
        self::assertTrue($erased['items_removed']);
        self::assertSame(array('_upay_customer_token_v2_b1_' . str_repeat('a', 32)), array_keys($store->user_meta[7]), 'page two leaves the user record alone');
    }

    public function test_erase_removes_the_card_digests_and_the_tokens_a_card_needed_subscription_cannot_use(): void {
        $store = self::store();
        $digests = array(
            '_supcheckout_card_baseline_v1' => array('requested' => 'a', 'digests' => array(str_repeat('d', 64))),
            '_supcheckout_attempt_plans_v1' => array('a' => array('plan' => 'monthly', 'interval' => '1', 'card' => str_repeat('e', 64))),
        );
        $plan = array('_upay_subscription_plan' => 'monthly', '_upay_customer_unique_token' => self::CUSTOMER);
        $recent = (time() - 6 * 86400) . '.000001';
        $charges = array('_supcheckout_token_charge_v1_7' => array('1700000000.000001', $recent), '_supcheckout_token_charge_v1_8' => array('1700000000.000001'));
        $store->orders[101] = new FakeOrder(101, $digests + $plan + $charges + array('_upay_subscription_status' => 'active'));
        $store->orders[102] = new FakeOrder(102, $plan + array('_upay_subscription_status' => 'paused', '_supcheckout_renewal_card_state_v1' => 'needs_reauth'));

        $export = json_encode(PersonalData::export_with($store, self::EMAIL, 1));
        self::assertStringNotContainsString(str_repeat('d', 64), $export);
        self::assertStringNotContainsString(str_repeat('e', 64), $export);
        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['items_removed']);
        foreach (array_keys($digests) as $key) {
            self::assertArrayNotHasKey($key, $store->orders[101]->meta);
        }
        self::assertSame(array($recent), $store->orders[101]->meta['_supcheckout_token_charge_v1_7'], 'a recent time keeps an open card check safe');
        self::assertSame($charges['_supcheckout_token_charge_v1_8'], $store->orders[101]->meta['_supcheckout_token_charge_v1_8'], 'the time of another person');
        self::assertArrayHasKey('_upay_customer_unique_token', $store->orders[101]->meta, 'an active subscription keeps its tokens');
        self::assertArrayNotHasKey('_upay_customer_unique_token', $store->orders[102]->meta, 'without a card this subscription cannot renew');
    }

    public function test_erase_says_that_it_keeps_recent_payment_times(): void {
        $store = self::store();
        $store->orders = array(101 => new FakeOrder(101, array('_supcheckout_token_charge_v1_7' => array((time() - 86400) . '.000001'))));

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['items_retained']);
        self::assertFalse($result['items_removed']);
        self::assertSame(array(self::KEPT_TIMES), $result['messages']);
        self::assertTrue($result['done']);

        $store->orders[101]->meta['_supcheckout_token_charge_v1_7'] = array('1700000000.000001');
        self::assertSame(array(), PersonalData::erase_with($store, self::EMAIL, 1)['messages'], 'nothing was kept');
    }

    public function test_erase_reaches_payment_times_on_orders_of_other_people(): void {
        $store = self::store();
        $count = PersonalData::PAGE_SIZE + 2;
        for ($id = 201; $id < 201 + $count; $id++) {
            $store->other_orders[$id] = new FakeOrder($id, array(
                '_supcheckout_token_charge_v1_7' => array('1700000000.000001'),
                '_supcheckout_token_charge_v1_8' => array('1700000000.000001'),
                '_upay_customer_unique_token' => self::CUSTOMER,
            ));
        }

        $first = PersonalData::erase_with($store, self::EMAIL, 1);
        self::assertFalse($first['done']);
        self::assertTrue($first['items_removed']);
        $second = PersonalData::erase_with($store, self::EMAIL, 2);
        self::assertTrue($second['done']);

        foreach ($store->other_orders as $order) {
            self::assertSame(array(
                '_supcheckout_token_charge_v1_7' => array(),
                '_supcheckout_token_charge_v1_8' => array('1700000000.000001'),
                '_upay_customer_unique_token' => self::CUSTOMER,
            ), $order->meta, 'nothing else of the other person changes');
        }
    }

    public function test_erase_ends_when_an_order_cannot_be_changed(): void {
        $store = self::store();
        $store->unreadable = range(301, 300 + PersonalData::PAGE_SIZE);

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['done']);
        self::assertTrue($result['items_retained']);
    }

    public function test_erase_for_a_guest_looks_for_no_payment_times(): void {
        $store = self::store();
        $store->user_id = null;
        $store->unreadable = array(301);

        self::assertFalse(PersonalData::erase_with($store, self::EMAIL, 1)['items_retained']);
    }

    private const KEPT_TIMES = 'Kept the times of the shopper\'s UPayments payments in the last 7 days: an unfinished check of a renewal card may still need them. Run the erase tool again after 7 days to remove them.';

    public function test_erase_saves_an_order_that_held_only_old_payment_times(): void {
        $store = self::store();
        $store->orders = array(101 => new FakeOrder(101, array('_supcheckout_token_charge_v1_7' => array('1700000000.000001'))));

        self::assertTrue(PersonalData::erase_with($store, self::EMAIL, 1)['items_removed']);

        self::assertSame(array(), $store->orders[101]->meta['_supcheckout_token_charge_v1_7']);
        self::assertSame(1, $store->orders[101]->saves);
    }

    public function test_erase_removes_tokens_under_both_names_and_keeps_payment_references(): void {
        $store = self::store();
        $key = '_upay_customer_token_v2_b1_' . str_repeat('a', 32);
        $copy = '_supcheckout_customer_token_v2_b1_' . str_repeat('a', 32);
        $other_site = '_upay_customer_token_v2_b2_' . str_repeat('c', 32);
        $store->user_meta[7][$key] = array(self::record('11112222'));
        $store->user_meta[7][$copy] = array(self::record('11112222'));
        $store->user_meta[7][$other_site] = array(self::record('33334444'));
        $store->orders[101] = new FakeOrder(101, array(
            '_upay_credit_card_token' => self::CARD,
            '_supcheckout_card_token' => self::CARD,
            '_upay_customer_unique_token' => self::CUSTOMER,
            'UPayments_order_id' => 'provider-101',
            '_supcheckout_track_id' => 'track-101',
            '_billing_phone' => '+96500000000',
        ));
        $store->orders[102] = new FakeOrder(102, array('_upay_credit_card_token' => self::CARD, '_upay_subscription_plan' => 'monthly', '_upay_subscription_status' => 'cancelled'));

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['done']);
        self::assertTrue($result['items_removed']);
        self::assertTrue($result['items_retained'], 'the payment references stay');
        self::assertSame(array($other_site), array_keys($store->user_meta[7]), 'both names of this site\'s record go; another site\'s stays');
        $order = $store->orders[101];
        foreach (array('_upay_credit_card_token', '_supcheckout_card_token', '_upay_customer_unique_token', '_supcheckout_customer_token') as $token_key) {
            self::assertArrayNotHasKey($token_key, $order->meta, $token_key);
        }
        self::assertSame('provider-101', $order->meta['UPayments_order_id'], 'payment references are kept');
        self::assertSame('track-101', $order->meta['_supcheckout_track_id']);
        self::assertSame('+96500000000', $order->meta['_billing_phone'], 'WooCommerce order data is never touched');
        self::assertSame(1, $order->saves);
        self::assertArrayNotHasKey('_upay_credit_card_token', $store->orders[102]->meta, 'a cancelled subscription keeps nothing');
        self::assertCount(1, $result['messages']);
        self::assertStringContainsString('#101', $result['messages'][0]);
        self::assertStringContainsString('payment references', $result['messages'][0]);
    }

    public function test_erase_removes_the_payment_session_kept_to_find_a_lost_callback(): void {
        $store = self::store();
        $lookup = array(
            '_supcheckout_charge_lookup_v1' => array(array('requested' => 'provider-103', 'session' => 'session-103', 'track' => null, 'charged_at' => 1, 'tries' => 0, 'runs' => 0, 'due' => 2)),
            '_supcheckout_charge_lookup_due_v1' => 2,
            '_supcheckout_charge_lookup_upkeep_v1' => 2,
            '_supcheckout_no_callback_noted_v1' => 'lookup',
        );
        $store->orders[103] = new FakeOrder(103, array('UPayments_order_id' => 'provider-103') + $lookup);
        // Even with an active subscription: renewals never read it.
        $store->orders[104] = new FakeOrder(104, array('_upay_credit_card_token' => self::CARD, '_upay_subscription_plan' => 'monthly', '_upay_subscription_status' => 'active') + $lookup);

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['items_removed']);
        self::assertSame(array('UPayments_order_id' => 'provider-103'), $store->orders[103]->meta);
        self::assertSame(1, $store->orders[103]->saves);
        self::assertSame(array('_upay_credit_card_token', '_upay_subscription_plan', '_upay_subscription_status'), array_keys($store->orders[104]->meta));
    }

    public function test_erase_keeps_what_an_active_subscription_needs_and_says_why(): void {
        $store = self::store();
        $key = '_upay_customer_token_v2_b1_' . str_repeat('a', 32);
        $store->user_meta[7][$key] = array(self::record('11112222'));
        $parent = array('_upay_credit_card_token' => self::CARD, '_upay_customer_unique_token' => self::CUSTOMER, '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1');
        foreach (array('' => 201, 'active' => 202, 'paused' => 203) as $status => $id) {
            $store->orders[$id] = new FakeOrder($id, $parent + ($status === '' ? array() : array('_upay_subscription_status' => $status)));
        }
        // A renewal copies the tokens, but renewals read them from the parent.
        $store->orders[204] = new FakeOrder(204, $parent + array('UPayments_AutoDeduction' => 'yes', 'UPayments_ParentOrderID' => '201'));
        $store->orders[205] = new FakeOrder(205, array('_upay_credit_card_token' => self::CARD, '_upay_subscription_plan' => 'one_time'));

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertTrue($result['items_retained']);
        self::assertTrue($result['items_removed']);
        self::assertSame(array($key), array_keys($store->user_meta[7]), 'the customer token record stays while a subscription is active');
        foreach (array(201, 202, 203) as $id) {
            self::assertSame(self::CARD, $store->orders[$id]->meta['_upay_credit_card_token'], "subscription order $id keeps its card token");
            self::assertSame(self::CUSTOMER, $store->orders[$id]->meta['_upay_customer_unique_token']);
            self::assertSame(0, $store->orders[$id]->saves);
        }
        self::assertArrayNotHasKey('_upay_credit_card_token', $store->orders[204]->meta, 'a renewal copy goes');
        self::assertArrayNotHasKey('_upay_credit_card_token', $store->orders[205]->meta, 'a one-time purchase keeps nothing');
        $messages = implode("\n", $result['messages']);
        self::assertStringContainsString('active subscription', $messages);
        self::assertStringContainsString('#201', $messages);
        self::assertStringContainsString('#203', $messages);
    }

    /**
     * Final review F10: the customer token the UPayments plugin itself saved in the user
     * profile is exported masked, labelled as that plugin's data, and never changed.
     */
    public function test_export_lists_the_upayments_plugin_customer_token_masked_and_labelled(): void {
        $store = self::store();
        $official = Keys::official_only()['user_meta'][0];
        $store->user_meta[7][$official] = array('official-customer-5566');

        $result = PersonalData::export_with($store, self::EMAIL, 1);
        $again = PersonalData::export_with($store, self::EMAIL, 2);

        $items = self::by_item($result['data']);
        self::assertSame(array('supcheckout-upayments-plugin-customer-token'), array_keys($items));
        $item = $items['supcheckout-upayments-plugin-customer-token'];
        self::assertSame(PersonalData::GROUP_ID, $item['group_id']);
        self::assertContains('****5566', array_column($item['data'], 'value'));
        self::assertStringNotContainsString('official-customer-5566', (string) json_encode($result['data']));
        self::assertStringContainsString('UPayments plugin', implode("\n", array_column($item['data'], 'value')), 'labelled as the other plugin\'s data');
        self::assertSame(array(), $again['data'], 'page two carries no user data');
        self::assertSame(array('official-customer-5566'), $store->user_meta[7][$official], 'read-only');
    }

    public function test_erase_keeps_the_upayments_plugin_customer_token_and_says_why(): void {
        $store = self::store();
        $official = Keys::official_only()['user_meta'][0];
        $store->user_meta[7][$official] = array('official-customer-5566');

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertSame(array('official-customer-5566'), $store->user_meta[7][$official], 'the UPayments plugin\'s data is never deleted');
        self::assertFalse($result['items_removed']);
        self::assertTrue($result['items_retained']);
        self::assertCount(1, $result['messages']);
        self::assertStringContainsString('UPayments plugin', $result['messages'][0]);
        self::assertStringNotContainsString('official-customer-5566', $result['messages'][0]);

        $second = PersonalData::erase_with($store, self::EMAIL, 2);
        self::assertSame(array(), $second['messages'], 'reported once, on page one');
    }

    /**
     * customer_unique_token is not a namespaced key: without other evidence of the UPayments
     * plugin on the store, SUPCheckout cannot say who saved it.
     */
    public function test_the_profile_customer_token_gets_a_neutral_label_without_evidence_of_the_upayments_plugin(): void {
        $store = self::store();
        $store->official_evidence = false;
        $official = Keys::official_only()['user_meta'][0];
        $store->user_meta[7][$official] = array('official-customer-5566');

        $export = PersonalData::export_with($store, self::EMAIL, 1);
        $erase = PersonalData::erase_with($store, self::EMAIL, 1);

        $items = self::by_item($export['data']);
        self::assertSame(array('supcheckout-profile-customer-token'), array_keys($items));
        $flat = implode("\n", array_merge(array_column($items['supcheckout-profile-customer-token']['data'], 'name'), array_column($items['supcheckout-profile-customer-token']['data'], 'value')));
        self::assertStringContainsString('****5566', $flat, 'still exported, masked');
        self::assertStringNotContainsString('official-customer-5566', (string) json_encode($export['data']));
        self::assertStringNotContainsString('UPayments', $flat, 'no claim about who saved it');
        self::assertStringContainsString($official, $flat, 'the administrator can find it');
        self::assertStringNotContainsString('UPayments plugin', $items['supcheckout-profile-customer-token']['group_description']);

        self::assertSame(array('official-customer-5566'), $store->user_meta[7][$official], 'never erased');
        self::assertFalse($erase['items_removed']);
        self::assertTrue($erase['items_retained']);
        self::assertCount(1, $erase['messages']);
        self::assertStringNotContainsString('UPayments', $erase['messages'][0]);
        self::assertStringContainsString($official, $erase['messages'][0]);
        self::assertStringNotContainsString('official-customer-5566', $erase['messages'][0]);
    }

    public function test_the_official_plugin_evidence_is_read_only_when_the_token_exists(): void {
        $store = self::store();

        PersonalData::export_with($store, self::EMAIL, 1);
        PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertSame(0, $store->evidence_reads);
    }

    public function test_erase_fails_closed_when_the_subscription_scan_cannot_finish(): void {
        $store = self::store();
        $key = '_upay_customer_token_v2_b1_' . str_repeat('a', 32);
        $store->user_meta[7][$key] = array(self::record('11112222'));
        for ($id = 1; $id <= PersonalData::PAGE_SIZE * PersonalData::MAX_SCAN_PAGES + 1; $id++) {
            $store->orders[$id] = new FakeOrder($id, array());
        }

        $result = PersonalData::erase_with($store, self::EMAIL, 1);

        self::assertSame(array($key), array_keys($store->user_meta[7]), 'kept when no answer is certain');
        self::assertTrue($result['items_retained']);
        self::assertStringContainsString('could not confirm', implode("\n", $result['messages']));
    }

    public function test_an_unknown_email_or_a_guest_exports_and_erases_order_data_only(): void {
        $store = self::store();
        $store->user_id = null;
        $store->orders[301] = new FakeOrder(301, array('_upay_credit_card_token' => self::CARD));

        $export = PersonalData::export_with($store, 'guest@example.test', 1);
        $erase = PersonalData::erase_with($store, 'guest@example.test', 1);

        self::assertSame(array('supcheckout-order-301'), array_keys(self::by_item($export['data'])));
        self::assertTrue($erase['items_removed']);
        self::assertFalse($erase['items_retained']);
        self::assertSame(array(), $store->user_meta_reads, 'no user meta is read for a guest');

        $empty = PersonalData::erase_with(self::store(), 'nobody@example.test', 1);
        self::assertSame(array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true), $empty);
    }

    public function test_saved_on_renders_the_production_timestamp_and_a_numeric_string(): void {
        self::assertSame('2026-01-02 03:04:05', PersonalData::saved_on(1767323045), 'an int timestamp, as production stores it');
        self::assertSame('2026-01-02 03:04:05', PersonalData::saved_on('1767323045'), 'a numeric string timestamp');
        self::assertSame('', PersonalData::saved_on(0));
        self::assertSame('', PersonalData::saved_on(-5));
        self::assertSame('', PersonalData::saved_on('2026-01-02 03:04:05'), 'a non-numeric value is not a timestamp');
        self::assertSame('', PersonalData::saved_on(null));
        self::assertSame('', PersonalData::saved_on(array(1767323045)));
    }

    public function test_mask_shows_only_the_last_four_characters(): void {
        self::assertSame('****7c21', PersonalData::mask('card-token-9f3a7c21'));
        self::assertSame('****', PersonalData::mask('1234567'), 'short values are fully masked');
        self::assertSame('', PersonalData::mask(''));
        self::assertSame('', PersonalData::mask(array('x')));
    }

    /** @return array<string, mixed> */
    private static function record($token) {
        return array(
            'version' => 3,
            'kind' => 'canonical',
            'token' => $token,
            'source' => 'create_201',
            'scope' => str_repeat('a', 32),
            'secret_generation_id' => str_repeat('f', 32),
            // The production shape: CustomerTokenIdentity writes time(), an int.
            'established_at_gmt' => 1767323045,
        );
    }

    private static function store(): FakeStore {
        return new FakeStore();
    }

    /**
     * @param list<array<string, mixed>> $data
     * @return array<string, array<string, mixed>>
     */
    private static function by_item(array $data) {
        $out = array();
        foreach ($data as $item) {
            $out[$item['item_id']] = $item;
        }
        return $out;
    }

    /** @return array<string, array{0: int}> */
    public static function payment_time_searches() {
        return array('old times' => array(1), 'recent times' => array(0));
    }

    /** @param int $old Which search fails. */
    #[\PHPUnit\Framework\Attributes\DataProvider('payment_time_searches')]
    public function test_a_failed_payment_time_search_is_reported_and_ends_the_erase($old) {
        $store = new FakeStore();
        $store->failed_searches = array($old => true);

        $result = PersonalData::erase_with($store, 'shopper@example.test', 1);

        $this->assertTrue($result['done']);
        $this->assertTrue($result['items_retained']);
        $this->assertSame(
            array('Could not remove every time of the shopper\'s UPayments payments. Run the erase tool again.'),
            $result['messages']
        );
    }
}

final class FakeStore implements PersonalDataStore {
    /** @var int|null */
    public $user_id = 7;
    /** @var array<int, array<string, list<mixed>>> */
    public $user_meta = array(7 => array());
    /** @var array<int, FakeOrder> */
    public $orders = array();
    /** @var array<int, FakeOrder> Orders of other people that this user paid. */
    public $other_orders = array();
    /** @var list<int> Orders with payment times that cannot be loaded. */
    public $unreadable = array();
    /** @var array<int, bool> Payment-time searches that fail, by $old (1 or 0). */
    public $failed_searches = array();
    /** @var bool */
    public $official_evidence = true;
    /** @var int */
    public $evidence_reads = 0;
    /** @var list<array{0:int,1:int}> */
    public $page_calls = array();
    /** @var list<int> */
    public $user_meta_reads = array();

    public function user_id_for_email($email) {
        return $email === 'shopper@example.test' ? $this->user_id : null;
    }

    public function order_ids($email, $user_id, $page, $per_page) {
        $this->page_calls[] = array((int) $page, (int) $per_page);
        $ids = array_keys($this->orders);
        sort($ids);
        return array_slice($ids, ((int) $page - 1) * (int) $per_page, (int) $per_page);
    }

    public function order($order_id) {
        return ($this->orders + $this->other_orders)[$order_id] ?? null;
    }

    public function charged_order_ids($user_id, $old, $limit) {
        if (isset($this->failed_searches[(int) $old])) {
            return null;
        }
        $ids = $this->unreadable;
        foreach ($this->orders + $this->other_orders as $id => $order) {
            foreach ($order->meta['_supcheckout_token_charge_v1_' . $user_id] ?? array() as $time) {
                if (((int) $time < time() - 7 * 86400) === $old) {
                    $ids[] = $id;
                    break;
                }
            }
        }
        return array_slice($ids, 0, $limit);
    }

    public function user_meta($user_id) {
        $this->user_meta_reads[] = (int) $user_id;
        return isset($this->user_meta[$user_id]) ? $this->user_meta[$user_id] : array();
    }

    public function delete_user_meta($user_id, $key) {
        unset($this->user_meta[$user_id][$key]);
        return true;
    }

    public function blog_id() {
        return 1;
    }

    public function official_plugin_evidence() {
        $this->evidence_reads++;
        return $this->official_evidence;
    }
}

final class FakeOrder {
    /** @var int */
    private $id;
    /** @var array<string, mixed> */
    public $meta;
    /** @var int */
    public $saves = 0;

    /** @param array<string, mixed> $meta */
    public function __construct($id, array $meta) {
        $this->id = (int) $id;
        $this->meta = $meta;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_order_number() {
        return (string) $this->id;
    }

    public function get_meta($key, $single = true) {
        if (!$single) {
            return array_map(static function ($value) { return (object) array('value' => $value); }, $this->meta[$key] ?? array());
        }
        return array_key_exists($key, $this->meta) ? $this->meta[$key] : '';
    }

    public function delete_meta_data($key) {
        unset($this->meta[$key]);
    }

    public function delete_meta_data_value($key, $value) {
        $this->meta[$key] = array_values(array_diff($this->meta[$key], array($value)));
    }

    public function save() {
        $this->saves++;
        return $this->id;
    }
}
