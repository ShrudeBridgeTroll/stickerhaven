<?php

// ======================================================
// STICKERHAVEN SHIPPING MANAGER API V2.1
// Free standard shipping + tracked shipping + pickup
// ======================================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/_core.php';

api_session();

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

if (
    session_status() !== PHP_SESSION_ACTIVE ||
    empty($_SESSION['admin'])
) {
    json_response(401, [
        'ok' => false,
        'error' => 'Please sign in to Studio.'
    ]);
}

$root = data_root();
$file = $root . '/shipping-settings.json';
$method = $_SERVER['REQUEST_METHOD'] ?? '';

// ======================================================
// 01. VALIDATION HELPERS
// ======================================================

function shShippingNumber(
    $value,
    float $min,
    float $max
): float {

    if (!is_numeric($value)) {
        throw new InvalidArgumentException(
            'Invalid numeric shipping setting.'
        );
    }

    $number = (float) $value;

    if (
        !is_finite($number) ||
        $number < $min ||
        $number > $max
    ) {
        throw new InvalidArgumentException(
            'Shipping setting outside allowed range.'
        );
    }

    return $number;
}

function shShippingInteger(
    $value,
    int $min,
    int $max
): int {

    $number = shShippingNumber(
        $value,
        $min,
        $max
    );

    if (floor($number) !== $number) {
        throw new InvalidArgumentException(
            'A whole number is required.'
        );
    }

    return (int) $number;
}

// ======================================================
// 02. NORMALIZE SHIPPING SETTINGS
// ======================================================

function shNormalizeShippingSettings(
    array $input
): array {

    $e = $input['envelope'] ?? [];
    $b = $input['bubbleMailer'] ?? [];

    if (!is_array($e) || !is_array($b)) {
        throw new InvalidArgumentException(
            'Invalid packaging configuration.'
        );
    }

    return [

        'version' => 2,

        'enabled' =>
            ($input['enabled'] ?? false) === true,

        'pickupEnabled' =>
            ($input['pickupEnabled'] ?? false) === true,

        'freeEnvelopeShipping' =>
            ($input['freeEnvelopeShipping'] ?? true) === true,

        'freeTrackedShipping' =>
            ($input['freeTrackedShipping'] ?? false) === true,

        'freeTrackedThresholdCents' =>
            shShippingInteger(
                $input['freeTrackedThresholdCents'] ?? 0,
                0,
                100000
            ),

        'envelopeHandlingFeeCents' =>
            shShippingInteger(
                $input['envelopeHandlingFeeCents'] ?? 0,
                0,
                10000
            ),

        'trackedHandlingFeeCents' =>
            shShippingInteger(
                $input['trackedHandlingFeeCents'] ?? 0,
                0,
                10000
            ),

        // Legacy compatibility.

        'handlingFeeCents' => 0,

        'freeShippingThresholdCents' => 0,

        'envelope' => [

            'enabled' =>
                ($e['enabled'] ?? false) === true,

            'confirmed' =>
                (
                    $e['confirmed']
                    ?? $input['envelopeConfirmed']
                    ?? false
                ) === true,

            'postageCents' =>
                shShippingInteger(
                    $e['postageCents'] ?? 82,
                    1,
                    1000
                ),

            'maxStickers' =>
                shShippingInteger(
                    $e['maxStickers'] ?? 0,
                    0,
                    500
                ),

            'packedWeightOz' =>
                shShippingNumber(
                    $e['packedWeightOz'] ?? 0,
                    0,
                    1
                ),

            'lengthIn' =>
                shShippingNumber(
                    $e['lengthIn'] ?? 0,
                    0,
                    11.5
                ),

            'heightIn' =>
                shShippingNumber(
                    $e['heightIn'] ?? 0,
                    0,
                    6.125
                ),

            'thicknessIn' =>
                shShippingNumber(
                    $e['thicknessIn'] ?? 0,
                    0,
                    0.25
                )
        ],

        'bubbleMailer' => [

            'enabled' =>
                ($b['enabled'] ?? false) === true,

            'confirmed' =>
                ($b['confirmed'] ?? false) === true,

            'emptyWeightOz' =>
                shShippingNumber(
                    $b['emptyWeightOz'] ?? 0,
                    0,
                    32
                ),

            'stickerWeightOz' =>
                shShippingNumber(
                    $b['stickerWeightOz'] ?? 0,
                    0,
                    16
                ),

            'lengthIn' =>
                shShippingNumber(
                    $b['lengthIn'] ?? 0,
                    0,
                    36
                ),

            'widthIn' =>
                shShippingNumber(
                    $b['widthIn'] ?? 0,
                    0,
                    36
                ),

            'heightIn' =>
                shShippingNumber(
                    $b['heightIn'] ?? 0,
                    0,
                    18
                ),

            'maxStickers' =>
                shShippingInteger(
                    $b['maxStickers'] ?? 0,
                    0,
                    500
                )
        ]
    ];
}

// ======================================================
// 03. PROCESS REQUEST
// ======================================================

try {

    umask(0077);

    require_once $root . '/calculate-shipping.php';

    // Confirm that the V2 shipping engine is installed.

    foreach ([
        'shShippingSettings',
        'shEnvelopeEligible',
        'shBubbleMailerEligible',
        'shBuildShippingOption',
        'shFreeTrackedShipping'
    ] as $function) {

        if (!function_exists($function)) {
            json_response(503, [
                'ok' => false,
                'error' =>
                    'Shipping calculator V2 must also be installed.',
                'missingFunction' => $function
            ]);
        }
    }

    // ==================================================
    // 04. LOAD SAVED SETTINGS
    // ==================================================

    if ($method === 'GET') {

        $settings = shShippingSettings();

        $settings['freeEnvelopeShipping'] =
            $settings['freeEnvelopeShipping'] ?? true;

        $settings['freeTrackedShipping'] =
            $settings['freeTrackedShipping'] ?? false;

        $settings['freeTrackedThresholdCents'] =
            $settings['freeTrackedThresholdCents'] ?? 0;

        $settings['envelopeHandlingFeeCents'] =
            $settings['envelopeHandlingFeeCents']
            ?? $settings['handlingFeeCents']
            ?? 0;

        $settings['trackedHandlingFeeCents'] =
            $settings['trackedHandlingFeeCents']
            ?? $settings['handlingFeeCents']
            ?? 0;

        json_response(200, [
            'ok' => true,
            'apiVersion' => '2.1',
            'settings' => $settings
        ]);
    }

    if ($method !== 'POST') {

        json_response(405, [
            'ok' => false,
            'error' => 'GET or POST required.'
        ]);
    }

    // ==================================================
    // 05. SECURITY VALIDATION
    // ==================================================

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

    $raw = $_POST['settings'] ?? '';

    if (
        !is_string($raw) ||
        strlen($raw) > 12000
    ) {
        throw new InvalidArgumentException(
            'Invalid shipping settings.'
        );
    }

    $input = json_decode(
        $raw,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($input)) {
        throw new InvalidArgumentException(
            'Invalid shipping configuration.'
        );
    }

    $settings = shNormalizeShippingSettings($input);

    $action = $_POST['action'] ?? 'save';

    // ==================================================
    // 06. ADMINISTRATOR SHIPPING PREVIEW
    // ==================================================
    // Demonstration only.
    // Never creates orders or modifies live settings.

    if ($action === 'preview') {

        $quantity = shShippingInteger(
            $_POST['quantity'] ?? 1,
            1,
            500
        );

        $subtotal = shShippingInteger(
            $_POST['subtotalCents'] ?? 499,
            1,
            500000
        );

        $options = [];

        if ($quantity <= 5) {

            $options[] = shBuildShippingOption(
                'standard_envelope',
                $settings['envelope']['postageCents'],
                $settings['envelopeHandlingFeeCents'],
                $settings['freeEnvelopeShipping'],
                false
            );
        }

        if ($quantity <= 25) {

            $options[] = shBuildShippingOption(
                'tracked_bubble_mailer',
                970,
                $settings['trackedHandlingFeeCents'],
                shFreeTrackedShipping(
                    $settings,
                    $subtotal
                ),
                false
            );
        }

        if ($settings['pickupEnabled']) {

            $options[] = [
                'id' => 'local_pickup',
                'name' => 'Local Pickup',
                'postageCents' => 0,
                'handlingCents' => 0,
                'discountCents' => 0,
                'shippingCents' => 0,
                'freeShipping' => true,
                'tracked' => false,
                'liveRate' => false
            ];
        }

        foreach ($options as &$option) {

            $option['subtotalBeforeTaxCents'] =
                $subtotal + $option['shippingCents'];

            $option['testOnly'] = true;
        }

        unset($option);

        json_response(200, [
            'ok' => true,
            'apiVersion' => '2.1',
            'testOnly' => true,
            'settingsSaved' => false,
            'quantity' => $quantity,
            'subtotalCents' => $subtotal,
            'options' => $options,
            'message' =>
                'Demonstration only. No payments or settings changed.'
        ]);
    }

    if ($action !== 'save') {

        json_response(404, [
            'ok' => false,
            'error' => 'Unknown shipping action.'
        ]);
    }

    // ==================================================
    // 07. VALIDATE STANDARD ENVELOPE
    // ==================================================

    $e = $settings['envelope'];

    if ($e['enabled']) {

        if (!$e['confirmed']) {

            throw new InvalidArgumentException(
                'Check the standard envelope packaging confirmation.'
            );
        }

        if ($e['maxStickers'] < 1) {

            throw new InvalidArgumentException(
                'Enter the maximum stickers per envelope.'
            );
        }

        if (
            !shEnvelopeEligible(
                $e,
                $e['maxStickers']
            )
        ) {

            throw new InvalidArgumentException(
                'Envelope measurements do not meet the supported letter-mail requirements.'
            );
        }
    }

    // ==================================================
    // 08. VALIDATE TRACKED SHIPPING
    // ==================================================

    $b = $settings['bubbleMailer'];

    if ($b['enabled']) {

        if (!$b['confirmed']) {

            throw new InvalidArgumentException(
                'Check the tracked bubble mailer packaging confirmation.'
            );
        }

        if (
            $b['maxStickers'] < 1 ||
            !shBubbleMailerEligible(
                $b,
                $b['maxStickers']
            )
        ) {

            throw new InvalidArgumentException(
                'Complete valid tracked mailer measurements.'
            );
        }
    }

    if (
        $settings['enabled'] &&
        !$e['enabled'] &&
        !$b['enabled']
    ) {

        throw new InvalidArgumentException(
            'Enable at least one valid shipping profile.'
        );
    }

    // ==================================================
    // 09. SAVE SETTINGS ATOMICALLY
    // ==================================================

    $settings['updatedAt'] = gmdate('c');

    $temp = tempnam(
        dirname($file),
        '.shipping-settings-'
    );

    if ($temp === false) {

        throw new RuntimeException(
            'Cannot prepare shipping settings.'
        );
    }

    try {

        $json = json_encode(
            $settings,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        if (
            file_put_contents(
                $temp,
                $json,
                LOCK_EX
            ) !== strlen($json) ||

            !rename($temp, $file)
        ) {

            throw new RuntimeException(
                'Unable to save shipping settings.'
            );
        }

        @chmod($file, 0600);

    } finally {

        if (is_file($temp)) {
            @unlink($temp);
        }
    }

    json_response(200, [
        'ok' => true,
        'apiVersion' => '2.1',
        'message' => 'Shipping settings saved successfully.',
        'settings' => $settings
    ]);

} catch (InvalidArgumentException | JsonException $e) {

    json_response(422, [
        'ok' => false,
        'error' => $e->getMessage()
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven Shipping Manager V2.1: '
        . $e->getMessage()
    );

    json_response(503, [
        'ok' => false,
        'error' =>
            'Shipping Manager temporarily unavailable.'
    ]);
}