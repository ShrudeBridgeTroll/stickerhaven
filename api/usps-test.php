<?php
// ==========================================
// STICKERHAVEN USPS CONNECTION TEST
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
        . '/.stickerhaven-private/usps-engine.php';

    $config = shUspsConfig();

    $token = shUspsAccessToken();

    json_response(200, [

        'ok' => true,

        'provider' => 'USPS',

        'environment' => 'production',

        'authenticated' => true,

        'message' =>
            'USPS connection successful.',

        'originConfigured' =>
            preg_match(
                '/^\d{5}$/D',
                (string)($config['origin_zip'] ?? '')
            ) === 1,

        'priceType' =>
            $config['price_type'] ?? 'RETAIL',

        'shippingEnabled' =>
            ($config['enabled'] ?? false) === true,

        'postagePurchased' => false
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven USPS test: '
        . $e->getMessage()
    );

    json_response(503, [
        'ok' => false,
        'error' => $e->getMessage()
    ]);
}