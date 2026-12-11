<?php
declare(strict_types=1);

require_once __DIR__ . '/nexus-tracker.php';

// ==========================================
// StickerHaven Economic Nexus Monitoring
// ==========================================

function loadNexusRules(): array
{
    return json_decode(
        file_get_contents(__DIR__ . '/state-rules.json'),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

// Calculate sales and transaction progress.

function calculateNexusProgress(
    array $rule,
    array $sales
): float {

    $salesProgress = null;
    $transactionProgress = null;

    // Gross order revenue excluding collected sales tax.
    $revenueCents =
        $sales['merchandiseCents'] +
        $sales['shippingCents'];

    if (!empty($rule['sales'])) {

        $salesProgress =
            $revenueCents /
            ($rule['sales'] * 100) * 100;
    }

    if (!empty($rule['transactions'])) {

        $transactionProgress =
            $sales['transactions'] /
            $rule['transactions'] * 100;
    }

    if (
        $salesProgress !== null &&
        $transactionProgress !== null
    ) {

        if (($rule['operator'] ?? 'OR') === 'AND') {
            return min(
                $salesProgress,
                $transactionProgress
            );
        }

        return max(
            $salesProgress,
            $transactionProgress
        );
    }

    return $salesProgress ??
           $transactionProgress ??
           0.0;
}

// ==========================================
// DETERMINE WARNING LEVEL
// ==========================================

function getNexusWarning(float $progress): string
{
    if ($progress >= 100) {
        return 'registration_review';
    }

    if ($progress >= 90) {
        return 'critical';
    }

    if ($progress >= 75) {
        return 'warning';
    }

    return 'monitoring';
}

// ==========================================
// EVALUATE INDIVIDUAL STATE
// ==========================================

function evaluateStateNexus(string $state): array
{
    $state = strtoupper(trim($state));

    $config = loadNexusRules();

    if (!isset($config['states'][$state])) {
        throw new InvalidArgumentException(
            'Invalid state.'
        );
    }

    $rule = $config['states'][$state];

    $today = new DateTimeImmutable(
        'today',
        new DateTimeZone('America/Chicago')
    );

    $endDate = $today->format('Y-m-d');

    $currentYearStart =
        $today->format('Y') . '-01-01';

    $previousYearStart =
        $today->modify('-1 year')->format('Y')
        . '-01-01';

    $previousYearEnd =
        $today->modify('-1 year')->format('Y')
        . '-12-31';

    $rollingStart =
        $today->modify('-1 year')
        ->modify('+1 day')
        ->format('Y-m-d');

    // Evaluate multiple periods for preliminary screening.
    // Individual state legal periods require verification.

    $periods = [
        'current_year' => getStateSales(
            $state,
            $currentYearStart,
            $endDate
        ),

        'previous_year' => getStateSales(
            $state,
            $previousYearStart,
            $previousYearEnd
        ),

        'rolling_year' => getStateSales(
            $state,
            $rollingStart,
            $endDate
        )
    ];

    $progress = 0.0;
    $highestPeriod = 'current_year';

    foreach ($periods as $name => $sales) {

        $periodProgress = calculateNexusProgress(
            $rule,
            $sales
        );

        if ($periodProgress > $progress) {
            $progress = $periodProgress;
            $highestPeriod = $name;
        }
    }

    $status = $rule['status'];

    if ($status === 'collect') {

        $warning = 'collection_enabled';

    } elseif ($status === 'no_sales_tax') {

        $warning = 'no_general_sales_tax';

    } else {

        $warning = getNexusWarning($progress);
    }

    return [
        'state' => $state,
        'collectionStatus' => $status,
        'warningLevel' => $warning,
        'salesThresholdCents' =>
            isset($rule['sales'])
            ? $rule['sales'] * 100
            : null,
        'transactionThreshold' =>
            $rule['transactions'] ?? null,
        'thresholdOperator' =>
            $rule['operator'] ?? null,
        'progressPercent' => round($progress, 2),
        'highestPeriod' => $highestPeriod,
        'periods' => $periods,

        // Screening results are not legal determinations.
        'preliminaryScreening' => true,
        'legalRuleVerificationRequired' => true,
        'salesHistoryCompletenessVerified' => false,
        'automaticCollectionChange' => false
    ];
}

// ==========================================
// EVALUATE ALL STATES
// ==========================================

function evaluateAllStates(): array
{
    $config = loadNexusRules();

    $results = [];

    foreach ($config['states'] as $state => $rule) {

        $results[$state] =
            evaluateStateNexus($state);
    }

    return $results;
}

// ==========================================
// GET ACTIVE WARNINGS
// ==========================================

function getNexusAlerts(): array
{
    $states = evaluateAllStates();

    $alerts = [];

    foreach ($states as $state => $result) {

        if (in_array(
            $result['warningLevel'],
            [
                'warning',
                'critical',
                'registration_review'
            ],
            true
        )) {

            $alerts[$state] = $result;
        }
    }

    uasort(
        $alerts,
        fn($a, $b) =>
            $b['progressPercent']
            <=> $a['progressPercent']
    );

    return $alerts;
}
