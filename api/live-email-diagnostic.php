<?php

// ==========================================
// STICKERHAVEN EMAIL DIAGNOSTIC
// Administrator access only
// ==========================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/_core.php';

api_session();

if (empty($_SESSION['admin'])) {
    json_response(401, [
        'ok' => false,
        'error' => 'Studio login required.'
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(405, [
        'ok' => false,
        'error' => 'POST required.'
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
        'error' => 'Invalid security token.'
    ]);
}

$root = data_root();

$checks = [];

$files = [
    'live-email-config.php',
    'live-order-email.php',
    'order-email.php',
    'email-engine.php',
    'email-products.php',
    'live-email-test.php',
    'phpmailer/PHPMailer.php',
    'phpmailer/SMTP.php',
    'phpmailer/Exception.php'
];

foreach ($files as $file) {

    $path = $root . '/' . $file;

    $checks[$file] = [
        'exists' => is_file($path),
        'readable' => is_readable($path),
        'size' => is_file($path)
            ? filesize($path)
            : 0
    ];
}

$result = [

    'ok' => true,

    'phpVersion' => PHP_VERSION,

    'sqliteAvailable' =>
        extension_loaded('pdo_sqlite'),

    'opensslAvailable' =>
        extension_loaded('openssl'),

    'privateDirectoryWritable' =>
        is_writable($root),

    'files' => $checks
];

try {

    require_once $root . '/live-order-email.php';

    $config = shLiveEmailConfig();

    $result['configuration'] = [

        'enabled' =>
            $config['enabled'],

        'environment' =>
            $config['environment'],

        'testMode' =>
            $config['test_mode'],

        'safeRecipient' =>
            ($config['test_recipient'] ?? '') ===
            'support@sticker-haven.com'
    ];

    $result['functions'] = [

        'shEmailDatabase' =>
            function_exists('shEmailDatabase'),

        'shSendEmail' =>
            function_exists('shSendEmail'),

        'shSendLiveEmail' =>
            function_exists('shSendLiveEmail'),

        'shBuildLiveNotification' =>
            function_exists('shBuildLiveNotification')
    ];

    $db = shEmailDatabase();

    $result['databaseConnected'] = true;

    if (
        $config['enabled'] !== true ||
        $config['test_mode'] !== true ||
        ($config['test_recipient'] ?? '') !==
            'support@sticker-haven.com'
    ) {
        throw new RuntimeException(
            'Email test safety check failed.'
        );
    }

    // Prevent repeated test requests.

    $lastTest = (int)(
        $_SESSION['live_email_last_test'] ?? 0
    );

    if (time() - $lastTest < 60) {

        $result['emailSent'] = false;

        $result['message'] =
            'Test already attempted within 60 seconds.';

        json_response(200, $result);
    }

    $_SESSION['live_email_last_test'] = time();

    session_write_close();

    // Send a simple diagnostic email.
    // No purchase or order record is created.

    $message = [

        'subject' =>
            '[TEST] StickerHaven Email Diagnostic',

        'html' => '
            <div style="
                background:#f3eee7;
                padding:30px;
                font-family:Arial,sans-serif;
                color:#49372d;
            ">

                <h1 style="color:#95523c;">
                    StickerHaven Studio
                </h1>

                <h2>Email connection test</h2>

                <p>
                    Your production test email
                    connection is working!
                </p>

                <p>
                    No payment was processed.
                    No customer order was created.
                </p>

                <p>
                    Made with heart. ♡
                </p>

            </div>
        ',

        'plain' =>
            'StickerHaven email connection test. ' .
            'No payment or customer order was created.'
    ];

    $result['emailSent'] = shSendLiveEmail(
        $config,
        $message
    );

    $result['message'] =
        $result['emailSent']

            ? 'Test email accepted by the email engine.'

            : 'Email engine returned false.';

} catch (Throwable $e) {

    $result['ok'] = false;

    $result['errorType'] = get_class($e);

    $result['error'] =
        $e instanceof ParseError
            ? 'PHP syntax error in an email dependency.'
            : 'Email diagnostic failed. Check private error logs.';

    error_log(
        'StickerHaven Email Diagnostic: ' .
        get_class($e) . ' in ' .
        basename($e->getFile()) . ':' .
        $e->getLine()
    );
}

json_response(
    $result['ok'] ? 200 : 500,
    $result
);