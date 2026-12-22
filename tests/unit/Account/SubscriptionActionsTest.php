<?php
namespace Simplixi\SUPCheckout\Tests\Account;

use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Account\SubscriptionActions;

final class SubscriptionActionsTest extends TestCase {
    /** @var array<string, mixed> */
    private $server_backup = array();

    /** @var array<string, mixed> */
    private $post_backup = array();

    protected function setUp(): void {
        $this->server_backup = $_SERVER;
        $this->post_backup = $_POST;
        \supcheckout_test_reset_public_order_status();
        \supcheckout_test_reset_subscription_presentation();
        $GLOBALS['supcheckout_test_redirects'] = array();
    }

    protected function tearDown(): void {
        $_SERVER = $this->server_backup;
        $_POST = $this->post_backup;
        $GLOBALS['supcheckout_test_status_orders'] = array();
        $GLOBALS['supcheckout_test_redirects'] = array();
    }

    public function test_non_post_and_unrelated_requests_are_ignored_without_side_effects(): void {
        $order = $this->store_order(44);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = array('upay_action' => 'pause', 'order_id' => '44');
        SubscriptionActions::handle();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('unrelated' => '1');
        SubscriptionActions::handle();

        $this->assert_ignored($order, array());
    }

    public function test_an_action_outside_the_allowlist_is_ignored_before_any_order_lookup(): void {
        $order = $this->store_order(44);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('upay_action' => 'delete', 'order_id' => '44', '_wpnonce' => 'n');
        SubscriptionActions::handle();

        $this->assert_ignored($order, array());
    }

    public function test_a_missing_or_zero_order_id_is_ignored_before_any_order_lookup(): void {
        $order = $this->store_order(44);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        foreach (array(array(), array('order_id' => '0'), array('order_id' => 'abc')) as $order_field) {
            $_POST = array('upay_action' => 'pause', '_wpnonce' => 'n') + $order_field;
            SubscriptionActions::handle();
        }

        $this->assert_ignored($order, array());
    }

    public function test_a_valid_action_for_an_order_that_does_not_exist_is_ignored(): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('upay_action' => 'pause', 'order_id' => '45', '_wpnonce' => 'n');
        SubscriptionActions::handle();

        $this->assert_ignored(null, array(45));
    }

    public function test_the_redirect_observation_is_live_for_a_foreign_order(): void {
        // Control for the cases above: a request that does reach a redirect is seen.
        $order = $this->store_order(44, 99);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('upay_action' => 'pause', 'order_id' => '44', '_wpnonce' => 'n');
        try {
            SubscriptionActions::handle();
            self::fail('a foreign order must be rejected with a redirect');
        } catch (\SUPCheckout_Test_Redirect $redirect) {
            self::assertSame('https://example.test/account/orders/', $redirect->location);
        }

        self::assertSame(array(array('Unauthorized request.', 'error')), $GLOBALS['supcheckout_test_subscription_presentation']['notices']);
        self::assertSame(array(), $order->writes);
    }

    public function test_a_fresh_install_reads_the_supcheckout_action_field(): void {
        // WordPress.org readiness B3: the form posts supcheckout_subscription_action there.
        \supcheckout_test_reset_wp_options();
        \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
        self::assertTrue(\Simplixi\SUPCheckout\Takeover\TakeoverState::record_classification(true));
        try {
            foreach (array('supcheckout_subscription_action', 'upay_action') as $field) {
                $order = $this->store_order(44, 99);
                $GLOBALS['supcheckout_test_subscription_presentation']['notices'] = array();
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = array($field => 'pause', 'order_id' => '44', '_wpnonce' => 'n');
                try {
                    SubscriptionActions::handle();
                    self::fail($field . ' must reach the ownership check');
                } catch (\SUPCheckout_Test_Redirect $redirect) {
                    self::assertSame('https://example.test/account/orders/', $redirect->location, $field);
                }
                self::assertSame(array(array('Unauthorized request.', 'error')), $GLOBALS['supcheckout_test_subscription_presentation']['notices'], $field);
                self::assertSame(array(), $order->writes, $field);
            }
        } finally {
            \supcheckout_test_reset_wp_options();
            \Simplixi\SUPCheckout\Takeover\TakeoverState::flush_cache();
        }
    }

    public function test_the_current_field_wins_when_a_request_carries_both(): void {
        $order = $this->store_order(44);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        // Before the switch the current field is upay_action: its unknown value is ignored
        // even though the other name carries an allowed one.
        $_POST = array('upay_action' => 'delete', 'supcheckout_subscription_action' => 'pause', 'order_id' => '44', '_wpnonce' => 'n');
        SubscriptionActions::handle();

        $this->assert_ignored($order, array());
    }

    public function test_before_cutover_a_supcheckout_order_is_not_a_manual_subscription_order(): void {
        // 0b Task 2: Keys::is_our_gateway() accepts only 'upayments' until cutover.
        $order = new class() {
            /** @var array<int, array<int, mixed>> */
            public $writes = array();
            public function get_user_id() { return 7; }
            public function get_payment_method() { return 'supcheckout'; }
            public function get_meta($key) {
                $meta = array('_upay_subscription_plan' => 'monthly', '_upay_subscription_interval' => '1');
                return isset($meta[$key]) ? $meta[$key] : '';
            }
            public function update_meta_data($key, $value) { $this->writes[] = array('update_meta_data', $key, $value); }
            public function save() { $this->writes[] = array('save'); }
        };
        $GLOBALS['supcheckout_test_status_orders'][46] = $order;
        $GLOBALS['supcheckout_test_status_logged_in'] = true;
        $GLOBALS['supcheckout_test_status_user_id'] = 7;

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('upay_action' => 'pause', 'order_id' => '46', '_wpnonce' => 'n');
        try {
            SubscriptionActions::handle();
            self::fail('a supcheckout order must be rejected before cutover');
        } catch (\SUPCheckout_Test_Redirect $redirect) {
            self::assertSame('https://example.test/account/orders/', $redirect->location);
        }
        self::assertSame(array(array('Invalid subscription request.', 'error')), $GLOBALS['supcheckout_test_subscription_presentation']['notices']);
        self::assertSame(array(), $order->writes);
    }

    /**
     * @param int $order_id
     * @param int $user_id
     * @return object
     */
    private function store_order($order_id, $user_id = 7) {
        $order = new class($user_id) {
            /** @var array<int, array<int, mixed>> */
            public $writes = array();
            /** @var int */
            private $user_id;
            public function __construct($user_id) { $this->user_id = (int) $user_id; }
            public function get_user_id() { return $this->user_id; }
            public function get_payment_method() { return 'upayments'; }
            public function get_meta($key) { return ''; }
            public function update_meta_data($key, $value) { $this->writes[] = array('update_meta_data', $key, $value); }
            public function save() { $this->writes[] = array('save'); }
        };
        $GLOBALS['supcheckout_test_status_orders'][(int) $order_id] = $order;
        return $order;
    }

    /**
     * @param object|null $order
     * @param array<int, int> $expected_lookups
     * @return void
     */
    private function assert_ignored($order, array $expected_lookups) {
        self::assertSame(array(), $GLOBALS['supcheckout_test_redirects'], 'no redirect (and so no exit)');
        self::assertSame(array(), $GLOBALS['supcheckout_test_subscription_presentation']['notices'], 'no customer notice');
        self::assertSame($expected_lookups, $GLOBALS['supcheckout_test_wc_get_order_calls'], 'order lookups');
        if ($order !== null) {
            self::assertSame(array(), $order->writes, 'no meta write or save');
        }
    }

    /** A paused subscription of the signed-in customer 7. */
    private function paused_subscription(string $card_state): \WC_Order {
        require_once dirname(__DIR__, 2) . '/support/wc-order-revalidation-fixture.php';
        \supcheckout_test_reset_wp_options();
        $order = new class() extends \WC_Order {
            /** @var array What another process saved after this one loaded the order. */
            public $saved_meanwhile = array();
            /** @var bool */
            public $refresh_ok = true;
            public function get_user_id() { return 7; }
        };
        $order->set_id(44);
        $order->set_payment_method('upayments');
        $order->set_meta(array(
            '_upay_subscription_plan' => 'monthly',
            '_upay_subscription_interval' => 1,
            '_upay_subscription_status' => 'paused',
            '_supcheckout_renewal_card_state_v1' => $card_state,
        ));
        $GLOBALS['supcheckout_test_status_orders'][44] = $order;
        return $order;
    }

    /** @return array{0: string, 1: string} The customer's notice: text, type. */
    private function act(string $action): array {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array('upay_action' => $action, 'order_id' => '44', '_wpnonce' => 'n');
        $GLOBALS['supcheckout_test_subscription_presentation']['notices'] = array();
        try {
            SubscriptionActions::handle();
        } catch (\SUPCheckout_Test_Redirect $redirect) {
            return $GLOBALS['supcheckout_test_subscription_presentation']['notices'][0];
        }
        self::fail('every accepted or refused action redirects');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_resume_is_refused_while_card_is_needed(): void {
        $order = $this->paused_subscription('needs_reauth');

        self::assertSame(array('Your payment was received. We have no card on file to renew this subscription. To continue it later, buy it again and choose a saved card at checkout.', 'error'), $this->act('resume'));
        self::assertSame('paused', $order->get_meta('_upay_subscription_status'));
        self::assertSame(0, $order->saves);

        self::assertSame('success', $this->act('unsubscribe')[1], 'the customer can still cancel');
        self::assertSame('cancelled', $order->get_meta('_upay_subscription_status'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_a_change_waits_for_the_order_and_is_decided_on_its_latest_state(): void {
        $order = $this->paused_subscription('');
        $order->saved_meanwhile = array('_supcheckout_renewal_card_state_v1' => 'needs_reauth');

        self::assertSame(array(\Simplixi\SUPCheckout\Subscription\RenewalCardCapture::customer_text(), 'error'), $this->act('resume'));
        self::assertSame(0, $order->saves, 'the card check ended while the customer clicked Resume');

        $order->saved_meanwhile = array('_upay_subscription_status' => 'cancelled');
        self::assertSame(array('Invalid subscription state transition.', 'error'), $this->act('unsubscribe'));
        self::assertSame(0, $order->saves);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_a_change_is_refused_while_another_process_works_on_the_order(): void {
        $order = $this->paused_subscription('');
        $lock = \Simplixi\SUPCheckout\Payment\OrderLock::acquire(44);
        self::assertNotNull($lock);

        self::assertSame(array('Your subscription could not be changed just now. Please try again.', 'error'), $this->act('unsubscribe'));
        self::assertSame('paused', $order->get_meta('_upay_subscription_status'));

        \Simplixi\SUPCheckout\Payment\OrderLock::release(44, $lock);
        $order->refresh_ok = false;
        self::assertSame(array('Your subscription could not be changed just now. Please try again.', 'error'), $this->act('unsubscribe'));
        $order->refresh_ok = true;
        self::assertSame('success', $this->act('unsubscribe')[1], 'the order is free again');
        self::assertNotNull(\Simplixi\SUPCheckout\Payment\OrderLock::acquire(44));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_a_subscription_with_a_recorded_card_can_be_resumed(): void {
        $order = $this->paused_subscription('recorded');

        self::assertSame('success', $this->act('resume')[1]);
        self::assertSame('active', $order->get_meta('_upay_subscription_status'));
    }
}
