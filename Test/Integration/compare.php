<?php
declare(strict_types=1);

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\InventoryConfiguration\Model\LegacyStockItem\CacheStorage;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 2 || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from the Magento test root and supply a source-managed SKU.\n");
    exit(2);
}
require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$manager->get(State::class)->setAreaCode(Area::AREA_ADMINHTML);
$stores = $manager->get(StoreManagerInterface::class);
$cache = $manager->get(CacheStorage::class);
$diagnose = $manager->get(Diagnose::class);
$originalStore = $stores->getStore()->getId();
$first = $diagnose->execute($argv[1]);
$sku = $first['sku'];
if (count($first['websites']) < 2 || $first['websites'][0]['requested_salable'] === null) {
    throw new RuntimeException('Use two or more active websites and a source-managed SKU.');
}

// Preload the request-local legacy item. Its first store must not leak into other checks.
$manager->get(GetStockItemConfigurationInterface::class)->execute($sku, $first['websites'][0]['stock_id']);
$previous = $cache->get($sku);
foreach (array_reverse($first['websites']) as $expected) {
    $actual = $diagnose->execute($sku, $expected['website'])['websites'][0];
    if ($expected !== $actual) {
        throw new RuntimeException('Different result in a separate check. Repeat on a quiet fixture catalog.');
    }
    if ((int)$stores->getStore()->getId() !== (int)$originalStore || $cache->get($sku) !== $previous) {
        throw new RuntimeException('Inventory inspection changed the calling store or cached item.');
    }
    printf("Verified %s (%s)\n", $actual['website'], $actual['status']);
}

// Use the native guest group and an explicit store. Neither may leak into the next lookup.
$website = $first['websites'][0];
$scoped = $diagnose->execute($sku, $website['website'], '1', $website['store'], '0');
if ($scoped['customer_group_id'] !== 0 || $scoped['websites'][0]['store'] !== $website['store']
    || $cache->get($sku) !== $previous || (int)$stores->getStore()->getId() !== (int)$originalStore
    || $diagnose->execute($sku, $website['website'])['websites'][0] !== $website
) {
    throw new RuntimeException('Store or customer group simulation changed the next lookup.');
}
echo "Explicit store and guest group isolation verified.\n";
