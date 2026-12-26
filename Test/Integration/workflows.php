<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Comparison\Baseline;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare as SnapshotComparison;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Check;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Quantity;
use KramKit\MsiInventoryDiagnostics\Model\Network\Report as InventoryNetwork;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 3 || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from a Magento test root and supply a website and a simple SKU available in quantity two.\n");
    exit(2);
}
require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$website = $argv[1];
$diagnose = $manager->get(Diagnose::class);
$report = $diagnose->execute($argv[2], $website, '2', '', '0');
$sku = $report['sku'];
$before = $report['websites'][0];
if ($report['product_type'] !== 'simple' || $before['status'] !== 'pass') {
    throw new RuntimeException('Choose a simple product with an unqualified pass for two guest units.');
}

$quote = static fn (string $value): string => '"' . str_replace('"', '""', $value) . '"';
$input = $quote($sku) . ',1';
$basket = $manager->get(Check::class)->execute("$input\n$input", $website, '', '0');
if (count($basket['lines']) !== 1 || $basket['lines'][0]['row_count'] !== 2
    || $basket['lines'][0]['requested_qty'] !== '2' || $basket['sales_status'] !== 'accepted'
    || $basket['stock_id'] !== $before['stock_id'] || $basket['allocation'] === null
) {
    throw new RuntimeException('Expected an accepted, physically coverable combined request on the same stock.');
}

$decimal = $manager->get(Decimal::class);
$quantity = $manager->get(Quantity::class);
$compare = $manager->get(Compare::class);
$items = [];
foreach ($manager->get(GetSourceItemsBySkuInterface::class)->execute($sku) as $item) {
    $items[$item->getSourceCode()] = $item;
}
$eligible = [];
foreach ($before['sources'] as $source) {
    if ($source['linked'] && $source['enabled'] && $source['in_stock']) {
        $eligible[$source['code']] = true;
    }
}
$total = 0;
foreach ($basket['allocation']['lines'][0]['assignments'] as $assignment) {
    $code = $assignment['source'];
    $item = $items[$code] ?? null;
    $units = $quantity->parse($assignment['qty']);
    if (!$item || !isset($eligible[$code]) || $units > $quantity->fromSource((float)$item->getQuantity())) {
        throw new RuntimeException('Allocation exceeded the observed inventory of an eligible source.');
    }
    unset($eligible[$code]);
    $total += $units;
    $onHand = $quantity->fromSource((float)$item->getQuantity());
    $prefix = Csv::HEADER . "\n" . $quote($code) . ',' . $quote($sku) . ',';
    $exact = $compare->execute($prefix . $decimal->format($onHand) . ',1', Csv::ADMIN_ROWS);
    // Change only the in-memory feed. Magento source items remain untouched.
    $drift = $compare->execute($prefix . $decimal->format($onHand - 1) . ',0', Csv::ADMIN_ROWS);
    if ($exact['status'] !== 'pass' || $drift['status'] !== 'differences'
        || $drift['rows'][0]['quantity_delta'] !== '-0.0001' || $drift['sources'][0]['warehouse_lower'] !== 1
        || $drift['sources'][0]['status_differences'] !== 1
    ) {
        throw new RuntimeException('The source comparison did not reproduce the feed adjustments.');
    }
}
if ($total !== 2 * Quantity::SCALE) {
    throw new RuntimeException('Allocation did not cover the requested quantity exactly.');
}
$network = $manager->get(InventoryNetwork::class)->execute();
$routes = array_column($network['websites'], null, 'code');
if ($network['status'] !== 'complete' || ($routes[$website]['stock_id'] ?? null) !== $before['stock_id']) {
    throw new RuntimeException('Check website assignment, network limits and any custom stock routing.');
}

$omit = $basket['allocation']['sources'][0];
$simulation = $manager->get(Check::class)->execute("$input\n$input", $website, '', '0', $omit);
$remaining = $simulation['outage'];
if ($simulation['physical'] !== $basket['physical'] || $simulation['sales_status'] !== $basket['sales_status']
    || $remaining['excluded_source'] !== $omit
    || in_array($omit, $remaining['allocation']['sources'] ?? [], true)
    || in_array($omit, $remaining['physical']['common_sources'], true)
) {
    throw new RuntimeException('Outage rehearsal did not keep the live and simulated results separate.');
}
$replay = $manager->get(SnapshotComparison::class);
$requests = "sku,website,qty,store,group\n" . $quote($sku) . ',' . $quote($website) . ',2,,0';
$baseline = $replay->capture($requests, Baseline::ADMIN_ROWS);
if ($replay->execute($baseline, Baseline::ADMIN_ROWS)['totals']['unchanged'] !== 1) {
    throw new RuntimeException('Snapshot differs on replay. Repeat with a quiet test catalog.');
}
// Reproduce a change in prior observations without applying an import.
$previous = json_decode($baseline, true, flags: JSON_THROW_ON_ERROR);
$previous['requests'][0]['facts']['source_qty'] += 1;
$delta = $replay->execute(json_encode($previous, JSON_THROW_ON_ERROR), Baseline::ADMIN_ROWS)['items'][0];
if ($delta['verdict'] !== 'changed' || array_column($delta['changes'], 'field') !== ['source_qty']) {
    throw new RuntimeException('The replay did not isolate the simulated change.');
}
echo "Verified network routing, source exclusion, repeatability and change detection.\n";
$export = $manager->get(Evidence::class)->export($report);
if (isset($export['sku']) || $export['websites'][0]['stock'] !== 'stock-1'
    || $export['websites'][0]['status'] !== 'pass' || $export['requested_qty'] != 2
) {
    throw new RuntimeException('Unexpected redacted evidence.');
}
if ($diagnose->execute($sku, $website, '2', '', '0')['websites'][0] !== $before) {
    throw new RuntimeException('Inventory readings changed. Repeat with a quiet fixture catalog.');
}
echo "Verified combined requests, allocation, exact feed comparison, simulated drift and redacted evidence.\n";
