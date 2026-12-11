<?php
declare(strict_types=1);

// ==========================================
// StickerHaven Economic Nexus Tracker
// ==========================================

function openNexusDatabase(): PDO
{
    $dataDir = __DIR__ . '/data';

    if (!is_dir($dataDir)) {
        throw new RuntimeException(
            'Tax data directory does not exist.'
        );
    }

    umask(0077);

    $path = $dataDir . '/nexus-tracking.sqlite';

    $db = new PDO('sqlite:' . $path);

    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $db->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    $db->exec('PRAGMA busy_timeout = 5000');

    $db->exec(
        "CREATE TABLE IF NOT EXISTS sales (
            order_id TEXT PRIMARY KEY,
            payment_id TEXT NOT NULL UNIQUE,
            state TEXT NOT NULL,
            subtotal_cents INTEGER NOT NULL,
            shipping_cents INTEGER NOT NULL,
            tax_cents INTEGER NOT NULL,
            total_cents INTEGER NOT NULL,
            sale_date TEXT NOT NULL,
            recorded_at TEXT NOT NULL
        )"
    );

    $db->exec(
        "CREATE INDEX IF NOT EXISTS idx_sales_state_date
         ON sales (state, sale_date)"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS refunds (
            refund_id TEXT PRIMARY KEY,
            payment_id TEXT NOT NULL,
            amount_cents INTEGER NOT NULL,
            refund_date TEXT NOT NULL
        )"
    );

    return $db;
}

// ==========================================
// RECORD A COMPLETED SALE
// ==========================================

function recordCompletedSale(
    string $orderId,
    string $paymentId,
    string $state,
    int $subtotalCents,
    int $shippingCents,
    int $taxCents,
    string $saleDate
): bool {

    $state = strtoupper(trim($state));

    $rules = json_decode(
        file_get_contents(
            __DIR__ . '/state-rules.json'
        ),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!isset($rules['states'][$state])) {
        throw new InvalidArgumentException(
            'Invalid destination state.'
        );
    }

    if (
        trim($orderId) === '' ||
        trim($paymentId) === ''
    ) {
        throw new InvalidArgumentException(
            'Order and payment IDs are required.'
        );
    }

    if (
        $subtotalCents < 0 ||
        $shippingCents < 0 ||
        $taxCents < 0
    ) {
        throw new InvalidArgumentException(
            'Invalid sale amounts.'
        );
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $saleDate
    );

    if (
        !$date ||
        $date->format('Y-m-d') !== $saleDate
    ) {
        throw new InvalidArgumentException(
            'Invalid sale date.'
        );
    }

    $db = openNexusDatabase();

    $totalCents =
        $subtotalCents +
        $shippingCents +
        $taxCents;

    $statement = $db->prepare(
        "INSERT INTO sales (
            order_id,
            payment_id,
            state,
            subtotal_cents,
            shipping_cents,
            tax_cents,
            total_cents,
            sale_date,
            recorded_at
        ) VALUES (
            :order_id,
            :payment_id,
            :state,
            :subtotal,
            :shipping,
            :tax,
            :total,
            :sale_date,
            :recorded_at
        )
        ON CONFLICT DO NOTHING"
    );

    $statement->execute([
        ':order_id' => $orderId,
        ':payment_id' => $paymentId,
        ':state' => $state,
        ':subtotal' => $subtotalCents,
        ':shipping' => $shippingCents,
        ':tax' => $taxCents,
        ':total' => $totalCents,
        ':sale_date' => $saleDate,
        ':recorded_at' => gmdate('c')
    ]);

    return $statement->rowCount() === 1;
}

// ==========================================
// GET SALES TOTALS BY STATE
// ==========================================

function getStateSales(
    string $state,
    string $startDate,
    string $endDate
): array {

    $db = openNexusDatabase();

    $statement = $db->prepare(
        "SELECT
            COUNT(*) AS transactions,
            COALESCE(SUM(subtotal_cents), 0)
                AS merchandise_cents,
            COALESCE(SUM(shipping_cents), 0)
                AS shipping_cents,
            COALESCE(SUM(tax_cents), 0)
                AS tax_collected_cents,
            COALESCE(SUM(total_cents), 0)
                AS total_paid_cents
         FROM sales
         WHERE state = :state
           AND sale_date >= :start_date
           AND sale_date <= :end_date"
    );

    $statement->execute([
        ':state' => strtoupper(trim($state)),
        ':start_date' => $startDate,
        ':end_date' => $endDate
    ]);

    $result = $statement->fetch();

    return [
        'state' => strtoupper(trim($state)),
        'startDate' => $startDate,
        'endDate' => $endDate,
        'transactions' =>
            (int) $result['transactions'],
        'merchandiseCents' =>
            (int) $result['merchandise_cents'],
        'shippingCents' =>
            (int) $result['shipping_cents'],
        'taxCollectedCents' =>
            (int) $result['tax_collected_cents'],
        'totalPaidCents' =>
            (int) $result['total_paid_cents']
    ];
}

// ==========================================
// GET NATIONWIDE SALES SUMMARY
// ==========================================

function getNationwideSales(
    string $startDate,
    string $endDate
): array {

    $db = openNexusDatabase();

    $statement = $db->prepare(
        "SELECT
            state,
            COUNT(*) AS transactions,
            SUM(subtotal_cents) AS merchandise_cents,
            SUM(shipping_cents) AS shipping_cents,
            SUM(tax_cents) AS tax_collected_cents,
            SUM(total_cents) AS total_paid_cents
         FROM sales
         WHERE sale_date >= :start_date
           AND sale_date <= :end_date
         GROUP BY state
         ORDER BY merchandise_cents DESC"
    );

    $statement->execute([
        ':start_date' => $startDate,
        ':end_date' => $endDate
    ]);

    return $statement->fetchAll();
}
