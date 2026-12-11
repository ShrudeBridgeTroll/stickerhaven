<?php
// ==========================================
// STICKERHAVEN PRODUCTION ORDER STATUS
// ==========================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

function shLiveStatusReply(
    int $code,
    array $data
): never {

    http_response_code($code);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {

    shLiveStatusReply(405, [
        'ok' => false,
        'error' => 'GET required.'
    ]);
}

try {

    $reference = $_GET['ref'] ?? '';

    $token = $_GET['token'] ?? '';

    if (
        !is_string($reference) ||
        !preg_match(
            '/^SH-[A-F0-9]{14}$/D',
            $reference
        ) ||
        !is_string($token) ||
        !preg_match(
            '/^[a-f0-9]{48}$/D',
            $token
        )
    ) {

        shLiveStatusReply(400, [
            'ok' => false,
            'error' => 'Invalid order confirmation link.'
        ]);
    }

    $dir = dirname(__DIR__, 2)
        . '/.stickerhaven-private/square-live-orders';

    $file = $dir . '/' . $reference . '.json';

    if (!is_readable($file)) {

        shLiveStatusReply(404, [
            'ok' => false,
            'error' => 'Order not found.'
        ]);
    }

    $order = json_decode(

        (string)file_get_contents($file),

        true,

        32,

        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($order) ||
        ($order['reference'] ?? '') !== $reference ||
        ($order['environment'] ?? '') !== 'production' ||
        !is_string(
            $order['receiptTokenHash'] ?? null
        ) ||
        !hash_equals(
            $order['receiptTokenHash'],
            hash('sha256', $token)
        )
    ) {

        shLiveStatusReply(404, [
            'ok' => false,
            'error' => 'Order not found.'
        ]);
    }

    $subtotal = $order['subtotalCents'] ?? null;

    $shipping = $order['shippingCents'] ?? null;

    $tax = $order['taxCents'] ?? null;

    if (
        !is_int($subtotal) ||
        !is_int($shipping) ||
        !is_int($tax) ||
        min($subtotal, $shipping, $tax) < 0
    ) {

        throw new RuntimeException(
            'Invalid order amounts.'
        );
    }

    $total = $subtotal + $shipping + $tax;

    // Never confirm payment unless the
    // verified webhook recorded it.

    $paid =
        ($order['status'] ?? '') === 'paid' &&
        !empty($order['squarePaymentId']) &&
        ($order['verifiedAmountCents'] ?? null)
            === $total &&
        $total > 0;

    $items = [];

    foreach (($order['items'] ?? []) as $item) {

        if (!is_array($item)) {
            continue;
        }

        $items[] = [

            'id' => $item['id'] ?? '',

            'title' => $item['title']
                ?? 'Sticker',

            'qty' => $item['qty'] ?? 0,

            'priceCents' =>
                $item['priceCents'] ?? 0
        ];
    }

    shLiveStatusReply(200, [

        'ok' => true,

        'environment' => 'production',

        'reference' => $reference,

        'paid' => $paid,

        'status' => $paid
            ? 'paid'
            : 'payment_pending',

        'fulfillment' =>
            $order['fulfillment'] ?? '',

        'items' => $items,

        'subtotalCents' => $subtotal,

        'shippingCents' => $shipping,

        'taxCents' => $tax,

        'totalCents' => $total,

        'paidAt' => $paid
            ? ($order['paidAt'] ?? null)
            : null
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven live order status: '
        . $e->getMessage()
    );

    shLiveStatusReply(503, [

        'ok' => false,

        'error' =>
            'Order verification temporarily unavailable.'
    ]);
}