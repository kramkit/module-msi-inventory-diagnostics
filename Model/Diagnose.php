<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use KramKit\MsiInventoryDiagnostics\Model\Health\HealthReport;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Product\Components;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\InventoryConfiguration\Model\LegacyStockItem\CacheStorage;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;

class Diagnose
{
    /**
     * @param DiagnosticInput $input
     * @param StoreManagerInterface $stores
     * @param CatalogEvidence $products
     * @param StockResolverInterface $stockResolver
     * @param DefaultStockProviderInterface $defaultStock
     * @param IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement
     * @param CacheStorage $legacyItems
     * @param StockProbe $probe
     * @param ReservationBreakdown $reservations
     * @param Assessment $assessment
     * @param Scope $scope
     * @param HealthReport $health
     * @param Components $components
     * @param AlternativeQuantity $alternative
     */
    public function __construct(
        private readonly DiagnosticInput $input,
        private readonly StoreManagerInterface $stores,
        private readonly CatalogEvidence $products,
        private readonly StockResolverInterface $stockResolver,
        private readonly DefaultStockProviderInterface $defaultStock,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement,
        private readonly CacheStorage $legacyItems,
        private readonly StockProbe $probe,
        private readonly ReservationBreakdown $reservations,
        private readonly Assessment $assessment,
        private readonly Scope $scope,
        private readonly HealthReport $health,
        private readonly Components $components,
        private readonly AlternativeQuantity $alternative
    ) {
    }

    /**
     * Compare one SKU across storefront websites or inspect an individual store view.
     *
     * @param string $sku
     * @param string $website
     * @param string $qty
     * @param string $store
     * @param string $group
     * @param bool $includeContext
     * @throws InputException
     */
    public function execute(
        string $sku,
        string $website = '',
        string $qty = '1',
        string $store = '',
        string $group = '',
        bool $includeContext = true
    ): array {
        $sku = $this->input->sku($sku);
        $quantity = $this->input->quantity($qty);
        [$website, $storeId] = $this->scope->resolve($website, $store);
        $groupId = $this->scope->group($group);
        $websites = $this->input->websites($this->stores->getWebsites(false, true), $website);
        try {
            $product = $this->products->identify($sku);
        } catch (NoSuchEntityException) {
            throw new InputException(__('No product was found for this SKU.'));
        }
        // MSI type lookups use the exact catalog casing as the array key.
        $sku = $product['sku'];
        $type = $product['type'];
        $sourceManaged = $this->sourceManagement->execute($type);
        $websiteIds = $product['website_ids'];
        $rows = [];
        $ledgers = [];
        $originalStore = $this->stores->getStore()->getId();
        foreach ($websites as $site) {
            $assigned = in_array((int)$site->getId(), $websiteIds, true);
            // MSI caches the legacy item by SKU, but the item remembers its first store.
            // Isolate only this request-local entry and return the caller's object intact.
            $previous = $this->legacyItems->get($sku);
            $this->legacyItems->delete($sku);
            try {
                $row = $this->inspect(
                    $site,
                    $product,
                    $quantity,
                    $sourceManaged,
                    $ledgers,
                    $storeId,
                    $groupId,
                    $includeContext
                );
                $row['alternative_qty'] = null;
                if ($includeContext && $sourceManaged && $assigned && ($row['requested_salable'] ?? null) === false) {
                    $row['alternative_qty'] = $this->alternative->find($sku, $row + ['assigned' => true], $quantity);
                }
            } finally {
                $this->stores->setCurrentStore($originalStore);
                $this->legacyItems->delete($sku);
                if ($previous !== null) {
                    $this->legacyItems->set($sku, $previous);
                }
            }
            $rows[] = $this->assessment->evaluate($row + [
                'website' => (string)$site->getCode(),
                'website_name' => (string)$site->getName(),
                'assigned' => $assigned,
            ], $sourceManaged, $quantity);
        }

        $report = [
            'schema_version' => 2,
            'customer_group_id' => $groupId,
            'store' => $store,
            'generated_at' => gmdate(DATE_ATOM),
            'sku' => $sku,
            'product_type' => $type,
            'requested_qty' => $quantity,
            'websites' => $rows,
        ];
        if ($includeContext) {
            try {
                $report['health'] = $this->health->execute();
            } catch (\Exception) {
                $report['health'] = ['status' => 'unknown', 'checks' => []];
            }
            if (in_array($type, ['configurable', 'bundle', 'grouped'], true)) {
                try {
                    $report['components'] = $this->components->execute($sku, $store);
                } catch (\Exception) {
                    $report['components'] = null;
                }
            }
        }
        return $report;
    }

    /**
     * Probe one sales channel and reuse the order sample for websites sharing its stock.
     *
     * @param WebsiteInterface $site
     * @param array $product
     * @param float $quantity
     * @param bool $sourceManaged
     * @param array $ledgers
     * @param int|null $selectedStore
     * @param int|null $groupId
     * @param bool $includeContext
     */
    private function inspect(
        WebsiteInterface $site,
        array $product,
        float $quantity,
        bool $sourceManaged,
        array &$ledgers,
        ?int $selectedStore,
        ?int $groupId,
        bool $includeContext
    ): array {
        $sku = $product['sku'];
        $row = ['enabled' => null, 'reservations' => null, 'store' => null];
        try {
            $defaultGroup = (int)$site->getDefaultGroupId();
            $storeId = $selectedStore ?? ($defaultGroup
                ? (int)$this->stores->getGroup($defaultGroup)->getDefaultStoreId() : 0);
            $store = $storeId ? $this->stores->getStore($storeId) : null;
        } catch (NoSuchEntityException) {
            return $row + ['unavailable' => ['store']];
        }
        if (!$store || (int)$store->getWebsiteId() !== (int)$site->getId() || !$store->getIsActive()) {
            return $row + ['unavailable' => ['store']];
        }
        $row['store'] = (string)$store->getCode();
        $this->stores->setCurrentStore($storeId);
        try {
            $row['enabled'] = $this->products->enabled($product['id'], $storeId);
        } catch (NoSuchEntityException) {
            // Preserve the independent MSI decision when a scoped catalog lookup fails.
            $row['enabled'] = null;
        }
        try {
            $stock = $this->stockResolver->execute(SalesChannelInterface::TYPE_WEBSITE, (string)$site->getCode());
        } catch (NoSuchEntityException) {
            return $row + ['unavailable' => ['stock_link']];
        } catch (\Exception) {
            return $row + ['unavailable' => ['stock_resolver']];
        }
        $stockId = (int)$stock->getStockId();
        $row['stock_id'] = $stockId;
        $row['stock_name'] = (string)$stock->getName();
        $row['default_stock'] = $this->defaultStock->getId() === $stockId;
        if ($groupId !== null && $sourceManaged) {
            $this->scope->applyGroup($sku, $groupId);
        }
        $row += $this->probe->execute($sku, $stockId, $sourceManaged, $quantity);
        if ($sourceManaged) {
            if (!array_key_exists($stockId, $ledgers)) {
                try {
                    $ledgers[$stockId] = $includeContext
                        ? $this->reservations->execute($sku, $stockId)
                        : $this->reservations->forDecision($sku, $stockId);
                } catch (\Exception) {
                    $ledgers[$stockId] = null;
                }
            }
            $row['reservations'] = $ledgers[$stockId];
            if ($ledgers[$stockId] === null) {
                $row['unavailable'][] = 'reservations';
            }
        }
        return $row;
    }
}
