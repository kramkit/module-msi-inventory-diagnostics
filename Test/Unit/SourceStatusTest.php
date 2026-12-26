<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\SourceStatus;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\LimitRenderer;
use Magento\Framework\DB\Select\OrderRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SourceStatusTest extends TestCase
{
    public function testLinkedReadLimitsBeforeOrderingAndKeepsMissingSourceFlags(): void
    {
        $db = $this->connection();
        $db->expects(self::once())->method('quoteInto')->with('stock_id = ?', 7)->willReturn('stock_id = 7');
        $db->expects(self::once())->method('fetchPairs')->with(self::callback(static function (Select $query): bool {
            $sql = (string)$query->assemble();
            self::assertStringStartsWith('SELECT `link`.`source_code`, `source`.`enabled` FROM (SELECT', $sql);
            self::assertStringContainsString(
                'FROM `prefix_inventory_source_stock_link` WHERE (stock_id = 7) LIMIT '
                    . (SourceStatus::MAX_ROWS + 1) . ') AS `link`',
                $sql
            );
            self::assertStringContainsString('LEFT JOIN `prefix_inventory_source` AS `source`', $sql);
            self::assertStringEndsWith('ORDER BY `link`.`priority` ASC, `link`.`source_code` ASC', trim($sql));
            return true;
        }))->willReturn(['west' => '1', '042' => '0', 42 => null] + array_fill(1000, SourceStatus::MAX_ROWS - 3, '1'));

        $links = $this->reader($db)->linked(7);

        self::assertCount(SourceStatus::MAX_ROWS, $links);
        self::assertSame(['west' => true, '042' => false, 42 => null], array_slice($links, 0, 3, true));
    }

    public function testItemsReadUsesABoundedProjectionAndKeepsItemsWithoutSourceFlags(): void
    {
        $items = [];
        for ($index = 0; $index < SourceStatus::MAX_ROWS; ++$index) {
            $items[] = ['source_code' => (string)$index, 'quantity' => '1.2500', 'status' => '1', 'enabled' => null];
        }
        $db = $this->connection();
        $db->expects(self::once())->method('quoteInto')->with('item.sku = ?', "Café's")
            ->willReturn("item.sku = 'Café''s'");
        $db->expects(self::once())->method('fetchAll')->with(self::callback(static function (Select $query): bool {
            $sql = (string)$query->assemble();
            self::assertStringStartsWith(
                'SELECT `item`.`source_code`, `item`.`quantity`, `item`.`status`, `source`.`enabled`'
                    . ' FROM `prefix_inventory_source_item` AS `item`',
                $sql
            );
            self::assertStringContainsString(
                'LEFT JOIN `prefix_inventory_source` AS `source` ON source.source_code = item.source_code',
                $sql
            );
            self::assertStringContainsString(
                'AND CAST(source.source_code AS BINARY) = CAST(item.source_code AS BINARY)',
                $sql
            );
            self::assertStringEndsWith("WHERE (item.sku = 'Café''s') LIMIT " . (SourceStatus::MAX_ROWS + 1), $sql);
            return true;
        }))->willReturn($items);

        self::assertSame($items, $this->reader($db)->items("Café's"));
    }

    #[DataProvider('overflows')]
    public function testRejectsExtraRows(string $method, int|string $input, string $fetch, array $rows): void
    {
        $db = $this->connection();
        $db->expects(self::once())->method($fetch)->willReturn($rows);

        $this->expectException(\OverflowException::class);
        $this->reader($db)->$method($input);
    }

    public static function overflows(): iterable
    {
        $count = SourceStatus::MAX_ROWS + 1;
        yield 'links' => ['linked', 7, 'fetchPairs', array_fill(0, $count, '1')];
        yield 'items' => ['items', 'SKU-1', 'fetchAll', array_fill(0, $count, [])];
    }

    private function connection(): Mysql&MockObject
    {
        $db = $this->getMockBuilder(Mysql::class)->disableOriginalConstructor()
            ->onlyMethods(['select', 'fetchPairs', 'fetchAll', 'quoteInto'])->getMock();
        $quote = new Quote();
        $renderer = new SelectRenderer([
            ['sort' => 1, 'part' => Select::COLUMNS, 'renderer' => new ColumnsRenderer($quote)],
            ['sort' => 2, 'part' => Select::FROM, 'renderer' => new FromRenderer($quote)],
            ['sort' => 3, 'part' => Select::WHERE, 'renderer' => new WhereRenderer()],
            ['sort' => 4, 'part' => Select::ORDER, 'renderer' => new OrderRenderer($quote)],
            ['sort' => 5, 'part' => Select::LIMIT_COUNT, 'renderer' => new LimitRenderer()],
        ]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        return $db;
    }

    private function reader(Mysql $db): SourceStatus
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'prefix_' . $name);
        return new SourceStatus($resource);
    }
}
