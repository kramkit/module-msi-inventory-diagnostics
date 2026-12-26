<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli') {
    exit;
}
if (!is_file('app/bootstrap.php') || $argc < 3 || $argc > 42 || $argv[1] === '') {
    fwrite(STDERR, "Run from a Magento test root. Supply one website code and 1 to 40 source-managed SKUs.\n");
    exit(2);
}
require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$diagnose = $manager->get(Diagnose::class);
$skus = array_slice($argv, 2);
$durations = [];
$statuses = [];
$sources = [];
$samples = [];
for ($i = -1; $i < 40; ++$i) {
    $sku = $skus[max(0, $i) % count($skus)];
    $start = hrtime(true);
    $report = $diagnose->execute($sku, $argv[1], '2');
    $elapsed = (hrtime(true) - $start) / 1000000;
    $row = $report['websites'][0];
    if ($row['requested_salable'] === null || $row['reservations'] === null || $row['source_qty'] === null) {
        throw new RuntimeException('Benchmark requires active inventory services and source-managed SKUs.');
    }
    if ($i === -1) {
        $first = $elapsed;
        continue;
    }
    $durations[] = $elapsed;
    $statuses[$row['status']] = ($statuses[$row['status']] ?? 0) + 1;
    $sources[] = count($row['sources']);
    $samples[] = $row['reservations']['events'];
}
sort($durations, SORT_NUMERIC);
echo json_encode([
    'sku_count' => count(array_unique($skus)),
    'first_ms' => round($first, 2),
    'warm_calls' => count($durations),
    'p50_ms' => round($durations[19], 2),
    'p95_ms' => round($durations[37], 2),
    'max_ms' => round(max($durations), 2),
    'process_peak_mib' => round(memory_get_peak_usage(true) / 1048576, 2),
    'source_range' => [min($sources), max($sources)],
    'event_sample_range' => [min($samples), max($samples)],
    'statuses' => $statuses,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
