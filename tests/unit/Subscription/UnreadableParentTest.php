<?php

namespace Simplixi\SUPCheckout\Tests\Subscription;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Subscription\Scheduling\DueParentWorker;
use Simplixi\SUPCheckout\Subscription\Scheduling\HistoricalEnrollment;
use Simplixi\SUPCheckout\Subscription\Scheduling\LifecycleScheduler;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * One subscription whose data cannot be read is skipped with one note. It never stops the
 * others, the customer's own action, or a checkout.
 */
final class UnreadableParentTest extends TestCase {
    private const NOTE = 'SUPCheckout cannot read the billing data of this subscription';

    /** @var mixed */
    private $saved_wpdb;
    /** @var mixed */
    private $saved_options;

    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/support/wc-order-revalidation-fixture.php';
        require_once dirname(__DIR__, 2) . '/support/action-scheduler-stubs.php';
    }

    protected function setUp(): void {
        $this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
        $this->saved_options = $GLOBALS['supcheckout_test_options'] ?? null;
        \supcheckout_test_reset_wp_options();
        $GLOBALS['supcheckout_test_status_orders'] = array();
        $GLOBALS['supcheckout_as_calls'] = array('scheduled' => array(), 'unscheduled' => array(), 'unscheduled_all' => array(), 'did_action' => array());
        \ActionScheduler::$initialized = true;
        HistoricalEnrollment::reset_cursor();
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->saved_wpdb;
        $GLOBALS['supcheckout_test_options'] = $this->saved_options;
        $GLOBALS['supcheckout_test_migration_core']['query_exception'] = false;
    }

    public function test_the_others_are_visited_and_the_cursor_moves(): void {
        for ($id = 1; $id <= 60; $id++) {
            self::parent($id, $id === 3 ? array('items' => array(array('type' => self::broken()))) : array());
        }

        $first = HistoricalEnrollment::run_batch();
        $second = HistoricalEnrollment::run_batch();
        HistoricalEnrollment::run_batch();

        self::assertSame(array(50, 50, 0), array($first['scanned'], $first['cursor'], $second['cursor']));
        self::assertSame(1, $first['unreadable']);
        foreach (array(1, 2, 4, 50, 51, 60) as $id) {
            self::assertCount(1, wc_get_order($id)->notes, 'parent ' . $id . ' was visited');
            self::assertStringNotContainsString(self::NOTE, wc_get_order($id)->notes[0]);
        }
        self::assertCount(1, wc_get_order(3)->notes, 'told once in two passes');
        self::assertStringContainsString(self::NOTE, wc_get_order(3)->notes[0]);
    }

    /** One order object that cannot be built makes WooCommerce fail for the whole list. */
    public function test_a_list_that_fails_is_read_one_by_one(): void {
        foreach (array(1, 2, 3) as $id) {
            self::parent($id);
        }
        $GLOBALS['supcheckout_test_migration_core']['query_exception'] = true;

        $stats = HistoricalEnrollment::run_batch();

        self::assertSame(array(3, 0), array($stats['scanned'], $stats['cursor']));
        self::assertCount(1, wc_get_order(3)->notes);
    }

    /** The process ends inside an order (out of memory, exit): the next run starts after it. */
    public function test_an_order_that_ends_the_process_is_left_behind(): void {
        foreach (array(5, 6, 7) as $id) {
            self::parent($id);
        }
        $visiting = new \ReflectionProperty(HistoricalEnrollment::class, 'visiting');
        $resume = new \ReflectionMethod(HistoricalEnrollment::class, 'continue_after');
        if (PHP_VERSION_ID < 80100) {
            $visiting->setAccessible(true);
            $resume->setAccessible(true);
        }
        $visiting->setValue(null, 6);

        $resume->invoke(null);

        self::assertSame(6, (int) Keys::get_option(HistoricalEnrollment::OPTION_CURSOR, 0));
        $visiting->setValue(null, null);
        HistoricalEnrollment::run_batch();
        $resume->invoke(null);
        self::assertSame(0, (int) Keys::get_option(HistoricalEnrollment::OPTION_CURSOR, 0), 'a run that finished is left alone');
        self::assertSame(array(0, 0, 1), array(count(wc_get_order(5)->notes), count(wc_get_order(6)->notes), count(wc_get_order(7)->notes)));
    }

    #[DataProvider('entries')]
    public function test_no_other_step_throws(string $entry): void {
        $order = self::parent(8, array('meta' => array('_upay_last_billed_at' => 'not-a-date') + self::meta()));

        for ($run = 0; $run < 2; $run++) {
            if ($entry === 'worker') {
                DueParentWorker::handle(8, time() - 60, 0);
            } elseif ($entry === 'cancel') {
                LifecycleScheduler::cancel_after_state_change($order);
            } else {
                $order->set_items(array(array('type' => self::broken())));
                LifecycleScheduler::maybe_schedule_initial(8);
            }
        }

        self::assertCount(1, $order->notes);
        self::assertStringContainsString(self::NOTE, $order->notes[0]);
        self::assertSame(array(), $GLOBALS['supcheckout_as_calls']['scheduled']);
    }

    public static function entries(): array {
        return array('the due-parent worker' => array('worker'), 'pause or cancel by the customer' => array('cancel'), 'a paid checkout' => array('payment'));
    }

    // -----------------------------------------------------------------

    private static function broken(): object {
        return new class() {
            public function __toString(): string { throw new \Error('another plugin'); }
        };
    }

    private static function meta(): array {
        return array(
            'UPayments_AutoDeduction' => 'no', '_upay_subscription_status' => 'active', '_upay_subscription_plan' => 'monthly',
            '_upay_subscription_interval' => '1', '_upay_customer_unique_token' => 'cust-1', '_upay_credit_card_token' => 'card-A',
        );
    }

    private static function parent(int $id, array $attrs = array()): \WC_Order {
        $order = new \WC_Order();
        $attrs += array(
            'id' => $id, 'status' => 'processing', 'payment_method' => 'upayments', 'total' => '10.000', 'currency' => 'KWD',
            'meta' => self::meta(), 'items' => array(array('type' => 'custom_type')),
        );
        foreach ($attrs as $name => $value) {
            $order->{'set_' . $name}($value);
        }
        return $GLOBALS['supcheckout_test_status_orders'][$id] = $order;
    }
}
