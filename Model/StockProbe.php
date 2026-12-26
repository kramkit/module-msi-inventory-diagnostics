<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Exception\SkuIsNotAssignedToStockException;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;

class StockProbe
{
    /**
     * @param IsProductSalableInterface $isSalable
     * @param IsProductSalableForRequestedQtyInterface $isRequestedSalable
     * @param GetProductSalableQtyInterface $salableQty
     * @param GetStockItemDataInterface $stockItemData
     * @param GetReservationsQuantityInterface $reservationQty
     * @param GetStockItemConfigurationInterface $stockItemConfiguration
     * @param SourceProbe $sources
     */
    public function __construct(
        private readonly IsProductSalableInterface $isSalable,
        private readonly IsProductSalableForRequestedQtyInterface $isRequestedSalable,
        private readonly GetProductSalableQtyInterface $salableQty,
        private readonly GetStockItemDataInterface $stockItemData,
        private readonly GetReservationsQuantityInterface $reservationQty,
        private readonly GetStockItemConfigurationInterface $stockItemConfiguration,
        private readonly SourceProbe $sources
    ) {
    }

    /**
     * Read independent MSI signals, preserving a missing value separately from an observed zero.
     *
     * @param string $sku
     * @param int $stockId
     * @param bool $sourceManaged
     * @param float $requestedQty
     */
    public function execute(string $sku, int $stockId, bool $sourceManaged, float $requestedQty = 1.0): array
    {
        $result = [
            'salable' => null,
            'requested_salable' => null,
            'salable_qty' => null,
            'stock_qty' => null,
            'stock_salable' => null,
            'source_qty' => null,
            'reservation_qty' => null,
            'threshold' => null,
            'calculated_qty' => null,
            'manage_stock' => null,
            'backorders' => null,
            'min_sale_qty' => null,
            'max_sale_qty' => null,
            'qty_increment' => null,
            'decimal_qty' => null,
            'sources' => [],
            'errors' => [],
            'unavailable' => [],
        ];

        $this->observe($result, ['salable'], function () use ($sku, $stockId): array {
            return ['salable' => $this->isSalable->execute($sku, $stockId)];
        });
        $this->observe($result, ['stock_qty', 'stock_salable'], function () use ($sku, $stockId): array {
            $stockData = $this->stockItemData->execute($sku, $stockId);
            $qty = $stockData[GetStockItemDataInterface::QUANTITY] ?? null;
            $salable = $stockData[GetStockItemDataInterface::IS_SALABLE] ?? null;
            return [
                'stock_qty' => $qty === null ? null : (float) $qty,
                'stock_salable' => $salable === null ? null : (bool) $salable,
            ];
        });
        $this->observeConfiguration($result, $sku, $stockId);

        if (!$sourceManaged) {
            return $result;
        }

        $this->observe($result, ['requested_salable'], function () use ($sku, $stockId, $requestedQty): array {
            $check = $this->isRequestedSalable->execute($sku, $stockId, $requestedQty);
            $errors = [];
            foreach ($check->getErrors() as $error) {
                $errors[] = ['code' => $error->getCode(), 'message' => $error->getMessage()];
            }
            return ['requested_salable' => $check->isSalable(), 'errors' => $errors];
        });
        $this->observe($result, ['salable_qty'], function () use ($sku, $stockId): array {
            return ['salable_qty' => $this->salableQty->execute($sku, $stockId)];
        });
        $this->observe($result, ['reservation_qty'], function () use ($sku, $stockId): array {
            return ['reservation_qty' => $this->reservationQty->execute($sku, $stockId)];
        });
        $this->observe($result, ['sources', 'source_qty'], function () use ($sku, $stockId): array {
            return $this->sources->execute($sku, $stockId);
        });

        if ($result['stock_qty'] !== null && $result['reservation_qty'] !== null && $result['threshold'] !== null) {
            $result['calculated_qty'] = round(
                $result['stock_qty'] + $result['reservation_qty'] - $result['threshold'],
                4
            );
        }

        return $result;
    }

    /**
     * Keep available limits even if one configuration accessor fails.
     *
     * @param array $result
     * @param string $sku
     * @param int $stockId
     */
    private function observeConfiguration(array &$result, string $sku, int $stockId): void
    {
        $fields = [
            'threshold' => 'getMinQty',
            'manage_stock' => 'isManageStock',
            'backorders' => 'getBackorders',
            'min_sale_qty' => 'getMinSaleQty',
            'max_sale_qty' => 'getMaxSaleQty',
            'qty_increment' => 'getQtyIncrements',
            'decimal_qty' => 'isQtyDecimal',
        ];
        try {
            $config = $this->stockItemConfiguration->execute($sku, $stockId);
        } catch (SkuIsNotAssignedToStockException) {
            return;
        } catch (\Throwable) {
            array_push($result['unavailable'], ...array_keys($fields));
            return;
        }

        foreach ($fields as $field => $getter) {
            $this->observe($result, [$field], static fn (): array => [$field => $config->$getter()]);
        }
    }

    /**
     * Record unavailable fields without exposing service exception text.
     *
     * @param array $result
     * @param string[] $fields
     * @param callable $read
     */
    private function observe(array &$result, array $fields, callable $read): void
    {
        try {
            $observed = $read();
        } catch (SkuIsNotAssignedToStockException) {
            return;
        } catch (\Throwable) {
            $observed = ['unavailable' => $fields];
        }
        array_push($result['unavailable'], ...($observed['unavailable'] ?? []));
        unset($observed['unavailable']);
        $result = array_replace($result, $observed);
    }
}
