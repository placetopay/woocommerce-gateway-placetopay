<?php

/**
 * Runs the scenarios of VERIFICATION.md against a local WordPress + WooCommerce store, paying on the
 * checkout page of the payment service test environment with the credentials configured in the store.
 *
 * php tests/e2e/runner/run.php --wp-path=/path/to/wordpress [--gateway=placetopay-colombia]
 *     [--only=approved_on_return,rejected_then_retry] [--headed]
 *
 * The other gateway settings of the store are restored when the run ends.
 */

use E2E\Browser;
use E2E\Scenarios;
use E2E\Store;

$options = getopt('', ['wp-path:', 'gateway::', 'only::', 'headed']);
$headed = isset($options['headed']);
$wpPath = rtrim((string) ($options['wp-path'] ?? getenv('E2E_WP_PATH')), '/');
$gatewayId = (string) ($options['gateway'] ?? getenv('E2E_GATEWAY') ?: 'placetopay-colombia');
$only = array_filter(explode(',', (string) ($options['only'] ?? '')));
$e2eDir = dirname(__DIR__);
$stateDir = "{$e2eDir}/.state";
$screenshotsDir = "{$stateDir}/screenshots";

if ($wpPath === '' || !is_file("{$wpPath}/wp-load.php")) {
    fwrite(STDERR, "Pass --wp-path with the WordPress directory of the local store (or E2E_WP_PATH).\n");
    exit(2);
}

if (!is_dir($screenshotsDir)) {
    mkdir($screenshotsDir, 0777, true);
}

if (!getenv('NODE_PATH')) {
    putenv('NODE_PATH=' . trim((string) shell_exec('npm root -g')));
}

require __DIR__ . '/Browser.php';
require __DIR__ . '/Store.php';
require __DIR__ . '/Scenarios.php';

define('WP_USE_THEMES', false);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require "{$wpPath}/wp-load.php";

$store = new Store($gatewayId, $stateDir);
$store->gateway();
$store->backupSettings();
$store->disableComingSoon();

register_shutdown_function(function () use ($store) {
    $store->restoreSettings();
});

// The credentials and the environment are the ones configured in the store.
$settings = [
    'enabled' => 'yes',
    'allow_partial_payments' => 'yes',
    'allow_to_pay_with_pending_orders' => 'yes',
    'minimum_amount' => '',
    'maximum_amount' => '',
    'redirect_page_id' => 'default',
    'use_lightbox' => 'no',
    'skip_result' => 'no',
];

$scenarioSettings = [
    'pending_orders_blocked' => ['allow_to_pay_with_pending_orders' => 'no'],
    'maximum_amount_blocked' => ['maximum_amount' => (string) (Store::PRODUCT_PRICE - 1)],
    'approved_return_to_my_orders' => ['redirect_page_id' => 'my-orders'],
];

$cards = json_decode((string) file_get_contents("{$e2eDir}/cards.json"), true) ?: [];
$browser = new Browser(home_url(), $screenshotsDir, $cards, $headed);
$scenarios = new Scenarios($store, $browser);

foreach ($scenarios->all() as $name => $scenario) {
    if ($only !== [] && !in_array($name, $only, true)) {
        continue;
    }

    echo "Running {$name}...\n";
    $scenarios->run($name, $scenario, array_merge($settings, $scenarioSettings[$name] ?? []));
}

$browser->close();
$results = $scenarios->results();
$count = function (string $result) use ($results): int {
    return count(array_filter($results, function ($item) use ($result) {
        return $item['result'] === $result;
    }));
};

$report = [
    'date' => date('c'),
    'store' => home_url(),
    'wordpress' => get_bloginfo('version'),
    'woocommerce' => WC_VERSION,
    'php' => PHP_VERSION,
    'hpos' => get_option('woocommerce_custom_orders_table_enabled') === 'yes',
    'gateway' => $gatewayId,
    'plugin_version' => $store->pluginVersion(),
    'passed' => $count('PASS'),
    'failed' => $count('FAIL'),
    'skipped' => $count('SKIP'),
    'results' => $results,
];

file_put_contents("{$stateDir}/report.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

echo "\nStore {$report['store']} - WordPress {$report['wordpress']}, WooCommerce {$report['woocommerce']}, "
    . 'HPOS ' . ($report['hpos'] ? 'on' : 'off') . ", plugin {$report['plugin_version']}\n\n";

$scenario = null;

foreach ($results as $result) {
    if ($result['scenario'] !== $scenario) {
        $scenario = $result['scenario'];
        echo "{$scenario}\n";
    }

    echo "  {$result['result']}  {$result['check']}" . ($result['detail'] !== '' ? "\n        {$result['detail']}" : '') . "\n";
}

echo "\n{$report['passed']} passed, {$report['failed']} failed, {$report['skipped']} skipped."
    . " Report: tests/e2e/.state/report.json, screenshots: tests/e2e/.state/screenshots/\n";

exit($report['failed'] === 0 ? 0 : 1);
