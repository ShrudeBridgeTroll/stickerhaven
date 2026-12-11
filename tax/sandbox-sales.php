
<?php
declare(strict_types=1);

// StickerHaven sandbox sales ledger.
// Never writes to the real nexus database.

function shSandboxSalesDatabase(): PDO
{
    umask(0077);

    $db = new PDO(
        'sqlite:' . __DIR__ . '/sandbox-sales.sqlite',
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

    $db->exec("
        CREATE TABLE IF NOT EXISTS sales (
            order_id TEXT PRIMARY KEY,
            payment_id TEXT NOT NULL UNIQUE,
            state TEXT NOT NULL,
            subtotal_cents INTEGER NOT NULL,
            shipping_cents INTEGER NOT NULL,
            tax_cents INTEGER NOT NULL,
            total_cents INTEGER NOT NULL,
            sale_date TEXT NOT NULL,
            recorded_at TEXT NOT NULL
        )
    ");

    return $db;
}

// ==========================================
// RECORD A VERIFIED SANDBOX SALE
// ==========================================

function shRecordSandboxSale(array $order): bool
{
    if (
        ($order['environment'] ?? '') !== 'sandbox' ||
        ($order['status'] ?? '') !== 'paid_sandbox'
    ) {
        return false;
    }

    $reference = $order['reference'] ?? '';
    $paymentId = $order['squarePaymentId'] ?? '';

    if (
        !is_string($reference) ||
        !preg_match('/^SH-[A-F0-9]{14}$/D', $reference) ||
        !is_string($paymentId) ||
        !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $paymentId)
    ) {
        throw new RuntimeException('Invalid sale identity.');
    }

    $subtotal = $order['subtotalCents'] ?? null;
    $shipping = $order['shippingCents'] ?? null;
    $tax = $order['taxCents'] ?? null;
    $total = $order['verifiedAmountCents'] ?? null;

    if (
        !is_int($subtotal) ||
        !is_int($shipping) ||
        !is_int($tax) ||
        !is_int($total) ||
        min($subtotal, $shipping, $tax) < 0 ||
        $total < 1 ||
        $subtotal + $shipping + $tax !== $total
    ) {
        throw new RuntimeException('Sale amount mismatch.');
    }

    $state = ($order['fulfillment'] ?? '') === 'pickup'
        ? 'WI'
        : ($order['destinationState']
            ?? $order['shippingAddress']['state']
            ?? '');

    $validStates = explode(' ', 
        'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN ' .
        'IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH ' .
        'NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT ' .
        'VT VA WA WV WI WY'
    );

    if (
        !is_string($state) ||
        !in_array($state, $validStates, true)
    ) {
        throw new RuntimeException('Invalid destination state.');
    }

    $paidAt = $order['paidAt'] ?? '';

    if (
        !is_string($paidAt) ||
        $paidAt === ''
    ) {
        throw new RuntimeException('Missing payment date.');
    }

    $date = new DateTimeImmutable($paidAt);

    $saleDate = $date->setTimezone(
        new DateTimeZone('America/Chicago')
    )->format('Y-m-d');

    $db = shSandboxSalesDatabase();

    $stmt = $db->prepare("
        INSERT INTO sales (
            order_id,
            payment_id,
            state,
            subtotal_cents,
            shipping_cents,
            tax_cents,
            total_cents,
            sale_date,
            recorded_at
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT DO NOTHING
    ");

    $stmt->execute([
        $reference,
        $paymentId,
        $state,
        $subtotal,
        $shipping,
        $tax,
        $total,
        $saleDate,
        gmdate('c')
    ]);

    return $stmt->rowCount() === 1;
}

// ==========================================
// RECONCILE EXISTING VERIFIED TEST ORDERS
// ==========================================

function shSyncSandboxSales(string $directory): array
{
    $result = [
        'added' => 0,
        'existing' => 0,
        'skipped' => 0,
        'errors' => 0
    ];

    if (!is_dir($directory)) {
        return $result;
    }

    if (!is_readable($directory)) {
        throw new RuntimeException('Order directory unavailable.');
    }

    foreach (glob($directory . '/SH-*.json') ?: [] as $file) {

        try {

            $order = json_decode(
                (string)file_get_contents($file),
                true,
                32,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($order)) {
                throw new RuntimeException('Invalid order.');
            }

            if (
                ($order['environment'] ?? '') !== 'sandbox' ||
                ($order['status'] ?? '') !== 'paid_sandbox'
            ) {
                $result['skipped']++;
                continue;
            }

            if (
                ($order['reference'] ?? '') . '.json'
                    !== basename($file)
            ) {
                throw new RuntimeException('Order reference mismatch.');
            }

            if (shRecordSandboxSale($order)) {
                $result['added']++;
            } else {
                $result['existing']++;
            }

        } catch (Throwable $e) {

            $result['errors']++;

            error_log(
                'StickerHaven sandbox sales: ' .
                $e->getMessage()
            );
        }
    }

    return $result;
}

// ==========================================
// SANDBOX SALES SUMMARY
// ==========================================

function shSandboxSalesSummary(): array
{
    $db = shSandboxSalesDatabase();

    $summary = $db->query("
        SELECT
            COUNT(*) AS orders,
            COALESCE(SUM(subtotal_cents), 0) AS merchandiseCents,
            COALESCE(SUM(shipping_cents), 0) AS shippingCents,
            COALESCE(SUM(tax_cents), 0) AS taxCents,
            COALESCE(SUM(total_cents), 0) AS paidCents
        FROM sales
    ")->fetch();

    $states = $db->query("
        SELECT
            state,
            COUNT(*) AS orders,
            SUM(subtotal_cents) AS merchandiseCents,
            SUM(shipping_cents) AS shippingCents,
            SUM(tax_cents) AS taxCents,
            SUM(total_cents) AS paidCents
        FROM sales
        GROUP BY state
        ORDER BY state
    ")->fetchAll();

    return [
        'environment' => 'sandbox',
        'summary' => $summary,
        'states' => $states
    ];
}
