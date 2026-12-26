<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Incident\Report as Incidents;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use KramKit\MsiInventoryDiagnostics\Model\SourceChanges\Report as Changes;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report as Health;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 3 || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from a quiet Magento test root with a website and an enabled, source-managed SKU.\n");
    exit(2);
}

require 'app/bootstrap.php';
$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$monitor = $manager->get(Monitor::class);
$before = $monitor->view();
$health = $manager->get(Health::class)->execute($argv[2], $argv[1]);
if ($health['applicability'] !== 'applicable' || !$health['stock_id'] || !$health['sources']) {
    throw new RuntimeException('Select an enabled, managed SKU on a website with a linked stock.');
}
$decimal = new Decimal();
$below = $evaluated = 0;
foreach ($health['sources'] as $row) {
    if ($row['below_threshold'] === null) {
        continue;
    }
    $quantity = $decimal->units($row['quantity']);
    $threshold = $decimal->units($row['threshold']);
    if (!$row['item_in_stock'] || !$row['source_enabled'] || !$row['item_assigned']
        || $quantity === null || $threshold === null || ($quantity < $threshold) !== $row['below_threshold']
        || $row['shortfall'] !== ($quantity < $threshold ? $decimal->format($threshold - $quantity) : null)
    ) {
        throw new RuntimeException('Source threshold result and raw inputs disagree.');
    }
    ++$evaluated;
    $below += (int)$row['below_threshold'];
}
if ($evaluated !== $health['summary']['evaluated'] || $below !== $health['summary']['below_threshold']) {
    throw new RuntimeException('Source summary and evaluated rows disagree.');
}
$changes = $manager->get(Changes::class)->view(['sku' => $health['sku'], 'website' => $argv[1], 'days' => '30']);
$seen = [];
foreach ($changes['changes'] as $change) {
    $id = $change['watch_id'];
    $seen[$id] ??= $monitor->focus($id)['items'][0]['source_history']['changes'];
    $fields = array_intersect_key($change, array_flip(['at', 'stock_id', 'source_code', 'before', 'after', 'fields']));
    if ($change['sku'] !== $health['sku'] || $change['website'] !== $argv[1] || !in_array($fields, $seen[$id], true)) {
        throw new RuntimeException('A reported source change does not match the focused watch.');
    }
}
$groups = $manager->get(Incidents::class)->view($argv[1])['groups'];
if ($groups) {
    $ids = array_slice($groups[0]['watch_ids'], 0, 2);
    sort($ids, SORT_NUMERIC);
    $plan = $manager->get(Selection::class)->preview($groups[0]['id'], $argv[1], '', $ids);
    if ($plan['report']['watch_ids'] !== $ids || array_column($plan['report']['requests'], 'watch_id') !== $ids) {
        throw new RuntimeException('The group preview does not match the selected incident watches.');
    }
}
$after = $monitor->view();
foreach (['enabled', 'cursor', 'last_run', 'tracked', 'open', 'items'] as $key) {
    if ($before[$key] !== $after[$key]) {
        throw new RuntimeException('Monitor state changed. Repeat without concurrent checks or schedule updates.');
    }
}
printf(
    "Verified %d linked sources, %d evaluated thresholds, %d saved changes and %d incident preview.\n",
    count($health['sources']),
    $evaluated,
    count($changes['changes']),
    (int)(bool)$groups
);
