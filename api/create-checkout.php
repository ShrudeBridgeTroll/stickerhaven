<?php
declare(strict_types=1);

// StickerHaven Square Sandbox Checkout
// TEST PAYMENTS ONLY - not for production.

// Keep notices and accidental output from corrupting the JSON API.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$checkoutBufferLevel = ob_get_level();
ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function checkout_reply(int $code, array $data): never {
    global $checkoutBufferLevel;
    while (ob_get_level() > $checkoutBufferLevel) {
        $unexpected = ob_get_clean();
        if (is_string($unexpected) && trim($unexpected) !== '') {
            error_log('StickerHaven checkout: unexpected output suppressed (' . strlen($unexpected) . ' bytes)');
        }
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

// Only POST requests can start checkout.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    checkout_reply(405, [
        'ok' => false,
        'error' => 'POST required'
    ]);
}

// Allow requests from our website.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '' && !in_array($origin, [
    'https://sticker-haven.com',
    'https://www.sticker-haven.com'
], true)) {
    checkout_reply(403, [
        'ok' => false,
        'error' => 'Invalid request origin'
    ]);
}

if (!str_starts_with(
    strtolower($_SERVER['CONTENT_TYPE'] ?? ''),
    'application/json'
)) {
    checkout_reply(415, [
        'ok' => false,
        'error' => 'JSON required'
    ]);
}

$raw = file_get_contents('php://input');

if (!is_string($raw) || strlen($raw) > 12000) {
    checkout_reply(413, [
        'ok' => false,
        'error' => 'Invalid cart size'
    ]);
}

try {
    $input = json_decode(
        $raw,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    $items = $input['items'] ?? null;
    $method = $input['fulfillment'] ?? null;
    $action = $input['action'] ?? '';
    if (!in_array($action, ['quote', 'checkout'], true)) {
        checkout_reply(422, ['ok' => false, 'error' => 'Refresh the shop before starting checkout.']);
    }

    if (
        !is_array($items) ||
        count($items) < 1 ||
        count($items) > 50 ||
        !in_array($method, ['shipping', 'pickup'], true)
    ) {
        checkout_reply(422, [
            'ok' => false,
            'error' => 'Invalid cart or delivery method'
        ]);
    }

    // Load the existing StickerHaven inventory.
    require_once __DIR__ . '/_products.php';

    // Private config outside public_html.
    $configFile = dirname(__DIR__, 2)
        . '/stickerhaven-secrets/square-config.php';

    if (!is_file($configFile)) {
        throw new RuntimeException(
            'Private Square config missing'
        );
    }

    $config = require $configFile;

    // Never use production credentials in this file.
    if (
        !is_array($config) ||
        ($config['environment'] ?? '') !== 'sandbox' ||
        !is_string($config['access_token'] ?? null) ||
        $config['access_token'] === '' ||
        $config['access_token'] ===
            'PASTE_YOUR_SANDBOX_TOKEN_HERE' ||
        !is_string($config['location_id'] ?? null) ||
        $config['location_id'] === '' ||
        ($config['currency'] ?? '') !== 'USD'
    ) {
        throw new RuntimeException(
            'Square Sandbox configuration incomplete'
        );
    }

    // Same publication rule as products.php.
    $published = array_values(array_filter(
        product_list(),
        static fn($p) => !empty($p['published'])
    ));

    // Index published products by their ID.
    $catalog = [];

    foreach ($published as $product) {
        if (isset($product['id'])) {
            $catalog[$product['id']] = $product;
        }
    }

    $seen = [];
    $lines = [];
    $savedItems = [];
    $subtotalCents = 0;

    foreach ($items as $item) {
        $id = is_array($item)
            ? ($item['id'] ?? null)
            : null;

        $qty = is_array($item)
            ? ($item['qty'] ?? null)
            : null;

        if (
            !is_string($id) ||
            !product_id_ok($id) ||
            !is_int($qty) ||
            $qty < 1 ||
            $qty > 500 ||
            isset($seen[$id])
        ) {
            checkout_reply(422, [
                'ok' => false,
                'error' => 'Invalid sticker or quantity'
            ]);
        }

        $seen[$id] = true;
        $product = $catalog[$id] ?? null;

        if ($product === null) {
            checkout_reply(422, [
                'ok' => false,
                'error' => 'One sticker is no longer published'
            ]);
        }

        $price = $product['priceCents'] ?? null;
        $stock = $product['stock'] ?? null;

        if (
            !is_int($price) ||
            $price < 1 ||
            $price > 9999999 ||
            (
                $stock !== null &&
                (!is_int($stock) || $stock < $qty)
            )
        ) {
            checkout_reply(422, [
                'ok' => false,
                'error' => 'Price or stock changed; refresh cart'
            ]);
        }

        // Prices always come from Lindsey's inventory.
        $subtotalCents += $price * $qty;

        if ($subtotalCents > 99999999) {
            checkout_reply(422, [
                'ok' => false,
                'error' => 'Cart exceeds test limit'
            ]);
        }

        // Send the real sticker price to Square.
        $lines[] = [
            'name' => substr(
                (string)$product['title'],
                0,
                120
            ),
            'quantity' => (string)$qty,
            'base_price_money' => [
                'amount' => $price,
                'currency' => 'USD'
            ],
            'note' => 'StickerHaven ' . $id
        ];

        // Save the same items in our private order.
        $savedItems[] = [
            'id' => $id,
            'qty' => $qty,
            'priceCents' => $price
        ];
    }

    // Unique test order and confirmation token.
    $reference = 'SH-'
        . strtoupper(bin2hex(random_bytes(7)));

    $confirmationToken = bin2hex(random_bytes(24));

    /*
     * SHIPPING AND LOCAL PICKUP
     *
     * SANDBOX ONLY
     *
     * Shipping: $4.99 example test charge
     * Local pickup: FREE
     *
     * Replace with Lindsey's approved shipping
     * rates before enabling real payments.
     */

    $shippingCents = $method === 'shipping' ? 499 : 0;

    // Sandbox uses a fixed test pickup jurisdiction, not a real pickup address.
    $taxRoot = dirname(__DIR__, 2) . '/.stickerhaven-private/tax';
    require_once $taxRoot . '/lookup-address.php';
    $address = null;
    if ($method === 'shipping') {
        $rawAddress = $input['address'] ?? null;
        if (!is_array($rawAddress)) {
            checkout_reply(422, ['ok' => false, 'error' => 'Enter the shipping address first.']);
        }
        $address = [];
        foreach (['name', 'street', 'unit', 'city', 'state', 'zip'] as $field) {
            $value = $rawAddress[$field] ?? '';
            if (!is_string($value) || strlen($value) > 120 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                checkout_reply(422, ['ok' => false, 'error' => 'Invalid shipping address.']);
            }
            $address[$field] = trim($value);
            if ($field !== 'unit' && $address[$field] === '') {
                checkout_reply(422, ['ok' => false, 'error' => 'Complete all required shipping fields.']);
            }
        }
        $address['state'] = strtoupper($address['state']);
        if (!preg_match('/^[A-Z]{2}$/D', $address['state']) || !preg_match('/^\d{5}(?:-\d{4})?$/D', $address['zip'])) {
            checkout_reply(422, ['ok' => false, 'error' => 'Enter a valid US state and ZIP.']);
        }
        $address['country'] = 'US';
        $state = $address['state'];
    } else {
        $state = 'WI';
    }
    try {
        $rate = null;
        if ($state === 'WI') {
            // Only street matching is allowed in this test; ZIP+4 alone is unverified.
            $jurisdiction = $method === 'pickup'
                ? lookupWisconsinAddress('215 Church Ave', '54901')
                : lookupWisconsinAddress($address['street'], substr($address['zip'], 0, 5));
            if (($jurisdiction['lookupMethod'] ?? '') !== 'street_address' || !empty($jurisdiction['specialTaxReviewRequired'])) {
                throw new RuntimeException('Jurisdiction requires review');
            }
            $rate = $jurisdiction['totalRateBps'];
        }
        $tax = calculateTax($state, $subtotalCents, $shippingCents, $rate);
    } catch (Throwable $e) {
        error_log('StickerHaven sandbox tax quote: ' . $e->getMessage());
        checkout_reply(422, ['ok' => false, 'error' => 'Unable to calculate tax for this destination. Check the street, state and ZIP.']);
    }
    $quote = [
        'subtotalCents' => $subtotalCents,
        'shippingCents' => $shippingCents,
        'taxCents' => $tax['taxCents'],
        'taxRatePercent' => $tax['taxRatePercent'],
        'totalCents' => $tax['totalCents'],
        'state' => $state,
        'fulfillment' => $method
    ];
    // Bind the preview to the exact cart, address and amount using a server secret.
    $quoteKey = hash_hmac('sha256', json_encode([$savedItems, $address, $quote], JSON_THROW_ON_ERROR), $config['access_token']);
    if ($action === 'quote') {
        checkout_reply(200, ['ok' => true, 'quote' => $quote, 'quoteKey' => $quoteKey]);
    }
    if (!is_string($input['quoteKey'] ?? null) || !hash_equals($quoteKey, $input['quoteKey'])) {
        checkout_reply(409, ['ok' => false, 'error' => 'Cart or tax changed. Calculate the total again.']);
    }
    // Address is captured by StickerHaven and saved in the private order record.
    // Do not let hosted checkout collect a different shipping destination.
    $checkoutOptions = [
        'allow_tipping' => false,
        'ask_for_shipping_address' => false,
        'redirect_url' => 'https://sticker-haven.com/checkout-success.html'
            . '?ref=' . rawurlencode($reference)
            . '&token=' . rawurlencode($confirmationToken)
    ];
    // Shipping is an explicit order line so order-scoped tax covers it.
    if ($shippingCents > 0) {
        $lines[] = ['name' => 'StickerHaven Shipping', 'quantity' => '1',
            'base_price_money' => ['amount' => $shippingCents, 'currency' => 'USD']];
    }

    /*
     * CREATE SQUARE CHECKOUT
     *
     * This combines the sticker order and
     * shipping settings into one request.
     */

    $payload = [
        'idempotency_key' => bin2hex(random_bytes(16)),

        'order' => [
            'location_id' => $config['location_id'],

            'reference_id' =>
                $reference . '-' . strtoupper($method),

            'line_items' => $lines
        ],

        'checkout_options' => $checkoutOptions
    ];

    if ($tax['taxRatePercent'] > 0) {
        $payload['order']['taxes'] = [[
            'uid' => 'sh-sales-tax', 'name' => 'Sales tax',
            'type' => 'ADDITIVE', 'scope' => 'ORDER',
            'percentage' => (string)$tax['taxRatePercent']
        ]];
    }

    // Square Sandbox endpoint only.
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL missing');
    }

    $ch = curl_init(
        'https://connect.squareupsandbox.com/v2/online-checkout/payment-links'
    );

    if ($ch === false) {
        throw new RuntimeException(
            'Unable to initialize cURL'
        );
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,

        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer '
                . $config['access_token'],

            'Square-Version: 2026-11-18',
            'Content-Type: application/json'
        ],

        CURLOPT_POSTFIELDS => json_encode(
            $payload,
            JSON_THROW_ON_ERROR
        )
    ]);

    $body = curl_exec($ch);

    $status = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    $curlError = curl_error($ch);

    unset($ch);

    if (
        !is_string($body) ||
        $status < 200 ||
        $status >= 300
    ) {
        error_log(
            'StickerHaven Square Sandbox error HTTP '
            . $status . ' '
            . $curlError . ' '
            . substr((string)$body, 0, 800)
        );

        throw new RuntimeException(
            'Square failed to create checkout link'
        );
    }

    $reply = json_decode(
        $body,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    $link = $reply['payment_link'] ?? [];

    $url = $link['url'] ?? null;

    $squareOrderId = $link['order_id'] ?? null;

    // Verify that Square returned a Sandbox link.
    if (
        !is_string($url) ||
        parse_url($url, PHP_URL_SCHEME) !== 'https' ||
        parse_url($url, PHP_URL_HOST) !==
            'sandbox.square.link' ||
        !is_string($squareOrderId) ||
        $squareOrderId === ''
    ) {
        throw new RuntimeException(
            'Unexpected Square Sandbox checkout response'
        );
    }

    // Compare Square's authoritative order totals before exposing its payment URL.
    $squareOrder = null;
    foreach (($reply['related_resources']['orders'] ?? []) as $candidate) {
        if (($candidate['id'] ?? '') === $squareOrderId) { $squareOrder = $candidate; break; }
    }
    if ($squareOrder === null) {
        $verify = curl_init('https://connect.squareupsandbox.com/v2/orders/' . rawurlencode($squareOrderId));
        if ($verify === false) { throw new RuntimeException('Cannot verify Square order'); }
        curl_setopt_array($verify, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $config['access_token'], 'Square-Version: 2026-11-18']]);
        $verifyBody = curl_exec($verify);
        $verifyStatus = (int)curl_getinfo($verify, CURLINFO_HTTP_CODE);
        unset($verify);
        if (!is_string($verifyBody) || $verifyStatus !== 200) { throw new RuntimeException('Cannot verify Square order'); }
        $squareOrder = json_decode($verifyBody, true, 32, JSON_THROW_ON_ERROR)['order'] ?? null;
    }
    if (($squareOrder['id'] ?? '') !== $squareOrderId ||
        ($squareOrder['total_money']['currency'] ?? '') !== 'USD' ||
        ($squareOrder['total_money']['amount'] ?? null) !== $tax['totalCents'] ||
        ($squareOrder['total_tax_money']['amount'] ?? null) !== $tax['taxCents']) {
        checkout_reply(409, ['ok' => false, 'error' => 'Square tax or total differs from the quote. Test payment stopped; rounding needs review.']);
    }

    /*
     * SAVE THE ORDER TO STICKERHAVEN
     *
     * This record starts as checkout_link_created.
     * Our verified webhook updates it to paid_sandbox
     * after Square confirms payment.
     */

    try {
        $dir = data_root() . '/square-test-orders';

        if (
            !is_dir($dir) &&
            !mkdir($dir, 0700, true) &&
            !is_dir($dir)
        ) {
            throw new RuntimeException(
                'Could not make test-order directory'
            );
        }

        $record = [
            'reference' => $reference,

            'status' => 'checkout_link_created',

            'environment' => 'sandbox',

            'squareOrderId' => $squareOrderId,

            'fulfillment' => $method,

            'items' => $savedItems,

            'subtotalCents' => $subtotalCents,

            // Includes shipping for webhook verification.
            'shippingCents' => $shippingCents,

            'taxCents' => $tax['taxCents'],
            'taxRatePercent' => $tax['taxRatePercent'],
            'destinationState' => $state,
            'shippingAddress' => $address,
            'totalCents' => $tax['totalCents'],

            'receiptTokenHash' =>
                hash('sha256', $confirmationToken),

            'createdAt' => gmdate('c')
        ];

        $file = $dir . '/' . $reference . '.json';

        if (
            file_put_contents(
                $file,
                json_encode(
                    $record,
                    JSON_THROW_ON_ERROR
                ),
                LOCK_EX
            ) === false
        ) {
            throw new RuntimeException(
                'Unable to store test order'
            );
        }

        @chmod($file, 0600);

    } catch (Throwable $recordError) {
        throw new RuntimeException(
            'Unable to save Square test order',
            0,
            $recordError
        );
    }

    // Give the browser the Square checkout link.
    checkout_reply(200, [
        'ok' => true,
        'checkoutUrl' => $url,
        'reference' => $reference,
        'quote' => $quote
    ]);

} catch (Throwable $e) {
    error_log(
        'StickerHaven Square checkout: '
        . $e->getMessage()
    );

    checkout_reply(500, [
        'ok' => false,
        'error' =>
            'Sandbox checkout failed; check PHP error log'
    ]);
}
