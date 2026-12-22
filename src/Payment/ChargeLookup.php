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
 * The metas are born under their SUPCheckout names, so they are not in Takeover\Keys. The
 * session is a payment-page address: it is never logged or shown in a note, and the
 * privacy eraser removes it (forget()). Methods change the order object; callers save it.
 */
final class ChargeLookup {
    /** list of {requested, session, track, charged_at, tries, runs, due}, oldest first. */
    public const ENTRIES_META = '_supcheckout_charge_lookup_v1';
    /** Unix time of the order's next lookup. */
    public const DUE_META = '_supcheckout_charge_lookup_due_v1';
    /**
     * Unix time by which the order needs attention even if no lookup runs: its owed
     * missing-callback note, then the end of its oldest entry's 48 hours.
     */
    public const UPKEEP_META = '_supcheckout_charge_lookup_upkeep_v1';
    /**
     * The once-per-order missing-callback note (PaymentLifecycle). NOTE_PENDING means the
     * note is owed: PaymentLifecycle::tidy_lookups() writes it once the newest Charge has
     * had time for its first lookup. NOTE_WRITTEN means the merchant has a note, so an
     * overlapping run never writes it again. Any other value: a callback has arrived.
     */
    public const NOTE_FLAG_META = '_supcheckout_no_callback_noted_v1';
    public const NOTE_PENDING = 'lookup';
    public const NOTE_WRITTEN = 'noted';

    public const MAX_ENTRIES = 3;
    // By then the default payment link (30 min) has expired and a KNET result has settled.
    private const FIRST_DELAY_SECONDS = 2700;
    private const MAX_AGE_SECONDS = 172800;
    // UPayments answered that no payment was started: ask once more, much later.
    private const NEXT_TRY_SECONDS = 21600;
    private const MAX_TRIES = 2;
    // No answer: the next hourly sweep asks again. Just under an hour, so that sweep finds it
    // due but the short follow-up runs before it do not use up the six runs.
    private const NEXT_RUN_SECONDS = 3300;
    private const MAX_RUNS = 6;
    // A claimed entry's two requests take at most 30 seconds; after this its run has died.
    private const CHECK_SECONDS = 120;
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
        // JSON can carry an all-digit track as a number.
        $value = is_int($value) && $value > 0 ? (string) $value : $value;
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
        // First the flag: store() derives the upkeep time from it.
        if ((string) $order->get_meta(self::NOTE_FLAG_META) === '') {
            $order->update_meta_data(self::NOTE_FLAG_META, self::NOTE_PENDING);
        }
        self::store($order, array_slice($entries, -self::MAX_ENTRIES));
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
     * Writes the entries with the times derived from them; no entries removes all three metas.
     * Set NOTE_FLAG_META first when it changes.
     *
     * @param object $order   Order.
     * @param array  $entries Entries.
     * @return void
     */
    public static function store($order, array $entries) {
        if ($entries === array()) {
            $order->delete_meta_data(self::ENTRIES_META);
            $order->delete_meta_data(self::DUE_META);
            $order->delete_meta_data(self::UPKEEP_META);
            return;
        }
        $order->update_meta_data(self::ENTRIES_META, array_values($entries));
        $order->update_meta_data(self::DUE_META, min(array_column($entries, 'due')));
        $expires = min(array_column($entries, 'charged_at')) + self::MAX_AGE_SECONDS;
        $order->update_meta_data(self::UPKEEP_META, self::note_owed($order) ? min($expires, self::note_time($entries)) : $expires);
    }

    /**
     * @param object $order Order.
     * @return bool Whether the missing-callback note is still to be written.
     */
    public static function note_owed($order) {
        return (string) $order->get_meta(self::NOTE_FLAG_META) === self::NOTE_PENDING;
    }

    /**
     * When the newest Charge has had time for its first lookup.
     *
     * @param array $entries Entries; not empty.
     * @return int Unix time.
     */
    public static function note_time(array $entries) {
        return max(array_column($entries, 'charged_at')) + self::FIRST_DELAY_SECONDS;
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
     * Orders whose note is owed or whose oldest entry has expired. See due_meta_query().
     *
     * @param int $now Unix time.
     * @return array<string,array<string,mixed>> Conditions for OrderMetaQuery.
     */
    public static function upkeep_meta_query($now) {
        return array(
            'supcheckout_lookup_upkeep' => array('key' => self::UPKEEP_META, 'value' => (int) $now, 'compare' => '<=', 'type' => 'NUMERIC'),
        );
    }

    /**
     * Whether a due attempt of this order was never asked about.
     *
     * @param object $order Order.
     * @param int    $now   Unix time.
     * @return bool
     */
    public static function has_first_lookup_due($order, $now) {
        foreach (self::entries($order) as $entry) {
            if ($entry['due'] <= $now && $entry['tries'] === 0 && $entry['runs'] === 0) {
                return true;
            }
        }
        return false;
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
     * Whether a run may be asking UPayments about this entry right now. claim() derives the
     * due time from the moment of the claim. Another run must then leave the entry alone:
     * the cursor it sees may be the check's own, not a callback's.
     *
     * @param array $entry Entry.
     * @param int   $now   Unix time.
     * @return bool
     */
    public static function is_being_checked(array $entry, $now) {
        $claimed_at = $entry['due'] - self::NEXT_RUN_SECONDS;
        return $entry['runs'] > 0 && $claimed_at <= $now && $now < $claimed_at + self::CHECK_SECONDS;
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
     * Whether the session can still be asked if the track from the Charge response, which is
     * only a hint, turns out to be unknown or another payment's.
     *
     * @param array $entry Entry as it was before the claim.
     * @param int   $now   Unix time.
     * @return bool
     */
    public static function can_fall_back(array $entry, $now) {
        return $entry['track'] !== null && $entry['session'] !== null
            && self::is_open(array('tries' => $entry['tries'] + 1, 'runs' => $entry['runs'] + 1) + $entry, $now);
    }

    /**
     * The track found nothing: one try is used, and the next one asks for the session.
     *
     * @param array $entry Claimed entry.
     * @param int   $now   Unix time.
     * @return array<string,mixed>
     */
    public static function fall_back(array $entry, $now) {
        return array('track' => null, 'tries' => $entry['tries'] + 1, 'due' => $now + self::NEXT_RUN_SECONDS) + $entry;
    }

    /**
     * Removes the stored identifiers for the privacy eraser.
     *
     * @param object $order Order.
     * @return bool Whether anything was stored.
     */
    public static function forget($order) {
        if ($order->get_meta(self::ENTRIES_META) === '' && $order->get_meta(self::DUE_META) === ''
            && $order->get_meta(self::UPKEEP_META) === ''
        ) {
            return false;
        }
        self::store($order, array());
        if (self::note_owed($order)) {
            $order->delete_meta_data(self::NOTE_FLAG_META);
        }
        return true;
    }

    private function __construct() {}
}
