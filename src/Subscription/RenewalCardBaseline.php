<?php

namespace Simplixi\SUPCheckout\Subscription;

defined('ABSPATH') || exit;

use Simplixi\SUPCheckout\Payment\OrderMetaQuery;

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
    /** Order meta, followed by the paying user's ID: time of each Charge with that user's token. */
    public const CHARGE_META_PREFIX = '_supcheckout_token_charge_v1_';

    public const KNOWN = 'known';
    public const UNAVAILABLE = 'unavailable';

    /**
     * How long an earlier payment page may still add its card. A Charge this recent makes a
     * new card ambiguous, on the same order and on another one.
     */
    private const OPEN_PAGE_SECONDS = 86400;
    /** Longer than any check can stay open: a late capture (2 days), the check and the window. */
    private const KEEP_SECONDS = 7 * 86400;

    private const KEY_DOMAIN = 'supcheckout_renewal_card_baseline_key_v1';
    private const CARD_DOMAIN = 'supcheckout_renewal_card_baseline_card_v1';
    private const CHECK_DOMAIN = 'supcheckout_renewal_card_baseline_check_v1';

    /**
     * Read the cards the customer has before a new-card subscription Charge. Never throws and
     * writes nothing: checkout does not depend on it.
     *
     * @param object $gateway   Gateway with getSavedCards().
     * @param object $order     Order about to be charged.
     * @param string $requested Provider order identity of this Charge.
     * @param int    $user_id   Current customer.
     * @param array  $token     get_or_establish_token() result of this checkout.
     * @return array<string, mixed> For open().
     */
    public static function cards_before($gateway, $order, string $requested, int $user_id, array $token): array
    {
        $digests = self::digests_before($gateway, $order, $requested, $user_id, $token);
        return array(
            'state'      => $digests === null ? self::UNAVAILABLE : self::KNOWN,
            'digests'    => $digests === null ? array() : $digests,
            'scope'      => isset($token['scope']) ? $token['scope'] : null,
            'generation' => isset($token['secret_generation_id']) ? $token['secret_generation_id'] : null,
            'check'      => self::check($gateway, $user_id, $requested),
        );
    }

    /**
     * Stage a Charge that carries the customer's token, just before it is sent. Any of them
     * may add a card, so each one adds its own time, under the user who pays: the order can
     * belong to nobody or be given to somebody else. The caller saves the order.
     *
     * @param object                    $order     Order about to be charged.
     * @param string                    $requested Provider order identity of this Charge.
     * @param int                       $user_id   Current customer.
     * @param array<string, mixed>|null $cards     cards_before() for a new-card subscription.
     * @return array{requested: string, user: int, charge: string, previous: mixed} For withdraw().
     */
    public static function open($order, string $requested, int $user_id, ?array $cards): array
    {
        // The fraction tells the Charges of one second apart.
        $charge = sprintf('%d.%06d', time(), random_int(0, 999999));
        $previous = $order->get_meta(self::META);
        $order->add_meta_data(self::charge_key($user_id), $charge);
        if ($cards !== null) {
            $order->update_meta_data(self::META, $cards + array('requested' => $requested, 'user' => $user_id, 'charge' => $charge));
        }
        return array('requested' => $requested, 'user' => $user_id, 'charge' => $charge, 'previous' => $previous);
    }

    /**
     * Take back an open() whose Charge was certainly never accepted, so it cannot spoil the
     * check of another payment. The caller saves the order.
     *
     * @param object $order  Fresh order.
     * @param array  $opened open() result.
     */
    public static function withdraw($order, array $opened): void
    {
        $order->delete_meta_data_value(self::charge_key($opened['user']), $opened['charge']);
        $stored = $order->get_meta(self::META);
        // A baseline of another request is never replaced.
        if (is_array($stored) && ($stored['charge'] ?? null) === $opened['charge']) {
            if (is_array($opened['previous'])) {
                $order->update_meta_data(self::META, $opened['previous']);
            } else {
                $order->delete_meta_data(self::META);
            }
        }
    }

    /**
     * Order meta with one row per Charge that carried this user's customer token. The user is
     * part of the name so that a search reads only the orders this user paid.
     */
    public static function charge_key(int $user_id): string
    {
        return self::CHARGE_META_PREFIX . $user_id;
    }

    /** The oldest Charge time that can still have added a card to a Charge at $charge. */
    public static function window_start(string $charge): int
    {
        return (int) $charge - self::OPEN_PAGE_SECONDS;
    }

    /**
     * @param object $order   Order.
     * @param int    $user_id Paying user.
     * @param int    $since   Unix time.
     * @return list<string> The order's Charge times from then on.
     */
    public static function charges_since($order, int $user_id, int $since): array
    {
        $charges = array();
        foreach ((array) $order->get_meta(self::charge_key($user_id), false) as $row) {
            $charge = is_object($row) ? $row->value : null;
            if (is_scalar($charge) && (int) $charge >= $since) {
                $charges[] = (string) $charge;
            }
        }
        return $charges;
    }

    /**
     * The orders with a Charge time of this user before or from a moment on, whatever their
     * status and whoever they belong to now.
     *
     * The paying user is part of the meta key, so both order storages start from the few rows
     * of that user on the meta-key index: one query, one join.
     *
     * @param int    $user_id Paying user.
     * @param string $compare '<' or '>='.
     * @param int    $time    Unix time.
     * @param int    $limit   Most orders to return.
     * @return list<int>|null Lowest order IDs first; null for an unusable answer.
     */
    public static function charged_order_ids(int $user_id, string $compare, int $time, int $limit): ?array
    {
        $charged = array(array(
            'key'     => self::charge_key($user_id),
            'value'   => $time,
            'compare' => $compare,
            'type'    => 'NUMERIC',
        ));
        $found = wc_get_orders(array(
            'type'       => 'shop_order',
            'status'     => array_merge(array_keys(wc_get_order_statuses()), array('trash', 'auto-draft', 'checkout-draft')),
            'limit'      => $limit,
            'orderby'    => 'ID',
            'order'      => 'ASC',
            'return'     => 'ids',
            'meta_query' => OrderMetaQuery::hpos($charged),
            OrderMetaQuery::POSTS_ARG => OrderMetaQuery::posts($charged),
        ));
        return is_array($found) ? array_values(array_map('intval', $found)) : null;
    }

    /** From when on an open card check can still need a Charge time. */
    public static function needed_since(): int
    {
        return time() - self::KEEP_SECONDS;
    }

    /**
     * Remove Charge times that no open card check can need any more (privacy eraser). The
     * caller saves the order.
     *
     * @param object $order   Order.
     * @param int    $user_id Paying user.
     * @return bool Whether something was removed.
     */
    public static function forget_old_charges($order, int $user_id): bool
    {
        $all = self::charges_since($order, $user_id, 0);
        $old = array_diff($all, self::charges_since($order, $user_id, self::needed_since()));
        foreach ($old as $charge) {
            $order->delete_meta_data_value(self::charge_key($user_id), $charge);
        }
        return $old !== array();
    }

    /**
     * The stored baseline, or null unless it is complete, known and readable with today's keys.
     *
     * @param object $order   Order.
     * @param object $gateway Current gateway.
     * @return array{requested: string, digests: list<string>, scope: string, generation: string, user: int, charge: string}|null
     */
    public static function read($order, $gateway): ?array
    {
        $stored = $order->get_meta(self::META);
        if (!is_array($stored) || ($stored['state'] ?? null) !== self::KNOWN) {
            return null;
        }
        foreach (array('requested', 'scope', 'generation', 'check', 'charge') as $field) {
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
            'charge'     => $stored['charge'],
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
     * A card from the baseline that is missing now is no proof of anything: either it was
     * deleted, the list is incomplete, or UPayments gives cards other tokens over time.
     *
     * @param object       $gateway  Current gateway.
     * @param array        $baseline read() result.
     * @param list<string> $tokens   card_tokens() result.
     * @return list<string>|null Null when a card from the baseline is missing.
     */
    public static function new_cards($gateway, array $baseline, array $tokens): ?array
    {
        $new = array();
        $missing = array_flip($baseline['digests']);
        foreach ($tokens as $token) {
            $digest = self::digest($gateway, $baseline['user'], $baseline['requested'], self::CARD_DOMAIN . '|' . $token);
            if ($digest === null) {
                return null;
            }
            if (!in_array($digest, $baseline['digests'], true)) {
                $new[] = $token;
            }
            unset($missing[$digest]);
        }
        return $missing === array() ? $new : null;
    }

    /** @return list<string>|null Digests of the cards before the Charge; null when unknown. */
    private static function digests_before($gateway, $order, string $requested, int $user_id, array $token): ?array
    {
        if (!is_object($order) || !method_exists($order, 'get_customer_id') || (int) $order->get_customer_id() !== $user_id) {
            return null;
        }
        if (self::charges_since($order, $user_id, time() - self::OPEN_PAGE_SECONDS) !== array()) {
            // An earlier payment page of this order is still open. No read is needed.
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
