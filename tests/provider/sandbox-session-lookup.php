<?php
/**
 * One signed lookup of an unpaid payment session, through the production method.
 *
 * Loaded by sandbox-charge-smoke.php (real transport, once, in CI) and by
 * tests/unit/Provider/SandboxSessionLookupTest.php (offline). No loop, no retry, no
 * payment completion. No identifier is returned or printed.
 */

declare(strict_types=1);

$supcheckout_lookup_root = dirname(__DIR__, 2);
require_once $supcheckout_lookup_root . '/tests/support/wordpress-http.php';
require_once $supcheckout_lookup_root . '/tests/support/wordpress-option-store.php';
foreach (array(
    'Takeover/TakeoverState', 'Takeover/Keys', 'Provider/EndpointResolver', 'Provider/RequestSigner', 'Provider/SigningSecret',
    'Provider/SigningDiagnostics', 'Payment/OrderLock', 'Payment/StatusRateGate', 'Payment/ProviderResult', 'Payment/StatusVerifier',
    'Payment/ChargeLookup',
) as $supcheckout_lookup_class) {
    require_once $supcheckout_lookup_root . '/src/' . $supcheckout_lookup_class . '.php';
}

/** The two parts of the gateway that StatusVerifier::discover_track() uses. */
final class SUPCheckout_Provider_Lookup_Gateway {
    public string $apiKey;
    public string $hmacSecret;

    public function __construct(string $api_key, string $hmac_secret) {
        $this->apiKey = $api_key;
        $this->hmacSecret = $hmac_secret;
    }

    public function getMode(): bool {
        return true;
    }

    public function getAPIUrl(string $route = ''): string {
        return (new \Simplixi\SUPCheckout\Provider\EndpointResolver(true))->resolve($route);
    }
}

/** Only the ID, which is the Charge's reference. */
final class SUPCheckout_Provider_Lookup_Order {
    private string $reference;

    public function __construct(string $reference) {
        $this->reference = $reference;
    }

    public function get_id(): string {
        return $this->reference;
    }
}

/**
 * @param array<mixed> $charge_data `data` of the accepted Charge.
 * @param string       $requested   Its order.id.
 * @param string       $reference   Its reference.id.
 * @param string       $token       Public sandbox API key.
 * @param string       $hmac_secret Public sandbox Secret Key (HMAC).
 * @param Closure      $transport   fn(string $url, array $args): array WordPress HTTP response.
 * @return array{outcome: string, requests: int, http_status: int, track_is_null: bool}
 *         outcome: 'no_session' (nothing was sent) or "<state>:<reason>" of discover_track().
 */
function supcheckout_provider_session_lookup(array $charge_data, string $requested, string $reference, string $token, string $hmac_secret, Closure $transport): array {
    $result = array('outcome' => 'no_session', 'requests' => 0, 'http_status' => 0, 'track_is_null' => false);
    $ids = \Simplixi\SUPCheckout\Payment\ChargeLookup::from_charge_response($charge_data);
    if ($ids['session'] === null) {
        return $result;
    }
    supcheckout_test_reset_wp_options();
    supcheckout_test_reset_wp_http();
    $GLOBALS['supcheckout_test_http_response'] = static function (string $url) use ($transport, &$result): array {
        $calls = $GLOBALS['supcheckout_test_http_calls'];
        $response = $transport($url, $calls[count($calls) - 1]['args']);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $transaction = $body['data']['transaction'] ?? null;
        $result['http_status'] = wp_remote_retrieve_response_code($response);
        $result['track_is_null'] = is_array($transaction) && array_key_exists('track_id', $transaction) && $transaction['track_id'] === null;
        return $response;
    };
    $answer = \Simplixi\SUPCheckout\Payment\StatusVerifier::discover_track(
        new SUPCheckout_Provider_Lookup_Gateway($token, $hmac_secret),
        new SUPCheckout_Provider_Lookup_Order($reference),
        $ids['session'],
        $requested
    );
    $result['outcome'] = $answer['state'] . ':' . $answer['reason'];
    $result['requests'] = count($GLOBALS['supcheckout_test_http_calls']);
    return $result;
}

/**
 * What the smoke requires of the result. A Charge without a session fails: then lost
 * callbacks can no longer be looked up, and only this test would notice.
 *
 * @param array{outcome: string, requests: int, http_status: int, track_is_null: bool} $lookup
 * @return list<array{0: bool, 1: string}> Checks and their messages.
 */
function supcheckout_provider_session_lookup_checks(array $lookup): array {
    return array(
        array($lookup['outcome'] !== 'no_session', 'the sandbox Charge returns a payment link with a session'),
        array($lookup['requests'] === 1, 'exactly one session lookup is sent'),
        array(
            $lookup['outcome'] === 'awaiting:no_track_yet',
            'the production lookup finds no track for the unpaid session (' . $lookup['outcome'] . ', HTTP ' . $lookup['http_status'] . ')',
        ),
        array(
            $lookup['http_status'] === 201 && $lookup['track_is_null'],
            'the unpaid session has the documented shape: HTTP 201 and track_id null',
        ),
    );
}
