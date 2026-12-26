<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli') {
    exit;
}
if (!in_array($argc, [3, 4], true) || !is_file('app/bootstrap.php')
    || !in_array($argv[3] ?? '', ['', '--expect-partial'], true)
) {
    fwrite(STDERR, "Run from a Magento test root with a website, simple SKU and optional --expect-partial.\n");
    exit(2);
}
require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$service = $manager->get(Diagnose::class);
$observation = $manager->get(Observation::class);
$profiler = $manager->get(ResourceConnection::class)->getConnection()->getProfiler();
$full = $service->execute($argv[2], $argv[1], '1', '', '0')['websites'][0];
$profiler->clear();
$profiler->setEnabled(true);
try {
    $compact = $service->execute($argv[2], $argv[1], '1', '', '0', false)['websites'][0];
} finally {
    $profiler->setEnabled(false);
}
$queries = $profiler->getQueryProfiles() ?: [];
if (!$queries || !is_array($full['reservations']) || !is_array($compact['reservations'])) {
    throw new RuntimeException('A reservation ledger and a SQL trace on the default connection are required.');
}
$now = gmdate('Y-m-d H:i:s');
foreach ([true, false] as $automatic) {
    if ($observation->capture($full, $automatic, $now) !== $observation->capture($compact, $automatic, $now)) {
        throw new RuntimeException('Monitor observations differ. Repeat on a quiet fixture with stable inventory.');
    }
}
$partial = $full['reservations']['truncated'];
if (!$partial && ($argc === 4 || $full['reservations'] !== $compact['reservations'])) {
    throw new RuntimeException('Expected a partial sample or identical complete ledgers.');
}
if ($partial && ($compact['reservations'] !== ['truncated' => true, 'sample_skipped' => true]
    || !in_array('reservation_sample', array_column($compact['findings'], 'code'), true))
) {
    throw new RuntimeException('Partial evidence must remain visible on the compact path.');
}
foreach ($queries as $query) {
    $sql = $query->getQuery();
    if ($partial && (preg_match('/metadata.+inventory_reservation/is', $sql)
        || preg_match('/sales_order\b/i', $sql))
    ) {
        throw new RuntimeException('Unexpected event details or order lookup on a partial ledger.');
    }
}
printf(
    "Matching manual and automatic observations. Ledger %s. Compact SQL statements %d.\n",
    $partial ? 'partial' : 'complete',
    count($queries)
);
