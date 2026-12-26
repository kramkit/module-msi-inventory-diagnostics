<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Inventory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class ReconcileInventoryTest extends TestCase
{
    public function testReadsUsePrefixedTablesAndOnlyRequestedPairs(): void
    {
        $sources = $this->createMock(Select::class);
        $sources->expects(self::once())->method('from')
            ->with('store_inventory_source', ['source_code', 'enabled'])->willReturnSelf();
        $sources->expects(self::once())->method('where')
            ->with('source_code IN (?)', ['east', 'west', 'missing'])->willReturnSelf();

        $products = $this->createMock(Select::class);
        $products->expects(self::once())->method('from')
            ->with('store_catalog_product_entity', ['sku'])->willReturnSelf();
        $products->expects(self::once())->method('where')
            ->with('sku IN (?)', ["Café's", '商品', 'Unknown'])->willReturnSelf();

        $items = $this->createMock(Select::class);
        $items->expects(self::once())->method('from')
            ->with('store_inventory_source_item', ['source_code', 'sku', 'quantity', 'status'])->willReturnSelf();
        $items->expects(self::once())->method('where')
            ->with("(source_code = 'east' AND sku IN ('Café''s')) OR (source_code = 'west' AND sku IN ('商品'))")
            ->willReturnSelf();

        $item = ['source_code' => 'east', 'sku' => "Café's", 'quantity' => '1.0000', 'status' => '1'];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::exactly(3))->method('select')->willReturn($sources, $products, $items);
        $connection->expects(self::once())->method('fetchPairs')->with($sources)
            ->willReturn(['east' => '1', 'west' => '0']);
        $connection->expects(self::once())->method('fetchCol')->with($products)->willReturn(["Café's", '商品']);
        $connection->expects(self::once())->method('fetchAll')->with($items)->willReturn([$item]);
        $connection->expects(self::exactly(4))->method('quoteInto')->willReturnMap([
            ['source_code = ?', 'east', null, null, "source_code = 'east'"],
            ['source_code = ?', 'west', null, null, "source_code = 'west'"],
            ['sku IN (?)', ["Café's"], null, null, "sku IN ('Café''s')"],
            ['sku IN (?)', ['商品'], null, null, "sku IN ('商品')"],
        ]);

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'store_' . $table);
        $evidence = (new Inventory($resource))->read([
            ['source_code' => 'east', 'sku' => "Café's"],
            ['source_code' => 'west', 'sku' => '商品'],
            ['source_code' => 'missing', 'sku' => 'Unknown'],
        ]);

        self::assertSame(['east' => '1', 'west' => '0'], $evidence['sources']);
        self::assertSame(["Café's" => true, '商品' => true], $evidence['products']);
        self::assertSame(['east' => ["Café's" => $item]], $evidence['items']);
    }
}
