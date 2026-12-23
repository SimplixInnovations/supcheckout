<?php

namespace Simplixi\SUPCheckout\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Simplixi\SUPCheckout\Provider\SigningSecret;
use Simplixi\SUPCheckout\Provider\WebhookSignature;

/** The signature of a UPayments payment notification (defense in depth, never payment truth). */
final class WebhookSignatureTest extends TestCase {
    private const NOW = 1766059200;
    private const SECRET = 'test_secret_123';
    private const ORIGIN = 'https://merchant.example.com';
    private const URI = '/wc-api/supcheckout/?wc_order_id=42';

    /** UPayments' published example body (https://developers.upayments.com/reference/webhook, read 2026-12-23). */
    private const DOCUMENTED_BODY = 'payment_id=100634810000011880&result=CANCELED&post_date=&tran_id=&ref=&track_id=01a2745aa38a88a034ff31bb30639a1bv2&auth=&order_id=01a2745aa38a88a034ff31bb30639a1a&requested_order_id=202210101255255144669&refund_order_id=01a2745aa38a88a034ff31bb30639a1a&invoice_id=6135011&payment_type=knet&payment_method=knet&transaction_date=2026-12-14 14:40:39&receipt_id=01a2745aa38a88a034ff31bb30639a1a&gateway_response={"result":"CANCELED","responseCode":null,"gatewayCode":"CANCELED","acquirerCode":null,"acquirerMessage":"CANCELED","gatewayRecommendation":null}&gateway_source=KNET&trn_udf=User define data&isTerminalStatus=0';

    protected function setUp(): void {
        \supcheckout_test_reset_wp_options();
    }

    /** The documented formula, written out here so the test does not use the code it checks. */
    private static function signature(string $body, string $uri = self::URI, int $at = self::NOW, string $secret = self::SECRET, string $origin = self::ORIGIN): string {
        return base64_encode(hash_hmac('sha256', $at . 'POST' . $origin . $uri . $body, $secret, true));
    }

    /** @param array<string, mixed> $changes Arguments of verify() by name. */
    private static function verify(array $changes = array()): string {
        $input = $changes + array(
            'secret' => self::SECRET,
            'timestamp' => (string) self::NOW,
            'signature' => self::signature('track_id=t1'),
            'origins' => array(self::ORIGIN),
            'uri' => self::URI,
            'body' => 'track_id=t1',
            'order_id' => 42,
            'now' => self::NOW,
        );
        return WebhookSignature::verify($input['secret'], $input['timestamp'], $input['signature'], $input['origins'], $input['uri'], $input['body'], $input['order_id'], $input['now']);
    }

    public function test_the_published_test_vector_of_upayments_matches(): void {
        // The published URL carries no order, so the signature alone matches and the order check refuses it.
        $vector = array(
            'signature' => 'QQ2qCItJ7PDqpJQU7SiFuzqdnlwf9GO1ZO3MI79lDt4=',
            'uri' => '/webhooks/upayments',
            'body' => self::DOCUMENTED_BODY,
        );
        self::assertSame(WebhookSignature::OTHER_ORDER, self::verify($vector));
        self::assertSame(WebhookSignature::MISMATCH, self::verify(array('body' => self::DOCUMENTED_BODY . ' ') + $vector), 'any changed character is a mismatch');
    }

    /** @return array<string, array{0: string, 1: string}> Body and Base64 signature, computed with OpenSSL. */
    public static function known_vectors(): array {
        return array(
            'ascii' => array('track_id=t1', '/6gjaM1h7SMzwekixx3xEOvzLIENvt9+0Jt8ahxGdWA='),
            'empty body' => array('', 'LukF2AozUvkvGWf8HppbDOR0XOlHLuzgJg5hfn9yoEs='),
            'arabic text and an emoji' => array("trn_udf=طلب رقم ٤٢ 🎁&track_id=t1", 'HCm8i1mPI/tzNhYxrkksvYs6mBHXmNOsogx0ISipWNA='),
            'bytes that are not UTF-8, plus and percent' => array("trn_udf=a+b%20c\xff\x00&track_id=t1", 'sjzIVqjbols+estxWqfowh/eNTgaZPGuTz899Sx6+fQ='),
        );
    }

    #[DataProvider('known_vectors')]
    public function test_known_vectors_are_valid(string $body, string $signature): void {
        self::assertSame(self::signature($body), $signature, 'the vector was computed independently of PHP');
        self::assertSame(WebhookSignature::VALID, self::verify(array('body' => $body, 'signature' => $signature)));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function other_results(): array {
        $raw = base64_decode(self::signature('track_id=t1'));
        return array(
            'no headers' => array(array('timestamp' => null, 'signature' => null), WebhookSignature::UNSIGNED),
            'empty headers' => array(array('timestamp' => '', 'signature' => ' '), WebhookSignature::UNSIGNED),
            'no timestamp' => array(array('timestamp' => null), WebhookSignature::MALFORMED),
            'no signature' => array(array('signature' => null), WebhookSignature::UNSIGNED),
            'an empty signature' => array(array('signature' => ' '), WebhookSignature::UNSIGNED),
            'no signature and a time in words' => array(array('signature' => null, 'timestamp' => 'yesterday'), WebhookSignature::UNSIGNED),
            'milliseconds' => array(array('timestamp' => self::NOW . '000'), WebhookSignature::MALFORMED),
            'negative time' => array(array('timestamp' => '-' . self::NOW), WebhookSignature::MALFORMED),
            'time with an exponent' => array(array('timestamp' => '1766059e3'), WebhookSignature::MALFORMED),
            'time in words' => array(array('timestamp' => 'yesterday'), WebhookSignature::MALFORMED),
            'time as an array' => array(array('timestamp' => array('1')), WebhookSignature::MALFORMED),
            'signature as an array' => array(array('signature' => array('x')), WebhookSignature::MALFORMED),
            'hexadecimal signature' => array(array('signature' => bin2hex($raw)), WebhookSignature::MALFORMED),
            'signature without padding' => array(array('signature' => rtrim(self::signature('track_id=t1'), '=')), WebhookSignature::MALFORMED),
            'two signatures in one header' => array(array('signature' => self::signature('track_id=t1') . ', ' . self::signature('track_id=t1')), WebhookSignature::MALFORMED),
            'signature that is not Base64' => array(array('signature' => str_repeat('*', 43) . '='), WebhookSignature::MALFORMED),
            'a very long signature' => array(array('signature' => str_repeat('A', 100000)), WebhookSignature::MALFORMED),
            'another secret' => array(array('secret' => 'another'), WebhookSignature::MISMATCH),
            'a changed body' => array(array('body' => 'track_id=t2'), WebhookSignature::MISMATCH),
            'a changed address' => array(array('uri' => '/wc-api/supcheckout/?wc_order_id=43'), WebhookSignature::MISMATCH),
            'a changed time' => array(array('timestamp' => (string) (self::NOW + 1)), WebhookSignature::MISMATCH),
            'the address of another shop' => array(array('origins' => array('https://other.example')), WebhookSignature::MISMATCH),
            'no known shop address' => array(array('origins' => array()), WebhookSignature::MISMATCH),
            'another scheme' => array(array('origins' => array('http://merchant.example.com')), WebhookSignature::MISMATCH),
            'no secret' => array(array('secret' => null), WebhookSignature::NOT_CHECKED),
            'blank secret' => array(array('secret' => '  '), WebhookSignature::NOT_CHECKED),
            'body that was not read' => array(array('body' => null), WebhookSignature::NOT_CHECKED),
            'no address' => array(array('uri' => null), WebhookSignature::NOT_CHECKED),
            'absolute request target' => array(array('uri' => 'https://merchant.example.com/x'), WebhookSignature::NOT_CHECKED),
            'another order than the signed one' => array(array('order_id' => 43), WebhookSignature::OTHER_ORDER),
            'no order in the processing' => array(array('order_id' => 0), WebhookSignature::OTHER_ORDER),
        );
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('other_results')]
    public function test_every_other_form_gives_a_result_without_a_warning(array $changes, string $expected): void {
        set_error_handler(static function ($level, $message) {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            self::assertSame($expected, self::verify($changes));
        } finally {
            restore_error_handler();
        }
    }

    public function test_the_window_is_sixty_seconds_in_both_directions(): void {
        foreach (array(-61 => WebhookSignature::EXPIRED, -60 => WebhookSignature::VALID, 0 => WebhookSignature::VALID, 60 => WebhookSignature::VALID, 61 => WebhookSignature::EXPIRED) as $offset => $expected) {
            self::assertSame($expected, self::verify(array('now' => self::NOW + $offset)), 'server clock ' . $offset . ' s');
        }
        self::assertSame(WebhookSignature::MISMATCH, self::verify(array('now' => self::NOW + 61, 'body' => 'x')), 'an old signature that is also wrong is a mismatch');
    }

    public function test_the_signed_address_names_the_processed_order(): void {
        foreach (array(
            '/?wc-api=wc_upayments&wc_order_id=42' => WebhookSignature::VALID,
            '/wc-api/wc_upayments/?wc_order_id=42' => WebhookSignature::VALID,
            '/shop/wc-api/supcheckout/?lang=ar&wc_order_id=42' => WebhookSignature::VALID,
            '/wc-api/supcheckout/' => WebhookSignature::OTHER_ORDER,
            '/wc-api/supcheckout/?wc_order_id[]=42' => WebhookSignature::OTHER_ORDER,
            '/wc-api/supcheckout/?wc_order_id=42x' => WebhookSignature::OTHER_ORDER,
            '/wc-api/supcheckout/?wc_order_id=42&wc_order_id=43' => WebhookSignature::OTHER_ORDER,
        ) as $uri => $expected) {
            self::assertSame($expected, self::verify(array('uri' => $uri, 'signature' => self::signature('track_id=t1', $uri))), $uri);
        }
    }

    public function test_each_known_address_of_the_shop_is_tried(): void {
        self::assertSame(WebhookSignature::VALID, self::verify(array('origins' => array('http://merchant.example.com', 'https://ar.example.com', self::ORIGIN))));
    }

    private static function gateway(string $secret = self::SECRET, bool $sandbox = false, string $api_key = 'merchant-key'): object {
        return new class($secret, $sandbox, $api_key) {
            public $hmacSecret;
            public $apiKey;
            private $sandbox;
            public function __construct($secret, $sandbox, $api_key) {
                $this->hmacSecret = $secret;
                $this->apiKey = $api_key;
                $this->sandbox = $sandbox;
            }
            public function getAPIUrl($route = '') {
                return ($this->sandbox ? 'https://sandboxapi.upayments.com/api/v1/' : 'https://apiv2api.upayments.com/api/v1/') . $route;
            }
        };
    }

    /** @param array<string, mixed> $server */
    private function request(array $server, string $body): void {
        require_once dirname(__DIR__, 2) . '/support/php-input.php';
        \function_exists('home_url') || eval('function home_url($path = "", $scheme = null) { return "https://shop.test" . $path; }
            function site_url($path = "", $scheme = null) { return "https://admin.shop.test/wp" . $path; }');
        $GLOBALS['supcheckout_test_subscription_presentation']['wc'] = new class() {
            public function api_request_url($route) { return ($route === 'wc_upayments' ? 'https://legacy.shop.test' : 'https://api.shop.test:8443') . '/wc-api/' . $route . '/'; }
        };
        $_SERVER = $server + array('REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'attacker.test', 'HTTP_X_FORWARDED_HOST' => 'attacker.test', 'REQUEST_URI' => self::URI);
        \SUPCheckout_Test_Php_Input::set($body);
    }

    /** @return array<string, string> */
    private static function headers(string $body, string $origin, string $uri = self::URI, string $secret = self::SECRET, int $age = 0): array {
        $at = time() - $age;
        return array('HTTP_X_TIMESTAMP' => (string) $at, 'HTTP_X_SIGNATURE' => self::signature($body, $uri, $at, $secret, $origin));
    }

    private static function check(object $gateway): string {
        try {
            return WebhookSignature::check_request($gateway, 42);
        } finally {
            \SUPCheckout_Test_Php_Input::restore();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_signed_request_is_checked_against_the_configured_addresses_and_the_raw_body(): void {
        $body = "trn_udf=a+b%20c&track_id=t1&note=عربي";
        $this->request(self::headers($body, 'https://shop.test'), $body);
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
        self::assertSame(1, \SUPCheckout_Test_Php_Input::$opened, 'the body is read once');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_wordpress_address_counts_when_it_differs_from_the_site_address(): void {
        $this->request(self::headers('a=1', 'https://admin.shop.test'), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_callback_address_of_woocommerce_counts_on_both_routes(): void {
        $this->request(self::headers('a=1', 'https://api.shop.test:8443'), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
        $this->request(self::headers('a=1', 'https://legacy.shop.test'), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
    }

    /** A plugin can filter home_url() and site_url(), for example per language. The saved addresses still count. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_saved_addresses_count_next_to_the_filtered_ones(): void {
        \update_option('home', 'https://saved-home.test');
        \update_option('siteurl', 'https://saved-site.test/wp');
        foreach (array('https://saved-home.test', 'https://saved-site.test') as $origin) {
            $this->request(self::headers('a=1', $origin), 'a=1');
            self::assertSame(WebhookSignature::VALID, self::check(self::gateway()), $origin);
        }
    }

    /** At most 50 addresses are tried; the shop's own ones come first. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_long_list_of_language_domains_is_cut(): void {
        $domains = array();
        for ($i = 0; $i < 60; $i++) {
            $domains[] = 'l' . $i . '.shop.test';
        }
        \update_option('icl_sitepress_settings', array('language_negotiation_type' => 2, 'language_domains' => $domains));
        foreach (array('l0' => WebhookSignature::VALID, 'l45' => WebhookSignature::VALID, 'l46' => WebhookSignature::MISMATCH) as $name => $expected) {
            $this->request(self::headers('a=1', 'https://' . $name . '.shop.test'), 'a=1');
            self::assertSame($expected, self::check(self::gateway()), $name);
        }
    }

    /** Checked on the raw length: the WordPress cleaning functions are slow on a long, hostile value. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_long_headers_and_addresses_are_refused_before_they_are_cleaned(): void {
        $headers = self::headers('a=1', 'https://shop.test');
        $this->request(array('HTTP_X_SIGNATURE' => $headers['HTTP_X_SIGNATURE'] . str_repeat(' ', 57)) + $headers, 'a=1');
        self::assertSame(WebhookSignature::MALFORMED, self::check(self::gateway()), '101 bytes, valid once cleaned');
        $this->request(array('HTTP_X_SIGNATURE' => $headers['HTTP_X_SIGNATURE'] . str_repeat(' ', 56)) + $headers, 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()), '100 bytes');
        $this->request(array('HTTP_X_TIMESTAMP' => $headers['HTTP_X_TIMESTAMP'] . str_repeat(' ', 91)) + $headers, 'a=1');
        self::assertSame(WebhookSignature::MALFORMED, self::check(self::gateway()), 'the time');

        foreach (array(4096 => WebhookSignature::VALID, 4097 => WebhookSignature::NOT_CHECKED) as $length => $expected) {
            $uri = self::URI . '&x=' . str_repeat('a', $length - strlen(self::URI) - 3);
            $this->request(array('REQUEST_URI' => $uri) + self::headers('a=1', 'https://shop.test', $uri), 'a=1');
            self::assertSame($expected, self::check(self::gateway()), 'an address of ' . $length . ' bytes');
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_language_domain_of_wpml_counts(): void {
        \update_option('icl_sitepress_settings', array('language_negotiation_type' => 2, 'language_domains' => array('ar' => 'ar.shop.test', 'fr' => array('broken'))));
        $this->request(self::headers('a=1', 'https://ar.shop.test'), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
    }

    /** WPML keeps the domains it no longer uses when a store changes to language folders. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_language_domain_wpml_no_longer_uses_does_not_count(): void {
        \update_option('icl_sitepress_settings', array('language_negotiation_type' => 1, 'language_domains' => array('ar' => 'ar.shop.test')));
        $this->request(self::headers('a=1', 'https://ar.shop.test'), 'a=1');
        self::assertSame(WebhookSignature::MISMATCH, self::check(self::gateway()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_request_host_is_never_trusted(): void {
        $this->request(self::headers('a=1', 'https://attacker.test'), 'a=1');
        self::assertSame(WebhookSignature::MISMATCH, self::check(self::gateway()));
    }

    /** WordPress adds slashes to $_SERVER (wp_magic_quotes()). */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_address_is_read_without_the_slashes_of_wordpress(): void {
        $uri = "/wc-api/supcheckout/?note=o'k&wc_order_id=42";
        $this->request(array('REQUEST_URI' => addslashes($uri)) + self::headers('a=1', 'https://shop.test', $uri), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_unsigned_request_reads_no_body_and_no_option(): void {
        $this->request(array(), 'a=1');
        self::assertSame(WebhookSignature::UNSIGNED, self::check(self::gateway()));
        self::assertSame(0, \SUPCheckout_Test_Php_Input::$opened);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_only_a_post_request_is_checked(): void {
        $this->request(array('REQUEST_METHOD' => 'GET') + self::headers('', 'https://shop.test'), '');
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check(self::gateway()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_body_over_the_limit_is_not_checked_and_not_read_to_its_end(): void {
        $body = str_repeat('a', 5000000);
        $this->request(self::headers($body, 'https://shop.test'), $body);
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check(self::gateway()));
        self::assertLessThan(200000, \SUPCheckout_Test_Php_Input::$read);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_secret_is_the_one_that_signs_requests(): void {
        $this->request(self::headers('a=1', 'https://shop.test', self::URI, SigningSecret::PUBLIC_SANDBOX_SECRET), 'a=1');
        self::assertSame(WebhookSignature::VALID, self::check(self::gateway('', true, SigningSecret::PUBLIC_SANDBOX_API_KEYS[0])), 'the public sandbox secret in test mode');
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check(self::gateway('', false, SigningSecret::PUBLIC_SANDBOX_API_KEYS[0])), 'never in live mode');
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check(self::gateway('')), 'no secret');
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check(new \stdClass()), 'no usable gateway');
    }

    /** Another plugin's filter on home_url() can throw; the notification still has to be processed. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_failure_while_checking_is_a_result_not_an_exception(): void {
        $this->request(self::headers('a=1', 'https://shop.test'), 'a=1');
        $gateway = new class() {
            public $hmacSecret = 's';
            public $apiKey = 'k';
            public function getAPIUrl($route = '') { throw new \RuntimeException('broken'); }
        };
        self::assertSame(WebhookSignature::NOT_CHECKED, self::check($gateway));
    }
}
