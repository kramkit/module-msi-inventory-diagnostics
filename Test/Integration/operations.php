<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Demand\Report as Demand;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report as Incidents;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 3 || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from a Magento test root with a website and a simple product SKU.\n");
    exit(2);
}
require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$monitor = $manager->get(Monitor::class);
$before = $monitor->view();
$quote = static fn (string $value): string => '"' . str_replace('"', '""', $value) . '"';
$request = $quote($argv[2]) . ',' . $quote($argv[1]) . ',1,,0';
$preview = $manager->get(Import::class)->fromText("sku,website,qty,store,group\n$request\n$request");
if (!in_array($preview['rows'][0]['status'] ?? '', ['new', 'existing', 'automatic_conflict'], true)
    || $preview['counts']['duplicate'] !== 1 || $preview['counts']['created'] !== 0
) {
    throw new RuntimeException('Expected one valid request and one duplicate in a read-only watch list preview.');
}

$demand = $manager->get(Demand::class)->execute($argv[1], 7, 20);
$seen = [];
$previous = PHP_INT_MAX;
foreach ($demand['items'] as $row) {
    if ($row['order_count'] > $previous || $row['order_count'] < 1 || isset($seen[$row['sku']])
        || array_intersect(['order_id', 'customer_id', 'email', 'increment_id'], array_keys($row))
    ) {
        throw new RuntimeException('The demand ranking does not match the expected aggregate contract.');
    }
    $previous = $row['order_count'];
    $seen[$row['sku']] = true;
}
$incidents = $manager->get(Incidents::class)->view();
$requests = array_column($incidents['requests'], null, 'watch_id');
if (count($requests) !== array_sum($incidents['summary']['states'])
    || $incidents['summary']['states']['open'] !== $before['open']
) {
    throw new RuntimeException('Monitor counts differ. Repeat the check without concurrent writes.');
}
foreach ($incidents['groups'] as $group) {
    foreach ($group['watch_ids'] as $id) {
        if (!in_array($group['signal'], $requests[$id]['confirmed_signals'] ?? [], true)) {
            throw new RuntimeException('An incident group contains an unconfirmed signal.');
        }
    }
}
$after = $monitor->view();
if ($before['tracked'] !== $after['tracked'] || $before['last_run'] !== $after['last_run']
    || $before['enabled'] !== $after['enabled'] || $before['cursor'] !== $after['cursor']
    || $after['schedule']['cron']['code'] !== 'cron.kramkit_msi_monitor'
) {
    throw new RuntimeException('Unexpected monitor change. Repeat on a quiet test store.');
}
if ($after['items']) {
    $id = $after['items'][0]['id'];
    $selection = $monitor->focus($id);
    if ($selection['tracked'] !== $after['tracked'] || array_column($selection['items'], 'id') !== [$id]) {
        throw new RuntimeException('Watch selection does not match the monitor.');
    }
}
printf(
    "Verified read-only preview, %d demand rows, %d incident groups and %d monitored requests.\n",
    count($demand['items']),
    count($incidents['groups']),
    $after['tracked']
);
