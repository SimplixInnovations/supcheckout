<?php

namespace Simplixi\SUPCheckout\Payment;

defined('ABSPATH') || exit;

/**
 * What an order remembers, for at most 48 hours, about its accepted Charges, so a payment
 * whose notification and browser return both got lost can still be found.
 *
 * A Charge response names its hosted session, or sometimes already its track. Either only
 * says where to look: PaymentLifecycle::recover_lost_callback() turns it into a track and
 * hands that to the ordinary authenticated check. Nothing here is payment evidence.
 *
 * Both metas are born under their SUPCheckout names, so they are not in Takeover\Keys. The
 * session is a payment-page address: it is never logged or shown in a note, and the
 * privacy eraser removes it (forget()). Methods change the order object; callers save it.
 */
final class ChargeLookup {
    /** list of {requested, session, track, charged_at, tries, runs, due}, oldest first. */
    public const ENTRIES_META = '_supcheckout_charge_lookup_v1';
    /** Unix time of the order's next lookup; the only key the hourly sweep queries. */
    public const DUE_META = '_supcheckout_charge_lookup_due_v1';
    /**
     * The once-per-order missing-callback note (PaymentLifecycle). NOTE_PENDING means the
     * note waits until the lookups of this order have ended.
     */
    public const NOTE_FLAG_META = '_supcheckout_no_callback_noted_v1';
    public const NOTE_PENDING = 'lookup';

    public const MAX_ENTRIES = 3;
    // By then the default payment link (30 min) has expired and a KNET result has settled.
    private const FIRST_DELAY_SECONDS = 2700;
    private const MAX_AGE_SECONDS = 172800;
    // UPayments answered that no payment was started: ask once more, much later.
    private const NEXT_TRY_SECONDS = 21600;
    private const MAX_TRIES = 2;
    // No answer: the next hourly sweep asks again. Under an hour, so that sweep finds it due.
    private const NEXT_RUN_SECONDS = 1800;
    private const MAX_RUNS = 6;
    private const SESSION_PATTERN = '/^[A-Za-z0-9_-]{8,128}\z/';

    /**
     * The identifiers of an accepted Charge response.
     *
     * @param array<mixed> $data The response's `data`.
     * @return array{session: string|null, track: string|null}
     */
    public static function from_charge_response(array $data) {
        $nested = isset($data['transactionData']) && is_array($data['transactionData']) ? $data['transactionData'] : array();
        $track = self::track(isset($data['trackId']) ? $data['trackId'] : null);
        $session = self::session_from_link(isset($data['link']) ? $data['link'] : null);
        return array(
            'session' => $session !== null ? $session : self::session_from_link(isset($nested['redirect_url']) ? $nested['redirect_url'] : null),
            'track' => $track !== null ? $track : self::track(isset($nested['track_id']) ? $nested['track_id'] : null),
        );
    }

    /**
     * Only an https link on upayments.com or a subdomain names a session we may ask about.
     *
     * @param mixed $link Provider link.
     * @return string|null
     */
    private static function session_from_link($link) {
        if (!is_string($link) || preg_match('/[\x00-\x20\x7F]/', $link)) {
            return null;
        }
        $parts = wp_parse_url($link);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['query'])
            || strtolower($parts['scheme']) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || !preg_match('/^(?:[a-z0-9-]+\.)*upayments\.com\z/', strtolower($parts['host']))
        ) {
            return null;
        }
        $found = array();
        foreach (explode('&', $parts['query']) as $pair) {
            $pair = explode('=', $pair, 2);
            if (preg_match('/^session_id(?:\[|\z)/', rawurldecode($pair[0]))) {
                $found[] = isset($pair[1]) && $pair[0] === 'session_id' ? $pair[1] : '';
            }
        }
        return count($found) === 1 ? self::session($found[0]) : null;
    }

    /**
     * @param mixed $value Candidate session ID.
     * @return string|null
     */
    public static function session($value) {
        return is_string($value) && preg_match(self::SESSION_PATTERN, $value) === 1 ? $value : null;
    }

    private static function track($value) {
        return is_string($value) && preg_match(StatusVerifier::TRACK_ID_PATTERN, $value) === 1 ? $value : null;
    }

    /**
     * Adds an accepted Charge attempt. An attempt without an identifier stores nothing, so
     * its order keeps the ordinary missing-callback note.
     *
     * @param object   $order     Fresh order, under the order lock.
     * @param string   $requested Provider order identity of the attempt.
     * @param array    $ids       from_charge_response().
     * @param int|null $now       Unix time.
     * @return bool Whether the attempt can be looked up later.
     */
    public static function remember($order, $requested, array $ids, $now = null) {
        if ($ids['session'] === null && $ids['track'] === null) {
            return false;
        }
        $now = $now === null ? time() : (int) $now;
        $entries = self::entries($order);
        $entries[] = array(
            'requested' => (string) $requested,
            'session' => $ids['session'],
            'track' => $ids['track'],
            'charged_at' => $now,
            'tries' => 0,
            'runs' => 0,
            'due' => $now + self::FIRST_DELAY_SECONDS,
        );
        self::store($order, array_slice($entries, -self::MAX_ENTRIES));
        if ((string) $order->get_meta(self::NOTE_FLAG_META) === '') {
            $order->update_meta_data(self::NOTE_FLAG_META, self::NOTE_PENDING);
        }
        return true;
    }

    /**
     * @param object $order Order.
     * @return list<array{requested:string,session:string|null,track:string|null,charged_at:int,tries:int,runs:int,due:int}>
     */
    public static function entries($order) {
        $raw = $order->get_meta(self::ENTRIES_META);
        $entries = array();
        foreach (is_array($raw) ? $raw : array() as $entry) {
            if (!is_array($entry) || !isset($entry['requested'], $entry['charged_at'], $entry['tries'], $entry['runs'], $entry['due'])
                || !is_string($entry['requested']) || $entry['requested'] === ''
                || !is_int($entry['charged_at']) || !is_int($entry['tries']) || !is_int($entry['runs']) || !is_int($entry['due'])
            ) {
                continue;
            }
            $session = self::session(isset($entry['session']) ? $entry['session'] : null);
            $track = self::track(isset($entry['track']) ? $entry['track'] : null);
            if ($session === null && $track === null) {
                continue;
            }
            $entries[] = array(
                'requested' => $entry['requested'],
                'session' => $session,
                'track' => $track,
                'charged_at' => $entry['charged_at'],
                'tries' => $entry['tries'],
                'runs' => $entry['runs'],
                'due' => $entry['due'],
            );
        }
        return $entries;
    }

    /**
     * Writes the entries and the time of the earliest one; no entries removes both metas.
     *
     * @param object $order   Order.
     * @param array  $entries Entries.
     * @return void
     */
    public static function store($order, array $entries) {
        if ($entries === array()) {
            $order->delete_meta_data(self::ENTRIES_META);
            $order->delete_meta_data(self::DUE_META);
            return;
        }
        $order->update_meta_data(self::ENTRIES_META, array_values($entries));
        $order->update_meta_data(self::DUE_META, min(array_column($entries, 'due')));
    }

    /**
     * Orders with a lookup due. One join on one key; the clause has a name so that the
     * query can sort by it.
     *
     * @param int $now Unix time.
     * @return array<string,array<string,mixed>> Conditions for OrderMetaQuery.
     */
    public static function due_meta_query($now) {
        return array(
            'supcheckout_lookup_due' => array('key' => self::DUE_META, 'value' => (int) $now, 'compare' => '<=', 'type' => 'NUMERIC'),
        );
    }

    /**
     * The attempt has a verified track or a recorded capture: nothing is left to look up.
     *
     * @param object $order     Order.
     * @param string $requested Provider order identity.
     * @return void
     */
    public static function resolve($order, $requested) {
        $entries = self::entries($order);
        $kept = self::without($entries, $requested);
        if (count($kept) !== count($entries)) {
            self::store($order, $kept);
        }
    }

    /**
     * @param array  $entries   Entries.
     * @param string $requested Provider order identity.
     * @return list<array<string,mixed>>
     */
    public static function without(array $entries, $requested) {
        return array_values(array_filter($entries, static function ($entry) use ($requested) {
            return $entry['requested'] !== $requested;
        }));
    }

    /**
     * Whether an entry may still be looked up: under 48 hours old, with a try and a run left.
     *
     * @param array $entry Entry.
     * @param int   $now   Unix time.
     * @return bool
     */
    public static function is_open(array $entry, $now) {
        return $entry['charged_at'] > $now - self::MAX_AGE_SECONDS
            && $entry['tries'] < self::MAX_TRIES
            && $entry['runs'] < self::MAX_RUNS;
    }

    /**
     * Takes the entry that has been due longest. Its run is counted, and its next time set,
     * before the caller asks UPayments, so a run that dies midway is still bounded.
     *
     * @param array $entries Entries.
     * @param int   $now     Unix time.
     * @return array{0: list<array<string,mixed>>, 1: array<string,mixed>|null} The entries to
     *               store, and the claimed entry as it was before the claim.
     */
    public static function claim(array $entries, $now) {
        $claimed = null;
        foreach ($entries as $index => $entry) {
            if ($entry['due'] <= $now && ($claimed === null || $entry['due'] < $entries[$claimed]['due'])) {
                $claimed = $index;
            }
        }
        if ($claimed === null) {
            return array(array_values($entries), null);
        }
        $before = $entries[$claimed];
        $entries[$claimed] = array('runs' => $before['runs'] + 1, 'due' => $now + self::NEXT_RUN_SECONDS) + $before;
        return array(array_values($entries), $before);
    }

    /**
     * UPayments answered that this session has no payment yet.
     *
     * @param array $entry Claimed entry.
     * @param int   $now   Unix time.
     * @return array<string,mixed>
     */
    public static function answered_empty(array $entry, $now) {
        return array('tries' => $entry['tries'] + 1, 'due' => $now + self::NEXT_TRY_SECONDS) + $entry;
    }

    /**
     * Removes the stored identifiers for the privacy eraser.
     *
     * @param object $order Order.
     * @return bool Whether anything was stored.
     */
    public static function forget($order) {
        if ($order->get_meta(self::ENTRIES_META) === '' && $order->get_meta(self::DUE_META) === '') {
            return false;
        }
        self::store($order, array());
        if ((string) $order->get_meta(self::NOTE_FLAG_META) === self::NOTE_PENDING) {
            $order->delete_meta_data(self::NOTE_FLAG_META);
        }
        return true;
    }

    private function __construct() {}
}
