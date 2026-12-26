<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\AlternativeQuantity;
use Magento\InventorySalesApi\Api\Data\ProductSalableResultInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use PHPUnit\Framework\TestCase;

class AlternativeQuantityTest extends TestCase
{
    public function testConfirmsNearestFractionalIncrementInTheRequestedStock(): void
    {
        $row = $this->row(['min_sale_qty' => 0.0001, 'decimal_qty' => true, 'qty_increment' => 0.0003]);

        self::assertSame(0.9999, $this->finder(['0.9999' => true])->find('SKU-1', $row, 1.0));
    }

    public function testRespectsMinimumAndRoundsUpToTheFirstLegalIncrement(): void
    {
        $row = $this->row(['min_sale_qty' => 2.1, 'qty_increment' => 2.0]);

        self::assertSame(4.0, $this->finder([4 => true])->find('SKU-1', $row, 2.0));
    }

    public function testRespectsMaximumAndWholeUnitsWithFractionalIncrement(): void
    {
        $row = $this->row(['max_sale_qty' => 5.5, 'qty_increment' => 1.5]);

        self::assertSame(3.0, $this->finder([3 => true])->find('SKU-1', $row, 6.0));
    }

    public function testUsesEligibleSourcesAfterReservationsAndThreshold(): void
    {
        $row = $this->row([
            'min_sale_qty' => 0.2,
            'decimal_qty' => true,
            'qty_increment' => 0.2,
            'salable_qty' => 10.0,
            'source_qty' => 4.0,
            'reservation_qty' => -1.0,
            'threshold' => 0.3,
        ]);

        self::assertSame(2.6, $this->finder(['2.6' => true])->find('SKU-1', $row, 4.0));
    }

    public function testUsesNativeStockBalanceWhenEligibleSourceQuantityIsUnknown(): void
    {
        $row = $this->row(['salable_qty' => 5.9, 'source_qty' => null]);

        self::assertSame(5.0, $this->finder([5 => true])->find('SKU-1', $row, 7.0));
    }

    public function testUnlimitedBackordersCanPermitAQuantityAboveCurrentBalance(): void
    {
        $row = $this->row([
            'backorders' => 1,
            'source_qty' => 0.0,
            'salable_qty' => 0.0,
            'qty_increment' => 4.0,
        ]);

        self::assertSame(4.0, $this->finder([4 => true])->find('SKU-1', $row, 3.0));
    }

    public function testBackordersWithNegativeThresholdRespectTheObservedLimit(): void
    {
        $row = $this->row([
            'backorders' => 2,
            'source_qty' => 1.0,
            'salable_qty' => 5.0,
            'threshold' => -4.0,
            'qty_increment' => 2.0,
        ]);

        self::assertSame(4.0, $this->finder([4 => true])->find('SKU-1', $row, 7.0));
    }

    public function testDoesNotCheckQuantitiesWhenTheRowCannotSupportAnAlternative(): void
    {
        $finder = $this->finder([]);
        foreach ([
            ['assigned' => false],
            ['enabled' => false],
            ['enabled' => null],
            ['salable' => false],
            ['requested_salable' => null],
            ['requested_salable' => true],
            ['stock_id' => null],
            ['min_sale_qty' => 3.0, 'salable_qty' => 2.0],
            ['salable_qty' => 0.0],
            ['qty_increment' => 0.00001],
        ] as $overrides) {
            self::assertNull($finder->find('SKU-1', $this->row($overrides), 2.3));
        }
        self::assertNull($finder->find('SKU-1', $this->row(), 2.00001));
    }

    public function testAttemptsAtMostThreeDistinctCandidatesAndRequiresNativeConfirmation(): void
    {
        $row = $this->row([
            'qty_increment' => null,
            'decimal_qty' => null,
            'min_sale_qty' => null,
            'max_sale_qty' => null,
            'salable_qty' => null,
        ]);
        $finder = $this->finder([5 => false, 6 => false, 1 => false]);

        self::assertNull($finder->find('SKU-1', $row, 5.1));
    }

    public function testNativeLookupErrorLeavesTheSuggestionEmpty(): void
    {
        $native = $this->createMock(IsProductSalableForRequestedQtyInterface::class);
        $native->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('Unavailable'));

        self::assertNull((new AlternativeQuantity($native))->find('SKU-1', $this->row(), 5.1));
    }

    public function testTriesAnotherCandidateWhenTheNearestIsRejected(): void
    {
        self::assertSame(1.0, $this->finder([4 => false, 1 => true])->find('SKU-1', $this->row([
            'salable_qty' => 4.0,
        ]), 8.0));
    }

    private function finder(array $results): AlternativeQuantity
    {
        $native = $this->createMock(IsProductSalableForRequestedQtyInterface::class);
        $native->expects(self::exactly(count($results)))->method('execute')->willReturnCallback(
            function (string $sku, int $stockId, float $qty) use (&$results): ProductSalableResultInterface {
                self::assertSame('SKU-1', $sku);
                self::assertSame(7, $stockId);
                $candidate = array_key_first($results);
                self::assertSame((float) $candidate, $qty);
                $result = $this->createStub(ProductSalableResultInterface::class);
                $result->method('isSalable')->willReturn($results[$candidate]);
                unset($results[$candidate]);
                return $result;
            }
        );

        return new AlternativeQuantity($native);
    }

    private function row(array $overrides = []): array
    {
        return $overrides + [
            'assigned' => true,
            'enabled' => true,
            'stock_id' => 7,
            'salable' => true,
            'requested_salable' => false,
            'min_sale_qty' => 1.0,
            'max_sale_qty' => 100.0,
            'decimal_qty' => false,
            'qty_increment' => 0.0,
            'manage_stock' => true,
            'backorders' => 0,
            'threshold' => 0.0,
            'reservation_qty' => 0.0,
            'salable_qty' => 10.0,
            'source_qty' => null,
        ];
    }
}
