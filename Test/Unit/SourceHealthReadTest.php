<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Read;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class SourceHealthReadTest extends TestCase
{
    /**
     * Read the configured stock and exact SKU in a single bounded query that retains missing items.
     */
    public function testSourceQueryRetainsMissingRowsAndReadsOneExtraRowAtTheLimit(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['link' => 'prefix_inventory_source_stock_link'], ['source_code', 'priority'])
            ->willReturnSelf();
        $select->expects(self::exactly(3))->method('joinLeft')->willReturnSelf();
        $select->expects(self::once())->method('where')->with('link.stock_id = ?', 4)->willReturnSelf();
        $select->expects(self::once())->method('order')
            ->with(['link.priority ASC', 'link.source_code ASC'])
            ->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(Read::MAX_SOURCES + 1)->willReturnSelf();

        $rows = [['source_code' => 'north', 'source_item_id' => null]];
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('select')->willReturn($select);
        $db->expects(self::once())->method('quoteInto')
            ->with('item.sku = ?', "L'été")->willReturn("item.sku = 'quoted'");
        $db->expects(self::once())->method('fetchAll')->with($select)->willReturn($rows);

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);

        self::assertSame($rows, (new Read($resource))->sources(4, "L'été"));
    }
}
