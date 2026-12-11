<?php

declare(strict_types=1);

// ==========================================
// StickerHaven Wisconsin Tax Database Importer
// ==========================================

// Prevent execution through a web browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Access denied.');
}

set_time_limit(0);
umask(0077);

// Database and CSV file locations.
$dataDir = __DIR__ . '/data';

$rateFile = $dataDir . '/WIR112026.csv';
$boundaryFile = $dataDir . '/WIB112026.csv';

$dbFile = $dataDir . '/wisconsin-tax.sqlite';
$tempFile = $dataDir . '/wisconsin-tax-building.sqlite';

echo "StickerHaven Tax Database Importer\n";
echo "==================================\n\n";

try {

    // Check SQLite support.
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException(
            'PDO SQLite is not enabled.'
        );
    }

    echo "PASS: SQLite is available.\n";

    // Verify official Wisconsin CSV files.
    foreach ([$rateFile, $boundaryFile] as $file) {
        if (!is_readable($file)) {
            throw new RuntimeException(
                "Missing or unreadable file: $file"
            );
        }

        echo "PASS: " . basename($file) . " found.\n";
    }

    if (!is_writable($dataDir)) {
        throw new RuntimeException(
            'Data directory is not writable.'
        );
    }

    // Prevent overwriting an unfinished import.
    if (file_exists($tempFile)) {
        throw new RuntimeException(
            'A previous temporary database exists.'
        );
    }

    echo "\nCreating SQLite database...\n";

    $db = new PDO('sqlite:' . $tempFile);

    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $db->exec('PRAGMA synchronous = NORMAL');
    $db->exec('PRAGMA temp_store = FILE');

    // ==========================================
    // CSV IMPORT FUNCTION
    // ==========================================

    function importCsv(
        PDO $db,
        string $file,
        string $table
    ): int {

        $handle = fopen($file, 'r');

        if ($handle === false) {
            throw new RuntimeException(
                "Cannot open CSV file: $file"
            );
        }

        $first = fgetcsv($handle, 0, ',', '"', '');

        if ($first === false) {
            fclose($handle);

            throw new RuntimeException(
                "Empty CSV file: $file"
            );
        }

        $columnCount = count($first);
        $columns = [];

        for ($i = 1; $i <= $columnCount; $i++) {
            $columns[] = 'c' . $i . ' TEXT';
        }

        // Preserve all original CSV columns.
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

        try {

            while (($row = fgetcsv(
                $handle, 0, ',', '"', ''
            )) !== false) {

                if ($row === [null]) {
                    continue;
                }

                if (count($row) !== $columnCount) {
                    throw new RuntimeException(
                        "Unexpected column count in $table "
                        . "at record " . ($count + 1)
                    );
                }

                $statement->execute($row);

                $count++;

                // Save records in batches.
                if ($count % 50000 === 0) {

                    $db->commit();
                    $db->beginTransaction();

                    echo "$table: "
                        . number_format($count)
                        . " records imported\n";
                }
            }

            $db->commit();

        } catch (Throwable $e) {

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;

        } finally {

            fclose($handle);
        }

        echo "$table COMPLETE: "
            . number_format($count)
            . " records\n\n";

        return $count;
    }

    // ==========================================
    // IMPORT WISCONSIN TAX RATES
    // ==========================================

    echo "\nImporting Wisconsin tax rates...\n";

    $rateCount = importCsv(
        $db,
        $rateFile,
        'tax_rates'
    );

    // ==========================================
    // IMPORT WISCONSIN TAX BOUNDARIES
    // ==========================================

    echo "Importing Wisconsin tax boundaries...\n";

    $boundaryCount = importCsv(
        $db,
        $boundaryFile,
        'tax_boundaries'
    );

    // ==========================================
    // CREATE PRELIMINARY DATABASE INDEXES
    // ==========================================

    echo "Creating database indexes...\n";

    $db->exec(
        'CREATE INDEX idx_rates_jurisdiction
         ON tax_rates (c1, c2, c3)'
    );

    $db->exec(
        'CREATE INDEX idx_boundary_type
         ON tax_boundaries (c1, c2, c3)'
    );

    // ==========================================
    // VERIFY DATABASE INTEGRITY
    // ==========================================

    echo "Checking database integrity...\n";

    $integrity = $db->query(
        'PRAGMA integrity_check'
    )->fetchColumn();

    if ($integrity !== 'ok') {
        throw new RuntimeException(
            'Database integrity check failed.'
        );
    }

    // Close database connection.
    $db = null;

    // Activate the completed database.
    if (!rename($tempFile, $dbFile)) {
        throw new RuntimeException(
            'Could not activate completed database.'
        );
    }

    chmod($dbFile, 0600);

    echo "\nIMPORT SUCCESSFUL\n";
    echo "=================\n";
    echo "Rate records: $rateCount\n";
    echo "Boundary records: $boundaryCount\n";
    echo "Database: $dbFile\n";
    echo "Integrity check: PASSED\n";
    echo "\nStickerHaven database import complete.\n";

} catch (Throwable $e) {

    echo "\nIMPORT FAILED\n";
    echo "ERROR: " . $e->getMessage() . "\n";

    exit(1);
}
