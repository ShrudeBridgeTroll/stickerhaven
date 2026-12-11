<?php
// ==========================================
// STICKERHAVEN USPS ENVELOPE & PARCEL TEST
// ==========================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/_core.php';

api_session();

if (
    session_status() !== PHP_SESSION_ACTIVE ||
    empty($_SESSION['admin'])
) {
    json_response(401, [
        'ok' => false,
        'error' => 'Please sign in to Studio.'
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(405, [
        'ok' => false,
        'error' => 'POST required.'
    ]);
}

if (
    !same_site_origin() ||
    empty($_SESSION['csrf']) ||
    !is_string($_POST['csrf'] ?? null) ||
    !hash_equals(
        $_SESSION['csrf'],
        $_POST['csrf']
    )
) {
    json_response(403, [
        'ok' => false,
        'error' => 'Invalid security token.'
    ]);
}

session_write_close();

try {

    require_once dirname(__DIR__, 2)
        . '/.stickerhaven-private/usps-engine.php';

    $config = shUspsConfig();

    $token = shUspsAccessToken();

    $origin = $config['origin_zip'] ?? '';

    $destination = $_POST['zip'] ?? '90210';

    if (
        !is_string($origin) ||
        !is_string($destination) ||
        !preg_match('/^\d{5}$/D', $origin) ||
        !preg_match('/^\d{5}$/D', $destination)
    ) {
        json_response(422, [
            'ok' => false,
            'error' => 'Invalid ZIP code.'
        ]);
    }

    // ======================================
    // STANDARD ENVELOPE TEST
    // Weight in OUNCES
    // ======================================

    $letter = [

        'weight' => 1.0,

        'length' => 9.5,

        'height' => 4.125,

        'thickness' => 0.1,

        'processingCategory' => 'LETTERS',

        'mailingDate' => date('Y-m-d'),

        'nonMachinableIndicators' => [

            'isPolybagged' => false,

            'hasClosureDevices' => false,

            'hasLooseItems' => false,

            'isRigid' => false,

            'isSelfMailer' => false,

            'isBooklet' => false
        ]
    ];

    $letterResult = null;

    $letterError = null;

    try {

        $letterResult = shUspsRequest(

            '/prices/v3/letter-rates/search',

            $letter,

            $token
        );

    } catch (Throwable $e) {

        $letterError = $e->getMessage();
    }

    // ======================================
    // BUBBLE MAILER TEST
    // Weight in POUNDS
    // ======================================

    $parcel = [

        'originZIPCode' => $origin,

        'destinationZIPCode' => $destination,

        'weight' => 0.25,

        'length' => 8,

        'width' => 6,

        'height' => 1,

        'mailClass' => 'USPS_GROUND_ADVANTAGE',

        'processingCategory' => 'MACHINABLE',

        'rateIndicator' => 'SP',

        'destinationEntryFacilityType' => 'NONE',

        'priceType' => 'RETAIL',

        'mailingDate' => date('Y-m-d'),

        'hasNonstandardCharacteristics' => false
    ];

    $parcelResult = null;

    $parcelError = null;

    try {

        $parcelResult = shUspsRequest(

            '/prices/v3/base-rates/search',

            $parcel,

            $token
        );

    } catch (Throwable $e) {

        $parcelError = $e->getMessage();
    }

    // ======================================
    // RETURN BOTH RESULTS
    // ======================================

    json_response(200, [

        'ok' =>
            $letterError === null &&
            $parcelError === null,

        'provider' => 'USPS',

        'environment' => 'production',

        'testOnly' => true,

        'postagePurchased' => false,

        'standardEnvelope' => [

            'ok' => $letterError === null,

            'weightOunces' => 1,

            'tracked' => false,

            'response' => $letterResult,

            'error' => $letterError
        ],

        'bubbleMailer' => [

            'ok' => $parcelError === null,

            'weightOunces' => 4,

            'tracked' => true,

            'response' => $parcelResult,

            'error' => $parcelError
        ],

        'localPickup' => [

            'priceCents' => 0
        ]
        'letter_postage' => [

    'enabled' => false,

    'first_ounce_cents' => 82,

    'rate_verified_date' => '2026-11-26',

    'max_stickers' => null,

    'packed_weight_oz' => null,

    'length_in' => null,

    'height_in' => null,

    'thickness_in' => null

],

'bubble_mailer' => [

    'enabled' => false,

    'empty_weight_oz' => null,

    'sticker_weight_oz' => null,

    'length_in' => null,

    'width_in' => null,

    'height_in' => null,

    'max_stickers' => null

],
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven shipping test: '
        . $e->getMessage()
    );

    json_response(503, [

        'ok' => false,

        'error' => $e->getMessage()
    ]);
}