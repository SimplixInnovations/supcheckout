<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

/**
 * Which cards UPayments held for the customer just before a new-card subscription Charge.
 *
 * UPayments does not say which saved card a payment used. The only evidence is a card that
 * is present after the payment and was not there before it (RenewalCardCapture). This class
 * stores the "before" side on the order as keyed digests: never a card token, a masked
 * number or a brand. Whatever cannot be read exactly is stored as `unavailable`, and an
 * unavailable baseline never leads to a recorded card.
 */
final class RenewalCardBaseline
{
    /** Order meta: the cards before this Charge. */
    public const META = '_supcheckout_card_baseline_v1';
    /** Order meta: Unix time of the order's latest Charge that asked UPayments to save the card. */
    public const CHARGE_META = '_supcheckout_save_card_charge_v1';

    public const KNOWN = 'known';
    public const UNAVAILABLE = 'unavailable';

    /**
     * How long an earlier payment page may still add its card. A save-card Charge this recent
     * makes a new card ambiguous, on the same order and on another one.
     */
    public const OPEN_PAGE_SECONDS = 86400;

    private const KEY_DOMAIN = 'supcheckout_renewal_card_baseline_key_v1';
    private const CARD_DOMAIN = 'supcheckout_renewal_card_baseline_card_v1';
    private const CHECK_DOMAIN = 'supcheckout_renewal_card_baseline_check_v1';

    /**
     * Stage the save-card time and, for a subscription, the baseline on the order. The caller
     * saves the order before it sends the Charge. Never throws: checkout does not depend on
     * the baseline.
     *
     * @param object $gateway Gateway with getSavedCards().
     * @param object $order   Order about to be charged.
     * @param string $requested Provider order identity of this Charge.
     * @param int    $user_id Current customer.
     * @param array  $token   get_or_establish_token() result of this checkout.
     * @param bool   $is_subscription Whether the customer chose a plan.
     */
    public static function stage($gateway, $order, string $requested, int $user_id, array $token, bool $is_subscription): void
    {
        // Taken before the read, so a card added meanwhile falls inside this Charge's window.
        $now = time();
        if ($is_subscription) {
            $digests = self::digests_before($gateway, $order, $requested, $user_id, $token, $now);
            $order->update_meta_data(self::META, array(
                'requested'  => $requested,
                'state'      => $digests === null ? self::UNAVAILABLE : self::KNOWN,
                'digests'    => $digests === null ? array() : $digests,
                'scope'      => isset($token['scope']) ? $token['scope'] : null,
                'generation' => isset($token['secret_generation_id']) ? $token['secret_generation_id'] : null,
                'user'       => $user_id,
                'check'      => self::check($gateway, $user_id, $requested),
            ));
        } else {
            // This Charge can add a card too, so an earlier attempt's comparison no longer counts.
            $order->delete_meta_data(self::META);
        }
        $order->update_meta_data(self::CHARGE_META, (string) $now);
    }

    /**
     * The stored baseline, or null unless it is complete, known and readable with today's keys.
     *
     * @param object $order   Order.
     * @param object $gateway Current gateway.
     * @return array{requested: string, digests: list<string>, scope: string, generation: string, user: int}|null
     */
    public static function read($order, $gateway): ?array
    {
        $stored = $order->get_meta(self::META);
        if (!is_array($stored) || ($stored['state'] ?? null) !== self::KNOWN) {
            return null;
        }
        foreach (array('requested', 'scope', 'generation', 'check') as $field) {
            if (!is_string($stored[$field] ?? null) || $stored[$field] === '') {
                return null;
            }
        }
        if (!is_int($stored['user'] ?? null) || $stored['user'] <= 0 || !is_array($stored['digests'] ?? null)) {
            return null;
        }
        foreach ($stored['digests'] as $digest) {
            if (!is_string($digest) || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
                return null;
            }
        }
        // A changed site salt or API key gives every card another digest, and an old card
        // would look new.
        $check = self::check($gateway, $stored['user'], $stored['requested']);
        if ($check === null || !hash_equals($check, $stored['check'])) {
            return null;
        }
        return array(
            'requested'  => $stored['requested'],
            'digests'    => array_values($stored['digests']),
            'scope'      => $stored['scope'],
            'generation' => $stored['generation'],
            'user'       => $stored['user'],
        );
    }

    /**
     * Read the customer's cards once, with the short time limit of a display read.
     *
     * @param object $gateway Gateway.
     * @param string $customer_token Customer token of the order.
     * @return list<string>|null The distinct card tokens, or null unless every row is a usable card.
     */
    public static function card_tokens($gateway, string $customer_token): ?array
    {
        if (!method_exists($gateway, 'getSavedCards')) {
            return null;
        }
        $read = static function () use ($gateway, $customer_token) {
            return $gateway->getSavedCards($customer_token);
        };
        try {
            $answer = method_exists($gateway, 'read_for_display') ? $gateway->read_for_display($read) : $read();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($answer) || ($answer['result'] ?? null) !== 'success' || !is_array($answer['data'] ?? null)) {
            return null;
        }
        $tokens = array();
        foreach ($answer['data'] as $card) {
            $token = is_array($card) ? ($card['token'] ?? null) : null;
            if (!is_string($token) || $token === '' || preg_match('/\s/', $token) === 1) {
                return null;
            }
            if (!in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }
        return $tokens;
    }

    /**
     * The cards that are not in the baseline.
     *
     * @param object       $gateway  Current gateway.
     * @param array        $baseline read() result.
     * @param list<string> $tokens   card_tokens() result.
     * @return list<string>|null Null when a digest cannot be made.
     */
    public static function new_cards($gateway, array $baseline, array $tokens): ?array
    {
        $new = array();
        foreach ($tokens as $token) {
            $digest = self::digest($gateway, $baseline['user'], $baseline['requested'], self::CARD_DOMAIN . '|' . $token);
            if ($digest === null) {
                return null;
            }
            if (!in_array($digest, $baseline['digests'], true)) {
                $new[] = $token;
            }
        }
        return $new;
    }

    /** @return list<string>|null Digests of the cards before the Charge; null when unknown. */
    private static function digests_before($gateway, $order, string $requested, int $user_id, array $token, int $now): ?array
    {
        if (!is_object($order) || !method_exists($order, 'get_customer_id') || (int) $order->get_customer_id() !== $user_id) {
            return null;
        }
        $earlier = $order->get_meta(self::CHARGE_META);
        if (is_numeric($earlier) && (int) $earlier >= $now - self::OPEN_PAGE_SECONDS) {
            return null;
        }
        if (($token['reason'] ?? null) === 'created') {
            // UPayments accepted this customer token as new in this request: it has no cards.
            return array();
        }
        $cards = isset($token['token']) && is_string($token['token']) ? self::card_tokens($gateway, $token['token']) : null;
        if ($cards === null) {
            return null;
        }
        $digests = array();
        foreach ($cards as $card) {
            $digest = self::digest($gateway, $user_id, $requested, self::CARD_DOMAIN . '|' . $card);
            if ($digest === null) {
                return null;
            }
            $digests[] = $digest;
        }
        return $digests;
    }

    private static function check($gateway, int $user_id, string $requested): ?string
    {
        return self::digest($gateway, $user_id, $requested, self::CHECK_DOMAIN);
    }

    /**
     * A digest that means nothing outside this site, customer, UPayments account and Charge.
     * It follows SavedCardSelection, under its own domains, so it is never a selection handle.
     */
    private static function digest($gateway, int $user_id, string $requested, string $message): ?string
    {
        $api_key = isset($gateway->apiKey) ? $gateway->apiKey : null;
        $salt = wp_salt('auth');
        if ($user_id <= 0 || $requested === '' || !is_string($api_key) || $api_key === ''
            || !is_string($salt) || $salt === '' || !method_exists($gateway, 'getMode')
        ) {
            return null;
        }
        $context = implode('|', array(self::KEY_DOMAIN, (int) get_current_blog_id(), $user_id, $gateway->getMode() ? 'test' : 'live', $requested, $api_key));
        return hash_hmac('sha256', $message, hash_hmac('sha256', $context, $salt, true));
    }

    private function __construct()
    {
    }
}
