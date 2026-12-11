<?php
// ==========================================
// STICKERHAVEN PRODUCTION PAYMENT WEBHOOK
// ==========================================

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

ini_set('display_errors', '0');

function shLiveReply(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {

    shLiveReply(200, [
        'ok' => true,
        'message' => 'Production webhook online'
    ]);
}

if ($method !== 'POST') {

    shLiveReply(405, [
        'ok' => false,
        'error' => 'Method not allowed'
    ]);
}

$raw = file_get_contents('php://input');

if (
    !is_string($raw) ||
    strlen($raw) === 0 ||
    strlen($raw) > 262144
) {

    shLiveReply(400, [
        'ok' => false,
        'error' => 'Invalid request body'
    ]);
}

try {

    umask(0077);

    // ======================================
    // PRIVATE PRODUCTION CONFIGURATION
    // ======================================

    $root = dirname(__DIR__, 2);

    $configPath =
        $root . '/stickerhaven-secrets/square-production.php';

    if (!is_readable($configPath)) {

        throw new RuntimeException(
            'Production configuration missing'
        );
    }

    $config = require $configPath;

    $notificationUrl =
        'https://sticker-haven.com/api/square-live-webhook.php';

    if (
        !is_array($config) ||
        ($config['environment'] ?? '') !== 'production' ||
        empty($config['access_token']) ||
        empty($config['location_id']) ||
        empty($config['webhook_signature_key']) ||
        ($config['webhook_url'] ?? '') !== $notificationUrl
    ) {

        throw new RuntimeException(
            'Production configuration incomplete'
        );
    }

    // ======================================
    // VERIFY SQUARE WEBHOOK SIGNATURE
    // ======================================

    $calculated = base64_encode(

        hash_hmac(
            'sha256',
            $notificationUrl . $raw,
            $config['webhook_signature_key'],
            true
        )
    );

    $received =
        $_SERVER['HTTP_X_SQUARE_HMACSHA256_SIGNATURE']
        ?? '';

    if (
        !is_string($received) ||
        !hash_equals($calculated, $received)
    ) {

        shLiveReply(403, [
            'ok' => false,
            'error' => 'Invalid signature'
        ]);
    }

    // ======================================
    // READ VERIFIED EVENT
    // ======================================

    $event = json_decode(
        $raw,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($event) ||
        !is_string($event['event_id'] ?? null)
    ) {

        shLiveReply(400, [
            'ok' => false,
            'error' => 'Invalid event'
        ]);
    }

    if (!in_array(
        $event['type'] ?? '',
        ['payment.created', 'payment.updated'],
        true
    )) {

        shLiveReply(200, [
            'ok' => true,
            'action' => 'ignored_event_type'
        ]);
    }

    $notice =
        $event['data']['object']['payment'] ?? [];

    $paymentId = $notice['id'] ?? '';

    $orderId = $notice['order_id'] ?? '';

    if (
        !is_string($paymentId) ||
        !preg_match(
            '/^[A-Za-z0-9_-]{1,128}$/D',
            $paymentId
        ) ||
        !is_string($orderId) ||
        $orderId === ''
    ) {

        shLiveReply(200, [
            'ok' => true,
            'action' => 'no_order_reference'
        ]);
    }

    // ======================================
    // LOCATE PRODUCTION ORDER
    // ======================================

    $dir =
        $root . '/.stickerhaven-private/square-live-orders';

    if (!is_dir($dir) || !is_readable($dir)) {

        throw new RuntimeException(
            'Production order storage unavailable'
        );
    }

    $recordPath = null;

    foreach (glob($dir . '/SH-*.json') ?: [] as $file) {

        if (!preg_match(
            '/^SH-[A-F0-9]{14}\.json$/D',
            basename($file)
        )) {

            continue;
        }

        $saved = json_decode(
            (string)file_get_contents($file),
            true
        );

        if (
            is_array($saved) &&
            ($saved['environment'] ?? '') === 'production' &&
            ($saved['squareOrderId'] ?? '') === $orderId
        ) {

            $recordPath = $file;

            break;
        }
    }

    if ($recordPath === null) {

        error_log(
            'StickerHaven production webhook: '
            . 'Signed event without matching local order'
        );

        shLiveReply(200, [
            'ok' => true,
            'action' => 'no_matching_order'
        ]);
    }

    // ======================================
    // INDEPENDENT PAYMENT VERIFICATION
    // ======================================

    $ch = curl_init(

        'https://connect.squareup.com/v2/payments/'
        . rawurlencode($paymentId)
    );

    if ($ch === false) {

        throw new RuntimeException(
            'Unable to initialize Square request'
        );
    }

    curl_setopt_array($ch, [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_CONNECTTIMEOUT => 5,

        CURLOPT_TIMEOUT => 8,

        CURLOPT_SSL_VERIFYPEER => true,

        CURLOPT_SSL_VERIFYHOST => 2,

        CURLOPT_HTTPHEADER => [

            'Authorization: Bearer '
                . $config['access_token'],

            'Square-Version: 2026-11-18',

            'Accept: application/json'
        ]
    ]);

    $response = curl_exec($ch);

    $httpStatus = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    curl_close($ch);

    if (
        !is_string($response) ||
        $httpStatus !== 200
    ) {

        throw new RuntimeException(
            'Square payment verification failed: HTTP '
            . $httpStatus
        );
    }

    $result = json_decode(
        $response,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    $payment = $result['payment'] ?? null;

    // ======================================
    // VERIFY PAYMENT IDENTITY
    // ======================================

    if (
        !is_array($payment) ||
        ($payment['id'] ?? '') !== $paymentId ||
        ($payment['order_id'] ?? '') !== $orderId ||
        ($payment['location_id'] ?? '') !==
            $config['location_id']
    ) {

        error_log(
            'StickerHaven production: payment identity mismatch'
        );

        shLiveReply(200, [
            'ok' => true,
            'action' => 'payment_mismatch'
        ]);
    }

    if (($payment['status'] ?? '') !== 'COMPLETED') {

        shLiveReply(200, [
            'ok' => true,
            'action' => 'not_completed'
        ]);
    }

    // ======================================
    // LOCK PRODUCTION ORDER STORAGE
    // ======================================

    $lock = fopen(
        $dir . '/.square-live-webhook.lock',
        'c'
    );

    if (!$lock || !flock($lock, LOCK_EX)) {

        throw new RuntimeException(
            'Production order lock unavailable'
        );
    }

    try {

        $order = json_decode(

            (string)file_get_contents($recordPath),

            true,

            32,

            JSON_THROW_ON_ERROR
        );

        if (
            !is_array($order) ||
            ($order['environment'] ?? '') !== 'production' ||
            ($order['squareOrderId'] ?? '') !== $orderId ||
            ($order['reference'] ?? '') . '.json'
                !== basename($recordPath)
        ) {

            throw new RuntimeException(
                'Production order identity mismatch'
            );
        }

        // ==================================
        // VERIFY EXPECTED PAYMENT AMOUNT
        // ==================================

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
                'Invalid saved order amounts'
            );
        }

        $expectedCents =
            $subtotal + $shipping + $tax;

        $amount = $payment['amount_money'] ?? [];

        if (
            $expectedCents < 1 ||
            ($amount['currency'] ?? '') !== 'USD' ||
            ($amount['amount'] ?? null) !== $expectedCents
        ) {

            error_log(
                'StickerHaven production: amount mismatch '
                . $order['reference']
            );

            $action = 'amount_mismatch';

        } elseif (($order['status'] ?? '') === 'paid') {

            if (
                ($order['squarePaymentId'] ?? '') !== $paymentId
            ) {

                error_log(
                    'StickerHaven production: possible additional '
                    . 'payment for ' . $order['reference']
                );

                $action = 'additional_payment_review';

            } else {

                $action = 'already_recorded';
            }

        } elseif (!in_array(
            $order['status'] ?? '',
            ['pending', 'checkout_created'],
            true
        )) {

            error_log(
                'StickerHaven production: unexpected order status'
            );

            $action = 'order_status_review';

        } else {

            // ==============================
            // SAVE VERIFIED PRODUCTION SALE
            // ==============================

            $order['status'] = 'paid';

            $order['squarePaymentId'] = $paymentId;

            $order['paidAt'] = gmdate('c');

            $order['verifiedAmountCents'] =
                $expectedCents;

            $order['squareEventId'] =
                $event['event_id'];

            $order['squareReceiptUrl'] =
                $payment['receipt_url'] ?? null;

            // Keep the original saved customer information.
            // Use verified Square email only if missing.

            if (
                empty($order['customerEmail']) &&
                is_string(
                    $payment['buyer_email_address'] ?? null
                ) &&
                filter_var(
                    $payment['buyer_email_address'],
                    FILTER_VALIDATE_EMAIL
                )
            ) {

                $order['customerEmail'] =
                    $payment['buyer_email_address'];
            }

            $temp = tempnam(
                $dir,
                '.live-payment-'
            );

            if ($temp === false) {

                throw new RuntimeException(
                    'Cannot create temporary order record'
                );
            }

            try {

                $json = json_encode(

                    $order,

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
                    !rename($temp, $recordPath)
                ) {

                    throw new RuntimeException(
                        'Cannot save verified production order'
                    );
                }

                @chmod($recordPath, 0600);

            } finally {

                if (is_file($temp)) {

                    @unlink($temp);
                }
            }

            $action = 'paid_order_recorded';

            error_log(
                'StickerHaven production payment verified: '
                . $order['reference']
            );
        }

    } finally {

        flock($lock, LOCK_UN);

        fclose($lock);
    }

    shLiveReply(200, [
        'ok' => true,
        'action' => $action
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven production webhook: '
        . $e->getMessage()
    );

    shLiveReply(503, [
        'ok' => false,
        'error' => 'Payment verification temporarily unavailable'
    ]);
}