<?php
declare(strict_types=1);

require_once __DIR__ . '/_core.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

api_session();

if (empty($_SESSION['admin'])) {
    json_response(401, [
        'ok' => false,
        'error' => 'Please sign in.'
    ]);
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

try {

    // ==========================================
    // SAVE ORDER FULFILLMENT
    // ==========================================

    if ($action === 'order-save') {

        if ($method !== 'POST') {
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
                'error' => 'Refresh Studio and try again.'
            ]);
        }

        require_once __DIR__ . '/_products.php';

        $ref = $_POST['reference'] ?? '';
        $status = $_POST['status'] ?? '';
        $carrier = $_POST['carrier'] ?? '';
        $tracking = $_POST['tracking'] ?? '';

        $allowedStatuses = [
            'new',
            'processing',
            'ready',
            'shipped',
            'completed',
            'hold'
        ];

        $allowedCarriers = [
            '',
            'USPS',
            'UPS',
            'FedEx',
            'Other'
        ];

        if (
            !is_string($ref) ||
            !preg_match('/^SH-[A-F0-9]{14}$/D', $ref) ||
            !in_array($status, $allowedStatuses, true) ||
            !in_array($carrier, $allowedCarriers, true) ||
            !is_string($tracking) ||
            !preg_match('/^[A-Za-z0-9 -]{0,100}$/D', $tracking)
        ) {
            json_response(422, [
                'ok' => false,
                'error' => 'Invalid fulfillment details.'
            ]);
        }

        $dir = data_root() . '/square-test-orders';
        $file = $dir . '/' . $ref . '.json';

        $o = is_file($file)
            ? json_decode(
                (string)file_get_contents($file),
                true
            )
            : null;

        if (
            !is_array($o) ||
            ($o['reference'] ?? '') !== $ref ||
            ($o['environment'] ?? '') !== 'sandbox' ||
            ($o['status'] ?? '') !== 'paid_sandbox' ||
            empty($o['squarePaymentId']) ||
            !is_int($o['verifiedAmountCents'] ?? null) ||
            $o['verifiedAmountCents'] < 1 ||
            (
                ($o['subtotalCents'] ?? -1) +
                ($o['shippingCents'] ?? -1) +
                ($o['taxCents'] ?? -1)
            ) !== $o['verifiedAmountCents']
        ) {
            json_response(404, [
                'ok' => false,
                'error' => 'Verified test order not found.'
            ]);
        }

        if (($o['fulfillment'] ?? '') === 'pickup') {

            $carrier = '';
            $tracking = '';

            if ($status === 'shipped') {
                json_response(422, [
                    'ok' => false,
                    'error' => 'Pickup orders cannot be shipped.'
                ]);
            }

        } elseif (
            $status === 'shipped' &&
            ($carrier === '' || trim($tracking) === '')
        ) {
            json_response(422, [
                'ok' => false,
                'error' => 'Enter carrier and tracking before marking shipped.'
            ]);
        }

        umask(0077);

        $lock = fopen(
            $dir . '/.studio-fulfillment.lock',
            'c'
        );

        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException(
                'Fulfillment lock unavailable.'
            );
        }

        try {

            $path = $dir . '/' . $ref . '.fulfillment';

            $old = is_file($path)
                ? json_decode(
                    (string)file_get_contents($path),
                    true,
                    32,
                    JSON_THROW_ON_ERROR
                )
                : [];

            $entry = [
                'status' => $status,
                'carrier' => $carrier,
                'tracking' => trim($tracking),
                'updatedAt' => gmdate('c')
            ];

            $history = $old['history'] ?? [];

            $history[] = $entry;

            $entry['history'] = $history;

            $tmp = tempnam($dir, '.fulfillment-');

            if ($tmp === false) {
                throw new RuntimeException(
                    'Cannot prepare fulfillment record.'
                );
            }

            try {

                $json = json_encode(
                    $entry,
                    JSON_THROW_ON_ERROR
                );

                if (
                    file_put_contents($tmp, $json)
                        !== strlen($json) ||
                    !rename($tmp, $path)
                ) {
                    throw new RuntimeException(
                        'Cannot save fulfillment.'
                    );
                }

            } finally {

                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }

        } finally {

            flock($lock, LOCK_UN);
            fclose($lock);
        }

        json_response(200, [
            'ok' => true,
            'fulfillment' => $entry
        ]);
    }

    // ==========================================
    // SANDBOX SALES AND TAX REPORTING
    // ==========================================

    if ($action === 'sandbox-sales') {

        require_once dirname(__DIR__, 2)
            . '/.stickerhaven-private/tax/sandbox-sales.php';

        $sync = null;

        if ($method === 'POST') {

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
                    'error' => 'Refresh Studio and try again.'
                ]);
            }

            require_once __DIR__ . '/_products.php';

            $sync = shSyncSandboxSales(
                data_root() . '/square-test-orders'
            );

        } elseif ($method !== 'GET') {

            json_response(405, [
                'ok' => false,
                'error' => 'Method not allowed.'
            ]);
        }

        $report = shSandboxSalesSummary();

        json_response(200, [
            'ok' => true,
            'environment' => 'sandbox',
            'summary' => $report['summary'],
            'states' => $report['states'],
            'sync' => $sync
        ]);
    }

    // ==========================================
    // LOAD VERIFIED PAID ORDERS
    // ==========================================

    if ($action === 'paid-orders') {

        if ($method !== 'GET') {
            json_response(405, [
                'ok' => false,
                'error' => 'Use GET.'
            ]);
        }

        require_once __DIR__ . '/_products.php';

        $dir = data_root() . '/square-test-orders';

        $rows = [];
        $skipped = 0;
        $catalog = [];

        foreach (product_list() as $product) {

            if (
                is_array($product) &&
                isset($product['id'])
            ) {
                $catalog[$product['id']] = $product;
            }
        }

        if (is_dir($dir) && !is_readable($dir)) {
            throw new RuntimeException(
                'Orders unavailable.'
            );
        }

        foreach (glob($dir . '/SH-*.json') ?: [] as $file) {

            if (!preg_match(
                '/^SH-[A-F0-9]{14}\.json$/D',
                basename($file)
            )) {
                continue;
            }

            $raw = file_get_contents($file);

            $o = is_string($raw)
                ? json_decode($raw, true)
                : null;

            if (!is_array($o)) {
                $skipped++;
                continue;
            }

            if (
                ($o['environment'] ?? '') !== 'sandbox' ||
                ($o['status'] ?? '') !== 'paid_sandbox'
            ) {
                continue;
            }

            $subtotal = $o['subtotalCents'] ?? null;
            $shipping = $o['shippingCents'] ?? null;
            $tax = $o['taxCents'] ?? null;
            $paid = $o['verifiedAmountCents'] ?? null;

            if (
                !is_int($subtotal) ||
                !is_int($shipping) ||
                !is_int($tax) ||
                !is_int($paid) ||
                min($subtotal, $shipping, $tax) < 0 ||
                $paid < 1 ||
                $subtotal + $shipping + $tax !== $paid ||
                empty($o['squarePaymentId']) ||
                ($o['reference'] ?? '') . '.json'
                    !== basename($file)
            ) {
                $skipped++;
                continue;
            }

            $address = is_array(
                $o['shippingAddress'] ?? null
            ) ? array_intersect_key(
                $o['shippingAddress'],
                array_flip([
                    'name',
                    'street',
                    'unit',
                    'city',
                    'state',
                    'zip'
                ])
            ) : null;

            $items = [];

            foreach (($o['items'] ?? []) as $item) {

                if (!is_array($item)) {
                    continue;
                }

                $entry = array_intersect_key(
                    $item,
                    array_flip([
                        'id',
                        'qty',
                        'priceCents'
                    ])
                );

                $product = $catalog[$item['id'] ?? ''] ?? [];

                $entry['title'] = $product['title']
                    ?? ($item['id'] ?? 'Unknown product');

                $entry['imageUrl'] = $product['imageUrl']
                    ?? null;

                $items[] = $entry;
            }

            $metaPath = $dir . '/'
                . $o['reference']
                . '.fulfillment';

            $meta = is_file($metaPath)
                ? json_decode(
                    (string)file_get_contents($metaPath),
                    true,
                    32,
                    JSON_THROW_ON_ERROR
                )
                : [
                    'status' => 'new',
                    'carrier' => '',
                    'tracking' => '',
                    'history' => []
                ];

            $rows[] = [
                'reference' => $o['reference'],
                'paidAt' => $o['paidAt'] ?? null,
                'fulfillment' => $o['fulfillment'] ?? null,
                'destinationState' =>
                    $o['destinationState'] ?? null,
                'shippingAddress' => $address,
                'items' => $items,
                'fulfillmentDetails' => $meta,
                'subtotalCents' => $subtotal,
                'shippingCents' => $shipping,
                'taxCents' => $tax,
                'verifiedAmountCents' => $paid
            ];
        }

        usort(
            $rows,
            static fn($a, $b) => strcmp(
                (string)$b['paidAt'],
                (string)$a['paidAt']
            )
        );

        $summary = [
            'orders' => count($rows),

            'merchandiseCents' => array_sum(
                array_column($rows, 'subtotalCents')
            ),

            'shippingCents' => array_sum(
                array_column($rows, 'shippingCents')
            ),

            'taxCents' => array_sum(
                array_column($rows, 'taxCents')
            ),

            'paidCents' => array_sum(
                array_column($rows, 'verifiedAmountCents')
            )
        ];

        json_response(200, [
            'ok' => true,
            'environment' => 'sandbox',
            'summary' => $summary,
            'rows' => array_slice($rows, 0, 100),
            'skipped' => $skipped
        ]);
    }

    // ==========================================
    // TAX MANAGER
    // ==========================================

    if ($action === 'tax' && $method === 'GET') {

        $path = dirname(__DIR__, 2)
            . '/.stickerhaven-private/tax/nexus-rules.php';

        if (!is_readable($path)) {
            json_response(503, [
                'ok' => false,
                'error' => 'Tax monitoring is not installed yet.'
            ]);
        }

        require_once $path;

        $rows = array_values(
            array_map(
                static function (array $r): array {

                    return array_intersect_key(
                        $r,
                        array_flip([
                            'state',
                            'collectionStatus',
                            'warningLevel',
                            'progressPercent',
                            'highestPeriod',
                            'salesThresholdCents',
                            'transactionThreshold',
                            'thresholdOperator'
                        ])
                    );

                },
                evaluateAllStates()
            )
        );

        json_response(200, [
            'ok' => true,
            'rows' => $rows
        ]);
    }

    // ==========================================
    // FAITH CORNER
    // ==========================================

    $faithActions = [
        'faith',
        'journal-add',
        'journal-delete',
        'favorite-add',
        'favorite-delete'
    ];

    if (!in_array($action, $faithActions, true)) {

        json_response(404, [
            'ok' => false,
            'error' => 'Unknown action.'
        ]);
    }

    if ($action === 'faith') {

        if ($method !== 'GET') {

            json_response(405, [
                'ok' => false,
                'error' => 'Use GET.'
            ]);
        }

    } else {

        if ($method !== 'POST') {

            json_response(405, [
                'ok' => false,
                'error' => 'Use POST.'
            ]);
        }

        if (
            !same_site_origin() ||
            !hash_equals(
                (string)($_SESSION['csrf'] ?? ''),
                (string)($_POST['csrf'] ?? '')
            ) ||
            empty($_SESSION['csrf'])
        ) {
            json_response(403, [
                'ok' => false,
                'error' => 'Security token invalid. Refresh Studio.'
            ]);
        }
    }

    umask(0077);

    $root = dirname(__DIR__, 2)
        . '/.stickerhaven-private';

    if (!is_dir($root) || !is_writable($root)) {

        throw new RuntimeException(
            'Private storage unavailable.'
        );
    }

    $dir = $root . '/faith';

    if (
        !is_dir($dir) &&
        !mkdir($dir, 0700) &&
        !is_dir($dir)
    ) {
        throw new RuntimeException(
            'Cannot create private storage.'
        );
    }

    $db = new PDO(
        'sqlite:' . $dir . '/faith.sqlite',
        null,
        null,
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC
        ]
    );

    $db->exec('PRAGMA busy_timeout=5000');

    $db->exec(
        'CREATE TABLE IF NOT EXISTS journal (
            id INTEGER PRIMARY KEY,
            body TEXT NOT NULL,
            created TEXT NOT NULL
        )'
    );

    $db->exec(
        'CREATE TABLE IF NOT EXISTS favorites (
            reference TEXT PRIMARY KEY,
            created TEXT NOT NULL
        )'
    );

    // ==========================================
    // SAVE PRAYER
    // ==========================================

    if ($action === 'journal-add') {

        $body = trim(
            (string)($_POST['body'] ?? '')
        );

        if (
            $body === '' ||
            strlen($body) > 20000 ||
            !preg_match('//u', $body)
        ) {
            json_response(422, [
                'ok' => false,
                'error' => 'Enter a valid prayer of up to 5,000 characters.'
            ]);
        }

        $db->prepare(
            'INSERT INTO journal(body,created)
             VALUES(?,?)'
        )->execute([
            $body,
            gmdate('c')
        ]);

    // ==========================================
    // DELETE PRAYER
    // ==========================================

    } elseif ($action === 'journal-delete') {

        $id = filter_var(
            $_POST['id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$id) {
            json_response(422, [
                'ok' => false,
                'error' => 'Invalid entry.'
            ]);
        }

        $db->prepare(
            'DELETE FROM journal WHERE id=?'
        )->execute([$id]);

    // ==========================================
    // FAVORITE SCRIPTURES
    // ==========================================

    } elseif (
        $action === 'favorite-add' ||
        $action === 'favorite-delete'
    ) {

        $ref = trim(
            (string)($_POST['reference'] ?? '')
        );

        if (
            !preg_match(
                '/^[1-3]?[ A-Za-z]+ [0-9]{1,3}:[0-9]{1,3}(?:-[0-9]{1,3})?$/D',
                $ref
            ) ||
            strlen($ref) > 80
        ) {
            json_response(422, [
                'ok' => false,
                'error' => 'Invalid reading reference.'
            ]);
        }

        if ($action === 'favorite-add') {

            $db->prepare(
                'INSERT OR IGNORE INTO favorites
                 (reference,created) VALUES(?,?)'
            )->execute([
                $ref,
                gmdate('c')
            ]);

        } else {

            $db->prepare(
                'DELETE FROM favorites WHERE reference=?'
            )->execute([$ref]);
        }
    }

    // ==========================================
    // RETURN FAITH CORNER DATA
    // ==========================================

    json_response(200, [
        'ok' => true,

        'journal' => $db->query(
            'SELECT id,body,created
             FROM journal
             ORDER BY id DESC'
        )->fetchAll(),

        'favorites' => $db->query(
            'SELECT reference,created
             FROM favorites
             ORDER BY created DESC'
        )->fetchAll()
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven Studio: ' .
        get_class($e) . ' | ' .
        $e->getMessage() . ' | File: ' .
        $e->getFile() . ' | Line: ' .
        $e->getLine()
    );

    json_response(500, [
        'ok' => false,
        'error' => 'This Studio tool is temporarily unavailable.'
    ]);
}