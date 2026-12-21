<?php
/**
 * Reset CycleClaim journal schema for concurrency certification.
 */

require_once dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/Subscription/Cron/CycleClaim.php';

use Simplixi\SUPCheckout\Subscription\Cron\CycleClaim;

$table = CycleClaim::table_name();
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- disposable certification database only
$wpdb->query("DROP TABLE IF EXISTS {$table}");
// The schema option under the name(s) this store writes (WordPress.org readiness B3).
foreach (\Simplixi\SUPCheckout\Takeover\Keys::write_keys(CycleClaim::OPTION_KEY) as $option_name) {
    delete_option($option_name);
}

if (!CycleClaim::maybe_install()) {
    throw new RuntimeException('FAIL: CycleClaim schema reset install failed');
}
if (!CycleClaim::schema_ready()) {
    throw new RuntimeException('FAIL: CycleClaim schema reset not ready');
}

echo "PASS: CycleClaim schema reset ready\n";
