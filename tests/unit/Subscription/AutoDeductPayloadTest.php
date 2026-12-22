<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Payment\StatusVerifier;
use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\RenewalOrder;

/**
 * The renewal order and the one auto-deduct POST of a billing cycle, with the gate forced
 * open by reflection. In production the gate is a literal false (AutoDeductDispatchGateTest).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AutoDeductPayloadTest extends TestCase {
    private const PARENT = 70;

    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
        $this->answer(array('trackId' => 'track-1'));
    }

    public function test_each_cycle_sends_unique_order_and_renewal_reference(): void {
        self::parent();
        self::parent(array('_upay_subscription_interval' => '2'), 71);

        \supcheckout_test_renew_gate_open(self::PARENT);
        $GLOBALS['supcheckout_test_engine_now'] = '2026-03-10 00:00:00';
        \supcheckout_test_renew_gate_open(71);

        $bodies = self::bodies();
        self::assertCount(2, $bodies);
        self::assertNotSame($bodies[0]['order']['id'], $bodies[1]['order']['id']);
        $claims = array_values(self::claims());
        foreach (array(501 => self::PARENT, 502 => 71) as $renewal_id => $parent_id) {
            $body = $bodies[$renewal_id - 501];
            $claim = $claims[$renewal_id - 501];
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $body['order']['id']);
            self::assertSame((string) $renewal_id, $body['reference']['id']);
            self::assertSame(array($body['order']['id'], (string) $renewal_id), array($claim['provider_order_id'], $claim['renewal_order_id']));
            self::assertSame($body['order']['id'], \WC_Order::meta($renewal_id, 'UPayments_order_id'));
            self::assertSame($parent_id, (int) \WC_Order::meta($renewal_id, 'UPayments_ParentOrderID'));
        }
    }

    /** The renewal order exists, unpaid and quiet, before the request leaves. */
    public function test_the_renewal_order_is_complete_before_the_post(): void {
        self::parent();
        $seen = null;
        $this->answer(array('trackId' => 'track-1'), static function () use (&$seen) {
            $seen = array(\WC_Order::$saved, self::claims());
        });

        \supcheckout_test_renew_gate_open(self::PARENT);

        list($orders, $claims) = $seen;
        $renewal = $orders[501];
        self::assertSame(array('on-hold', 'upayments', '10', 'KWD', 7, 'supcheckout_renewal', ''), array(
            $renewal['status'], $renewal['method'], $renewal['total'], $renewal['currency'], $renewal['customer'], $renewal['via'], $renewal['transaction'],
        ));
        self::assertSame(array(), \WC_Order::$transitions, 'no status change, so no email and no stock change');
        $claim = array_values($claims)[0];
        self::assertSame(array('dispatching', '501', null), array($claim['state'], $claim['renewal_order_id'], $claim['track_id']));
        self::assertSame(
            StatusVerifier::charge_amount_snapshot($claim['provider_order_id'], '10', 'KWD'),
            $renewal['meta'][StatusVerifier::CHARGE_AMOUNT_META][0]
        );
        self::assertSame('yes', $renewal['meta']['UPayments_AutoDeduction'][0]);
        // The items are copies: new rows, without the marks that belong to the parent's stock.
        self::assertSame(array('line_item', 'shipping'), array_map(static function ($item) { return $item->get_type(); }, $renewal['items']));
        self::assertSame(array(0, array('Size' => 'L')), array($renewal['items'][0]->id, $renewal['items'][0]->meta));
        self::assertSame(array(11, 1), array($orders[70]['items'][0]->id, $orders[70]['items'][0]->meta['_reduced_stock']), 'the parent keeps its own');
        // Tokens and the plan stay on the parent.
        foreach (array('_upay_credit_card_token', '_upay_customer_unique_token', '_upay_subscription_plan') as $key) {
            self::assertArrayNotHasKey($key, $renewal['meta']);
        }
    }

    public function test_amount_is_number_and_unique_token_is_lossless_integer(): void {
        self::parent(array('_upay_customer_unique_token' => '987654321098765432'), self::PARENT, array('total' => '10.250'));

        \supcheckout_test_renew_gate_open(self::PARENT);

        $raw = \supcheckout_test_auto_deduct_posts()[0]['args']['body'];
        self::assertStringContainsString('"amount":10.25,', $raw);
        self::assertStringContainsString('"uniqueToken":987654321098765432', $raw);
        self::assertStringNotContainsString('SENTINEL', $raw);
        self::assertSame('card-A', json_decode($raw, true)['card']['token']);
    }

    #[DataProvider('unusable_tokens')]
    public function test_a_customer_token_that_is_not_a_lossless_integer_stops_before_everything(string $token): void {
        self::parent(array('_upay_customer_unique_token' => $token));

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), $GLOBALS['supcheckout_test_http_calls']);
        self::assertSame(array(), self::claims());
        self::assertSame(array(self::PARENT), array_keys(\WC_Order::$saved));
    }

    public static function unusable_tokens(): array {
        return array(
            'letters' => array('cust-1'), 'leading zero' => array('012345678'), 'too short' => array('1234567'),
            'too long' => array('1234567890123456789'), 'a sign' => array('+12345678'), 'line break' => array("12345678\n"), 'decimal' => array('12345678.0'),
        );
    }

    /** No answer, or one without a usable track: the charge may exist and cannot be looked up. */
    #[DataProvider('unclear_answers')]
    public function test_timeout_holds_and_never_reposts($response): void {
        self::parent();
        $GLOBALS['supcheckout_test_http_response'] = $response === 'timeout' ? new \SUPCheckout_Test_WP_Error() : $response;

        for ($run = 0; $run < 10; $run++) {
            \supcheckout_test_renew_gate_open(self::PARENT);
            self::age_claims();
        }

        self::assertCount(1, \supcheckout_test_auto_deduct_posts(), 'one POST across ten runs');
        $claims = array_values(self::claims());
        self::assertSame(array(1, 'held', '501'), array(count($claims), $claims[0]['state'], $claims[0]['renewal_order_id']));
        self::assertSame(array(70, 501), array_keys(\WC_Order::$saved), 'one renewal order');
        self::assertSame('on-hold', \WC_Order::$saved[501]['status']);
    }

    public static function unclear_answers(): array {
        $body = static function ($code, $body) { return array('response' => array('code' => $code), 'body' => $body); };
        return array(
            'timeout' => array('timeout'),
            'empty' => array($body(200, '')),
            'not JSON' => array($body(200, '<html>')),
            'no track' => array($body(200, '{"status":true,"data":{"transaction":{"paymentId":"p"}}}')),
            'malformed track' => array($body(200, '{"status":true,"data":{"trackId":"../x"}}')),
            'two different tracks' => array($body(200, '{"status":true,"data":{"trackId":"a1","transaction":{"trackId":"b2"}}}')),
            'server error' => array($body(500, '{"status":false}')),
            'rejected' => array($body(422, '{"status":false,"message":"card.token"}')),
        );
    }

    /** A clear acceptance with a track waits for the status check; the POST answer is not a payment. */
    public function test_an_accepted_charge_stays_dispatching_with_its_track_and_first_check_time(): void {
        self::parent();
        $this->answer(array('trackId' => 'track-1', 'transaction' => array('paymentId' => 'p1', 'paid_amount' => '10.000', 'paid_currency' => 'KWD', 'result' => 'CAPTURED', 'reference' => '501')));

        for ($run = 0; $run < 10; $run++) {
            \supcheckout_test_renew_gate_open(self::PARENT);
        }

        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        $claim = array_values(self::claims())[0];
        self::assertSame(array('dispatching', 'track-1', '0', null), array($claim['state'], $claim['track_id'], $claim['verify_runs'], $claim['payment_id']));
        self::assertEqualsWithDelta(time() + 300, strtotime($claim['next_verify_gmt'] . ' UTC'), 30);
        self::assertSame(array('on-hold', ''), array(\WC_Order::$saved[501]['status'], \WC_Order::$saved[501]['transaction']), 'no paid renewal');
        self::assertNull(\WC_Order::meta(self::PARENT, '_upay_last_billed_at'));
    }

    public function test_an_answer_about_another_charge_is_held_with_its_track(): void {
        self::parent();
        $this->answer(array('trackId' => 'track-1', 'transaction' => array('paymentId' => 'p1', 'paid_amount' => '99.000', 'paid_currency' => 'KWD')));

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));

        $claim = array_values(self::claims())[0];
        self::assertSame(array('held', 'track-1'), array($claim['state'], $claim['track_id']));
    }

    public function test_track_is_persisted_before_any_other_processing(): void {
        self::parent();
        $logs_at_post = 0;
        $this->answer(array('trackId' => 'track-1'), static function () use (&$logs_at_post) {
            $logs_at_post = count($GLOBALS['supcheckout_test_engine_logs']);
            $GLOBALS['supcheckout_test_orders_at_post'] = \WC_Order::$saved;
        });
        $first = null;
        $GLOBALS['wpdb']->before_write = static function ($sql) use (&$first, &$logs_at_post) {
            if ($first === null && \supcheckout_test_auto_deduct_posts() !== array()) {
                $first = array(strpos($sql, 'SET track_id') !== false, count($GLOBALS['supcheckout_test_engine_logs']) - $logs_at_post, \WC_Order::$saved == $GLOBALS['supcheckout_test_orders_at_post']);
            }
        };

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(true, 0, true), $first, 'the first write after the POST is the track, with no log line or order write before it');
    }

    /** The answer could not be recorded: the charge exists but nothing points to it, so it is held. */
    public function test_a_track_that_cannot_be_saved_holds_the_cycle(): void {
        self::parent();
        $GLOBALS['wpdb']->before_write = static function ($sql) {
            if (strpos($sql, 'SET track_id') !== false) {
                $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows'] = array_map(static function ($row) {
                    return array('track_id' => 'someone-else') + $row;
                }, $GLOBALS['wpdb']->tables[CycleClaim::table_name()]['rows']);
            }
        };

        self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
    }

    public function test_the_post_waits_longer_than_the_provider(): void {
        self::parent();

        \supcheckout_test_renew_gate_open(self::PARENT);

        $args = \supcheckout_test_auto_deduct_posts()[0]['args'];
        self::assertSame(array('POST', 30, 0), array($args['method'], $args['timeout'], $args['redirection']));
    }

    // --- Nothing was sent: no order stays behind. ---

    #[DataProvider('refusals')]
    public function test_a_refusal_before_the_post_leaves_no_renewal_order(string $refusal, string $state): void {
        self::parent();
        self::refuse($refusal);

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        self::assertSame($state === '' ? array() : array($state), array_column(self::claims(), 'state'));
        self::assertSame(array(self::PARENT), array_keys(\WC_Order::$saved));
    }

    public static function refusals(): array {
        return array(
            'no Secret Key' => array('secret', ''),
            'the parent is cancelled while the order is created' => array('cancelled', ''),
            // Trying these again every hour would make and remove an order each time.
            'creating the order fails' => array('insert', 'held'),
            'the order cannot be attached to the claim' => array('attach', 'held'),
            'the dispatch marker cannot be written' => array('dispatch', 'held'),
            'another plugin makes the new order payable' => array('payable', 'held'),
            'another plugin fails after the order is saved' => array('after', 'held'),
            'the order is saved without its lines' => array('lines', 'held'),
            'another plugin changes a line' => array('line_total', 'held'),
            'another plugin adds a line' => array('extra_line', 'held'),
            'another plugin changes a total' => array('shipping_total', 'held'),
            'another plugin changes the currency' => array('currency', 'held'),
            'another plugin changes the customer' => array('customer', 'held'),
            'another plugin changes the billing details' => array('address', 'held'),
        );
    }

    /** The hold is final and told once: no second order, no charge. */
    #[DataProvider('order_failures')]
    public function test_a_renewal_order_that_fails_is_not_tried_again(string $refusal): void {
        self::parent();
        self::refuse($refusal);
        $created = 0;
        $before = \WC_Order::$before_insert;
        \WC_Order::$before_insert = static function ($order) use (&$created, $before) {
            $created++;
            if ($before !== null) {
                $before($order);
            }
        };

        for ($run = 0; $run < 4; $run++) {
            self::assertSame('held', \supcheckout_test_renew_gate_open(self::PARENT));
            self::age_claims();
        }

        self::assertSame(1, $created);
        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        self::assertCount(1, \WC_Order::$saved[self::PARENT]['notes']);
        self::assertStringContainsString('no charge was sent', \WC_Order::$saved[self::PARENT]['notes'][0]);
    }

    public static function order_failures(): array {
        return array('while it is saved' => array('insert'), 'after it is saved' => array('after'), 'without its lines' => array('lines'));
    }

    private static function refuse(string $refusal): void {
        $fail_write = static function ($statement) {
            $GLOBALS['wpdb']->before_write = static function ($sql) use ($statement) {
                if (strpos($sql, $statement) !== false) {
                    throw new \RuntimeException('gone away');
                }
            };
        };
        switch ($refusal) {
            case 'secret':
                \WC()->payment_gateways->payment_gateways()['upayments']->hmacSecret = '';
                break;
            case 'cancelled':
                \WC_Order::$after_insert = static function () { \WC_Order::$saved[70]['meta']['_upay_subscription_status'] = array('cancelled'); };
                break;
            case 'insert':
                \WC_Order::$before_insert = static function () { throw new \RuntimeException('disk full'); };
                break;
            case 'attach':
                $fail_write('SET renewal_order_id');
                break;
            case 'dispatch':
                $fail_write('dispatched_gmt');
                break;
            case 'after':
                \WC_Order::$after_insert = static function () { throw new \Error('another plugin'); };
                break;
            case 'lines':
                \WC_Order::$lose_items = true;
                break;
            case 'line_total':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['items'][0] = new \SUPCheckout_Test_Order_Item(21, 'line_item', 'custom_type', array(), array('name' => 'line_item 11', 'total' => '4.000')); };
                break;
            case 'extra_line':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['items'][] = new \SUPCheckout_Test_Order_Item(22, 'fee'); };
                break;
            case 'shipping_total':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['props']['shipping_total'] = '1'; };
                break;
            case 'currency':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['currency'] = 'USD'; };
                break;
            case 'customer':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['customer'] = 8; };
                break;
            case 'address':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['address']['billing'] = array('email' => 'someone@example.test'); };
                break;
            case 'payable':
                \WC_Order::$after_insert = static function ($id) { \WC_Order::$saved[$id]['status'] = 'pending'; };
                break;
        }
    }

    /** The order could not be removed, so its cycle is held and a person sees both. */
    public function test_an_order_that_cannot_be_removed_holds_the_cycle(): void {
        self::parent();
        \WC_Order::$refuse_delete = true;
        \WC_Order::$after_insert = static function () { \WC_Order::$saved[70]['meta']['_upay_subscription_status'] = array('cancelled'); };

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        $claim = array_values(self::claims())[0];
        self::assertSame(array('held', '501'), array($claim['state'], $claim['renewal_order_id']));
    }

    /** The process ended between the insert and the claim write, or right after it. */
    #[DataProvider('crashes')]
    public function test_a_reclaimed_cycle_replaces_the_order_that_was_never_sent(bool $attached): void {
        self::parent();
        $this->crash($attached);
        self::assertSame(array(70, 501), array_keys(\WC_Order::$saved));

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(501), \WC_Order::$deleted);
        self::assertSame(array(70, 502), array_keys(\WC_Order::$saved));
        self::assertCount(1, \supcheckout_test_auto_deduct_posts());
        $claim = array_values(self::claims())[0];
        self::assertSame(array('502', self::bodies()[0]['order']['id']), array($claim['renewal_order_id'], $claim['provider_order_id']));
    }

    public static function crashes(): array {
        return array('before the order was attached' => array(false), 'after it was attached' => array(true));
    }

    /** Someone paid or changed the leftover order: it is not ours to delete, and the cycle is held. */
    public function test_a_leftover_order_that_changed_holds_the_cycle(): void {
        self::parent();
        $this->crash(true);
        \WC_Order::$saved[501]['status'] = 'processing';

        \supcheckout_test_renew_gate_open(self::PARENT);

        self::assertSame(array(), \supcheckout_test_auto_deduct_posts());
        self::assertSame(array('held'), array_column(self::claims(), 'state'));
        self::assertSame(array(), \WC_Order::$deleted);
    }

    // --- The customer can never pay a renewal order. ---

    public function test_a_renewal_order_never_needs_payment(): void {
        self::parent();
        \supcheckout_test_renew_gate_open(self::PARENT);
        foreach (array('on-hold', 'pending', 'failed') as $status) {
            \WC_Order::$saved[501]['status'] = $status;
            self::assertFalse(RenewalOrder::needs_payment(true, wc_get_order(501)), $status);
        }
        self::assertTrue(RenewalOrder::needs_payment(true, wc_get_order(self::PARENT)));
        self::assertFalse(RenewalOrder::needs_payment(false, wc_get_order(self::PARENT)));
        self::assertTrue(RenewalOrder::needs_payment(true, null));
    }

    public function test_the_customer_has_no_way_to_act_on_an_unpaid_renewal_order(): void {
        self::parent();
        \supcheckout_test_renew_gate_open(self::PARENT);
        $caps = array('read' => true, 'cancel_order' => true, 'pay_for_order' => true, 'order_again' => true);
        foreach (array('on-hold', 'pending', 'failed') as $status) {
            \WC_Order::$saved[501]['status'] = $status;
            self::assertSame(array(), RenewalOrder::cancel_statuses(array('pending', 'failed'), wc_get_order(501)));
            foreach (array('cancel_order', 'pay_for_order', 'order_again') as $cap) {
                self::assertSame(array_diff_key($caps, array($cap => true)), RenewalOrder::customer_capabilities($caps, array($cap), array($cap, 7, 501)), $cap . ' ' . $status);
                self::assertSame($caps, RenewalOrder::customer_capabilities($caps, array($cap), array($cap, 7, self::PARENT)), 'any other order');
            }
            self::assertTrue(RenewalOrder::is_no_sale(false, wc_get_order(501)));
        }
        self::assertSame(array('pending'), RenewalOrder::cancel_statuses(array('pending'), wc_get_order(self::PARENT)));
        self::assertSame(array('pending'), RenewalOrder::cancel_statuses(array('pending')));
        self::assertSame($caps, RenewalOrder::customer_capabilities($caps, array('read'), array('read', 7)));
        self::assertFalse(RenewalOrder::is_no_sale(false, wc_get_order(self::PARENT)));

        \WC_Order::$saved[501]['paid'] = new \DateTime('2026-02-10 00:00:00');
        foreach (array('refunded', 'cancelled', 'processing') as $status) {
            \WC_Order::$saved[501]['status'] = $status;
            self::assertFalse(RenewalOrder::is_no_sale(false, wc_get_order(501)), 'paid once: WooCommerce decides, ' . $status);
            self::assertTrue(RenewalOrder::is_no_sale(true, wc_get_order(501)));
        }
        self::assertSame($caps, RenewalOrder::customer_capabilities($caps, array('order_again'), array('order_again', 7, 501)));
        self::assertArrayNotHasKey('cancel_order', RenewalOrder::customer_capabilities($caps, array('cancel_order'), array('cancel_order', 7, 501)));
    }

    // -----------------------------------------------------------------

    private function crash(bool $attached): void {
        $ended = false;
        $GLOBALS['wpdb']->before_write = static function ($sql) use ($attached, &$ended) {
            $ended = $ended || strpos($sql, $attached ? 'SET state' : 'SET renewal_order_id') !== false;
            if ($ended) {
                throw new \Error('the process ends here');
            }
        };
        \WC_Order::$refuse_delete = true;
        try {
            \supcheckout_test_renew_gate_open(self::PARENT);
        } catch (\Error $e) {
            self::assertSame('the process ends here', $e->getMessage());
        }
        \WC_Order::$refuse_delete = false;
        $GLOBALS['wpdb']->before_write = null;
        self::assertSame(array('claimed'), array_column(self::claims(), 'state'));
        self::age_claims();
    }

    private static function age_claims(): void {
        $table = CycleClaim::table_name();
        foreach ($GLOBALS['wpdb']->tables[$table]['rows'] as $key => $row) {
            $GLOBALS['wpdb']->tables[$table]['rows'][$key]['updated_gmt'] = gmdate('Y-m-d H:i:s', time() - 86400);
        }
    }

    private function answer(array $data, ?callable $at_post = null): void {
        $GLOBALS['supcheckout_test_http_response'] = static function () use ($data, $at_post) {
            if ($at_post !== null) {
                $at_post();
            }
            return array('response' => array('code' => 200), 'body' => (string) json_encode(array('status' => true, 'data' => $data)));
        };
    }

    private static function parent(array $meta = array(), int $id = self::PARENT, array $state = array()): void {
        \WC_Order::create($id, $meta + array(
            'UPayments_AutoDeduction' => 'no', 'UPayments_Ref' => 'parent-ref', 'UPayments_order_id' => 'parent-provider-id',
            '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1',
            '_upay_customer_unique_token' => '12345678', '_upay_credit_card_token' => 'card-A',
        ), $state);
    }

    /** @return list<array<string, mixed>> */
    private static function bodies(): array {
        return array_map(static function ($call) { return json_decode($call['args']['body'], true); }, \supcheckout_test_auto_deduct_posts());
    }

    /** @return array<string, array<string, mixed>> */
    private static function claims(): array { return $GLOBALS['wpdb']->rows(CycleClaim::table_name()); }
}
