<?php
// ==========================================
// STICKERHAVEN PRODUCTION CHECKOUT V2
// Square + USPS + Tax + Studio
// ==========================================

ini_set('display_errors', '0');
ini_set('log_errors', '1');

$checkoutBufferLevel = ob_get_level();

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

// ==========================================
// JSON RESPONSE
// ==========================================

function liveCheckoutReply(
    int $code,
    array $data
): never {

    global $checkoutBufferLevel;

    while (ob_get_level() > $checkoutBufferLevel) {
        ob_end_clean();
    }

    http_response_code($code);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE |
        JSON_THROW_ON_ERROR
    );

    exit;
}

// ==========================================
// SQUARE PRODUCTION API
// ==========================================

function shLiveSquareRequest(
    array $config,
    string $path,
    ?array $payload = null,
    string $method = 'GET'
): array {

    if (!function_exists('curl_init')) {

        throw new RuntimeException(
            'PHP cURL is unavailable.'
        );
    }

    $ch = curl_init(
        'https://connect.squareup.com' . $path
    );

    if ($ch === false) {

        throw new RuntimeException(
            'Cannot initialize Square connection.'
        );
    }

    $options = [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_CONNECTTIMEOUT => 10,

        CURLOPT_TIMEOUT => 30,

        CURLOPT_SSL_VERIFYPEER => true,

        CURLOPT_SSL_VERIFYHOST => 2,

        CURLOPT_FOLLOWLOCATION => false,

        CURLOPT_CUSTOMREQUEST => $method,

        CURLOPT_HTTPHEADER => [

            'Authorization: Bearer '
                . $config['access_token'],

            'Square-Version: 2026-11-18',

            'Content-Type: application/json',

            'Accept: application/json'
        ]
    ];

    if ($payload !== null) {

        $options[CURLOPT_POSTFIELDS] = json_encode(
            $payload,
            JSON_THROW_ON_ERROR
        );
    }

    curl_setopt_array($ch, $options);

    $body = curl_exec($ch);

    $status = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    curl_close($ch);

    if (
        !is_string($body) ||
        $status < 200 ||
        $status >= 300
    ) {

        throw new RuntimeException(
            'Square API request failed: HTTP '
            . $status
        );
    }

    $result = json_decode(
        $body,
        true,
        32,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($result)) {

        throw new RuntimeException(
            'Invalid Square response.'
        );
    }

    return $result;
}

// ==========================================
// VALIDATE HTTP REQUEST
// ==========================================

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {

    liveCheckoutReply(405, [

        'ok' => false,

        'error' => 'POST required.'
    ]);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (
    $origin !== '' &&
    !in_array($origin, [

        'https://sticker-haven.com',

        'https://www.sticker-haven.com'

    ], true)
) {

    liveCheckoutReply(403, [

        'ok' => false,

        'error' => 'Invalid request origin.'
    ]);
}

if (!str_starts_with(

    strtolower(
        $_SERVER['CONTENT_TYPE'] ?? ''
    ),

    'application/json'

)) {

    liveCheckoutReply(415, [

        'ok' => false,

        'error' => 'JSON required.'
    ]);
}

$raw = file_get_contents(

    'php://input',

    false,

    null,

    0,

    16001
);

if (
    !is_string($raw) ||
    strlen($raw) > 16000
) {

    liveCheckoutReply(413, [

        'ok' => false,

        'error' => 'Invalid cart size.'
    ]);
}

// Track newly created payment links so failed
// local orders can be cleaned up.

$createdLinkId = null;

$config = null;

try {

    umask(0077);

    $root = dirname(__DIR__, 2);

    // ======================================
    // LOAD PRODUCTION CONFIGURATION
    // ======================================

    $configFile =

        $root
        . '/stickerhaven-secrets/square-production.php';

    if (!is_readable($configFile)) {

        throw new RuntimeException(
            'Production configuration missing.'
        );
    }

    $config = require $configFile;

    if (
        !is_array($config) ||
        ($config['environment'] ?? '') !== 'production' ||
        ($config['currency'] ?? '') !== 'USD' ||
        empty($config['access_token']) ||
        empty($config['location_id']) ||
        empty($config['webhook_signature_key']) ||
        str_starts_with(
            $config['access_token'],
            'PASTE_'
        ) ||
        str_starts_with(
            $config['location_id'],
            'PASTE_'
        ) ||
        str_starts_with(
            $config['webhook_signature_key'],
            'PASTE_'
        ) ||
        ($config['webhook_url'] ?? '') !==
            'https://sticker-haven.com/api/square-live-webhook.php'
    ) {

        throw new RuntimeException(
            'Production configuration incomplete.'
        );
    }

    // ======================================
    // PUBLIC CHECKOUT SAFETY SWITCH
    // ======================================

    $adminTest = false;

    if (($config['enabled'] ?? false) !== true) {

        if (
            ($config['admin_test_enabled'] ?? false)
                !== true
        ) {

            liveCheckoutReply(503, [

                'ok' => false,

                'error' =>
                    'StickerHaven checkout is coming soon.'
            ]);
        }

        require_once __DIR__ . '/_core.php';

        api_session();

        $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

        if (
            !same_site_origin() ||
            session_status() !== PHP_SESSION_ACTIVE ||
            empty($_SESSION['admin']) ||
            empty($_SESSION['csrf']) ||
            !is_string($csrf) ||
            !hash_equals($_SESSION['csrf'], $csrf)
        ) {

            liveCheckoutReply(503, [

                'ok' => false,

                'error' =>
                    'StickerHaven checkout is coming soon.'
            ]);
        }

        $adminTest = true;

        session_write_close();
    }

    require_once __DIR__ . '/_products.php';

    require_once $root
        . '/.stickerhaven-private/calculate-shipping.php';

    // ======================================
    // DECODE CUSTOMER REQUEST
    // ======================================

    try {

        $input = json_decode(

            $raw,

            true,

            32,

            JSON_THROW_ON_ERROR
        );

    } catch (JsonException $e) {

        liveCheckoutReply(400, [

            'ok' => false,

            'error' => 'Invalid JSON request.'
        ]);
    }

    if (!is_array($input)) {

        liveCheckoutReply(400, [

            'ok' => false,

            'error' => 'Invalid checkout request.'
        ]);
    }

    $items = $input['items'] ?? null;

    $method = $input['fulfillment'] ?? '';

    $action = $input['action'] ?? '';

    $shippingService =
        $input['shippingService'] ?? '';

    if (!in_array(

        $action,

        ['shipping_options', 'quote', 'checkout'],

        true

    )) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' => 'Invalid checkout action.'
        ]);
    }

    if (
        !is_array($items) ||
        count($items) < 1 ||
        count($items) > 50 ||
        !is_string($shippingService) ||
        !in_array(
            $method,
            ['shipping', 'pickup'],
            true
        )
    ) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' => 'Invalid cart or delivery method.'
        ]);
    }

    // ======================================
    // CUSTOMER CONTACT INFORMATION
    // ======================================

    $email = $input['customerEmail']
        ?? $input['email']
        ?? '';

    $customerName =
        $input['customerName'] ?? '';

    if (
        !is_string($email) ||
        !is_string($customerName) ||
        strlen($customerName) > 120 ||
        preg_match(
            '/[\x00-\x1F\x7F]/',
            $customerName
        )
    ) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'Invalid customer contact information.'
        ]);
    }

    $email = trim($email);

    $customerName = trim($customerName);

    if (
        strlen($email) > 254 ||
        (
            $email !== '' &&
            !filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            )
        ) ||
        (
            $action === 'checkout' &&
            $email === ''
        )
    ) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'Enter a valid email for your order confirmation.'
        ]);
    }

    // ======================================
    // LOAD PUBLISHED PRODUCTS
    // ======================================

    $catalog = [];

    foreach (product_list() as $product) {

        if (
            !empty($product['published']) &&
            isset($product['id'])
        ) {

            $catalog[$product['id']] =
                $product;
        }
    }

    $seen = [];

    $lines = [];

    $savedItems = [];

    $subtotalCents = 0;

    $totalQuantity = 0;

    foreach ($items as $item) {

        if (!is_array($item)) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' => 'Invalid cart item.'
            ]);
        }

        $id = $item['id'] ?? null;

        $qty = $item['qty'] ?? null;

        if (
            !is_string($id) ||
            !product_id_ok($id) ||
            !is_int($qty) ||
            $qty < 1 ||
            $qty > 500 ||
            isset($seen[$id])
        ) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Invalid sticker or quantity.'
            ]);
        }

        $seen[$id] = true;

        $totalQuantity += $qty;

        if ($totalQuantity > 500) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Please contact us for large custom orders.'
            ]);
        }

        $product = $catalog[$id] ?? null;

        if ($product === null) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'A sticker is no longer available.'
            ]);
        }

        // Prices come from the server, never
        // from the customer's browser.

        $price = $product['priceCents'] ?? null;

        $stock = $product['stock'] ?? null;

        if (
            !is_int($price) ||
            $price < 1 ||
            $price > 9999999 ||
            (
                $stock !== null &&
                (
                    !is_int($stock) ||
                    $stock < $qty
                )
            )
        ) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Price or availability changed. Refresh your cart.'
            ]);
        }

        $subtotalCents += $price * $qty;

        // Conservative initial order limit.

        if ($subtotalCents > 50000) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Please contact us for orders over $500.'
            ]);
        }

        $title = (string)(
            $product['title'] ?? 'Sticker'
        );

        $squareTitle = function_exists('mb_substr')

            ? mb_substr($title, 0, 120)

            : substr($title, 0, 120);

        $lines[] = [

            'name' => $squareTitle,

            'quantity' => (string)$qty,

            'base_price_money' => [

                'amount' => $price,

                'currency' => 'USD'
            ],

            'note' => 'StickerHaven ' . $id
        ];

        $savedItems[] = [

            'id' => $id,

            'title' => $title,

            'qty' => $qty,

            'priceCents' => $price,

            'imageUrl' =>

                $product['imageUrl'] ?? null
        ];
    }

    // ======================================
    // VALIDATE SHIPPING ADDRESS
    // ======================================

    $address = null;

    $state = 'WI';

    if ($method === 'shipping') {

        $rawAddress = $input['address'] ?? null;

        if (!is_array($rawAddress)) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Enter your shipping address.'
            ]);
        }

        $address = [];

        foreach ([

            'name',

            'street',

            'unit',

            'city',

            'state',

            'zip'

        ] as $field) {

            $value = $rawAddress[$field] ?? '';

            if (
                !is_string($value) ||
                strlen($value) > 120 ||
                preg_match(
                    '/[\x00-\x1F\x7F]/',
                    $value
                )
            ) {

                liveCheckoutReply(422, [

                    'ok' => false,

                    'error' =>
                        'Invalid shipping address.'
                ]);
            }

            $address[$field] = trim($value);

            if (
                $field !== 'unit' &&
                $address[$field] === ''
            ) {

                liveCheckoutReply(422, [

                    'ok' => false,

                    'error' =>
                        'Complete all required shipping fields.'
                ]);
            }
        }

        $address['state'] =

            strtoupper($address['state']);

        if (
            !preg_match(
                '/^[A-Z]{2}$/D',
                $address['state']
            ) ||
            !preg_match(
                '/^\d{5}(?:-\d{4})?$/D',
                $address['zip']
            )
        ) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Invalid state or ZIP code.'
            ]);
        }

        $address['country'] = 'US';

        $state = $address['state'];

        $customerName = $address['name'];

        // Only approved tax destinations.

        if (!in_array(

            $state,

            $config['approved_shipping_states']
                ?? [],

            true

        )) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Online shipping is not available to '
                    . 'your state yet. Please contact us.'
            ]);
        }

    } else {

        // Pickup requires a real tax location.

        if (
            ($config['pickup_enabled'] ?? false)
                !== true ||
            empty($config['pickup_street']) ||
            empty($config['pickup_zip'])
        ) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Local pickup is temporarily unavailable.'
            ]);
        }

        if (
            $action === 'checkout' &&
            $customerName === ''
        ) {

            liveCheckoutReply(422, [

                'ok' => false,

                'error' =>
                    'Enter your name for local pickup.'
            ]);
        }
    }

    // ======================================
    // DYNAMIC SHIPPING CALCULATION
    // ======================================

    $shippingCents = 0;

    $shippingDetails = null;

    $shippingOptions = [];

    try {

        if ($method === 'shipping') {

            // Uses actual saved Studio profiles.

            $shippingResult = shCalculateShipping(

                $savedItems,

                $subtotalCents,

                $address['zip']
            );

            $shippingOptions =
                $shippingResult['options'] ?? [];

        } else {

            $settings = shShippingSettings();

            if (
                ($settings['pickupEnabled'] ?? false)
                    !== true
            ) {

                throw new RuntimeException(
                    'Local pickup is unavailable.'
                );
            }

            $shippingOptions = [[

                'id' => 'local_pickup',

                'name' => 'Local Pickup',

                'carrier' => null,

                'service' => 'Local Pickup',

                'packaging' => null,

                'tracked' => false,

                'postageCents' => 0,

                'handlingCents' => 0,

                'discountCents' => 0,

                'shippingCents' => 0,

                'liveRate' => false
            ]];
        }

    } catch (Throwable $e) {

        error_log(
            'StickerHaven shipping calculation unavailable.'
        );

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'Delivery is unavailable for this order. '
                . 'Please contact StickerHaven.'
        ]);
    }

    if (!$shippingOptions) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'No delivery options are available.'
        ]);
    }

    // Return services before creating payment.

    if ($action === 'shipping_options') {

        liveCheckoutReply(200, [

            'ok' => true,

            'environment' => 'production',

            'subtotalCents' => $subtotalCents,

            'shippingOptions' => $shippingOptions
        ]);
    }

    if ($method === 'pickup') {

        $shippingService = 'local_pickup';
    }

    foreach ($shippingOptions as $option) {

        if (
            ($option['id'] ?? '') ===
                $shippingService
        ) {

            $shippingDetails = $option;

            break;
        }
    }

    if ($shippingDetails === null) {

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'Select an available shipping method.',

            'shippingOptions' => $shippingOptions
        ]);
    }

    $shippingCents =

        $shippingDetails['shippingCents'] ?? null;

    if (
        !is_int($shippingCents) ||
        $shippingCents < 0
    ) {

        throw new RuntimeException(
            'Invalid calculated shipping price.'
        );
    }

    // ======================================
    // CALCULATE SALES TAX
    // ======================================

    $taxRoot =

        $root . '/.stickerhaven-private/tax';

    require_once

        $taxRoot . '/lookup-address.php';

    try {

        $rate = null;

        if ($state === 'WI') {

            $jurisdiction =

                $method === 'pickup'

                ? lookupWisconsinAddress(

                    $config['pickup_street'],

                    $config['pickup_zip']

                )

                : lookupWisconsinAddress(

                    $address['street'],

                    substr($address['zip'], 0, 5)

                );

            if (
                ($jurisdiction['lookupMethod'] ?? '')
                    !== 'street_address' ||
                !empty(
                    $jurisdiction['specialTaxReviewRequired']
                )
            ) {

                throw new RuntimeException(
                    'Tax jurisdiction requires review.'
                );
            }

            $rate =
                $jurisdiction['totalRateBps'];
        }

        $tax = calculateTax(

            $state,

            $subtotalCents,

            $shippingCents,

            $rate
        );

        if (
            !is_int($tax['taxCents'] ?? null) ||
            !is_int($tax['totalCents'] ?? null) ||
            $tax['taxCents'] < 0 ||
            !is_numeric(
                $tax['taxRatePercent'] ?? null
            ) ||
            !is_finite(
                (float)$tax['taxRatePercent']
            ) ||
            $tax['taxRatePercent'] < 0 ||
            $tax['totalCents'] !==
                $subtotalCents +
                $shippingCents +
                $tax['taxCents']
        ) {

            throw new RuntimeException(
                'Invalid tax totals.'
            );
        }

    } catch (Throwable $e) {

        error_log(
            'StickerHaven live tax calculation failed.'
        );

        liveCheckoutReply(422, [

            'ok' => false,

            'error' =>
                'Unable to calculate tax. '
                . 'Please check your address.'
        ]);
    }

    // ======================================
    // BUILD COMPLETE ORDER QUOTE
    // ======================================

    $quote = [

        'subtotalCents' => $subtotalCents,

        'shippingCents' => $shippingCents,

        'shippingService' => $shippingService,

        'shippingDetails' => $shippingDetails,

        'taxCents' => $tax['taxCents'],

        'taxRatePercent' => $tax['taxRatePercent'],

        'totalCents' => $tax['totalCents'],

        'state' => $state,

        'fulfillment' => $method
    ];

    // Bind the quote to server-verified prices,
    // destination, shipping selection and totals.

    $quoteKey = hash_hmac(

        'sha256',

        json_encode(

            [
                $savedItems,

                $address,

                $quote
            ],

            JSON_THROW_ON_ERROR
        ),

        $config['access_token']
    );

    if ($action === 'quote') {

        liveCheckoutReply(200, [

            'ok' => true,

            'quote' => $quote,

            'quoteKey' => $quoteKey
        ]);
    }

    // ======================================
    // VERIFY CUSTOMER APPROVED TOTAL
    // ======================================

    if (
        !is_string($input['quoteKey'] ?? null) ||
        !hash_equals(
            $quoteKey,
            $input['quoteKey']
        )
    ) {

        liveCheckoutReply(409, [

            'ok' => false,

            'error' =>
                'Shipping, prices or tax changed. '
                . 'Calculate your total again.'
        ]);
    }

    // ======================================
    // VERIFY PRIVATE ORDER STORAGE
    // ======================================

    $dir =

        $root
        . '/.stickerhaven-private/square-live-orders';

    if (
        !is_dir($dir) ||
        !is_writable($dir)
    ) {

        throw new RuntimeException(
            'Production order storage unavailable.'
        );
    }

    // ======================================
    // GENERATE ORDER REFERENCE
    // ======================================

    $reference =

        'SH-' . strtoupper(
            bin2hex(random_bytes(7))
        );

    $confirmationToken =

        bin2hex(random_bytes(24));

    // ======================================
    // ADD SHIPPING TO SQUARE ORDER
    // ======================================

    if ($shippingCents > 0) {

        $lines[] = [

            'name' =>

                'Shipping - '
                . $shippingDetails['name'],

            'quantity' => '1',

            'base_price_money' => [

                'amount' => $shippingCents,

                'currency' => 'USD'
            ]
        ];
    }

    // ======================================
    // CREATE REAL SQUARE PAYMENT LINK
    // ======================================

    $payload = [

        'idempotency_key' =>

            bin2hex(random_bytes(16)),

        'order' => [

            'location_id' =>

                $config['location_id'],

            'reference_id' =>

                $reference
                . '-'
                . strtoupper($method),

            'line_items' => $lines
        ],

        'checkout_options' => [

            'allow_tipping' => false,

            'ask_for_shipping_address' => false,

            'redirect_url' =>

                'https://sticker-haven.com/live-checkout-success.html'

                . '?ref='
                . rawurlencode($reference)

                . '&token='
                . rawurlencode($confirmationToken)
        ],

        'pre_populated_data' => [

            'buyer_email' => $email
        ]
    ];

    // Apply the calculated sales tax.
    // Square's total must match our quote.

    if ($tax['taxRatePercent'] > 0) {

        $payload['order']['taxes'] = [[

            'uid' => 'sh-sales-tax',

            'name' => 'Sales tax',

            'type' => 'ADDITIVE',

            'scope' => 'ORDER',

            'percentage' =>

                (string)$tax['taxRatePercent']
        ]];
    }

    $reply = shLiveSquareRequest(

        $config,

        '/v2/online-checkout/payment-links',

        $payload,

        'POST'
    );

    $link = $reply['payment_link'] ?? [];

    $url = $link['url'] ?? '';

    $squareOrderId = $link['order_id'] ?? '';

    $createdLinkId = $link['id'] ?? null;

    // Production links only.

    if (
        !is_string($url) ||
        parse_url($url, PHP_URL_SCHEME) !== 'https' ||
        parse_url($url, PHP_URL_HOST) !== 'square.link' ||
        !is_string($squareOrderId) ||
        $squareOrderId === '' ||
        !is_string($createdLinkId) ||
        $createdLinkId === ''
    ) {

        throw new RuntimeException(
            'Unexpected Square production response.'
        );
    }

    // ======================================
    // VERIFY SQUARE ORDER TOTAL
    // ======================================

    $squareOrder = null;

    foreach (

        ($reply['related_resources']['orders'] ?? [])

        as $candidate
    ) {

        if (
            ($candidate['id'] ?? '') ===
                $squareOrderId
        ) {

            $squareOrder = $candidate;

            break;
        }
    }

    if ($squareOrder === null) {

        $verified = shLiveSquareRequest(

            $config,

            '/v2/orders/'

            . rawurlencode($squareOrderId)
        );

        $squareOrder =

            $verified['order'] ?? null;
    }

    if (
        ($squareOrder['id'] ?? '') !==
            $squareOrderId ||

        ($squareOrder['location_id'] ?? '') !==
            $config['location_id'] ||

        ($squareOrder['total_money']['currency'] ?? '')
            !== 'USD' ||

        ($squareOrder['total_money']['amount'] ?? null)
            !== $tax['totalCents'] ||

        ($squareOrder['total_tax_money']['amount'] ?? 0)
            !== $tax['taxCents']
    ) {

        throw new RuntimeException(
            'Square total differs from verified checkout quote.'
        );
    }

    // ======================================
    // BUILD PRIVATE PRODUCTION ORDER
    // ======================================

    $record = [

        'reference' => $reference,

        'status' => 'checkout_created',

        'environment' => 'production',

        'adminTest' => $adminTest,

        'squareOrderId' => $squareOrderId,

        'squarePaymentLinkId' => $createdLinkId,

        'customerName' => $customerName,

        'customerEmail' => $email,

        'fulfillment' => $method,

        'shippingService' => $shippingService,

        'shippingDetails' => $shippingDetails,

        'items' => $savedItems,

        'subtotalCents' => $subtotalCents,

        'shippingCents' => $shippingCents,

        'taxCents' => $tax['taxCents'],

        'taxRatePercent' =>

            $tax['taxRatePercent'],

        'destinationState' => $state,

        'shippingAddress' => $address,

        'totalCents' => $tax['totalCents'],

        'receiptTokenHash' =>

            hash('sha256', $confirmationToken),

        'createdAt' => gmdate('c')
    ];

    // ======================================
    // SAVE ORDER ATOMICALLY
    // ======================================

    $file =

        $dir . '/' . $reference . '.json';

    $temp = tempnam(

        $dir,

        '.live-order-'
    );

    if ($temp === false) {

        throw new RuntimeException(
            'Cannot prepare production order.'
        );
    }

    try {

        $json = json_encode(

            $record,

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

            !rename($temp, $file)
        ) {

            throw new RuntimeException(
                'Cannot save production order.'
            );
        }

        @chmod($file, 0600);

    } finally {

        if (is_file($temp)) {

            @unlink($temp);
        }
    }

    // Order is now safely stored.
    // Do not delete its payment link.

    $createdLinkId = null;

    // ======================================
    // REDIRECT CUSTOMER TO SQUARE
    // ======================================

    liveCheckoutReply(200, [

        'ok' => true,

        'environment' => 'production',

        'checkoutUrl' => $url,

        'reference' => $reference,

        'quote' => $quote
    ]);

} catch (Throwable $e) {

    // If Square created a payment link but the
    // order failed validation or storage,
    // attempt to remove the unused link.

    if (
        is_string($createdLinkId) &&
        $createdLinkId !== '' &&
        is_array($config)
    ) {

        try {

            shLiveSquareRequest(

                $config,

                '/v2/online-checkout/payment-links/'

                . rawurlencode($createdLinkId),

                null,

                'DELETE'
            );

        } catch (Throwable $cleanupError) {

            error_log(
                'StickerHaven unused payment link needs review: '
                . $createdLinkId
            );
        }
    }

    error_log(

        'StickerHaven production checkout: '

        . $e->getMessage()
    );

    liveCheckoutReply(500, [

        'ok' => false,

        'error' =>
            'Checkout is temporarily unavailable. '
            . 'Please try again or contact support.'
    ]);
}