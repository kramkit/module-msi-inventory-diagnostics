<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\SourceProbe;
use KramKit\MsiInventoryDiagnostics\Model\SourceStatus;
use KramKit\MsiInventoryDiagnostics\Model\StockProbe;
use Magento\Framework\Phrase;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Exception\SkuIsNotAssignedToStockException;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\ProductSalabilityErrorInterface;
use Magento\InventorySalesApi\Api\Data\ProductSalableResultInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use PHPUnit\Framework\TestCase;

final class StockProbeTest extends TestCase
{
    public function testReportsNativeDecisionAndPreservesSignedQuantityAndZero(): void
    {
        $error = $this->createStub(ProductSalabilityErrorInterface::class);
        $error->method('getCode')->willReturn('is_correct_qty-qty_increment');
        $error->method('getMessage')->willReturn('Use increments of two.');
        $requestedResult = $this->createStub(ProductSalableResultInterface::class);
        $requestedResult->method('isSalable')->willReturn(false);
        $requestedResult->method('getErrors')->willReturn([$error]);
        $requested = $this->createMock(IsProductSalableForRequestedQtyInterface::class);
        $requested->expects(self::once())->method('execute')->with('SKU-1', 7, 3.5)->willReturn($requestedResult);

        $salableQty = $this->createStub(GetProductSalableQtyInterface::class);
        $salableQty->method('execute')->willReturn(0.0);
        $stock = $this->createStub(GetStockItemDataInterface::class);
        $stock->method('execute')->willReturn(['quantity' => '0.0000', 'is_salable' => '0']);
        $reservationQty = $this->createStub(GetReservationsQuantityInterface::class);
        $reservationQty->method('execute')->willReturn(-1.74996);
        $configuration = $this->createStub(StockItemConfigurationInterface::class);
        $configuration->method('getMinQty')->willReturn(-2.0);
        $configuration->method('getQtyIncrements')->willReturn(2.0);
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $config->method('execute')->willReturn($configuration);

        $result = $this->probe($requested, $salableQty, $stock, $reservationQty, $config)->execute('SKU-1', 7, true, 3.5);

        self::assertTrue($result['salable']);
        self::assertFalse($result['requested_salable']);
        self::assertSame(0.0, $result['salable_qty']);
        self::assertSame(0.0, $result['stock_qty']);
        self::assertFalse($result['stock_salable']);
        self::assertSame(-1.74996, $result['reservation_qty']);
        self::assertSame(0.25, $result['calculated_qty']);
        self::assertSame(2.0, $result['qty_increment']);
        self::assertSame([['code' => 'is_correct_qty-qty_increment', 'message' => 'Use increments of two.']], $result['errors']);
        self::assertSame([], $result['unavailable']);
    }

    public function testUnsupportedTypeSkipsQuantityChecksAndReportsGeneralSalability(): void
    {
        $requested = $this->createMock(IsProductSalableForRequestedQtyInterface::class);
        $requested->expects(self::never())->method('execute');
        $salableQty = $this->createMock(GetProductSalableQtyInterface::class);
        $salableQty->expects(self::never())->method('execute');
        $stock = $this->createStub(GetStockItemDataInterface::class);
        $stock->method('execute')->willReturn(['quantity' => '0.0', 'is_salable' => '1']);
        $reservationQty = $this->createMock(GetReservationsQuantityInterface::class);
        $reservationQty->expects(self::never())->method('execute');
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $config->method('execute')->willReturn($this->createStub(StockItemConfigurationInterface::class));

        $result = $this->probe($requested, $salableQty, $stock, $reservationQty, $config)->execute('SKU-1', 7, false);

        self::assertTrue($result['salable']);
        self::assertTrue($result['stock_salable']);
        self::assertSame(0.0, $result['stock_qty']);
        self::assertNull($result['requested_salable']);
        self::assertNull($result['salable_qty']);
        self::assertNull($result['reservation_qty']);
        self::assertNull($result['source_qty']);
        self::assertSame([], $result['unavailable']);
    }

    public function testFailedLookupKeepsIndependentResultsAndOmitsExceptionText(): void
    {
        $requested = $this->createStub(IsProductSalableForRequestedQtyInterface::class);
        $requested->method('execute')->willThrowException(new \RuntimeException('Private failure detail'));
        $salableQty = $this->createStub(GetProductSalableQtyInterface::class);
        $salableQty->method('execute')->willReturn(0.0);
        $stock = $this->createStub(GetStockItemDataInterface::class);
        $stock->method('execute')->willReturn(null);
        $reservationQty = $this->createStub(GetReservationsQuantityInterface::class);
        $reservationQty->method('execute')->willThrowException(new \RuntimeException('Private reservation detail'));
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $config->method('execute')->willThrowException(new SkuIsNotAssignedToStockException(new Phrase('Unassigned')));

        $result = $this->probe($requested, $salableQty, $stock, $reservationQty, $config)->execute('SKU-1', 7, true);

        self::assertTrue($result['salable']);
        self::assertNull($result['requested_salable']);
        self::assertNull($result['stock_qty']);
        self::assertNull($result['threshold']);
        self::assertSame(0.0, $result['salable_qty']);
        self::assertSame(0.0, $result['source_qty']);
        self::assertSame([], $result['errors']);
        self::assertSame(['requested_salable', 'reservation_qty'], $result['unavailable']);
        self::assertStringNotContainsString('Private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    private function probe(
        IsProductSalableForRequestedQtyInterface $requested,
        GetProductSalableQtyInterface $salableQty,
        GetStockItemDataInterface $stock,
        GetReservationsQuantityInterface $reservationQty,
        GetStockItemConfigurationInterface $config
    ): StockProbe {
        $salable = $this->createStub(IsProductSalableInterface::class);
        $salable->method('execute')->willReturn(true);
        $status = $this->createStub(SourceStatus::class);
        return new StockProbe(
            $salable, $requested, $salableQty, $stock, $reservationQty, $config, new SourceProbe($status)
        );
    }
}
