<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\SourceHealth;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    private const MANAGE_STOCK = 'cataloginventory/item_options/manage_stock';
    private const NOTIFY_THRESHOLD = 'cataloginventory/item_options/notify_stock_qty';

    /**
     * @param DiagnosticInput $input
     * @param StoreManagerInterface $stores
     * @param CatalogEvidence $products
     * @param ScopeConfigInterface $config
     * @param StockResolverInterface $stocks
     * @param DefaultStockProviderInterface $defaultStock
     * @param DefaultSourceProviderInterface $defaultSource
     * @param IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement
     * @param Read $read
     * @param Decimal $decimal
     */
    public function __construct(
        private readonly DiagnosticInput $input,
        private readonly StoreManagerInterface $stores,
        private readonly CatalogEvidence $products,
        private readonly ScopeConfigInterface $config,
        private readonly StockResolverInterface $stocks,
        private readonly DefaultStockProviderInterface $defaultStock,
        private readonly DefaultSourceProviderInterface $defaultSource,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement,
        private readonly Read $read,
        private readonly Decimal $decimal
    ) {
    }

    /**
     * Inspect only linked sources for one SKU in one active storefront context.
     *
     * @param string $sku
     * @param string $website
     * @param string $store
     */
    public function execute(string $sku, string $website, string $store = ''): array
    {
        $this->input->sku($sku);
        [$websiteId, $storeId, $storeCode] = $this->scope($website, $store);
        try {
            $product = $this->products->identify($sku);
        } catch (NoSuchEntityException) {
            throw new InputException(__('No product was found for this SKU.'));
        }

        $sku = $product['sku'];
        $assigned = in_array($websiteId, $product['website_ids'], true);
        $enabled = $this->products->enabled($product['id'], $storeId);
        $sourceManaged = $this->sourceManagement->execute($product['type']);
        $settings = $this->read->productSettings($product['id'], $this->defaultStock->getId());
        $manageStock = !empty($settings['use_config_manage_stock']) || $settings === []
            ? $this->config->isSetFlag(self::MANAGE_STOCK, ScopeInterface::SCOPE_STORE, $storeId)
            : (bool)$settings['manage_stock'];
        $applicability = match (true) {
            !$sourceManaged => 'unsupported_product_type',
            !$assigned => 'product_not_assigned',
            $enabled === false => 'product_disabled',
            !$manageStock => 'manage_stock_disabled',
            $enabled === null => 'product_status_unavailable',
            default => 'applicable',
        };

        $report = [
            'schema_version' => 1,
            'sku' => $sku,
            'product_type' => $product['type'],
            'website' => $website,
            'store' => $storeCode,
            'stock_id' => null,
            'stock_name' => null,
            'product_assigned' => $assigned,
            'product_enabled' => $enabled,
            'manage_stock' => $manageStock,
            'applicability' => $applicability,
            'status' => 'review',
            'issues' => [],
            'summary' => ['sources' => 0, 'evaluated' => 0, 'below_threshold' => 0],
            'sources' => [],
        ];

        try {
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $website);
        } catch (NoSuchEntityException) {
            $report['issues'][] = 'stock_unavailable';
            return $report;
        }
        $report['stock_id'] = (int)$stock->getStockId();
        $report['stock_name'] = $stock->getName();
        if (!$sourceManaged) {
            $report['status'] = 'not_applicable';
            return $report;
        }

        $records = $this->read->sources($report['stock_id'], $sku);
        if (count($records) > Read::MAX_SOURCES) {
            array_pop($records);
            $report['issues'][] = 'source_limit';
        }
        if ($applicability === 'product_status_unavailable') {
            $report['issues'][] = 'product_status_unavailable';
        }
        if ($applicability === 'applicable' && $records === []) {
            $report['issues'][] = 'no_linked_sources';
        }

        $defaultThreshold = $this->config->getValue(self::NOTIFY_THRESHOLD, ScopeInterface::SCOPE_STORE, $storeId);
        $defaultSourceCode = $this->defaultSource->getCode();
        $hasAssignment = false;
        $hasUnavailableEvidence = false;
        foreach ($records as $record) {
            $useProductThreshold = $record['source_code'] === $defaultSourceCode
                && isset($settings['use_config_notify_stock_qty'])
                && !(bool)$settings['use_config_notify_stock_qty'];
            $row = $this->sourceRow($record, $applicability, $defaultThreshold, $settings, $useProductThreshold);
            $report['sources'][] = $row;
            $report['summary']['evaluated'] += (int)($row['below_threshold'] !== null);
            $report['summary']['below_threshold'] += (int)($row['below_threshold'] === true);
            $hasAssignment = $hasAssignment || $row['item_assigned'];
            $hasUnavailableEvidence = $hasUnavailableEvidence || $row['status'] === 'evidence_unavailable';
        }
        if ($applicability === 'applicable' && $records !== [] && !$hasUnavailableEvidence
            && !in_array('source_limit', $report['issues'], true)
        ) {
            if (!$hasAssignment) {
                $report['issues'][] = 'no_assigned_sources';
            } elseif (!$report['summary']['evaluated']
                && !in_array('no_threshold', array_column($report['sources'], 'status'), true)
            ) {
                $report['issues'][] = 'no_eligible_sources';
            }
        }
        if ($hasUnavailableEvidence) {
            $report['issues'][] = 'source_evidence_unavailable';
        }
        $report['summary']['sources'] = count($report['sources']);
        $report['status'] = match (true) {
            $report['issues'] !== [], $report['summary']['below_threshold'] > 0 => 'review',
            $applicability !== 'applicable' => 'not_applicable',
            default => 'pass',
        };
        return $report;
    }

    /**
     * Use exact codes and an explicit active store in the selected website.
     *
     * @param string $website
     * @param string $store
     * @return array{int, int, string}
     */
    private function scope(string $website, string $store): array
    {
        if ($website === '' || strlen($website) > 64 || strlen($store) > 64) {
            throw new InputException(__('Select a storefront website and a valid store view.'));
        }
        $site = $this->stores->getWebsites(false, true)[$website] ?? null;
        if ($site === null) {
            throw new InputException(__('Select a valid storefront website code.'));
        }

        try {
            if ($store === '') {
                $groupId = (int)$site->getDefaultGroupId();
                $storeId = $groupId ? (int)$this->stores->getGroup($groupId)->getDefaultStoreId() : 0;
                $view = $storeId ? $this->stores->getStore($storeId) : null;
            } else {
                $view = $this->stores->getStores(false, true)[$store] ?? null;
            }
        } catch (NoSuchEntityException) {
            $view = null;
        }
        if (!$view || !$view->getIsActive()) {
            throw new InputException(__('Select an active store view. The website default may be unavailable.'));
        }
        if ((int)$view->getWebsiteId() !== (int)$site->getId()) {
            throw new InputException(__('The selected store view belongs to a different website.'));
        }
        return [(int)$site->getId(), (int)$view->getId(), (string)$view->getCode()];
    }

    /**
     * Keep threshold facts visible even when a source or product is not eligible for a comparison.
     *
     * @param array $record
     * @param string $applicability
     * @param mixed $defaultThreshold
     * @param array $settings
     * @param bool $useProductThreshold
     */
    private function sourceRow(
        array $record,
        string $applicability,
        mixed $defaultThreshold,
        array $settings,
        bool $useProductThreshold
    ): array {
        $assigned = $record['source_item_id'] !== null;
        $enabled = $record['source_enabled'] === null ? null : (bool)$record['source_enabled'];
        $inStock = match ($record['item_status']) {
            '1', 1 => true,
            '0', 0 => false,
            default => null,
        };
        $quantity = $this->decimal->units((string)$record['quantity']);

        $origin = match (true) {
            !$assigned => null,
            $record['source_threshold'] !== null => 'source_override',
            $useProductThreshold => 'product_override',
            default => 'store_configuration',
        };
        $rawThreshold = match ($origin) {
            'source_override' => $record['source_threshold'],
            'product_override' => $settings['notify_stock_qty'],
            'store_configuration' => $defaultThreshold,
            default => null,
        };
        $thresholdValue = trim((string)$rawThreshold);
        $threshold = $this->decimal->units($thresholdValue);
        $status = match (true) {
            $enabled === null => 'evidence_unavailable',
            !$enabled => 'source_disabled',
            !$assigned => 'missing_item',
            $applicability !== 'applicable' => 'not_applicable',
            $inStock === false => 'item_out_of_stock',
            $inStock === null || $quantity === null => 'evidence_unavailable',
            $thresholdValue === '' => 'no_threshold',
            $threshold === null => 'evidence_unavailable',
            $quantity < $threshold => 'below_threshold',
            $quantity === $threshold => 'at_threshold',
            default => 'above_threshold',
        };
        $below = match ($status) {
            'below_threshold' => true,
            'at_threshold', 'above_threshold' => false,
            default => null,
        };

        return [
            'source_code' => (string)$record['source_code'],
            'priority' => (int)$record['priority'],
            'source_enabled' => $enabled,
            'item_assigned' => $assigned,
            'item_in_stock' => $inStock,
            'quantity' => $quantity === null ? null : $this->decimal->format($quantity),
            'threshold' => $threshold === null ? null : $this->decimal->format($threshold),
            'threshold_origin' => $origin,
            'status' => $status,
            'below_threshold' => $below,
            'shortfall' => $below ? $this->decimal->format($threshold - $quantity) : null,
        ];
    }
}
