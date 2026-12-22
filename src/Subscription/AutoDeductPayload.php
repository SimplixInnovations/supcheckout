<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\StatusVerifier;

/**
 * The auto-deduct request body, and the track in its answer. Pure construction and parsing:
 * no request, no stored data.
 */
final class AutoDeductPayload {
    /** Field lengths in the UPayments auto-deduct reference. */
    private const ORDER_ID_MAX = 50;
    private const ORDER_REFERENCE_MAX = 255;
    private const REFERENCE_ID_MAX = 35;
    private const AMOUNT_SENTINEL = '__SUPCHECKOUT_RENEWAL_AMOUNT__';

    /**
     * UPayments takes customer.uniqueToken as an integer of 8 to 18 digits.
     *
     * @param mixed $token Stored customer token.
     * @return int|null Null when the token does not fit an integer without loss.
     */
    public static function customer_token($token) {
        if (!is_string($token) || preg_match('/^[1-9][0-9]{7,17}\z/', $token) !== 1 || (string) (int) $token !== $token) {
            return null;
        }
        return (int) $token;
    }

    /**
     * The customer details UPayments needs and this order does not have. They are never made
     * up: UPayments refuses the charge, or sends its messages to somebody else.
     *
     * @param \WC_Order $parent Subscription parent.
     * @return list<string> Of name, email, mobile.
     */
    public static function missing_customer_details($parent) {
        $customer = self::customer($parent);
        return array_keys(array_filter(array(
            'name' => $customer['name'] === '',
            'email' => is_email($customer['email']) === false,
            'mobile' => $customer['mobile'] === '',
        )));
    }

    /**
     * @param \WC_Order $parent Subscription parent.
     * @return array{name:string, email:string, mobile:string}
     */
    private static function customer($parent) {
        return array(
            'name'   => trim($parent->get_billing_first_name() . ' ' . $parent->get_billing_last_name()),
            'email'  => trim((string) $parent->get_billing_email()),
            'mobile' => (string) preg_replace('/\D+/', '', (string) $parent->get_billing_phone()),
        );
    }

    /**
     * @param \WC_Order $parent            Subscription parent, for the customer's contact data.
     * @param string    $provider_order_id The renewal's own provider order ID.
     * @param int       $renewal_order_id  Renewal order ID; UPayments returns it as `reference`.
     * @param string    $amount            Amount of the claim snapshot (canonical decimal).
     * @param string    $currency          Currency of the claim snapshot.
     * @param mixed     $customer_token    Stored customer token.
     * @param string    $card_token        The renewal card.
     * @return string|null The exact JSON body; null when a value cannot be sent as documented.
     */
    public static function build($parent, $provider_order_id, $renewal_order_id, $amount, $currency, $customer_token, $card_token) {
        $unique_token = self::customer_token($customer_token);
        $renewal_reference = (string) $renewal_order_id;
        $order_reference = 'Uniq Order ID: ' . $renewal_reference;
        if ($unique_token === null
            || $provider_order_id === ''
            || strlen($provider_order_id) > self::ORDER_ID_MAX
            || strlen($order_reference) > self::ORDER_REFERENCE_MAX
            || $renewal_order_id <= 0
            || strlen($renewal_reference) > self::REFERENCE_ID_MAX
            || CycleEconomics::canonical_decimal($amount) !== $amount
            || $amount === '0'
            || CycleEconomics::canonical_currency($currency) !== $currency
            || $card_token === ''
            || self::missing_customer_details($parent) !== array()
        ) {
            return null;
        }
        $json = wp_json_encode(array(
            'order' => array(
                'id'          => $provider_order_id,
                'amount'      => self::AMOUNT_SENTINEL,
                'currency'    => $currency,
                'description' => 'Woocommerce Auto Deduction Order: ' . $renewal_reference,
                'reference'   => $order_reference,
            ),
            'reference' => array('id' => $renewal_reference),
            'customer' => self::customer($parent) + array('uniqueToken' => $unique_token),
            'language' => 'en',
            'card' => array('token' => $card_token),
        ));
        // The amount is written as the exact decimal, never through a PHP float.
        $quoted = '"' . self::AMOUNT_SENTINEL . '"';
        if (!is_string($json) || substr_count($json, $quoted) !== 1) {
            return null;
        }
        return str_replace($quoted, $amount, $json);
    }

    /**
     * The track of an auto-deduct answer: data.trackId, or data.transaction.trackId.
     *
     * @param mixed $answer Decoded response body.
     * @return string|null Null without a track, and when the answer names two or an unusable one.
     */
    public static function track_id($answer) {
        $data = is_array($answer) && isset($answer['data']) && is_array($answer['data']) ? $answer['data'] : array();
        $transaction = isset($data['transaction']) && is_array($data['transaction']) ? $data['transaction'] : array();
        $track_id = null;
        foreach (array($data, $transaction) as $source) {
            if (!isset($source['trackId']) || $source['trackId'] === '') {
                continue;
            }
            $value = is_int($source['trackId']) ? (string) $source['trackId'] : $source['trackId'];
            if (!is_string($value)
                || preg_match(StatusVerifier::TRACK_ID_PATTERN, $value) !== 1
                || ($track_id !== null && $track_id !== $value)
            ) {
                return null;
            }
            $track_id = $value;
        }
        return $track_id;
    }

    private function __construct() {}
}
