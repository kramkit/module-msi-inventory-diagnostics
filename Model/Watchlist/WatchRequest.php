<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Watchlist;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Scope;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\Store\Model\StoreManagerInterface;

class WatchRequest
{
    /**
     * @param DiagnosticInput $input
     * @param Scope $scope
     * @param StoreManagerInterface $stores
     * @param CatalogEvidence $catalog
     * @param IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement
     */
    public function __construct(
        private readonly DiagnosticInput $input,
        private readonly Scope $scope,
        private readonly StoreManagerInterface $stores,
        private readonly CatalogEvidence $catalog,
        private readonly IsSourceItemManagementAllowedForProductTypeInterface $sourceManagement
    ) {
    }

    /**
     * Resolve the monitor key using the same validation and canonical SKU as Diagnose.
     *
     * @param string $sku
     * @param string $website
     * @param string $qty
     * @param string $store
     * @param string $group
     * @return array{sku: string, website: string, qty: string, store: string, group: string}
     */
    public function resolve(string $sku, string $website, string $qty, string $store, string $group): array
    {
        $sku = $this->input->sku($sku);
        $qty = number_format($this->input->quantity($qty), 4, '.', '');
        [$website] = $this->scope->resolve($website, $store);
        $this->input->websites($this->stores->getWebsites(false, true), $website);
        $group = (string)$this->scope->group($group);

        try {
            $product = $this->catalog->identify($sku);
        } catch (NoSuchEntityException) {
            throw new InputException(__('No product was found for this SKU.'));
        }
        if (!$this->sourceManagement->execute($product['type'])) {
            throw new InputException(__('Watch an individual source-managed component SKU.'));
        }
        $sku = $this->input->sku($product['sku']);

        return compact('sku', 'website', 'qty', 'store', 'group');
    }

    /**
     * Identify the exact canonical key in a validated request or a preview row.
     *
     * @param array $watch
     * @return string
     */
    public function key(array $watch): string
    {
        return hash('sha256', implode("\0", [
            $watch['sku'], $watch['website'], $watch['qty'], $watch['store'], $watch['group'],
        ]));
    }
}
