<?php

declare(strict_types=1);

function calculateTax(
    string $state,
    int $subtotalCents,
    int $shippingCents,
    ?int $verifiedRateBps = null
): array {

    $state = strtoupper(trim($state));

    // Load state tax rules.
    $rules = json_decode(
        file_get_contents(__DIR__ . '/state-rules.json'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    // Validate order information.
    if (!isset($rules['states'][$state])) {
        throw new InvalidArgumentException('Invalid state.');
    }

    if ($subtotalCents < 0 || $shippingCents < 0) {
        throw new InvalidArgumentException('Invalid order amount.');
    }

    $stateRule = $rules['states'][$state];
    $status = $stateRule['status'];

    $collectTax = in_array(
        $state,
        $rules['collectTaxIn'],
        true
    );

    $taxCents = 0;
    $rateBps = 0;
    $taxableCents = 0;

    // Check configuration consistency.
    if ($collectTax !== ($status === 'collect')) {
        throw new RuntimeException('Inconsistent tax configuration.');
    }

    // Calculate tax where collection is enabled.
    if ($collectTax) {

        if ($verifiedRateBps === null) {
            throw new RuntimeException(
                'Verified destination tax rate required.'
            );
        }

        if ($verifiedRateBps <= 0 || $verifiedRateBps > 10000) {
            throw new RuntimeException('Invalid tax rate.');
        }

        if (!isset($stateRule['shippingTaxable'])) {
            throw new RuntimeException('Shipping tax rule missing.');
        }

        $rateBps = $verifiedRateBps;
        $taxableCents = $subtotalCents;

        if ($stateRule['shippingTaxable']) {
            $taxableCents += $shippingCents;
        }

        $taxCents = (int) round(
            $taxableCents * $rateBps / 10000,
            0,
            PHP_ROUND_HALF_UP
        );
    }

    // Return order totals.
    return [
        'state' => $state,
        'status' => $status,
        'collectTax' => $collectTax,
        'taxRate' => $rateBps / 10000,
        'taxRatePercent' => $rateBps / 100,
        'subtotalCents' => $subtotalCents,
        'shippingCents' => $shippingCents,
        'taxableCents' => $taxableCents,
        'taxCents' => $taxCents,
        'totalCents' =>
            $subtotalCents + $shippingCents + $taxCents
    ];
}
