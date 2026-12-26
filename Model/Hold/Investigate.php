<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Hold;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\ReservationBreakdown;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventorySales\Model\GetStockBySalesChannel;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterfaceFactory;
use Magento\Store\Model\StoreManagerInterface;

class Investigate
{
    /**
     * @param Access $access
     * @param DiagnosticInput $input
     * @param StoreManagerInterface $stores
     * @param GetStockBySalesChannel $stockResolver
     * @param SalesChannelInterfaceFactory $channelFactory
     * @param ReservationBreakdown $reservations
     */
    public function __construct(
        private readonly Access $access,
        private readonly DiagnosticInput $input,
        private readonly StoreManagerInterface $stores,
        private readonly GetStockBySalesChannel $stockResolver,
        private readonly SalesChannelInterfaceFactory $channelFactory,
        private readonly ReservationBreakdown $reservations
    ) {
    }

    /**
     * Read the reservation balance by order on the selected website's current stock.
     *
     * @param string $sku
     * @param string $website
     */
    public function execute(string $sku, string $website): array
    {
        $this->access->assertAllowed();
        $sku = $this->input->sku($sku);
        if ($website === '' || strlen($website) > 32) {
            throw new InputException(__('Select a storefront website for the holding orders investigation.'));
        }
        [$site] = $this->input->websites($this->stores->getWebsites(false, true), $website);
        $channel = $this->channelFactory->create(['data' => [
            SalesChannelInterface::TYPE => SalesChannelInterface::TYPE_WEBSITE,
            SalesChannelInterface::CODE => $website,
        ]]);
        try {
            $stock = $this->stockResolver->execute($channel);
        } catch (NoSuchEntityException) {
            throw new InputException(__('The selected website has no current inventory stock.'));
        }
        $stockId = (int) $stock->getStockId();
        if ($stockId < 1) {
            throw new InputException(__('The selected website has no current inventory stock.'));
        }

        $report = $this->reservations->getHoldingOrders($sku, $stockId);
        // Use Magento's underlying resolver to avoid the request-local sales channel cache.
        try {
            $current = $this->stockResolver->execute($channel);
            $mappingChanged = $stockId !== (int) $current->getStockId();
        } catch (NoSuchEntityException) {
            $mappingChanged = true;
        }

        return [
            'sku' => $sku,
            'website' => $website,
            'website_name' => (string) $site->getName(),
            'stock_id' => $stockId,
            'stock_name' => (string) $stock->getName(),
            'mapping_changed' => $mappingChanged,
        ] + $report;
    }
}
