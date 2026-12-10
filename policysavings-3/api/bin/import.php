#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * One-shot CSV → SQLite importer for the CMS plan landscape file.
 *
 * Usage:
 *   php bin/import.php [csv_path] [db_path]
 *
 * Defaults:
 *   csv_path = data/data.csv
 *   db_path  = data/plans.sqlite
 *
 * Memory: streams the CSV line-by-line; never holds more than one row.
 * Safe to re-run: drops and rebuilds the DB from scratch.
 */

$csvPath = $argv[1] ?? __DIR__ . '/../data/data.csv';
$dbPath  = $argv[2] ?? __DIR__ . '/../data/plans.sqlite';

if (!is_readable($csvPath)) {
    fwrite(STDERR, "ERROR: CSV not readable: {$csvPath}\n");
    exit(1);
}

$csvSize = filesize($csvPath);
fwrite(STDERR, sprintf(
    "Importing %s (%.1f MB) → %s\n",
    $csvPath, $csvSize / 1048576, $dbPath
));

// Fresh DB every run.
if (file_exists($dbPath)) {
    @unlink($dbPath);
}
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: cannot open SQLite DB: {$e->getMessage()}\n");
    exit(1);
}

// Speed + durability tradeoff: WAL + NORMAL is safe for a rebuild.
$pdo->exec('PRAGMA journal_mode = WAL');
$pdo->exec('PRAGMA synchronous = NORMAL');
$pdo->exec('PRAGMA temp_store = MEMORY');
$pdo->exec('PRAGMA cache_size = -64000');   // ~64 MB page cache
$pdo->exec('PRAGMA mmap_size = 268435456'); // 256 MB mmap

// ---------- schema ----------
$pdo->exec(<<<SQL
CREATE TABLE plans (
    plan_year   INTEGER NOT NULL,
    state_abbr  TEXT    NOT NULL,
    county_name TEXT    NOT NULL,   -- lowercase; 'all counties' for statewide
    plan_type   TEXT    NOT NULL,   -- lowercase, normalized
    org_key     TEXT    NOT NULL,   -- lowercase marketing/parent org name
    product_key TEXT    NOT NULL    -- Contract Plan Segment ID
);
SQL);

// ---------- open CSV ----------
$fh = fopen($csvPath, 'rb');
if ($fh === false) {
    fwrite(STDERR, "ERROR: cannot open CSV handle\n");
    exit(1);
}

$header = fgetcsv($fh);
if ($header === false) {
    fwrite(STDERR, "ERROR: empty CSV\n");
    exit(1);
}
// strip UTF-8 BOM from first header cell
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
$header    = array_map(fn($h) => trim($h), $header);
$colCount  = count($header);
$idx       = array_flip($header);

// required columns — fail loudly if the feed changes shape
$required = [
    'Contract Year',
    'State Territory Abbreviation',
    'County Name',
    'Plan Type',
    'Organization Marketing Name',
    'Parent Organization Name',
    'Contract Plan Segment ID',
];
$missing = array_diff($required, $header);
if ($missing) {
    fwrite(STDERR, "ERROR: CSV missing required columns: " . implode(', ', $missing) . "\n");
    exit(1);
}

// Medigap/Supplement excluded; these are the Part C / Part D types we keep.
$allowedTypes = ['ma','ma-pd','pdp','pffs','msa','cost','mmp','ma only'];

$pdo->beginTransaction();
$insert = $pdo->prepare('INSERT INTO plans VALUES (?,?,?,?,?,?)');

$inserted = 0;
$skipped  = 0;
$lineNo   = 1; // header is line 1
$lastTick = microtime(true);

while (($line = fgetcsv($fh)) !== false) {
    $lineNo++;

    // Guard against ragged rows (CMS file occasionally has embedded newlines)
    if (count($line) !== $colCount) {
        $skipped++;
        continue;
    }

    $year    = (int)    ($line[$idx['Contract Year']] ?? 0);
    $state   = strtoupper(trim($line[$idx['State Territory Abbreviation']] ?? ''));
    $county  = strtolower(trim($line[$idx['County Name']] ?? ''));
    $ptype   = strtolower(trim($line[$idx['Plan Type']] ?? ''));
    $product = trim($line[$idx['Contract Plan Segment ID']] ?? '');

    if ($year === 0 || $state === '' || $county === '' || $product === '') {
        $skipped++;
        continue;
    }
    if (!in_array($ptype, $allowedTypes, true)) {
        $skipped++;               // Medigap / supplement / junk
        continue;
    }

    $org = strtolower(trim($line[$idx['Organization Marketing Name']] ?? ''));
    if ($org === '' || $org === 'not applicable') {
        $org = strtolower(trim($line[$idx['Parent Organization Name']] ?? ''));
    }
    if ($org === '') {
        $skipped++;
        continue;
    }

    $insert->execute([$year, $state, $county, $ptype, $org, $product]);
    $inserted++;

    // progress heartbeat every ~5s
    if ((microtime(true) - $lastTick) >= 5.0) {
        $pct = $csvSize > 0 ? (ftell($fh) / $csvSize) * 100 : 0;
        fwrite(STDERR, sprintf(
            "  … line %d | inserted %d | skipped %d | %.1f%%\n",
            $lineNo, $inserted, $skipped, $pct
        ));
        $lastTick = microtime(true);
    }
}

$pdo->commit();
fclose($fh);

// ---------- indexes + stats ----------
fwrite(STDERR, "Building indexes…\n");
$pdo->exec('CREATE INDEX idx_geo ON plans (plan_year, state_abbr, county_name)');
$pdo->exec('CREATE INDEX idx_org ON plans (plan_year, state_abbr, org_key)');
$pdo->exec('CREATE INDEX idx_product ON plans (plan_year, product_key)');
$pdo->exec('ANALYZE');

// ---------- summary ----------
$total = (int) $pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn();
$years = $pdo->query('SELECT plan_year, COUNT(*) c FROM plans GROUP BY plan_year ORDER BY plan_year')
             ->fetchAll();

fwrite(STDERR, "\nDone.\n");
fwrite(STDERR, sprintf("  inserted: %d\n", $inserted));
fwrite(STDERR, sprintf("  skipped:  %d\n", $skipped));
fwrite(STDERR, sprintf("  in DB:    %d rows\n", $total));
foreach ($years as $y) {
    fwrite(STDERR, sprintf("    year %d: %d rows\n", $y['plan_year'], $y['c']));
}
fwrite(STDERR, sprintf("  DB size:  %.1f MB\n", filesize($dbPath) / 1048576));
exit(0);