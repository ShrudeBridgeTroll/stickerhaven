<?php

// ==========================================
// STICKERHAVEN LIVE ORDER MANAGER
// Production orders only
// Supports tracked and untracked shipping
// ==========================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

ob_start();

require_once __DIR__ . '/_core.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

api_session();

// ==========================================
// REQUIRE STUDIO AUTHENTICATION
// ==========================================

if (
    session_status() !== PHP_SESSION_ACTIVE ||
    empty($_SESSION['admin'])
) {
    json_response(401, [
        'ok' => false,
        'error' => 'Please sign in to Studio.'
    ]);
}

$action = $_GET['action'] ?? 'list';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$dir = data_root() . '/square-live-orders';

// ==========================================
// VERIFY PRODUCTION ORDER
// ==========================================

function shValidLiveOrder(
    array $order,
    string $reference
): bool {

    if (
        !preg_match('/^SH-[A-F0-9]{14}$/D', $reference) ||
        ($order['reference'] ?? '') !== $reference ||
        ($order['environment'] ?? '') !== 'production' ||
        ($order['status'] ?? '') !== 'paid' ||
        empty($order['squarePaymentId'])
    ) {
        return false;
    }

    $subtotal = $order['subtotalCents'] ?? null;
    $shipping = $order['shippingCents'] ?? null;
    $tax = $order['taxCents'] ?? null;
    $paid = $order['verifiedAmountCents'] ?? null;

    return
        is_int($subtotal) &&
        is_int($shipping) &&
        is_int($tax) &&
        is_int($paid) &&
        min($subtotal, $shipping, $tax) >= 0 &&
        $paid > 0 &&
        $subtotal + $shipping + $tax === $paid;
}

// ==========================================
// DETERMINE PURCHASED SHIPPING SERVICE
// ==========================================

function shLiveDeliveryDetails(array $order): array {

    if (($order['fulfillment'] ?? '') === 'pickup') {

        return [
            'type' => 'pickup',
            'name' => 'Local pickup',
            'carrier' => '',
            'service' => 'Local pickup',
            'tracked' => false,
            'trackingRequired' => false
        ];
    }

    $details = $order['shippingDetails'] ?? [];

    if (!is_array($details)) {
        $details = [];
    }

    $serviceId = $order['shippingService']
        ?? $details['id']
        ?? '';

    $untracked =
        $serviceId === 'standard_envelope' &&
        ($details['tracked'] ?? null) === false;

    if ($untracked) {

        return [
            'type' => 'standard_envelope',
            'name' => 'Standard Envelope',
            'carrier' => 'USPS',
            'service' => 'First-Class Mail',
            'tracked' => false,
            'trackingRequired' => false
        ];
    }

    if ($serviceId === 'tracked_bubble_mailer') {

        return [
            'type' => 'tracked_bubble_mailer',
            'name' => 'Tracked Shipping',
            'carrier' => 'USPS',
            'service' => 'Ground Advantage',
            'tracked' => true,
            'trackingRequired' => true
        ];
    }

    // Older or unidentified shipping records
    // default to requiring tracking.

    return [
        'type' => 'shipping',
        'name' => 'Shipping',
        'carrier' => '',
        'service' => 'Shipping service not recorded',
        'tracked' => true,
        'trackingRequired' => true
    ];
}

// ==========================================
// MAIN REQUEST HANDLER
// ==========================================

try {

    umask(0077);

    if (!is_dir($dir) || !is_readable($dir)) {

        throw new RuntimeException(
            'Production order storage unavailable.'
        );
    }

    // ======================================
    // LIST VERIFIED LIVE ORDERS
    // ======================================

    if ($action === 'list' && $method === 'GET') {

        $rows = [];
        $pending = 0;
        $review = 0;

        $files = glob($dir . '/SH-*.json');

        if ($files === false) {

            throw new RuntimeException(
                'Cannot list production orders.'
            );
        }

        foreach ($files as $file) {

            $reference = basename($file, '.json');

            if (!preg_match(
                '/^SH-[A-F0-9]{14}$/D',
                $reference
            )) {
                continue;
            }

            $order = json_decode(
                (string)file_get_contents($file),
                true
            );

            if (
                !is_array($order) ||
                ($order['environment'] ?? '') !== 'production' ||
                ($order['reference'] ?? '') !== $reference
            ) {

                $review++;
                continue;
            }

            if (in_array(
                $order['status'] ?? '',
                ['checkout_created', 'pending'],
                true
            )) {

                $pending++;
                continue;
            }

            if (!shValidLiveOrder($order, $reference)) {

                $review++;
                continue;
            }

            $delivery = shLiveDeliveryDetails($order);

            $metaPath =
                $dir . '/' . $reference . '.fulfillment';

            $meta = [
                'status' => 'new',
                'carrier' => '',
                'tracking' => '',
                'history' => []
            ];

            if (is_file($metaPath)) {

                $savedMeta = json_decode(
                    (string)file_get_contents($metaPath),
                    true
                );

                if (!is_array($savedMeta)) {

                    $review++;
                    $meta['status'] = 'hold';

                } else {

                    $meta = $savedMeta;
                }
            }

            $items = [];

            foreach (($order['items'] ?? []) as $item) {

                if (!is_array($item)) {
                    continue;
                }

                $items[] = [
                    'id' => $item['id'] ?? '',
                    'title' => $item['title'] ?? 'Sticker',
                    'qty' => $item['qty'] ?? 0,
                    'priceCents' => $item['priceCents'] ?? 0,
                    'imageUrl' => $item['imageUrl'] ?? null
                ];
            }

            $rows[] = [

                'reference' => $reference,

                'environment' => 'production',

                'adminTest' =>
                    ($order['adminTest'] ?? false) === true,

                'paidAt' =>
                    $order['paidAt'] ?? null,

                'customerEmail' =>
                    $order['customerEmail'] ?? '',

                'customerName' =>
                    $order['shippingAddress']['name']
                    ?? $order['customerName']
                    ?? '',

                'fulfillment' =>
                    $order['fulfillment'] ?? '',

                'destinationState' =>
                    $order['destinationState'] ?? '',

                'shippingAddress' =>
                    $order['shippingAddress'] ?? null,

                'shippingService' =>
                    $delivery['type'],

                'deliveryDetails' =>
                    $delivery,

                'trackingRequired' =>
                    $delivery['trackingRequired'],

                'items' => $items,

                'fulfillmentDetails' => $meta,

                'subtotalCents' =>
                    $order['subtotalCents'],

                'shippingCents' =>
                    $order['shippingCents'],

                'taxCents' =>
                    $order['taxCents'],

                'verifiedAmountCents' =>
                    $order['verifiedAmountCents'],

                'squarePaymentId' =>
                    $order['squarePaymentId']
            ];
        }

        // Newest payments first.

        usort(
            $rows,
            static fn($a, $b) => strcmp(
                (string)$b['paidAt'],
                (string)$a['paidAt']
            )
        );

        $summary = [

            'orders' => count($rows),

            'pending' => $pending,

            'review' => $review,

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
            ),

            'openOrders' => count(
                array_filter(
                    $rows,
                    static fn($row) =>
                        ($row['fulfillmentDetails']['status']
                            ?? 'new') !== 'completed'
                )
            ),

            'envelopeOrders' => count(
                array_filter(
                    $rows,
                    static fn($row) =>
                        $row['shippingService']
                            === 'standard_envelope'
                )
            ),

            'trackedOrders' => count(
                array_filter(
                    $rows,
                    static fn($row) =>
                        $row['trackingRequired'] === true
                )
            ),

            'pickupOrders' => count(
                array_filter(
                    $rows,
                    static fn($row) =>
                        $row['fulfillment'] === 'pickup'
                )
            )
        ];

        $page = max(
            1,
            min(100000, (int)($_GET['page'] ?? 1))
        );

        json_response(200, [
            'ok' => true,
            'environment' => 'production',
            'summary' => $summary,
            'page' => $page,
            'pageSize' => 100,
            'rows' => array_slice(
                $rows,
                ($page - 1) * 100,
                100
            )
        ]);
    }

    // ======================================
    // SAVE LIVE FULFILLMENT DETAILS
    // ======================================

    if ($action === 'save') {

        if ($method !== 'POST') {

            json_response(405, [
                'ok' => false,
                'error' => 'POST required.'
            ]);
        }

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

        $reference = $_POST['reference'] ?? '';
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
            !is_string($reference) ||
            !preg_match('/^SH-[A-F0-9]{14}$/D', $reference) ||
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

        $tracking = trim($tracking);

        $file = $dir . '/' . $reference . '.json';

        $order = is_file($file)

            ? json_decode(
                (string)file_get_contents($file),
                true
            )

            : null;

        if (
            !is_array($order) ||
            !shValidLiveOrder($order, $reference)
        ) {

            json_response(404, [
                'ok' => false,
                'error' => 'Verified production order not found.'
            ]);
        }

        $delivery = shLiveDeliveryDetails($order);

        // ==================================
        // LOCAL PICKUP
        // ==================================

        if (($order['fulfillment'] ?? '') === 'pickup') {

            $carrier = '';
            $tracking = '';

            if ($status === 'shipped') {

                json_response(422, [
                    'ok' => false,
                    'error' => 'Pickup orders cannot be shipped.'
                ]);
            }

        // ==================================
        // SHIPPING
        // ==================================

        } elseif (
            ($order['fulfillment'] ?? '') === 'shipping'
        ) {

            // Standard envelopes are mailed
            // without package tracking.

            if ($delivery['trackingRequired'] === false) {

                $carrier = 'USPS';
                $tracking = '';

            } else {

                // USPS Ground Advantage requires tracking.
                // Older records also require tracking.

                if (
                    $delivery['type']
                        === 'tracked_bubble_mailer'
                ) {
                    $carrier = 'USPS';
                }

                if (
                    in_array(
                        $status,
                        ['shipped', 'completed'],
                        true
                    ) &&
                    (
                        $carrier === '' ||
                        !preg_match('/[A-Za-z0-9]/', $tracking)
                    )
                ) {

                    json_response(422, [
                        'ok' => false,
                        'error' =>
                            'Enter a carrier and tracking number.'
                    ]);
                }
            }

        } else {

            json_response(422, [
                'ok' => false,
                'error' => 'Unknown fulfillment method.'
            ]);
        }

        // ==================================
        // SAVE UNDER EXCLUSIVE LOCK
        // ==================================

        $lock = fopen(
            $dir . '/.live-fulfillment.lock',
            'c'
        );

        if (!$lock || !flock($lock, LOCK_EX)) {

            throw new RuntimeException(
                'Fulfillment lock unavailable.'
            );
        }

        try {

            $path =
                $dir . '/' . $reference . '.fulfillment';

            $old = is_file($path)

                ? json_decode(
                    (string)file_get_contents($path),
                    true,
                    32,
                    JSON_THROW_ON_ERROR
                )

                : [];

            if (!is_array($old)) {

                throw new RuntimeException(
                    'Invalid fulfillment record.'
                );
            }

            $entry = [

                'status' => $status,

                'carrier' => $carrier,

                'tracking' => $tracking,

                'shippingService' =>
                    $delivery['type'],

                'trackingRequired' =>
                    $delivery['trackingRequired'],

                'updatedAt' => gmdate('c')
            ];

            $history = $old['history'] ?? [];

            if (!is_array($history)) {

                throw new RuntimeException(
                    'Invalid fulfillment history.'
                );
            }

            // Avoid duplicate history entries.

            if (
                ($old['status'] ?? 'new') === $status &&
                ($old['carrier'] ?? '') === $carrier &&
                ($old['tracking'] ?? '') === $tracking &&
                ($old['shippingService'] ?? null)
                    === $delivery['type'] &&
                ($old['trackingRequired'] ?? null)
                    === $delivery['trackingRequired']
            ) {

                $entry = $old;

            } else {

                $history[] = $entry;

                $entry['history'] = $history;

                $tmp = tempnam(
                    $dir,
                    '.live-fulfillment-'
                );

                if ($tmp === false) {

                    throw new RuntimeException(
                        'Cannot prepare fulfillment record.'
                    );
                }

                try {

                    $json = json_encode(
                        $entry,
                        JSON_PRETTY_PRINT |
                        JSON_THROW_ON_ERROR
                    );

                    if (
                        file_put_contents(
                            $tmp,
                            $json,
                            LOCK_EX
                        ) !== strlen($json) ||
                        !rename($tmp, $path)
                    ) {

                        throw new RuntimeException(
                            'Cannot save fulfillment.'
                        );
                    }

                    @chmod($path, 0600);

                } finally {

                    if (is_file($tmp)) {
                        @unlink($tmp);
                    }
                }
            }

        } finally {

            flock($lock, LOCK_UN);
            fclose($lock);
        }

        json_response(200, [
            'ok' => true,
            'environment' => 'production',
            'fulfillment' => $entry
        ]);
    }

    // ======================================
    // UNKNOWN REQUEST
    // ======================================

    json_response(404, [
        'ok' => false,
        'error' => 'Unknown Live Orders action.'
    ]);

} catch (Throwable $e) {

    error_log(
        'StickerHaven Live Orders: '
        . $e->getMessage()
    );

    json_response(503, [
        'ok' => false,
        'error' =>
            'Live Order Manager temporarily unavailable.'
    ]);
}