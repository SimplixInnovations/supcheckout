<?php

namespace Simplixi\SUPCheckout\Provider;

use Simplixi\SUPCheckout\Takeover\Keys;

defined('ABSPATH') || exit;

/**
 * What the setup checks can say about signed UPayments notifications: when the last valid
 * one arrived, whether the signatures of recent ones could not be confirmed, and whether
 * UPayments uses a format SUPCheckout does not know.
 *
 * One small non-autoloaded option holds three times, a count and a fixed code; never a
 * header, a body, an order or the secret. Unsigned notifications write nothing. A valid one
 * writes at most once per WRITE_INTERVAL, and any other only that long after the last write.
 * A valid one does not wait for the failures before it: a store where some signatures match
 * must never be told that none do. That makes two writes per interval at most.
 *
 * Anyone can post a made-up signature, so one counts only when UPayments answered a status
 * check for that same notification and the answer belongs to the order. Our own request was
 * then signed with the saved Secret Key and accepted, so the key and the clock are right.
 * When UPayments refuses our own request, that is SigningDiagnostics' subject, not a failure
 * of the notification.
 */
final class WebhookDiagnostics {
    /** array{valid_at:int, failed_at:int, failures:int, reason:string, unknown_at:int}; failures since the last valid one. */
    public const OPTION = 'supcheckout_webhook_signature_v1';
    public const WRITE_INTERVAL = 600;
    /** Counted failures without a valid notification before the setup checks warn. */
    private const WARN_FAILURES = 3;
    /** Seconds after which a failure, or a format that is not known, is no longer reported: 7 days. */
    private const FORGET_AFTER = 604800;

    private const FAILURES = array(WebhookSignature::MISMATCH, WebhookSignature::EXPIRED);
    private const NOTHING = array('valid_at' => 0, 'failed_at' => 0, 'failures' => 0, 'reason' => '', 'unknown_at' => 0);

    /**
     * Hooks: a changed Secret Key (HMAC) ends a warning, wherever the gateway settings are
     * saved (settings screen, REST, WP-CLI). WordPress runs the hook only for a real change.
     * Which option the gateway reads can change during a request, so each save decides.
     *
     * @return void
     */
    public static function register() {
        foreach (Keys::all_settings_option_names() as $option) {
            add_action('update_option_' . $option, array(self::class, 'settings_updated'), 10, 3);
        }
    }

    /**
     * Only the option the gateway reads now counts: the takeover's copy is no new key.
     *
     * @param mixed  $old    Gateway settings before the save.
     * @param mixed  $new    Gateway settings after it.
     * @param string $option Option name.
     * @return void
     */
    public static function settings_updated($old, $new, $option) {
        if ($option !== Keys::settings_option_names()[0] || self::saved_secret($old) === self::saved_secret($new)) {
            return;
        }
        $record = self::normalize(get_option(self::OPTION));
        if ($record['failures'] > 0 || $record['unknown_at'] > 0) {
            self::store(array('valid_at' => $record['valid_at']) + self::NOTHING);
        }
    }

    /**
     * @param mixed $settings Gateway settings.
     * @return string The saved Secret Key (HMAC) as it is used, or ''.
     */
    private static function saved_secret($settings) {
        return SigningSecret::normalize(is_array($settings) && isset($settings[SigningSecret::SETTING]) ? $settings[SigningSecret::SETTING] : null);
    }

    /**
     * Remembers the signature result of one processed notification. Never throws: other
     * plugins hook option writes, and the notification must still get its answer.
     *
     * @param string   $result  WebhookSignature result.
     * @param mixed    $outcome PaymentLifecycle::route_callback() outcome.
     * @param int|null $now     Unix time; time() when null.
     * @return void
     */
    public static function record($result, $outcome, $now = null) {
        $reported = $result === WebhookSignature::MALFORMED || in_array($result, self::FAILURES, true);
        if ($result !== WebhookSignature::VALID && !($reported && self::is_answered($outcome))) {
            return;
        }
        try {
            self::update($result, $now === null ? time() : (int) $now);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * @param string $result WebhookSignature result: valid, a failure or malformed.
     * @param int    $now    Unix time.
     * @return void
     */
    private static function update($result, $now) {
        $record = self::normalize(get_option(self::OPTION));
        $last = $result === WebhookSignature::VALID ? $record['valid_at'] : self::last_at($record);
        // The distance, not the age: a clock that was set back must not stop the record.
        if (abs($now - $last) < self::WRITE_INTERVAL) {
            return;
        }
        if ($result === WebhookSignature::VALID) {
            self::store(array('valid_at' => $now) + self::NOTHING);
            return;
        }
        if ($result === WebhookSignature::MALFORMED) {
            self::store(array_merge($record, array('unknown_at' => $now)));
            return;
        }
        $earlier = self::is_recent($record['failed_at'], $now) ? $record['failures'] : 0;
        self::store(array_merge($record, array(
            'failed_at' => $now,
            'failures' => min($earlier + 1, self::WARN_FAILURES),
            'reason' => $result,
        )));
    }

    /**
     * @param mixed $value OPTION value.
     * @param int   $now   Unix time.
     * @return array{valid_at:int, last_at:int, unconfirmed:bool, unknown_format:bool, reason:string} valid_at is 0
     *         when none was seen; last_at is the time of the latest notification of any kind in the record.
     */
    public static function status($value, $now) {
        $record = self::normalize($value);
        return array(
            'valid_at' => $record['valid_at'],
            'last_at' => self::last_at($record),
            'unconfirmed' => $record['failures'] >= self::WARN_FAILURES && self::is_recent($record['failed_at'], $now),
            'unknown_format' => $record['unknown_at'] > 0 && self::is_recent($record['unknown_at'], $now),
            'reason' => $record['reason'],
        );
    }

    /**
     * @param array{valid_at:int, failed_at:int, failures:int, reason:string, unknown_at:int} $record Record.
     * @return int
     */
    private static function last_at(array $record) {
        return max($record['valid_at'], $record['failed_at'], $record['unknown_at']);
    }

    /**
     * @param int $at  Unix time of an event.
     * @param int $now Unix time.
     * @return bool
     */
    private static function is_recent($at, $now) {
        return abs($now - $at) <= self::FORGET_AFTER;
    }

    /**
     * Whether UPayments answered a status check made for this notification, with a payment of
     * this order. Every state except unchanged needs that answer; only already_verified can
     * also come from the order alone.
     *
     * @param mixed $outcome PaymentLifecycle outcome.
     * @return bool
     */
    private static function is_answered($outcome) {
        return is_array($outcome) && isset($outcome['state'], $outcome['reason'])
            && $outcome['state'] !== 'unchanged' && $outcome['reason'] !== 'already_verified';
    }

    /**
     * @param mixed $value OPTION value.
     * @return array{valid_at:int, failed_at:int, failures:int, reason:string, unknown_at:int}
     */
    private static function normalize($value) {
        $record = self::NOTHING;
        if (!is_array($value)) {
            return $record;
        }
        foreach (array('valid_at', 'failed_at', 'failures', 'unknown_at') as $field) {
            if (isset($value[$field]) && is_int($value[$field]) && $value[$field] > 0) {
                $record[$field] = $value[$field];
            }
        }
        if (isset($value['reason']) && in_array($value['reason'], self::FAILURES, true)) {
            $record['reason'] = $value['reason'];
        }
        return $record;
    }

    /**
     * @param array{valid_at:int, failed_at:int, failures:int, reason:string, unknown_at:int} $record Record.
     * @return void
     */
    private static function store(array $record) {
        update_option(self::OPTION, $record, false);
    }

    private function __construct() {}
}
