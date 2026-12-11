<?php

declare(strict_types=1);

// ==========================================
// STICKERHAVEN TAX DIAGNOSTIC
// Administrator access only.
// ==========================================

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

$taxRoot = $root . '/.stickerhaven-private/tax';

$checks = [];

$stage = 'Initialization';

try {

    // ======================================
    // 01. VERIFY REQUIRED FILES
    // ======================================

    $stage = 'Required files';

    $checks['databaseExists'] = is_file(
        $taxRoot . '/data/wisconsin-tax.sqlite'
    );

    $checks['databaseReadable'] = is_readable(
        $taxRoot . '/data/wisconsin-tax.sqlite'
    );

    $checks['stateRulesReadable'] = is_readable(
        $taxRoot . '/state-rules.json'
    );

    // ======================================
    // 02. LOAD PICKUP CONFIGURATION
    // ======================================

    $stage = 'Pickup configuration';

    $config = require $root
        . '/stickerhaven-secrets/square-production.php';

    $street = $config['pickup_street'] ?? '';

    $zip = $config['pickup_zip'] ?? '';

    $checks['pickupStreetConfigured'] =
        $street !== '';

    $checks['pickupZipConfigured'] =
        preg_match('/^\d{5}$/D', $zip) === 1;

    // ======================================
    // 03. LOAD TAX ENGINE
    // ======================================

    $stage = 'Loading tax engine';

    require_once $taxRoot . '/lookup-address.php';

    $checks['taxEngineLoaded'] = true;

    // ======================================
    // 04. TEST DATABASE CONNECTION
    // ======================================

    $stage = 'Opening SQLite database';

    $db = openTaxDatabase();

    $checks['databaseConnected'] = true;

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('America/Chicago')
    ))->format('Ymd');

    $checks['lookupDate'] = $date;

    // ======================================
    // 05. CHECK EFFECTIVE BOUNDARY RECORDS
    // ======================================

    $stage = 'Checking boundary records';

    $statement = $db->prepare(
        "SELECT COUNT(*)
         FROM tax_boundaries
         WHERE c1 = 'A'
           AND c16 = :zip
           AND c2 <= :date
           AND c3 >= :date"
    );

    $statement->execute([
        ':zip' => $zip,
        ':date' => $date
    ]);

    $checks['activeZipBoundaryRecords'] =
        (int) $statement->fetchColumn();

    // ======================================
    // 06. LOOK UP ACTUAL PICKUP JURISDICTION
    // ======================================

    $stage = 'Wisconsin address lookup';

    $jurisdiction = lookupWisconsinAddress(
        $street,
        $zip
    );

    $checks['addressLookupSuccessful'] = true;

    $checks['lookupMethod'] =
        $jurisdiction['lookupMethod'];

    $checks['specialTaxReviewRequired'] =
        $jurisdiction['specialTaxReviewRequired'];

    $checks['verifiedTaxRatePercent'] =
        $jurisdiction['totalRatePercent'];

    if (
        $jurisdiction['lookupMethod'] !== 'street_address' ||
        $jurisdiction['specialTaxReviewRequired']
    ) {
        throw new RuntimeException(
            'Tax jurisdiction requires review.'
        );
    }

    // ======================================
    // 07. CALCULATE EXAMPLE PICKUP ORDER
    // ======================================

    $stage = 'Sales tax calculation';

    $tax = calculateTax(
        'WI',
        499,
        0,
        $jurisdiction['totalRateBps']
    );

    $checks['taxCalculationSuccessful'] = true;

    $checks['taxCollectionEnabled'] =
        $tax['collectTax'];

    $checks['merchandiseCents'] =
        $tax['subtotalCents'];

    $checks['shippingCents'] =
        $tax['shippingCents'];

    $checks['taxCents'] =
        $tax['taxCents'];

    $checks['totalCents'] =
        $tax['totalCents'];

    json_response(200, [
        'ok' => true,
        'checks' => $checks
    ]);

} catch (Throwable $e) {

    $message = $e->getMessage();

    // Remove potentially sensitive address
    // and server path information.

    foreach ([$street ?? '', $zip ?? '', $root] as $privateValue) {

        if ($privateValue !== '') {
            $message = str_replace(
                $privateValue,
                '[REDACTED]',
                $message
            );
        }
    }

    json_response(500, [
        'ok' => false,
        'failedStage' => $stage,
        'checks' => $checks,
        'errorType' => get_class($e),
        'error' => $message,
        'errorFile' => basename($e->getFile()),
        'errorLine' => $e->getLine()
    ]);
}