<?php

ini_set('display_errors', '0');

require_once __DIR__ . '/_core.php';

api_session();

if (empty($_SESSION['admin'])) {
    json_response(401, [
        'ok' => false,
        'error' => 'Studio authorization required.'
    ]);
}

header('Cache-Control: no-store, private');

$root = dirname(__DIR__, 2);

$checks = [];

try {

    $file = $root
        . '/stickerhaven-secrets/square-production.php';

    $checks['configurationExists'] = is_file($file);

    $checks['configurationReadable'] = is_readable($file);

    if (!is_readable($file)) {
        throw new RuntimeException(
            'Production configuration unavailable.'
        );
    }

    $config = require $file;

    $checks['configurationLoaded'] = is_array($config);

    foreach ([
        'application_id',
        'access_token',
        'location_id',
        'webhook_signature_key'
    ] as $key) {

        $value = $config[$key] ?? '';

        $checks[$key . '_configured'] =
            is_string($value)
            && trim($value) !== ''
            && !str_starts_with($value, 'PASTE_')
            && !str_starts_with($value, 'https://');
    }

    $checks['productionEnvironment'] =
        ($config['environment'] ?? '') === 'production';

    $checks['publicCheckoutEnabled'] =
        ($config['enabled'] ?? false) === true;

    $checks['adminTestingEnabled'] =
        ($config['admin_test_enabled'] ?? false) === true;

    $checks['pickupEnabled'] =
        ($config['pickup_enabled'] ?? false) === true;

    $checks['pickupStreetConfigured'] =
        !empty($config['pickup_street']);

    $checks['pickupZipConfigured'] =
        preg_match(
            '/^\d{5}$/D',
            $config['pickup_zip'] ?? ''
        ) === 1;

    $checks['webhookURLCorrect'] =
        ($config['webhook_url'] ?? '') ===
        'https://sticker-haven.com/api/square-live-webhook.php';

    $checks['currencyCorrect'] =
        ($config['currency'] ?? '') === 'USD';

    $private = $root . '/.stickerhaven-private';

    require_once $private . '/calculate-shipping.php';

    $checks['shippingCalculatorLoaded'] = true;

    $settings = shShippingSettings();

    $checks['studioPickupEnabled'] =
        ($settings['pickupEnabled'] ?? false) === true;

    require_once $private . '/tax/lookup-address.php';

    $checks['taxLookupLoaded'] =
        function_exists('lookupWisconsinAddress');

    $checks['taxCalculatorLoaded'] =
        function_exists('calculateTax');

    $checks['orderDirectoryWritable'] =
        is_writable($private . '/square-live-orders');

    $checks['curlAvailable'] =
        function_exists('curl_init');

    $checks['sqliteAvailable'] =
        extension_loaded('pdo_sqlite');

    json_response(200, [
        'ok' => true,
        'checks' => $checks
    ]);

} catch (Throwable $e) {

    json_response(500, [
        'ok' => false,
        'checks' => $checks,
        'errorType' => get_class($e),
        'errorLine' => $e->getLine(),
        'errorFile' => basename($e->getFile())
    ]);
}