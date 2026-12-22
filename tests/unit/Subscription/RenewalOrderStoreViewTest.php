<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\RenewalOrder;

/** What the store owner sees of a renewal: the "New order" email and WooCommerce > Reports. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RenewalOrderStoreViewTest extends TestCase {
    protected function setUp(): void {
        require_once dirname(__DIR__, 2) . '/support/renewal-engine-fixture.php';
        \supcheckout_test_reset_renewal_engine();
        \WC_Order::create(501, array(), array('via' => 'supcheckout_renewal', 'status' => 'processing'));
        \WC_Order::create(70, array());
        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class() {
            /** @var list<int> */
            public $sent = array();
            public $fails = false;
            public function mailer() { return $this; }
            public function get_emails() { return array('WC_Email_New_Order' => $this); }
            public function trigger($order_id, $order = false) {
                if ($this->fails) {
                    throw new \RuntimeException('mail');
                }
                $this->sent[] = $order_id;
            }
        };
    }

    public function test_the_store_is_told_about_a_paid_renewal_and_no_other_order(): void {
        RenewalOrder::send_new_order_email(501, wc_get_order(501));
        RenewalOrder::send_new_order_email(70, wc_get_order(70));
        RenewalOrder::send_new_order_email(501);

        self::assertSame(array(501), \WC()->sent);
    }

    /** An email never stops the payment that is being saved. */
    public function test_an_email_that_fails_stops_nothing(): void {
        \WC()->fails = true;
        RenewalOrder::send_new_order_email(501, wc_get_order(501));

        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class() {
            public function mailer() { return $this; }
            public function get_emails() { return array(); }
        };
        RenewalOrder::send_new_order_email(501, wc_get_order(501));

        $this->addToAssertionCount(1);
    }

    public static function storages(): array {
        return array(
            'posts' => array('FROM wp_posts AS posts', "posts.post_status = 'wc-on-hold'", 'wp_postmeta'),
            'order tables' => array('FROM wp_wc_orders AS orders', "orders.status = 'wc-on-hold'", 'wp_wc_order_operational_data'),
        );
    }

    #[DataProvider('storages')]
    public function test_the_old_reports_leave_out_renewals_that_wait(string $from, string $status, string $table): void {
        $GLOBALS['wpdb'] = new class() {
            public $prefix = 'wp_';
            public function prepare($sql, ...$args) { return vsprintf(str_replace(array('%i', '%s'), array('`%s`', "'%s'"), $sql), $args); }
        };
        $query = array('select' => 'SELECT 1', 'from' => $from, 'join' => '', 'where' => 'WHERE 1=1', 'group_by' => 'GROUP BY x');

        $changed = RenewalOrder::leave_out_of_reports($query);

        self::assertStringStartsWith('WHERE 1=1 AND NOT (', $changed['where']);
        self::assertStringContainsString($status, $changed['where']);
        self::assertStringContainsString($table, $changed['where']);
        self::assertStringContainsString('supcheckout_renewal', $changed['where']);
        self::assertSame(array('where' => 'WHERE 1=1') + $changed, array('where' => 'WHERE 1=1') + $query);
        self::assertSame(array_keys($query), array_keys($changed), 'WooCommerce joins the clauses in this order');
    }

    public function test_a_query_of_another_form_is_left_alone(): void {
        foreach (array(null, 'SELECT 1', array(), array('from' => 'FROM x AS y', 'where' => 'WHERE 1=1'), array('from' => 'FROM wp_posts AS posts')) as $query) {
            self::assertSame($query, RenewalOrder::leave_out_of_reports($query));
        }
    }
}
