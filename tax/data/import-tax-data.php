<?php

declare(strict_types=1);

// Prevent execution through a web browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Access denied.');
}

set_time_limit(0);
umask(0077);

$dataDir = __DIR__ . '/data';

$rateFile = $dataDir . '/WIR112026.csv';
$boundaryFile = $dataDir . '/WIB112026.csv';

$dbFile = $dataDir . '/wisconsin-tax.sqlite';
$tempFile = $dataDir . '/wisconsin-tax-building.sqlite';

echo "StickerHaven Tax Database Importer\n";
echo "==================================\n\n";

try {

    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('SQLite is unavailable.');
    }

    foreach ([$rateFile, $boundaryFile] as $file) {
        if (!is_readable($file)) {
            throw new RuntimeException("Missing file: $file");
        }
    }

    if (file_exists($tempFile)) {
        throw new RuntimeException(
            'A previous temporary database exists.'
        );
    }

    $db = new PDO('sqlite:' . $tempFile);

    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $db->exec('PRAGMA synchronous = NORMAL');
    $db->exec('PRAGMA temp_store = FILE');

    function importCsv(
        PDO $db,
        string $file,
        string $table
    ): int {

        $handle = fopen($file, 'r');

        if ($handle === false) {
            throw new RuntimeException('Cannot open CSV.');
        }

        $first = fgetcsv($handle, 0, ',', '"', '');

        if ($first === false) {
            fclose($handle);
            throw new RuntimeException('Empty CSV file.');
        }

        $columnCount = count($first);
        $columns = [];

        for ($i = 1; $i <= $columnCount; $i++) {
            $columns[] = 'c' . $i . ' TEXT';
        }

        $db->exec(
            "CREATE TABLE $table (
                id INTEGER PRIMARY KEY,
                " . implode(', ', $columns) . "
            )"
        );

        $placeholders = implode(
            ',',
            array_fill(0, $columnCount, '?')
        );

        $statement = $db->prepare(
            "INSERT INTO $table VALUES (
                NULL, $placeholders
            )"
        );

        rewind($handle);

        $count = 0;

        $db->beginTransaction();

        while (($row = fgetcsv(
            $handle, 0, ',', '"', ''
        )) !== false) {

            if ($row === [null]) {
                continue;
            }

            if (count($row) !== $columnCount) {
                fclose($handle);

                throw new RuntimeException(
                    "Unexpected column count at record "
                    . ($count + 1)
                );
            }

            $statement->execute($row);
            $count++;

            if ($count % 50000 === 0) {

                $db->commit();
                $db->beginTransaction();

                echo "$table: "
                    . number_format($count)
                    . " records imported\n";
            }
        }

        $db->commit();

        fclose($handle);

        echo "$table COMPLETE: "
            . number_format($count)
            . " records\n\n";

        return $count;
    }

    echo "Importing Wisconsin tax rates...\n";

    $rateCount = importCsv(
        $db,
        $rateFile,
        'tax_rates'
    );

    echo "Importing Wisconsin tax boundaries...\n";

    $boundaryCount = importCsv(
        $db,
        $boundaryFile,
        'tax_boundaries'
    );

    echo "Creating database indexes...\n";

    $db->exec(
        'CREATE INDEX idx_rates_jurisdiction
         ON tax_rates (c1, c2, c3)'
    );

    $db->exec(
        'CREATE INDEX idx_boundary_type
         ON tax_boundaries (c1, c2, c3)'
    );

    echo "Checking database integrity...\n";

    $integrity = $db->query(
        'PRAGMA integrity_check'
    )->fetchColumn();

    if ($integrity !== 'ok') {
        throw new RuntimeException(
            'Database integrity check failed.'
        );
    }

    $db = null;

    if (!rename($tempFile, $dbFile)) {
        throw new RuntimeException(
            'Could not activate database.'
        );
    }

    chmod($dbFile, 0600);

    echo "\nIMPORT SUCCESSFUL\n";
    echo "=================\n";
    echo "Rate records: $rateCount\n";
    echo "Boundary records: $boundaryCount\n";
    echo "Database: $dbFile\n";
    echo "Integrity check: PASSED\n";

} catch (Throwable $e) {

    echo "\nERROR: " . $e->getMessage() . "\n";
    exit(1);
}
