<?php
declare(strict_types=1);

// StickerHaven: Square SANDBOX payment confirmation.
// No production payments, stock changes, or customer email yet.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function sh_reply(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sh_reply(200, [
        'ok' => true,
        'message' => 'Sandbox webhook online'
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sh_reply(405, [
        'ok' => false,
        'error' => 'Method not allowed'
    ]);
}

$raw = file_get_contents('php://input');

if (!is_string($raw) || strlen($raw) === 0 ||
    strlen($raw) > 262144) {
    sh_reply(400, [
        'ok' => false,
        'error' => 'Invalid request body'
    ]);
}

try {
    require_once __DIR__ . '/_products.php';

    // Private Square configuration
    $configPath = dirname(__DIR__, 2)
        . '/stickerhaven-secrets/square-config.php';

    $config = is_file($configPath)
        ? require $configPath
        : null;

    if (
        !is_array($config) ||
        ($config['environment'] ?? '') !== 'sandbox' ||
        !is_string($config['webhook_signature_key'] ?? null) ||
        $config['webhook_signature_key'] === '' ||
        !is_string($config['access_token'] ?? null) ||
        $config['access_token'] === '' ||
        !is_string($config['location_id'] ?? null) ||
        $config['location_id'] === ''
    ) {
        throw new RuntimeException(
            'Sandbox Square config is incomplete'
        );
    }

    // This must exactly match Square's notification URL.
    $notificationUrl =
        'https://sticker-haven.com/api/square-webhook.php';

    $calculated = base64_encode(hash_hmac(
        'sha256',
        $notificationUrl . $raw,
        $config['webhook_signature_key'],
        true
    ));

    $received =
        $_SERVER['HTTP_X_SQUARE_HMACSHA256_SIGNATURE'] ?? '';

    if (
        !is_string($received) ||
        !hash_equals($calculated, $received)
    ) {
        sh_reply(403, [
            'ok' => false,
            'error' => 'Invalid signature'
        ]);
    }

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
        sh_reply(400, [
            'ok' => false,
            'error' => 'Invalid event'
        ]);
    }

    // We only process payment.updated for now.
    if (($event['type'] ?? '') !== 'payment.updated') {
        sh_reply(200, [
            'ok' => true,
            'action' => 'ignored_event_type'
        ]);
    }

    $notice = $event['data']['object']['payment'] ?? null;

    $paymentId = is_array($notice)
        ? ($notice['id'] ?? null)
        : null;

    $orderId = is_array($notice)
        ? ($notice['order_id'] ?? null)
        : null;

    if (
        !is_string($paymentId) ||
        !preg_match(
            '/^[A-Za-z0-9_-]{1,128}$/D',
            $paymentId
        ) ||
        !is_string($orderId) ||
        $orderId === ''
    ) {
        sh_reply(200, [
            'ok' => true,
            'action' => 'no_order_reference'
        ]);
    }

    // Find the corresponding StickerHaven test order.
    $dir = data_root() . '/square-test-orders';

    if (!is_dir($dir)) {
        error_log(
            'StickerHaven webhook: no sandbox order directory'
        );

        sh_reply(200, [
            'ok' => true,
            'action' => 'no_matching_order'
        ]);
    }

    $recordPath = null;

    foreach (glob($dir . '/SH-*.json') ?: [] as $candidate) {

        $saved = json_decode(
            (string)@file_get_contents($candidate),
            true
        );

        if (
            is_array($saved) &&
            ($saved['environment'] ?? '') === 'sandbox' &&
            ($saved['squareOrderId'] ?? '') === $orderId
        ) {
            $recordPath = $candidate;
            break;
        }
    }

    if ($recordPath === null) {
        // Ignore unrelated or synthetic test orders.
        error_log(
            'StickerHaven webhook: signed payment event ' .
            'without local order'
        );

        sh_reply(200, [
            'ok' => true,
            'action' => 'no_matching_order'
        ]);
    }

    // Independently verify payment with Square.
    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'PHP cURL is unavailable'
        );
    }

    $ch = curl_init(
        'https://connect.squareupsandbox.com/v2/payments/'
        . rawurlencode($paymentId)
    );

    if ($ch === false) {
        throw new RuntimeException(
            'Cannot initialize cURL'
        );
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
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

    $curlError = curl_error($ch);
    curl_close($ch);

    if (
        !is_string($response) ||
        $httpStatus !== 200
    ) {
        error_log(
            'StickerHaven webhook: GetPayment failed HTTP '
            . $httpStatus . ' ' . $curlError
        );

        sh_reply(503, [
            'ok' => false,
            'error' => 'Payment verification pending'
        ]);
    }

    $result = json_decode(
        $response,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    $payment = $result['payment'] ?? null;

    // Validate identity, order, and Square location.
    if (
        !is_array($payment) ||
        ($payment['id'] ?? '') !== $paymentId ||
        ($payment['order_id'] ?? '') !== $orderId ||
        ($payment['location_id'] ?? '') !==
            $config['location_id']
    ) {
        error_log(
            'StickerHaven webhook: Square payment identity mismatch'
        );

        sh_reply(200, [
            'ok' => true,
            'action' => 'payment_mismatch'
        ]);
    }

    if (($payment['status'] ?? '') !== 'COMPLETED') {
        sh_reply(200, [
            'ok' => true,
            'action' => 'not_completed'
        ]);
    }

    // Lock order records to prevent duplicate processing.
    $lock = fopen(
        $dir . '/.square-webhook.lock',
        'c'
    );

    if (
        $lock === false ||
        !flock($lock, LOCK_EX)
    ) {
        throw new RuntimeException(
            'Cannot lock sandbox orders'
        );
    }

    try {
        $order = json_decode(
            (string)file_get_contents($recordPath),
            true
        );

        if (
            !is_array($order) ||
            ($order['squareOrderId'] ?? '') !== $orderId ||
            ($order['environment'] ?? '') !== 'sandbox'
        ) {
            throw new RuntimeException(
                'Local order changed during verification'
            );
        }

        // Match payment against our saved checkout total.
        $expectedCents =
            (int)($order['subtotalCents'] ?? 0)
            + (int)($order['shippingCents'] ?? 0)
            + (int)($order['taxCents'] ?? 0);

        $amount = $payment['amount_money'] ?? [];

        if (
            $expectedCents < 1 ||
            !is_array($amount) ||
            ($amount['currency'] ?? '') !== 'USD' ||
            ($amount['amount'] ?? null) !== $expectedCents
        ) {
            error_log(
                'StickerHaven webhook: amount mismatch for '
                . $orderId
            );

            $action = 'amount_mismatch';

        } elseif (($order['status'] ?? '') === 'paid_sandbox') {

            // Already recorded; do not process twice.
            $action = 'already_recorded';

        } else {

            // All verification checks passed.
            $order['status'] = 'paid_sandbox';
            $order['squarePaymentId'] = $paymentId;
            $order['paidAt'] = gmdate('c');
            $order['verifiedAmountCents'] = $expectedCents;
            $order['squareEventId'] = $event['event_id'];

            // Safely replace the saved order record.
            $temp = tempnam(
                $dir,
                '.square-order-'
            );

            if ($temp === false) {
                throw new RuntimeException(
                    'Cannot create temp order file'
                );
            }

            try {
                $json = json_encode(
                    $order,
                    JSON_PRETTY_PRINT |
                    JSON_THROW_ON_ERROR
                );

                if (
                    file_put_contents(
                        $temp,
                        $json,
                        LOCK_EX
                    ) === false ||
                    !rename($temp, $recordPath)
                ) {
                    throw new RuntimeException(
                        'Cannot save verified order'
                    );
                }

                @chmod($recordPath, 0600);

            } finally {
                @unlink($temp);
            }

            $action = 'paid_order_recorded';
        }

    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

// ==========================================
// AUTOMATIC SANDBOX SALES RECORDING
// ==========================================

if (
    in_array(
        $action,
        ['paid_order_recorded', 'already_recorded'],
        true
    )
) {
    try {

        require_once dirname(__DIR__, 2)
            . '/.stickerhaven-private/tax/sandbox-sales.php';

        shRecordSandboxSale($order);

    } catch (Throwable $salesError) {

        error_log(
            'StickerHaven sales recording: ' .
            $salesError->getMessage()
        );
    }
}

    sh_reply(200, [
        'ok' => true,
        'action' => $action
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven Square webhook: '
        . $e->getMessage()
    );

    sh_reply(503, [
        'ok' => false,
        'error' => 'Webhook temporarily unavailable'
    ]);
}
