<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Access;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\ReservationBreakdown;
use Magento\Framework\Exception\InputException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySales\Model\GetStockBySalesChannel;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterfaceFactory;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class HoldInvestigationTest extends TestCase
{
    public function testRetainsSelectedWebsiteAndStockAndSignalsRemapping(): void
    {
        $site = $this->createStub(WebsiteInterface::class);
        $site->method('getName')->willReturn('European Website');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getWebsites')->with(false, true)->willReturn(['eu' => $site]);
        $channel = $this->createStub(SalesChannelInterface::class);
        $factory = $this->createMock(SalesChannelInterfaceFactory::class);
        $factory->expects(self::once())->method('create')->with(['data' => ['type' => 'website', 'code' => 'eu']])
            ->willReturn($channel);
        $firstStock = $this->stock(3, 'Shared Stock');
        $changedStock = $this->stock(6, 'Replacement Stock');
        $resolver = $this->createMock(GetStockBySalesChannel::class);
        $resolver->expects(self::exactly(2))->method('execute')->with($channel)
            ->willReturnOnConsecutiveCalls($firstStock, $changedStock);
        $reservations = $this->createMock(ReservationBreakdown::class);
        $reservations->expects(self::once())->method('getHoldingOrders')->with('ÄLP-40', 3)
            ->willReturn(['events' => 1]);
        $investigate = new Investigate(
            $this->createStub(Access::class),
            new DiagnosticInput(),
            $stores,
            $resolver,
            $factory,
            $reservations
        );

        self::assertSame([
            'sku' => 'ÄLP-40',
            'website' => 'eu',
            'website_name' => 'European Website',
            'stock_id' => 3,
            'stock_name' => 'Shared Stock',
            'mapping_changed' => true,
            'events' => 1,
        ], $investigate->execute('ÄLP-40', 'eu'));
    }

    public function testMissingWebsiteCannotRequestAnUnscopedRead(): void
    {
        $resolver = $this->createMock(GetStockBySalesChannel::class);
        $resolver->expects(self::never())->method('execute');
        $reservations = $this->createMock(ReservationBreakdown::class);
        $reservations->expects(self::never())->method('getHoldingOrders');
        $investigate = new Investigate(
            $this->createStub(Access::class),
            new DiagnosticInput(),
            $this->createStub(StoreManagerInterface::class),
            $resolver,
            $this->createStub(SalesChannelInterfaceFactory::class),
            $reservations
        );

        $this->expectException(InputException::class);
        $investigate->execute('ÄLP-40', '');
    }

    private function stock(int $id, string $name): StockInterface
    {
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn($id);
        $stock->method('getName')->willReturn($name);
        return $stock;
    }
}
