<?php
/**
 * Permanent WordPress.org submission-readiness contract for SUPCheckout.
 */

$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;

function wporg_assert($condition, $label) {
    global $pass, $fail;
    if ($condition) {
        ++$pass;
        echo "PASS: {$label}\n";
        return;
    }
    ++$fail;
    echo "FAIL: {$label}\n";
}

function wporg_read($root, $relative) {
    $value = @file_get_contents($root . '/' . $relative);
    wporg_assert(is_string($value) && $value !== '', 'submission control file exists: ' . $relative);
    return is_string($value) ? $value : '';
}

$readme = wporg_read($root, 'readme.txt');
$plugin = wporg_read($root, 'supcheckout.php');
$identity = wporg_read($root, 'src/Release/Identity.php');
$build = wporg_read($root, 'scripts/build-release.sh');
$verify = wporg_read($root, 'scripts/verify-release.sh');
$distignore = wporg_read($root, '.distignore');
$release_workflow = wporg_read($root, '.github/workflows/release-artifact.yml');
$submission_workflow = wporg_read($root, '.github/workflows/wordpress-org-submission-check.yml');

$version = '';
if (preg_match("/public const VERSION = '([^']+)';/", $identity, $matches) === 1) {
    $version = $matches[1];
}
wporg_assert($version !== '', 'submission harness reads canonical release version');

wporg_assert(strpos($readme, '=== SUPCheckout for UPayments ===') !== false, 'WordPress.org readme uses canonical human-facing product name');
wporg_assert(strlen($readme) > 0 && strlen($readme) < 10000, 'WordPress.org readme remains below 10 KB directory guidance');
wporg_assert($version !== '' && strpos($readme, 'Stable tag: ' . $version) !== false, 'readme Stable Tag matches canonical release version');
wporg_assert(strpos($readme, 'Requires at least: 6.9') !== false, 'readme preserves verified WordPress floor');
wporg_assert(strpos($readme, 'Tested up to: 7.2') !== false, 'readme preserves verified WordPress ceiling');
wporg_assert(strpos($readme, 'Requires PHP: 7.4') !== false, 'readme preserves verified PHP floor');
wporg_assert(strpos($readme, 'License: MIT') !== false, 'readme declares repository license consistently');
wporg_assert(strpos($readme, 'https://upayments.com/en/terms-of-service') !== false, 'readme documents external service terms');
wporg_assert(strpos($readme, 'developed and maintained by Simplix Innovations') !== false, 'readme identifies the plugin maintainer');
wporg_assert(
    strpos($readme, 'UPayments is the external payment provider') !== false
    && strpos($readme, 'names and trademarks remain the property of their respective owners') !== false,
    'readme clearly separates plugin maintenance from provider ownership'
);
wporg_assert(strpos($readme, 'Stable tag: trunk') === false, 'new-plugin readme never uses trunk as stable tag');
wporg_assert(
    strpos($readme, '== Source code and build ==') !== false
        && strpos($readme, 'https://github.com/SimplixInnovations/supcheckout') !== false
        && strpos($readme, 'npm ci --ignore-scripts && npm run build') !== false,
    'readme links the human-readable source and documents the admin build (guideline 4)'
);
$nvmrc = trim(wporg_read($root, '.nvmrc'));
$npmrc = wporg_read($root, '.npmrc');
$package_json = json_decode(wporg_read($root, 'package.json'), true);
$pinned_npm = is_array($package_json) && isset($package_json['engines']['npm']) && is_string($package_json['engines']['npm'])
    ? $package_json['engines']['npm']
    : '';
wporg_assert(
    $nvmrc !== ''
        && $pinned_npm !== ''
        && preg_match('/^engine-strict=true$/m', $npmrc) === 1
        && strpos($readme, 'Node.js ' . $nvmrc . ' and npm ' . $pinned_npm) !== false
        && strpos($readme, '`engine-strict`') !== false,
    'readme states the pinned Node.js/npm toolchain (.nvmrc, package.json engines) enforced by engine-strict'
);
wporg_assert(stripos($readme, 'guaranteed PCI') === false && stripos($readme, 'PCI compliant plugin') === false, 'readme makes no plugin-level PCI compliance guarantee');

// S4: Contributors names the owner's WordPress.org username.
wporg_assert(preg_match('/^Contributors: simplixinnovations$/m', $readme) === 1, 'readme Contributors is the owner\'s WordPress.org username (S4)');
// S9: a merchant-facing product page, not a certification ledger.
foreach (array('== Description ==', '== Installation ==', '== Frequently Asked Questions ==', '== External services ==', '== Credits ==', '== Changelog ==') as $section) {
    wporg_assert(strpos($readme, $section) !== false, 'readme has the section ' . $section . ' (S9)');
}
foreach (array('Deterministic', 'certification', 'Plugin Check', 'release-engineering', 'harness', 'Canonical package') as $ledger_word) {
    wporg_assert(stripos($readme, $ledger_word) === false, 'readme reads as a product page, not an engineering ledger: no "' . $ledger_word . '" (S9)');
}
wporg_assert(preg_match('/= 0\.1\.0 =\s*\n\* Initial release\./', $readme) === 1, 'readme changelog starts at 0.1.0 with "Initial release." (S9)');
wporg_assert(stripos($readme, 'Secret Key (HMAC)') !== false, 'readme installation names the Secret Key (HMAC) step');
wporg_assert(stripos($readme, 'uninstall') !== false && stripos($readme, 'keeps') !== false, 'readme FAQ says uninstall keeps settings and order data (S9, N6)');
// B2: the External services section names both hosts, signing, the data per call and when.
$external = '';
if (preg_match('/== External services ==(.*?)(?:\n== |\z)/s', $readme, $external_match) === 1) {
    $external = $external_match[1];
}
wporg_assert($external !== '', 'readme has an External services section body (B2)');
foreach (array(
    'https://apiv2api.upayments.com/api/v1/' => 'the live host',
    'https://sandboxapi.upayments.com/api/v1/' => 'the sandbox host',
    'HMAC' => 'that requests are signed with the Secret Key (HMAC)',
    'check-payment-button-status' => 'the payment-method check',
    'charge' => 'the payment creation call',
    'create-customer-unique-token' => 'the customer token call',
    'retrieve-customer-cards' => 'the saved-card listing',
    'get-payment-status' => 'the payment status check',
    'auto-deduct' => 'the paused renewal charge call',
    'https://upayments.com/en/terms-of-service' => 'the provider terms',
    'privacy' => 'where the provider\'s privacy terms are',
) as $needle => $what) {
    wporg_assert(stripos($external, $needle) !== false, 'External services names ' . $what . ' (B2)');
}
// Every route the code sends to is named, and every host the code uses is named.
$routes_in_code = array();
foreach (array('src/Gateway/Gateway.php', 'src/Payment/CheckoutOrchestrator.php', 'src/Payment/StatusVerifier.php', 'src/Subscription/Cron/Scheduler.php', 'src/Provider/EndpointResolver.php') as $egress_file) {
    $egress = wporg_read($root, $egress_file);
    preg_match_all("/(?:execute_upayments_request|execute_request|getAPIUrl)\(\s*'([a-z-]+)/", $egress, $route_matches);
    preg_match_all("/const [A-Z_]+ = '([a-z]+(?:-[a-z]+)+)';/", $egress, $const_matches);
    $routes_in_code = array_merge($routes_in_code, $route_matches[1], $const_matches[1]);
}
$routes_in_code = array_values(array_unique($routes_in_code));
sort($routes_in_code);
wporg_assert(count($routes_in_code) >= 6, 'harness found the provider routes in the code: ' . implode(', ', $routes_in_code));
foreach ($routes_in_code as $route) {
    wporg_assert(strpos($external, $route) !== false, 'External services names the provider route the code calls: ' . $route);
}
$resolver = wporg_read($root, 'src/Provider/EndpointResolver.php');
preg_match_all("/_BASE = '([^']+)';/", $resolver, $base_matches);
wporg_assert(count($base_matches[1]) === 2, 'harness reads both provider hosts from EndpointResolver');
foreach ($base_matches[1] as $base) {
    wporg_assert(strpos($external, $base) !== false, 'External services names the host the code uses: ' . $base);
}
// B4: upstream attribution.
wporg_assert(strpos($readme, '== Credits ==') !== false && strpos($readme, 'https://github.com/upaymentskwt/woocommerce') !== false && strpos($readme, 'not affiliated with or endorsed by UPayments') !== false, 'readme Credits names the upstream MIT plugin and the non-affiliation (B4)');
$license = wporg_read($root, 'LICENSE');
wporg_assert(strpos($license, 'Copyright (c) 2026 Simplix Innovations') !== false, 'LICENSE keeps the Simplix Innovations notice');
wporg_assert(
    strpos($license, 'Portions derived from the UPayments WooCommerce plugin (https://github.com/upaymentskwt/woocommerce), Copyright (c) 2023 UPayments Company, licensed under the MIT License') !== false
        && substr_count($license, 'Permission is hereby granted, free of charge') === 2,
    'LICENSE carries the upstream MIT copyright and permission notice (B4)'
);
// S5: request input is sanitized (or only compared) before use; no shipped file silences the
// sanitization sniffs, which the directory's scanner does not accept as "validated later".
$s5_offenders = array();
$s5_iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
$s5_files = array($root . '/supcheckout.php', $root . '/uninstall.php');
foreach ($s5_iterator as $s5_file) {
    if ($s5_file->isFile() && strtolower($s5_file->getExtension()) === 'php') {
        $s5_files[] = $s5_file->getPathname();
    }
}
foreach (glob($root . '/templates/*.php') ?: array() as $s5_template) {
    $s5_files[] = $s5_template;
}
foreach ($s5_files as $s5_path) {
    $s5_source = (string) file_get_contents($s5_path);
    if (preg_match('/ValidatedSanitizedInput\.(?:InputNotSanitized|MissingUnslash)/', $s5_source) === 1) {
        $s5_offenders[] = str_replace('\\', '/', substr($s5_path, strlen($root) + 1));
    }
}
wporg_assert($s5_offenders === array(), 'no shipped file ignores InputNotSanitized or MissingUnslash (S5): ' . implode(', ', $s5_offenders));
// S10: fixed-shape SQL is prepared inline (%i for identifiers), so nothing needs a
// PreparedSQL.NotPrepared annotation except a dynamic placeholder list, which carries the
// one-line "every value is bound" note, and the ids() cursor helper prepared by its callers.
$s10_unexplained = array();
foreach ($s5_files as $s10_path) {
    $s10_lines = preg_split('/\R/', (string) file_get_contents($s10_path));
    foreach ($s10_lines as $s10_index => $s10_line) {
        if (strpos($s10_line, 'PreparedSQL.NotPrepared') === false) {
            continue;
        }
        $s10_previous = $s10_index > 0 ? trim($s10_lines[$s10_index - 1]) : '';
        $s10_helper = strpos($s10_line, 'Prepared by the caller') !== false;
        if ($s10_previous !== '// Placeholders only; every value is bound.' && !$s10_helper) {
            $s10_unexplained[] = str_replace('\\', '/', substr($s10_path, strlen($root) + 1)) . ':' . ($s10_index + 1);
        }
    }
}
wporg_assert($s10_unexplained === array(), 'every PreparedSQL.NotPrepared annotation is a bound dynamic placeholder list (S10): ' . implode(', ', array_slice($s10_unexplained, 0, 8)));
// S11: REST error messages an administrator reads are translatable: no Responses::error() or
// WP_Error in src/Rest carries a bare English literal or the untranslated MESSAGE_ constant,
// and the official-plugin-active refusal of the switch is translatable.
$s11_bare = array();
foreach (glob($root . '/src/Rest/*.php') ?: array() as $s11_path) {
    $s11_source = (string) file_get_contents($s11_path);
    $s11_pattern = '/(?:Responses::error\(\s*\'[^\']*\',\s*(?:\'|"|self::MESSAGE_|\$running \?)|new \\\\WP_Error\(\s*\'[^\']*\',\s*\')/';
    if (preg_match_all($s11_pattern, $s11_source, $s11_matches, PREG_OFFSET_CAPTURE) > 0) {
        foreach ($s11_matches[0] as $s11_match) {
            $s11_bare[] = basename($s11_path) . ':' . (substr_count(substr($s11_source, 0, $s11_match[1]), "\n") + 1);
        }
    }
}
wporg_assert($s11_bare === array(), 'REST error messages are wrapped in __() with the supcheckout text domain (S11): ' . implode(', ', $s11_bare));
$s11_onboarding = (string) file_get_contents($root . '/src/Takeover/Onboarding/Onboarding.php');
wporg_assert(
    substr_count($s11_onboarding, "is active; the copy is verified but the store was not switched.") === 1
        && preg_match("/__\(\s*'the official UPayments plugin \(%s\) is active; the copy is verified but the store was not switched\./", $s11_onboarding) === 1
        && preg_match("/__\(\s*'Deactivate the plugin named/", $s11_onboarding) === 1,
    'the official-plugin-active refusal of the switch and rollback is translatable (S11)'
);
// S3: WordPress resolves the WooCommerce dependency itself (6.5+).
wporg_assert(preg_match('/^ \* Requires Plugins: woocommerce$/m', $plugin) === 1, 'plugin header declares Requires Plugins: woocommerce (S3)');

wporg_assert(strpos($plugin, 'Plugin Name: SUPCheckout for UPayments') !== false, 'plugin header uses canonical product name');
wporg_assert(
    preg_match('/^[ \t\/*#@]*Tested up to:/mi', $plugin) === 0,
    'plugin header leaves Tested up to to readme.txt (Plugin Check plugin_header_tested_up_to_not_allowed)'
);
wporg_assert(strpos($distignore, '/NOTICE.md') !== false, 'WordPress.org package excludes source-only NOTICE markdown');
wporg_assert(strpos($distignore, '/assets/screenshots/') !== false, 'installable package excludes WordPress.org screenshot source material');
wporg_assert(strpos($plugin, 'Text Domain: supcheckout') !== false, 'plugin header uses canonical WordPress.org text domain');
wporg_assert(strpos($build, 'SLUG="supcheckout"') !== false, 'release builder emits canonical WordPress.org slug');
wporg_assert(strpos($verify, 'slug = "supcheckout"') !== false, 'release verifier requires canonical WordPress.org slug');
wporg_assert(strpos($release_workflow, "-name 'supcheckout-*.zip'") !== false, 'release workflow produces canonical submission ZIP');

wporg_assert(
    strpos($submission_workflow, 'WordPress/plugin-check-action@10857da14b6c2246d15402b3e69f777edcf8c12e') !== false
        && strpos($submission_workflow, 'build-dir: ${{ runner.temp }}/plugin-check/supcheckout') !== false
        && strpos($submission_workflow, 'slug: supcheckout') !== false
        && strpos($submission_workflow, 'categories: plugin_repo') !== false
        && strpos($submission_workflow, 'strict: true') !== false,
    'official Plugin Check runs on unpacked canonical package with immutable action pin'
);
$plugin_check_at = strpos($submission_workflow, 'WordPress/plugin-check-action@');
$cooldown_at = strpos($submission_workflow, 'npm_config_before=');
wporg_assert(
    false !== $cooldown_at
        && false !== $plugin_check_at
        && $cooldown_at < $plugin_check_at
        && strpos($submission_workflow, "date -u -d '14 days ago'") !== false,
    'Plugin Check installs its unpinned wp-env toolchain under the 14-day npm dependency cooldown'
);
wporg_assert(
    strpos($submission_workflow, 'bash scripts/build-release.sh submission-output') !== false
        && strpos($submission_workflow, 'bash scripts/verify-release.sh "$ZIP"') !== false,
    'submission gate consumes deterministic verified release artifact'
);
wporg_assert(
    strpos($submission_workflow, "simplixpay-upayments-*.zip") === false
        && strpos($submission_workflow, "sucheckout-upayments-*.zip") === false,
    'submission workflow contains no retired release ZIP slug'
);

echo "\nWordPress.org Submission Readiness: {$pass} PASS / {$fail} FAIL\n";
echo 'HARNESS-COMPLETE: ' . basename(__FILE__) . "\n";
exit($fail === 0 ? 0 : 1);
