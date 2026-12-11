
<?php
// StickerHaven automatic Sandbox email worker.
// Runs privately through SiteGround Cron Jobs.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

umask(0077);

ini_set('display_errors', '0');

$root = __DIR__;
$logFile = $root . '/order-email-worker.log';

// ==========================================
// PRIVATE ACTIVITY LOG
// ==========================================

function shWorkerLog(string $message): void
{
    global $logFile;

    file_put_contents(
        $logFile,
        '[' . gmdate('c') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

// ==========================================
// PREVENT OVERLAPPING WORKERS
// ==========================================

$lock = fopen(
    $root . '/.order-email-worker.lock',
    'c'
);

if (!$lock) {
    shWorkerLog('Unable to open worker lock.');
    exit(1);
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    exit;
}

try {

    // ======================================
    // VERIFY PRIVATE FILES
    // ======================================

    $required = [
        'email-config.php',
        'email-engine.php',
        'email-products.php',
        'order-email.php'
    ];

    foreach ($required as $file) {

        if (!is_readable($root . '/' . $file)) {
            throw new RuntimeException(
                'Missing email file: ' . $file
            );
        }
    }

    // ======================================
    // SANDBOX SAFETY CHECK
    // ======================================

    $config = require $root . '/email-config.php';

    if (
        !is_array($config) ||
        ($config['sandbox'] ?? false) !== true ||
        ($config['test_recipient'] ?? '') !==
            'support@sticker-haven.com'
    ) {
        throw new RuntimeException(
            'Sandbox email safety check failed.'
        );
    }

    require_once $root . '/order-email.php';

    // ======================================
    // INITIALIZE AUTOMATIC SENDING
    // ======================================

    $activationFile =
        $root . '/.sandbox-email-activated';

    if (!is_file($activationFile)) {

        if (
            file_put_contents(
                $activationFile,
                (string)time(),
                LOCK_EX
            ) === false
        ) {
            throw new RuntimeException(
                'Cannot initialize email worker.'
            );
        }

        shWorkerLog(
            'Automatic Sandbox email worker activated. ' .
            'Existing historical orders will not be emailed.'
        );

        exit;
    }

    $activationRaw = trim(
        (string)file_get_contents($activationFile)
    );

    if (
        !ctype_digit($activationRaw) ||
        (int)$activationRaw < 1
    ) {
        throw new RuntimeException(
            'Invalid activation timestamp.'
        );
    }

    $activatedAt = (int)$activationRaw;

    // ======================================
    // LOAD EMAIL ACTIVITY DATABASE
    // ======================================

    $db = shEmailDatabase();

    $check = $db->prepare("
        SELECT status
        FROM notifications
        WHERE environment = ?
          AND order_reference = ?
          AND notification_type = ?
    ");

    // ======================================
    // LOCATE VERIFIED PAID ORDERS
    // ======================================

    $directory = $root . '/square-test-orders';

    if (!is_readable($directory)) {
        throw new RuntimeException(
            'Sandbox order directory unavailable.'
        );
    }

    $files = glob(
        $directory . '/SH-*.json'
    ) ?: [];

    $sent = 0;
    $attempted = 0;
    $skipped = 0;
    $errors = 0;

    // Limit email attempts during each run.

    $limit = 5;

    foreach ($files as $file) {

        if ($attempted >= $limit) {
            break;
        }

        try {

            $order = json_decode(
                (string)file_get_contents($file),
                true,
                32,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($order)) {
                continue;
            }

            // Never send for unpaid orders.

            if (
                ($order['environment'] ?? '') !== 'sandbox' ||
                ($order['status'] ?? '') !== 'paid_sandbox'
            ) {
                continue;
            }

            $reference = $order['reference'] ?? '';

            if (
                !is_string($reference) ||
                !preg_match(
                    '/^SH-[A-F0-9]{14}$/D',
                    $reference
                ) ||
                $reference . '.json' !== basename($file)
            ) {
                throw new RuntimeException(
                    'Invalid order reference.'
                );
            }

            // Ignore orders paid before activation.

            $paidAt = $order['paidAt'] ?? '';

            if (!is_string($paidAt)) {
                continue;
            }

            $paidTimestamp = strtotime($paidAt);

            if (
                $paidTimestamp === false ||
                $paidTimestamp < $activatedAt
            ) {
                continue;
            }

            // Check existing notification history.

            $check->execute([
                'sandbox',
                $reference,
                'order_confirmation'
            ]);

            $existing = $check->fetchColumn();

            if ($existing !== false) {
                $skipped++;
                continue;
            }

            // Reuse our verified payment validation.

            shValidateEmailOrder($order);

            $attempted++;

            // ==================================
            // SEND BRANDED ORDER CONFIRMATION
            // ==================================

            $result = shSendOrderConfirmation($order);

            if (!empty($result['sent'])) {

                $sent++;

                shWorkerLog(
                    'Confirmation sent: ' . $reference
                );

            } elseif (empty($result['ok'])) {

                $errors++;

                shWorkerLog(
                    'Confirmation requires review: ' .
                    $reference
                );

            } else {

                $skipped++;
            }

        } catch (Throwable $e) {

            $errors++;

            shWorkerLog(
                'Order processing error: ' .
                basename($file) . ' | ' .
                get_class($e)
            );
        }
    }

    if ($sent > 0 || $errors > 0) {

        shWorkerLog(
            'Run completed. Sent: ' . $sent .
            ' | Skipped: ' . $skipped .
            ' | Errors: ' . $errors
        );
    }

} catch (Throwable $e) {

    shWorkerLog(
        'Worker failure: ' . get_class($e) .
        ' | ' . $e->getMessage()
    );

    exit(1);

} finally {

    flock($lock, LOCK_UN);
    fclose($lock);
}
