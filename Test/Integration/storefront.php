<?php
declare(strict_types=1);

use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 3 || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from the Magento test root with a store view code and a source-managed simple SKU.\n");
    exit(2);
}

require 'app/bootstrap.php';

$manager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
if (!$manager->get(Manager::class)->isEnabled('KramKit_MsiInventoryDiagnostics')) {
    throw new RuntimeException('Enable MSI Inventory Diagnostics on this test store before checking isolation.');
}

$connection = $manager->get(ResourceConnection::class)->getConnection();
$profiler = $connection->getProfiler();
$profiler->setEnabled(true);
$profiler->clear();
$before = get_declared_classes();
try {
    $manager->get(State::class)->setAreaCode(Area::AREA_FRONTEND);
    $manager->configure($manager->get(ConfigLoaderInterface::class)->load(Area::AREA_FRONTEND));
    $stores = $manager->get(StoreManagerInterface::class);
    $stores->setCurrentStore($argv[1]);
    $store = $stores->getStore();
    if (!$store->getId() || !$store->getIsActive()) {
        throw new RuntimeException('Choose an active frontend store view.');
    }
    $website = $stores->getWebsite($store->getWebsiteId());
    $stock = $manager->get(StockResolverInterface::class)
        ->execute(SalesChannelInterface::TYPE_WEBSITE, $website->getCode());
    $id = (int)$stock->getStockId();
    $manager->get(GetProductSalableQtyInterface::class)->execute($argv[2], $id);
    $manager->get(IsProductSalableForRequestedQtyInterface::class)->execute($argv[2], $id, 1.0);
} finally {
    $profiler->setEnabled(false);
}

$queries = $profiler->getQueryProfiles() ?: [];
if (!$queries) {
    throw new RuntimeException('No default-connection SQL captured. Check the Magento database profiler.');
}
foreach ($queries as $query) {
    if (preg_match('/kramkit_msi_(watch|schedule)\b/i', $query->getQuery())) {
        throw new RuntimeException('Native storefront inventory checks accessed monitoring tables.');
    }
}
foreach (array_diff(get_declared_classes(), $before) as $class) {
    if (str_starts_with($class, 'KramKit\\MsiInventoryDiagnostics\\')) {
        throw new RuntimeException('Storefront inventory checks loaded a diagnostics class.');
    }
}
printf("No diagnostics classes loaded or monitor table queries in %d frontend SQL statements.\n", count($queries));
