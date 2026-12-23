<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;
use Simplixi\SUPCheckout\Subscription\Cron\CycleHistory;
use Simplixi\SUPCheckout\Subscription\Cron\OpenCycles;
use Simplixi\SUPCheckout\Takeover\Keys;

/**
 * The automatic renewal that waits for the merchant, on the order screen of its
 * subscription, and the form behind its two buttons (RenewalReview does the work).
 *
 * WooCommerce prints the order screen inside one form. The buttons and the checkbox belong to
 * a small form of their own at the end of the page (the `form` attribute), so a click saves
 * nothing else of the order.
 */
final class RenewalReviewBox {
    /** admin-post.php action and start of the nonce action. */
    public const ACTION = 'supcheckout_renewal_review';
    private const NONCE_FIELD = '_supcheckout_nonce';
    /** Query argument that carries the result back to the order screen. */
    private const RESULT_ARG = 'supcheckout_renewal';
    private const NOT_CONFIRMED = 'not_confirmed';
    private const CAPABILITY = 'manage_woocommerce';
    private const CHECK = 'check';
    private const CLOSE = 'close';

    /** @var array<string, array{order_id: int, cycle_key: string}> Form ID => its fields. */
    private static $forms = array();

    /** @return void */
    public static function register(): void {
        add_action('woocommerce_admin_order_data_after_billing_address', array(self::class, 'render'), 20, 1);
        add_action('admin_footer', array(self::class, 'render_forms'));
        add_action('admin_post_' . self::ACTION, array(self::class, 'handle'));
    }

    /**
     * @param mixed $order Order on the screen.
     * @return void
     */
    public static function render($order): void {
        if (!$order instanceof \WC_Order || !self::may_decide((int) $order->get_id())) {
            return;
        }
        // Only a subscription is worth the queries below.
        if ((string) Keys::read_order_meta($order, '_upay_subscription_plan') === '') {
            return;
        }
        try {
            // While automatic charges are blocked, the table may not be there at all.
            if (!AutoDeductResultVerifier::can_verify_success() && !CycleClaim::schema_ready()) {
                return;
            }
            $history = CycleHistory::of((int) $order->get_id());
        } catch (\RuntimeException $e) {
            return; // The engine sends no charge either while the table cannot be read.
        }
        // The result is in the address of the screen, so any link can carry one.
        if ($history->open !== array() || $history->charged > 0) {
            self::render_result();
        }
        foreach ($history->open as $claim) {
            if (in_array((string) $claim['state'], array(CycleClaim::STATE_HELD, CycleClaim::STATE_DISPATCHING), true) && RenewalSettlement::is_followed($claim)) {
                self::render_claim($order, $claim);
            }
        }
    }

    /**
     * @param \WC_Order            $order Subscription parent.
     * @param array<string, mixed> $claim Open claim.
     * @return void
     */
    private static function render_claim($order, array $claim): void {
        $is_held = (string) $claim['state'] === CycleClaim::STATE_HELD;
        $form = 'supcheckout-renewal-' . count(self::$forms);
        self::$forms[$form] = array('order_id' => (int) $order->get_id(), 'cycle_key' => (string) $claim['cycle_key']);

        echo '<div class="supcheckout-renewal-review">';
        echo '<h4>' . ($is_held ? esc_html__('Automatic renewal on hold', 'supcheckout') : esc_html__('Automatic renewal in progress', 'supcheckout')) . '</h4>';
        /* translators: %s: date. */
        echo '<p>' . esc_html(sprintf(__('Billing period from %s.', 'supcheckout'), RenewalReview::date((string) $claim['cycle_due_gmt']))) . '</p>';
        echo '<p>' . esc_html($is_held
            ? OpenCycles::note($order, $claim)
            : __('An automatic renewal charge was sent and UPayments has no final result yet. SUPCheckout asks again by itself.', 'supcheckout')) . '</p>';
        if ($claim['hold_reason'] === OpenCycles::COPIES_DIFFER) {
            self::render_copies($order);
        }
        if (!OpenCycles::was_never_sent($claim)) {
            echo '<p><button type="submit" class="button" name="decision" value="' . esc_attr(self::CHECK) . '" form="' . esc_attr($form) . '" formnovalidate>'
                . esc_html__('Check the payment again', 'supcheckout') . '</button></p>';
        }
        $until = $is_held && $claim['hold_reason'] !== OpenCycles::NOT_SAVED ? RenewalReview::closed_until($order, $claim) : null;
        if ($until !== null) {
            self::render_close($claim, $form, RenewalReview::date(CycleClaim::format_gmt_datetime($until)));
        }
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $claim Held claim.
     * @param string               $form  Form ID.
     * @param string               $until Date before which nothing is charged.
     * @return void
     */
    private static function render_close(array $claim, string $form, string $until): void {
        /* translators: %s: date. */
        echo '<p>' . esc_html(sprintf(__('If you close this renewal, SUPCheckout does not charge it any more and sends no automatic charge before %s. Collect what is still owed until then yourself.', 'supcheckout'), $until)) . '</p>';
        if ($claim['hold_reason'] === OpenCycles::COPIES_DIFFER) {
            $confirmation = __('I checked the UPayments dashboard, and the customer did not cancel this subscription.', 'supcheckout');
        } elseif (OpenCycles::was_never_sent($claim)) {
            $confirmation = __('I checked the UPayments dashboard for payments of this subscription.', 'supcheckout');
        } else {
            $confirmation = __('I checked the UPayments dashboard: this renewal was not paid, or I refunded the payment.', 'supcheckout');
        }
        echo '<p><label><input type="checkbox" name="confirm" value="yes" form="' . esc_attr($form) . '" required> ' . esc_html($confirmation) . '</label></p>';
        echo '<p><button type="submit" class="button" name="decision" value="' . esc_attr(self::CLOSE) . '" form="' . esc_attr($form) . '">'
            . esc_html__('Close without a payment', 'supcheckout') . '</button></p>';
    }

    /**
     * Both saved values, so the merchant can tell which one is right.
     *
     * @param \WC_Order $order Subscription parent.
     * @return void
     */
    private static function render_copies($order): void {
        $labels = array(
            '_upay_last_billed_at' => __('Last billing date', 'supcheckout'),
            '_upay_last_attempt_at' => __('Last attempt', 'supcheckout'),
            '_upay_subscription_status' => __('Subscription Status', 'supcheckout'),
        );
        echo '<ul>';
        foreach (BillingStateDivergence::described($order) as $key => $pair) {
            echo '<li>' . esc_html(sprintf(
                /* translators: 1: name of a saved value, 2 and 3: the value. */
                __('%1$s: %2$s (official UPayments plugin), %3$s (SUPCheckout)', 'supcheckout'),
                $labels[$key],
                $pair[0] === '' ? '-' : $pair[0],
                $pair[1] === '' ? '-' : $pair[1]
            )) . '</li>';
        }
        echo '</ul>';
    }

    /** @return void */
    public static function render_forms(): void {
        foreach (self::$forms as $id => $fields) {
            echo '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
            echo '<input type="hidden" name="order_id" value="' . esc_attr((string) $fields['order_id']) . '">';
            echo '<input type="hidden" name="cycle_key" value="' . esc_attr($fields['cycle_key']) . '">';
            wp_nonce_field(self::nonce_action($fields['cycle_key']), self::NONCE_FIELD);
            echo '</form>';
        }
        self::$forms = array();
    }

    /** @return void */
    public static function handle(): void {
        $cycle_key = self::posted('cycle_key');
        check_admin_referer(self::nonce_action($cycle_key), self::NONCE_FIELD);
        $order_id = absint(self::posted('order_id'));
        $decision = self::posted('decision');
        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        if (!$order instanceof \WC_Order || !self::may_decide($order_id) || !in_array($decision, array(self::CHECK, self::CLOSE), true)) {
            wp_die(esc_html__('You cannot change this renewal.', 'supcheckout'));
        }
        if ($decision === self::CHECK) {
            $result = RenewalReview::check($order_id, $cycle_key);
        } else {
            $result = self::posted('confirm') === 'yes' ? RenewalReview::close($order_id, $cycle_key) : self::NOT_CONFIRMED;
        }
        wp_safe_redirect(add_query_arg(self::RESULT_ARG, $result, $order->get_edit_order_url()));
        exit;
    }

    /** @param string $name POST field, read after or for the nonce check. */
    private static function posted(string $name): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checks the nonce before it uses any other field.
        return isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_key(wp_unslash($_POST[$name])) : '';
    }

    private static function nonce_action(string $cycle_key): string {
        return self::ACTION . '_' . $cycle_key;
    }

    private static function may_decide(int $order_id): bool {
        return current_user_can(self::CAPABILITY) && current_user_can('edit_shop_order', $order_id);
    }

    /** What the last click did. @return void */
    private static function render_result(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: chooses one of the fixed texts below.
        $result = isset($_GET[self::RESULT_ARG]) && is_string($_GET[self::RESULT_ARG]) ? sanitize_key(wp_unslash($_GET[self::RESULT_ARG])) : '';
        $text = self::result_text($result);
        if ($text !== '') {
            echo '<p role="status"><strong>' . esc_html($text) . '</strong></p>';
        }
    }

    private static function result_text(string $result): string {
        switch ($result) {
            case RenewalReview::PAID:
                return __('UPayments confirms this payment. The renewal is paid.', 'supcheckout');
            case RenewalReview::DECLINED:
                return __('UPayments confirms that this renewal was not paid. It is closed.', 'supcheckout');
            case RenewalReview::NOT_FINAL:
                return __('UPayments has no final result for this charge, or did not answer. Nothing was changed.', 'supcheckout');
            case RenewalReview::NOT_ASKED:
                return __('SUPCheckout could not ask UPayments about this charge: it has no track ID for it, or the API key or the Secret Key (HMAC) in the UPayments settings is missing or wrong. Nothing was changed. Look for the payment in the UPayments dashboard.', 'supcheckout');
            case RenewalReview::OTHER_PAYMENT:
                return __('What UPayments says about this charge does not match this renewal. Nothing was changed.', 'supcheckout');
            case RenewalReview::NOT_SAVED:
                return __('UPayments confirms this payment, but it could not be saved. Another plugin may have stopped it. The renewal stays on hold.', 'supcheckout');
            case RenewalReview::NO_PAYMENT_NOW:
                return __('UPayments gives a final result that is neither a payment nor a decline, for example because the money was given back. Nothing was changed.', 'supcheckout');
            case RenewalReview::ASK_LATER:
                return __('SUPCheckout has already asked UPayments about many payments in this minute, so it did not ask about this one. Nothing was changed. Try again in a minute.', 'supcheckout');
            case RenewalReview::CLOSED:
                return __('The renewal is closed without a payment.', 'supcheckout');
            case RenewalReview::CLOSED_UNCONFIRMED:
                return self::result_text(RenewalReview::CLOSED) . ' ' . self::unconfirmed_text();
            case RenewalReview::PARTLY_CLOSED_UNCONFIRMED:
                return self::result_text(RenewalReview::PARTLY_CLOSED) . ' ' . self::unconfirmed_text();
            case RenewalReview::PARTLY_CLOSED:
                return __('The renewal is closed without a payment, but not everything could be saved, so the next one can be on hold too. Another plugin may have stopped an order from being saved.', 'supcheckout');
            case RenewalReview::GONE:
                return __('This renewal was settled in the meantime, or is still being checked. Nothing was changed.', 'supcheckout');
            case RenewalReview::BUSY:
                return __('A switch or a rollback is running. Try again when it is finished.', 'supcheckout');
            case RenewalReview::ROLLBACK_OPEN:
                return __('The rollback has not finished this order yet. Finish the rollback first.', 'supcheckout');
            case RenewalReview::UNREADABLE:
                return __('The plan or the interval of this subscription cannot be read, so the renewal was not closed.', 'supcheckout');
            case self::NOT_CONFIRMED:
                return __('Confirm first that you checked the UPayments dashboard. Nothing was changed.', 'supcheckout');
            default:
                return '';
        }
    }

    private static function unconfirmed_text(): string {
        return __('UPayments did not confirm this: it gave no clear answer about the charge, or none at all. If the UPayments dashboard shows a payment later, refund it or create an order for it.', 'supcheckout');
    }

    private function __construct() {}
}
