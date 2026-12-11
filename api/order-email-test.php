<?php
require_once __DIR__ . '/_core.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

api_session();

// ==========================================
// AUTHENTICATION
// ==========================================

if (empty($_SESSION['admin'])) {
    json_response(401, [
        'ok' => false,
        'error' => 'Please sign in.'
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(405, [
        'ok' => false,
        'error' => 'Use POST.'
    ]);
}

if (
    !same_site_origin() ||
    empty($_SESSION['csrf']) ||
    !is_string($_POST['csrf'] ?? null) ||
    !hash_equals($_SESSION['csrf'], $_POST['csrf'])
) {
    json_response(403, [
        'ok' => false,
        'error' => 'Security token invalid.'
    ]);
}

// ==========================================
// VALIDATE ORDER REFERENCE
// ==========================================

$reference = $_POST['reference'] ?? '';

if (
    !is_string($reference) ||
    !preg_match('/^SH-[A-F0-9]{14}$/D', $reference)
) {
    json_response(422, [
        'ok' => false,
        'error' => 'Invalid order reference.'
    ]);
}

// ==========================================
// SEND TEST ORDER CONFIRMATION
// ==========================================

try {

    require_once __DIR__ . '/_products.php';

    $privateRoot = dirname(__DIR__, 2)
        . '/.stickerhaven-private';

    $emailFile = $privateRoot . '/order-email.php';

    if (!is_readable($emailFile)) {
        json_response(503, [
            'ok' => false,
            'error' => 'order-email.php is missing or unreadable.'
        ]);
    }

    $orderPath = data_root()
        . '/square-test-orders/'
        . $reference
        . '.json';

    if (!is_readable($orderPath)) {
        json_response(404, [
            'ok' => false,
            'error' => 'Test order not found.'
        ]);
    }

    $order = json_decode(
        (string)file_get_contents($orderPath),
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($order) ||
        ($order['reference'] ?? '') !== $reference ||
        ($order['environment'] ?? '') !== 'sandbox' ||
        ($order['status'] ?? '') !== 'paid_sandbox' ||
        empty($order['squarePaymentId'])
    ) {
        json_response(422, [
            'ok' => false,
            'error' => 'Order payment has not been verified.'
        ]);
    }

    // Verify the Sandbox recipient configuration.

    $configPath = $privateRoot . '/email-config.php';

    if (!is_readable($configPath)) {
        throw new RuntimeException(
            'Email configuration unavailable.'
        );
    }

    $config = require $configPath;

    if (
        !is_array($config) ||
        ($config['sandbox'] ?? false) !== true ||
        ($config['test_recipient'] ?? '') !==
            'support@sticker-haven.com'
    ) {
        json_response(403, [
            'ok' => false,
            'error' => 'Sandbox email safety check failed.'
        ]);
    }

    // Prevent excessive test requests.

    if (
        time() -
        (int)($_SESSION['last_order_email_test'] ?? 0)
        < 10
    ) {
        json_response(429, [
            'ok' => false,
            'error' => 'Only one order email test per ten seconds.'
        ]);
    }

    $_SESSION['last_order_email_test'] = time();

    require_once $emailFile;

    // Send the branded confirmation.

    $result = shSendOrderConfirmation($order);

    json_response(
        !empty($result['ok']) ? 200 : 503,
        [
            'ok' => $result['ok'],
            'environment' => 'sandbox',
            'reference' => $reference,
            'sent' => $result['sent'],
            'status' => $result['status'],
            'recipient' => 'support@sticker-haven.com'
        ]
    );

} catch (Throwable $e) {

    error_log(
        'StickerHaven order email test: ' .
        get_class($e) . ' | ' .
        $e->getMessage() . ' | File: ' .
        $e->getFile() . ' | Line: ' .
        $e->getLine()
    );

    json_response(503, [
        'ok' => false,
        'error' => 'Order email test failed. Check server error log.'
    ]);
}
