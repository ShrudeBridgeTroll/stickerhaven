<?php

declare(strict_types=1);

require_once __DIR__ . '/calculate-tax.php';

// ==========================================
// StickerHaven Wisconsin Address Lookup
// ==========================================

function openTaxDatabase(): PDO
{
    $path = __DIR__ . '/data/wisconsin-tax.sqlite';

    if (!is_readable($path)) {
        throw new RuntimeException(
            'Wisconsin tax database unavailable.'
        );
    }

    return new PDO(
        'sqlite:' . $path,
        null,
        null,
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC,

            PDO::SQLITE_ATTR_OPEN_FLAGS =>
                PDO::SQLITE_OPEN_READONLY
        ]
    );
}

// Normalize street address abbreviations.

function normalizeTaxStreet(string $street): string
{
    $street = strtoupper(trim($street));

    $street = str_replace('.', '', $street);

    $street = preg_replace('/\s+/', ' ', $street);

    $words = [
        'NORTH' => 'N',
        'SOUTH' => 'S',
        'EAST' => 'E',
        'WEST' => 'W',
        'NORTHEAST' => 'NE',
        'NORTHWEST' => 'NW',
        'SOUTHEAST' => 'SE',
        'SOUTHWEST' => 'SW',
        'STREET' => 'ST',
        'AVENUE' => 'AVE',
        'ROAD' => 'RD',
        'DRIVE' => 'DR',
        'LANE' => 'LN',
        'COURT' => 'CT',
        'BOULEVARD' => 'BLVD',
        'PLACE' => 'PL',
        'CIRCLE' => 'CIR',
        'TERRACE' => 'TER',
        'HIGHWAY' => 'HWY',
        'PARKWAY' => 'PKWY',
        'TRAIL' => 'TRL'
    ];

    $parts = explode(' ', $street);

    foreach ($parts as &$part) {
        $part = $words[$part] ?? $part;
    }

    unset($part);

    return implode(' ', $parts);
}

// Retrieve the effective rate for a jurisdiction.

function getJurisdictionRate(
    PDO $db,
    string $type,
    string $code,
    string $date
): int {

    if ($code === '') {
        throw new RuntimeException(
            'Missing jurisdiction code.'
        );
    }

    $statement = $db->prepare(
        "SELECT DISTINCT c4
         FROM tax_rates
         WHERE c1 = '55'
           AND c2 = :type
           AND c3 = :code
           AND c8 <= :date
           AND c9 >= :date"
    );

    $statement->execute([
        ':type' => $type,
        ':code' => $code,
        ':date' => $date
    ]);

    $rates = $statement->fetchAll(PDO::FETCH_COLUMN);

    if (count($rates) !== 1 || !is_numeric($rates[0])) {
        throw new RuntimeException(
            "Missing or conflicting tax rate: $type/$code"
        );
    }

    $rate = (float) $rates[0];

    if ($rate < 0 || $rate > 1) {
        throw new RuntimeException('Invalid tax rate.');
    }

    return (int) round($rate * 10000);
}

// ==========================================
// MAIN WISCONSIN LOOKUP
// ==========================================

function lookupWisconsinAddress(
    string $street,
    string $zip
): array {

    $db = openTaxDatabase();

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('America/Chicago')
    ))->format('Ymd');

    $street = normalizeTaxStreet($street);
    $zip = trim($zip);

    if (!preg_match('/^\d{5}(-?\d{4})?$/', $zip)) {
        throw new InvalidArgumentException(
            'Invalid ZIP code.'
        );
    }

    $zip = str_replace('-', '', $zip);
    $zip5 = substr($zip, 0, 5);

    $zip4 = strlen($zip) === 9
        ? substr($zip, 5, 4)
        : null;

    $matches = [];
    $method = 'street_address';

    // Search street address records first.

    if (preg_match('/^(\d+)\s+(.+)$/', $street, $parts)) {

        $number = (int) $parts[1];
        $streetName = $parts[2];

        $statement = $db->prepare(
            "SELECT *
             FROM tax_boundaries
             WHERE c1 = 'A'
               AND c16 = :zip
               AND c2 <= :date
               AND c3 >= :date"
        );

        $statement->execute([
            ':zip' => $zip5,
            ':date' => $date
        ]);

        while ($row = $statement->fetch()) {

            $databaseStreet = normalizeTaxStreet(
                trim(
                    $row['c7'] . ' ' .
                    $row['c8'] . ' ' .
                    $row['c9'] . ' ' .
                    $row['c10']
                )
            );

            if ($databaseStreet !== $streetName) {
                continue;
            }

            if (
                !ctype_digit($row['c4']) ||
                !ctype_digit($row['c5'])
            ) {
                continue;
            }

            $low = (int) $row['c4'];
            $high = (int) $row['c5'];

            if ($number < $low || $number > $high) {
                continue;
            }

            $parity = strtoupper(trim($row['c6']));

            if ($parity === 'O' && $number % 2 === 0) {
                continue;
            }

            if ($parity === 'E' && $number % 2 !== 0) {
                continue;
            }

            if (!in_array($parity, ['O', 'E', 'B'], true)) {
                continue;
            }

            $matches[] = $row;
        }
    }

    // ZIP+4 fallback.
    // ZIP+4 must correspond to the actual shipping address.

    if (!$matches && $zip4 !== null) {

        $method = 'zip_plus_4';

        $statement = $db->prepare(
            "SELECT *
             FROM tax_boundaries
             WHERE c1 = '4'
               AND c18 <= :zip5
               AND c20 >= :zip5
               AND c19 <= :zip4
               AND c21 >= :zip4
               AND c2 <= :date
               AND c3 >= :date"
        );

        $statement->execute([
            ':zip5' => $zip5,
            ':zip4' => $zip4,
            ':date' => $date
        ]);

        $matches = $statement->fetchAll();
    }

    if (!$matches) {
        throw new RuntimeException(
            'Unable to determine tax jurisdiction. ' .
            'Please verify the shipping address.'
        );
    }

    // Check that all matches agree on jurisdictions.

    $jurisdictions = [];

    foreach ($matches as $row) {

        $key = implode('|', [
            $row['c23'],
            $row['c24'],
            $row['c25'],
            $row['c26']
        ]);

        // Preserve special district identifiers for review.
        for ($i = 33; $i <= 44; $i++) {
            $key .= '|' . ($row['c' . $i] ?? '');
        }

        $jurisdictions[$key] = $row;
    }

    if (count($jurisdictions) !== 1) {
        throw new RuntimeException(
            'Conflicting address jurisdictions.'
        );
    }

    $row = reset($jurisdictions);

    if ($row['c23'] !== '55' || $row['c24'] !== '55') {
        throw new RuntimeException(
            'Invalid Wisconsin state jurisdiction.'
        );
    }

    // State, county and city jurisdiction codes.

    $stateCode = $row['c24'];
    $countyCode = $row['c25'];
    $cityCode = $row['c26'];

    $stateRate = getJurisdictionRate(
        $db, '45', $stateCode, $date
    );

    $countyRate = getJurisdictionRate(
        $db, '00', $countyCode, $date
    );

    $cityRate = getJurisdictionRate(
        $db, '01', $cityCode, $date
    );

    $totalRate = $stateRate + $countyRate + $cityRate;

    // Special taxes require separate business review.

    $specialDistricts = [];

    for ($i = 33; $i <= 44; $i++) {

        $code = trim($row['c' . $i] ?? '');

        if ($code !== '') {
            $specialDistricts[] = $code;
        }
    }

    return [
        'state' => 'WI',
        'lookupMethod' => $method,
        'saleDate' => $date,
        'countyCode' => $countyCode,
        'cityCode' => $cityCode,
        'stateRateBps' => $stateRate,
        'countyRateBps' => $countyRate,
        'cityRateBps' => $cityRate,
        'totalRateBps' => $totalRate,
        'totalRatePercent' => $totalRate / 100,
        'specialDistricts' => $specialDistricts,
        'specialTaxReviewRequired' =>
            !empty($specialDistricts),
        'databaseVersion' => '2026-11'
    ];
}
