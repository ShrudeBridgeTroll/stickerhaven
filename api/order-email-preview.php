<?php
ob_start();

require_once __DIR__ . '/_core.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

try {

    // ==========================================
    // SESSION INITIALIZATION
    // ==========================================

    api_session();

    if (session_status() !== PHP_SESSION_ACTIVE) {
        json_response(500, [
            'ok' => false,
            'error' => 'Studio session could not be initialized.'
        ]);
    }

    if (empty($_SESSION['admin'])) {
        json_response(401, [
            'ok' => false,
            'error' => 'Please sign into Studio.',
            'sessionCookiePresent' =>
                isset($_COOKIE['stickerhaven_admin'])
        ]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        json_response(405, [
            'ok' => false,
            'error' => 'Use GET.'
        ]);
    }

    // ==========================================
    // LOAD PRIVATE EMAIL SYSTEM
    // ==========================================

    require_once __DIR__ . '/_products.php';

    $privateRoot = dirname(__DIR__, 2)
        . '/.stickerhaven-private';

    $required = [
        'order-email.php',
        'email-products.php',
        'email-engine.php'
    ];

    foreach ($required as $file) {

        if (!is_readable($privateRoot . '/' . $file)) {

            json_response(503, [
                'ok' => false,
                'error' => 'Missing file: ' . $file
            ]);
        }
    }

    require_once $privateRoot . '/order-email.php';

    // ==========================================
    // VERIFY TEMPLATE VERSION
    // ==========================================

    if (
        !function_exists('shValidateEmailOrder') ||
        !function_exists('shEnrichEmailProducts') ||
        !function_exists('shBuildOrderConfirmation')
    ) {
        json_response(503, [
            'ok' => false,
            'error' => 'The upgraded email template is not installed.'
        ]);
    }

    // ==========================================
    // LOAD VERIFIED SANDBOX ORDER
    // ==========================================

    $reference = $_GET['reference'] ?? '';

    if (
        !is_string($reference) ||
        !preg_match('/^SH-[A-F0-9]{14}$/D', $reference)
    ) {
        json_response(422, [
            'ok' => false,
            'error' => 'Invalid order reference.'
        ]);
    }

    $path = data_root()
        . '/square-test-orders/'
        . $reference
        . '.json';

    if (!is_readable($path)) {
        json_response(404, [
            'ok' => false,
            'error' => 'Order not found.'
        ]);
    }

    $order = json_decode(
        (string)file_get_contents($path),
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($order) ||
        ($order['reference'] ?? '') !== $reference
    ) {
        throw new RuntimeException(
            'Invalid order record.'
        );
    }

    shValidateEmailOrder($order);

    // ==========================================
    // GENERATE EMAIL WITHOUT SENDING
    // ==========================================

    $message = shBuildOrderConfirmation(
        $order,
        true
    );

    // Discard unwanted buffered output.

    ob_clean();

    header('Content-Type: text/html; charset=UTF-8');

    header(
        "Content-Security-Policy: default-src 'none'; " .
        "img-src https://sticker-haven.com; " .
        "style-src 'unsafe-inline'; " .
        "base-uri 'none'; " .
        "form-action 'none'; " .
        "frame-ancestors 'none'"
    );

    header('X-StickerHaven-Template: V2');

    http_response_code(200);

    echo $message['html'];

    ob_end_flush();

    exit;

} catch (Throwable $e) {

    if (ob_get_level() > 0) {
        ob_clean();
    }

    error_log(
        'StickerHaven email preview: ' .
        get_class($e) . ' | ' .
        $e->getMessage() . ' | File: ' .
        $e->getFile() . ' | Line: ' .
        $e->getLine()
    );

    json_response(500, [
        'ok' => false,
        'error' => 'Email preview unavailable.'
    ]);
}