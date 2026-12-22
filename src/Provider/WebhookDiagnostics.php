<?php

namespace Simplixi\SUPCheckout\Provider;

defined('ABSPATH') || exit;

/**
 * What the setup checks can say about signed UPayments notifications: when the last valid
 * one arrived, and whether the signatures never match.
 *
 * One small non-autoloaded option holds two times, a count and a fixed code; never a header,
 * a body, an order or the secret. Unsigned notifications write nothing. A valid one writes
 * at most once per WRITE_INTERVAL, and a failure only that long after the last write. A valid
 * one does not wait for the failures before it: a store where some signatures match must
 * never be told that none do. That makes two writes per interval at most.
 *
 * Anyone can post a made-up signature, so a failure counts only when UPayments confirmed
 * the notification it came with (its track belongs to the order), or refused our own
 * request signature, which is what a wrong Secret Key or server clock causes.
 */
final class WebhookDiagnostics {
    /** array{valid_at:int, failed_at:int, failures:int, reason:string}; failures since the last valid one. */
    public const OPTION = 'supcheckout_webhook_signature_v1';
    public const WRITE_INTERVAL = 600;
    /** Counted failures without a valid notification before the setup checks warn. */
    private const WARN_FAILURES = 3;

    private const FAILURES = array(WebhookSignature::MALFORMED, WebhookSignature::MISMATCH, WebhookSignature::EXPIRED);
    private const NOTHING = array('valid_at' => 0, 'failed_at' => 0, 'failures' => 0, 'reason' => '');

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
        $valid = $result === WebhookSignature::VALID;
        if (!$valid && !(in_array($result, self::FAILURES, true) && self::is_confirmed($outcome))) {
            return;
        }
        try {
            self::update($valid, $result, $now === null ? time() : (int) $now);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * @param bool   $valid  Whether the signature was valid.
     * @param string $result WebhookSignature result.
     * @param int    $now    Unix time.
     * @return void
     */
    private static function update($valid, $result, $now) {
        $record = self::normalize(get_option(self::OPTION));
        // The distance, not the age: a clock that was set back must not stop the record.
        $last = $valid ? $record['valid_at'] : max($record['valid_at'], $record['failed_at']);
        if (abs($now - $last) < self::WRITE_INTERVAL) {
            return;
        }
        self::store($valid
            ? array('valid_at' => $now) + self::NOTHING
            : array(
                'valid_at' => $record['valid_at'],
                'failed_at' => $now,
                'failures' => min($record['failures'] + 1, self::WARN_FAILURES),
                'reason' => $result,
            ));
    }

    /**
     * The gateway settings were saved: the merchant may have corrected the Secret Key.
     *
     * @return void
     */
    public static function forget_failures() {
        $record = self::normalize(get_option(self::OPTION));
        if ($record['failures'] > 0) {
            self::store(array('valid_at' => $record['valid_at']) + self::NOTHING);
        }
    }

    /**
     * @param mixed $value OPTION value.
     * @return array{valid_at:int, never_matches:bool, reason:string} valid_at is 0 when none was seen.
     */
    public static function status($value) {
        $record = self::normalize($value);
        return array(
            'valid_at' => $record['valid_at'],
            'never_matches' => $record['failures'] >= self::WARN_FAILURES,
            'reason' => $record['reason'],
        );
    }

    /**
     * @param mixed $outcome PaymentLifecycle outcome.
     * @return bool
     */
    private static function is_confirmed($outcome) {
        if (!is_array($outcome) || !isset($outcome['state'], $outcome['reason'])) {
            return false;
        }
        return $outcome['state'] !== 'unchanged' || $outcome['reason'] === SigningDiagnostics::REASON_SIGNATURE_REJECTED;
    }

    /**
     * @param mixed $value OPTION value.
     * @return array{valid_at:int, failed_at:int, failures:int, reason:string}
     */
    private static function normalize($value) {
        $record = self::NOTHING;
        if (!is_array($value)) {
            return $record;
        }
        foreach (array('valid_at', 'failed_at', 'failures') as $field) {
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
     * @param array{valid_at:int, failed_at:int, failures:int, reason:string} $record Record.
     * @return void
     */
    private static function store(array $record) {
        update_option(self::OPTION, $record, false);
    }

    private function __construct() {}
}
