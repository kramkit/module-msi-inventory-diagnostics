<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Order\OrderReader;
use KramKit\MsiInventoryDiagnostics\Model\Order\ReservationReference;
use KramKit\MsiInventoryDiagnostics\Model\Order\ReservationSample;
use KramKit\MsiInventoryDiagnostics\Model\Order\TraceAssessment;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySales\Model\ResourceModel\StockIdResolver;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderInvestigationTest extends TestCase
{
    public static function accessGrants(): array
    {
        return [
            'both granted' => [true, true, true],
            'view native order only' => [false, true, false],
            'view diagnostics only' => [true, false, false],
            'neither granted' => [false, false, false],
        ];
    }

    #[DataProvider('accessGrants')]
    public function testBothAclResourcesAreRequired(bool $diagnostics, bool $sales, bool $allowed): void
    {
        self::assertSame($allowed, $this->access($diagnostics, $sales)->isAllowed());
    }

    public function testAnUnauthorizedDirectOrderReadNeverConnectsToSales(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $reader = new OrderReader($this->access(true, false), $resource, $this->createStub(Product::class));

        $this->expectException(AuthorizationException::class);
        $reader->find('0001', 1);
    }

    public function testAnUnauthorizedDirectReservationReadNeverConnectsToInventory(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $reader = new ReservationSample($this->access(false, true), $resource);

        $this->expectException(AuthorizationException::class);
        $reader->read(['SKU'], 2);
    }

    public function testBlankOrControlCharacterOrderNumbersAreRejectedBeforeReading(): void
    {
        $orders = $this->createMock(OrderReader::class);
        $orders->expects(self::never())->method('find');
        $inventory = $this->createMock(ReservationSample::class);
        $inventory->expects(self::never())->method('read');

        $this->expectException(InputException::class);
        $this->investigator($orders, $inventory)->execute("0001\n", '');
    }

    public function testSalesItemsDriveExactExpectationsForShipmentAndVirtualInvoice(): void
    {
        $orders = $this->createMock(OrderReader::class);
        $orders->expects(self::exactly(2))->method('find')->with('ÉU-000042', 7)->willReturn($this->order());
        $items = [
            $this->item('Håndtag', 1),
            array_replace($this->item('Service', 2), [
                'is_virtual' => '1',
                'product_type' => 'virtual',
                'qty_shipped' => '0.0000',
                'qty_invoiced' => '2.5000',
            ]),
            array_replace($this->item('Kit', 3), [
                'product_type' => 'bundle',
                'qty_refunded' => '1.0000',
            ]),
            array_replace($this->item('Refunded', 4), ['qty_refunded' => '1.0000']),
            $this->item('Old SKU', 5),
        ];
        $orders->method('getItems')->with(42)->willReturn(['rows' => $items, 'truncated' => false]);
        $orders->method('getCatalogSkus')->with([1, 2, 3, 4, 5])->willReturn([
            1 => ['Håndtag'],
            2 => ['Service'],
            3 => ['Kit'],
            4 => ['Refunded'],
            5 => ['New SKU'],
        ]);
        $inventory = $this->createMock(ReservationSample::class);
        $inventory->expects(self::exactly(2))->method('read')
            ->with(['Håndtag', 'Kit', 'New SKU', 'Old SKU', 'Refunded', 'Service'], 2)
            ->willReturn(['rows' => [], 'stocks_truncated' => false, 'rows_truncated' => false]);

        $report = $this->investigator($orders, $inventory)->execute('ÉU-000042', '7');
        $balances = array_column($report['balances'], null, 'sku');

        self::assertSame('review_balance', $report['status']);
        self::assertSame(-20250, $balances['Håndtag']['expected']);
        self::assertSame(-6250, $balances['Service']['expected']);
        self::assertNull($balances['Kit']['expected']);
        self::assertNull($balances['Refunded']['expected']);
        self::assertNull($balances['New SKU']['expected']);
        self::assertNull($balances['Old SKU']['expected']);
        self::assertSame([['ordered' => 'Old SKU', 'current' => ['New SKU']]], $report['sku_differences']);
        self::assertSame(['id' => 2, 'name' => 'Primary'], $report['current_stock']);
    }

    public function testConcurrentOrderChangeSuppressesAbsenceAndComparisonClaims(): void
    {
        $orders = $this->createMock(OrderReader::class);
        $changed = $this->order();
        $changed['order']['state'] = 'complete';
        $orders->expects(self::exactly(2))->method('find')->willReturnOnConsecutiveCalls($this->order(), $changed);
        $orders->method('getItems')->willReturn(['rows' => [$this->item('SKU', 1)], 'truncated' => false]);
        $orders->method('getCatalogSkus')->willReturn([1 => ['SKU']]);
        $inventory = $this->createStub(ReservationSample::class);
        $inventory->method('read')->willReturn(['rows' => [], 'stocks_truncated' => false, 'rows_truncated' => false]);

        $report = $this->investigator($orders, $inventory)->execute('ÉU-000042', '');

        self::assertSame('incomplete', $report['status']);
        self::assertSame(['order_changed'], $report['coverage']);
        self::assertNull($report['balances'][0]['net']);
        self::assertNull($report['balances'][0]['difference']);
    }

    public function testConcurrentReservationCatalogAndMappingChangesSuppressConclusions(): void
    {
        $orders = $this->createStub(OrderReader::class);
        $orders->method('find')->willReturn($this->order());
        $orders->method('getItems')->willReturn(['rows' => [$this->item('SKU', 1)], 'truncated' => false]);
        $orders->method('getCatalogSkus')->willReturn([1 => ['SKU']], [1 => ['replacement']]);
        $sample = ['rows' => [], 'stocks_truncated' => false, 'rows_truncated' => false];
        $inventory = $this->createMock(ReservationSample::class);
        $inventory->expects(self::exactly(2))->method('read')->willReturn($sample, ['rows' => [['sku' => 'SKU']]] + $sample);
        $report = $this->investigator($orders, $inventory, 3)->execute('ÉU-000042', '7');

        self::assertSame('incomplete', $report['status']);
        self::assertSame(['reservations_changed', 'catalog_changed', 'mapping_differs'], $report['coverage']);
        self::assertNull($report['balances'][0]['difference']);
    }

    private function access(bool $diagnostics, bool $sales): Access
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([
            [Access::RESOURCE, null, $diagnostics],
            ['Magento_Sales::actions_view', null, $sales],
        ]);
        return new Access($authorization);
    }

    private function investigator(OrderReader $orders, ReservationSample $inventory, int $mappedId = 2): Investigate
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn('4');
        $stores->method('getStore')->willReturnMap([[7, $store]]);
        $website = $this->createStub(Website::class);
        $website->method('getCode')->willReturn('main');
        $stores->method('getWebsite')->willReturnMap([[4, $website]]);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(2);
        $stock->method('getName')->willReturn('Primary');
        $resolver = $this->createStub(StockByWebsiteIdResolverInterface::class);
        $resolver->method('execute')->willReturn($stock);
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $itemConfig = $this->createStub(StockItemConfigurationInterface::class);
        $itemConfig->method('isManageStock')->willReturn(true);
        $config->method('execute')->willReturn($itemConfig);

        $mapping = $this->createStub(StockIdResolver::class);
        $mapping->method('resolve')->willReturn($mappedId);
        return new Investigate(
            $this->access(true, true),
            $orders,
            $inventory,
            new TraceAssessment(new ReservationReference()),
            $stores,
            $resolver,
            $config,
            $mapping
        );
    }

    private function order(): array
    {
        return [
            'order' => [
                'entity_id' => '42',
                'increment_id' => 'ÉU-000042',
                'store_id' => '7',
                'state' => 'processing',
                'status' => 'processing',
                'updated_at' => '2026-12-20 08:00:00',
            ],
            'unique_increment' => true,
        ];
    }

    private function item(string $sku, int $productId): array
    {
        return [
            'item_id' => $productId,
            'parent_item_id' => null,
            'product_id' => $productId,
            'product_type' => 'simple',
            'sku' => $sku,
            'is_virtual' => '0',
            'qty_ordered' => '3.6250',
            'qty_canceled' => '0.5000',
            'qty_refunded' => '0.0000',
            'qty_shipped' => '1.1000',
            'qty_invoiced' => '3.1250',
        ];
    }
}
