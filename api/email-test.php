<?php
require_once __DIR__ . '/_core.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

api_session();

// ==========================================
// ADMIN AUTHENTICATION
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

// ==========================================
// SECURITY TOKEN
// ==========================================

if (
    !same_site_origin() ||
    empty($_SESSION['csrf']) ||
    !is_string($_POST['csrf'] ?? null) ||
    !hash_equals($_SESSION['csrf'], $_POST['csrf'])
) {
    json_response(403, [
        'ok' => false,
        'error' => 'Refresh Studio and try again.'
    ]);
}

// ==========================================
// RATE LIMITING
// ==========================================

if (
    time() - (int)($_SESSION['last_email_test'] ?? 0) < 60
) {
    json_response(429, [
        'ok' => false,
        'error' => 'Only one email test per minute.'
    ]);
}

$_SESSION['last_email_test'] = time();

try {

    // ==========================================
    // VERIFY PRIVATE EMAIL FILES
    // ==========================================

    $root = dirname(__DIR__, 2)
        . '/stickerhaven-secrets';

    $required = [
        'email-config.php',
        'email-engine.php',
        'phpmailer/Exception.php',
        'phpmailer/PHPMailer.php',
        'phpmailer/SMTP.php'
    ];

    foreach ($required as $file) {

        if (!is_readable($root . '/' . $file)) {

            json_response(503, [
                'ok' => false,
                'error' => 'Missing or unreadable file: ' . $file
            ]);
        }
    }

    require_once $root . '/email-engine.php';

    // ==========================================
    // BRANDED TEST EMAIL
    // ==========================================

    $html = '

    <div style="
        background:#f8f3ed;
        padding:30px;
        font-family:Arial,sans-serif;
        color:#49372d;
    ">

        <div style="
            max-width:600px;
            margin:auto;
            background:#fffdfa;
            border-radius:16px;
            overflow:hidden;
        ">

            <div style="
                background:#e7ebdd;
                padding:30px;
                text-align:center;
            ">

                <h1 style="
                    color:#95523c;
                    font-family:Georgia,serif;
                ">
                    ✿ StickerHaven.
                </h1>

                <p>Little stickers. Big personality.</p>

            </div>

            <div style="padding:30px;">

                <h2>It works, Lindsey! ♡</h2>

                <p>
                    Your StickerHaven email system
                    has successfully delivered its
                    first test message.
                </p>

                <p>
                    Another little step toward
                    something wonderful.
                </p>

                <p style="
                    color:#95523c;
                    font-style:italic;
                ">

                    One day. One prayer.
                    One little creation at a time.

                </p>

                <p>
                    With love,<br>
                    StickerHaven
                </p>

            </div>

            <div style="
                background:#95523c;
                color:white;
                text-align:center;
                padding:20px;
            ">

                StickerHaven<br>
                sticker-haven.com<br>
                Made with heart. ♡

            </div>

        </div>

    </div>';

    // ==========================================
    // SEND TEST MESSAGE
    // ==========================================

    $sent = shSendEmail(
        'support@sticker-haven.com',
        'Our first StickerHaven email!',
        $html,
        'Your StickerHaven email test was successful!',
        true
    );

    if (!$sent) {

        throw new RuntimeException(
            'SMTP delivery failed.'
        );
    }

    json_response(200, [
        'ok' => true,
        'message' => 'Test email accepted by SMTP server.'
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven email test: ' .
        get_class($e) . ' | ' .
        $e->getMessage() . ' | File: ' .
        $e->getFile() . ' | Line: ' .
        $e->getLine()
    );

    json_response(503, [
        'ok' => false,
        'error' => 'Email delivery failed. Check the server error log.'
    ]);
}
