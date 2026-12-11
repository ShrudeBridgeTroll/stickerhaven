<?php
declare(strict_types=1);

// StickerHaven Sandbox order confirmation.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function status_reply(int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    status_reply(405, [
        'ok' => false,
        'error' => 'GET required'
    ]);
}

$reference = $_GET['ref'] ?? null;
$token = $_GET['token'] ?? null;

if (
    !is_string($reference) ||
    !preg_match('/^SH-[A-F0-9]{14}$/D', $reference) ||
    !is_string($token) ||
    !preg_match('/^[a-f0-9]{48}$/D', $token)
) {
    status_reply(400, [
        'ok' => false,
        'error' => 'Invalid confirmation link'
    ]);
}

try {
    require_once __DIR__ . '/_products.php';

    $path = data_root()
        . '/square-test-orders/'
        . $reference
        . '.json';

    if (!is_file($path)) {
        status_reply(404, [
            'ok' => false,
            'error' => 'Order not found'
        ]);
    }

    $order = json_decode(
        (string)file_get_contents($path),
        true
    );

    $expected = is_array($order)
        ? ($order['receiptTokenHash'] ?? null)
        : null;

    // The confirmation token prevents visitors
    // from looking up other people's orders.
    if (
        !is_string($expected) ||
        !hash_equals(
            $expected,
            hash('sha256', $token)
        ) ||
        ($order['reference'] ?? '') !== $reference ||
        ($order['environment'] ?? '') !== 'sandbox'
    ) {
        status_reply(404, [
            'ok' => false,
            'error' => 'Order not found'
        ]);
    }

    $paid =
        ($order['status'] ?? '') === 'paid_sandbox' &&
        !empty($order['squarePaymentId']) &&
        is_int($order['verifiedAmountCents'] ?? null);

    status_reply(200, [
        'ok' => true,
        'reference' => $reference,
        'status' => $paid ? 'paid_sandbox' : 'pending',
        'fulfillment' =>
            ($order['fulfillment'] ?? '') === 'pickup'
                ? 'Local Pickup'
                : 'Shipping',
        'amountCents' => $paid
            ? $order['verifiedAmountCents']
            : null
    ]);

} catch (Throwable $e) {
    error_log(
        'StickerHaven order status: '
        . $e->getMessage()
    );

    status_reply(503, [
        'ok' => false,
        'error' => 'Order verification temporarily unavailable'
    ]);
}
