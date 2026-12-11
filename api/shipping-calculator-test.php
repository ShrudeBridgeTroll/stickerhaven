<?php
// ==========================================
// STICKERHAVEN SHIPPING CALCULATOR TEST
// STUDIO ADMIN ONLY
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
        . '/.stickerhaven-private/calculate-shipping.php';

    $quantity = filter_var(
        $_POST['quantity'] ?? null,
        FILTER_VALIDATE_INT
    );

    $zip = $_POST['zip'] ?? '';

    if (
        $quantity === false ||
        $quantity < 1 ||
        $quantity > 500 ||
        !is_string($zip)
    ) {
        json_response(422, [
            'ok' => false,
            'error' => 'Invalid test quantity or ZIP.'
        ]);
    }

    // Simulated merchandise for shipping testing.
    // No Square order or payment is created.

    $items = [
        [
            'qty' => $quantity
        ]
    ];

    $subtotalCents = 499 * $quantity;

    $result = shCalculateShipping(

        $items,

        $subtotalCents,

        $zip
    );

    json_response(200, [

        'ok' => true,

        'testOnly' => true,

        'postagePurchased' => false,

        'subtotalCents' => $subtotalCents,

        'shipping' => $result
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven shipping calculator test: '
        . $e->getMessage()
    );

    json_response(422, [

        'ok' => false,

        'error' => $e->getMessage()
    ]);
}