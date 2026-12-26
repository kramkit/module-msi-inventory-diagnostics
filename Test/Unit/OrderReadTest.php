<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\OrderReader;
use KramKit\MsiInventoryDiagnostics\Model\Order\ReservationSample;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\DistinctRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\LimitRenderer;
use Magento\Framework\DB\Select\OrderRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\UnionRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class OrderReadTest extends TestCase
{
    public function testUnscopedDuplicateOrderNumberCannotSelectEitherOrder(): void
    {
        $adapter = $this->adapter();
        $adapter->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select, array $bind): array {
                self::assertSame(['increment' => '00042', 'exact' => '00042'], $bind);
                self::assertStringContainsString('CAST(increment_id AS BINARY) = CAST(:exact AS BINARY)', (string) $select);
                self::assertStringNotContainsString('store_id =', (string) $select);
                self::assertStringContainsString('LIMIT 2', (string) $select);
                return [['entity_id' => 42], ['entity_id' => 43]];
            }
        );
        $adapter->expects(self::never())->method('fetchOne');
        $reader = new OrderReader($this->access(), $this->resource($adapter), $this->createStub(Product::class));

        $this->expectException(InputException::class);
        $reader->find('00042', null);
    }

    public function testScopedOrderStillChecksForDuplicateIncrementAcrossStores(): void
    {
        $adapter = $this->adapter();
        $row = ['entity_id' => 42, 'store_id' => 7, 'increment_id' => '00042'];
        $adapter->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select, array $bind) use ($row): array {
                self::assertSame(['increment' => '00042', 'exact' => '00042', 'store_id' => 7], $bind);
                self::assertStringContainsString('store_id = :store_id', (string) $select);
                return [$row];
            }
        );
        $adapter->expects(self::once())->method('fetchOne')->willReturnCallback(
            static function (Select $select, array $bind): string {
                self::assertSame(['increment' => '00042', 'exact' => '00042', 'entity_id' => 42], $bind);
                self::assertStringContainsString('entity_id <> :entity_id', (string) $select);
                self::assertStringNotContainsString('store_id =', (string) $select);
                self::assertStringContainsString('LIMIT 1', (string) $select);
                return '43';
            }
        );
        $reader = new OrderReader($this->access(), $this->resource($adapter), $this->createStub(Product::class));

        self::assertSame(['order' => $row, 'unique_increment' => false], $reader->find('00042', 7));
    }

    public function testOneBusyStockCannotCrowdOutAnotherStockWithRetainedRows(): void
    {
        $adapter = $this->adapter();
        $adapter->expects(self::once())->method('fetchCol')->willReturnCallback(
            static function (Select $select): array {
                self::assertStringContainsString('SELECT DISTINCT', (string) $select);
                self::assertStringContainsString('LIMIT 33', (string) $select);
                return [2, 8];
            }
        );
        $adapter->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $select): array {
                if (str_contains((string)$select, 'LIMIT 10001')) {
                    self::assertStringContainsString('stock_id = 2', (string)$select);
                    self::assertStringNotContainsString('stock_id = 8', (string)$select);
                    return array_fill(0, 10001, ['stock_id' => 2]);
                }
                self::assertStringContainsString(') UNION ALL (', (string) $select);
                self::assertSame(2, substr_count((string) $select, 'LIMIT 1001'));
                self::assertStringContainsString('stock_id = 2', (string) $select);
                self::assertStringContainsString('stock_id = 8', (string) $select);
                self::assertSame(2, substr_count((string) $select, "sku IN ('SKU')"));
                return [
                    ...array_fill(0, 1001, ['stock_id' => 2]),
                    ['stock_id' => 8],
                ];
            }
        );
        $sample = (new ReservationSample($this->access(), $this->resource($adapter)))->read(['SKU'], 2);

        self::assertTrue($sample['rows_truncated']);
        self::assertFalse($sample['stocks_truncated']);
        self::assertCount(10001, $sample['rows']);
        self::assertSame(8, $sample['rows'][10000]['stock_id']);
    }

    public function testTwoBusyStocksShareTheBudgetAndOnlyMatchingPrefixesAreExpanded(): void
    {
        $adapter = $this->adapter();
        $adapter->method('fetchCol')->willReturn([2, 3]);
        $rows = array_merge(array_fill(0, 1001, ['stock_id' => 2]), array_fill(0, 1001, ['stock_id' => 3]));
        $next = $rows;
        $next[0]['quantity'] = '0.1111';
        $adapter->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $select) use ($rows, $next): array {
                if (str_contains((string)$select, 'LIMIT 1001')) {
                    return $rows;
                }
                self::assertSame(2, substr_count((string)$select, 'LIMIT 5501'));
                return $next;
            }
        );
        $sample = (new ReservationSample($this->access(), $this->resource($adapter)))->read(['SKU'], 2);
        self::assertTrue($sample['rows_truncated']);
        self::assertCount(2001, $sample['rows']);
        self::assertArrayNotHasKey('quantity', $sample['rows'][0]);
        self::assertSame(3, $sample['rows'][1000]['stock_id']);
    }

    public function testDeepSampleCanProveACompleteResult(): void
    {
        $adapter = $this->adapter();
        $adapter->method('fetchCol')->willReturn([2]);
        $adapter->expects(self::exactly(2))->method('fetchAll')->willReturn(
            array_fill(0, 1001, ['stock_id' => 2]),
            array_fill(0, 10000, ['stock_id' => 2])
        );
        $sample = (new ReservationSample($this->access(), $this->resource($adapter)))->read(['SKU'], 2);
        self::assertFalse($sample['rows_truncated']);
        self::assertCount(10000, $sample['rows']);
    }

    private function access(): Access
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        return new Access($authorization);
    }

    private function resource(Mysql $adapter): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        return $resource;
    }

    private function adapter(): Mysql&MockObject
    {
        $quote = new Quote();
        $components = [
            Select::DISTINCT => new DistinctRenderer(),
            Select::COLUMNS => new ColumnsRenderer($quote),
            Select::UNION => new UnionRenderer(),
            Select::FROM => new FromRenderer($quote),
            Select::WHERE => new WhereRenderer(),
            Select::ORDER => new OrderRenderer($quote),
            Select::LIMIT_COUNT => new LimitRenderer(),
        ];
        $renderers = [];
        foreach ($components as $part => $renderer) {
            $renderers[] = ['part' => $part, 'renderer' => $renderer, 'sort' => count($renderers)];
        }
        $renderer = new SelectRenderer($renderers);
        $adapter = $this->createMock(Mysql::class);
        $adapter->method('select')->willReturnCallback(static fn (): Select => new Select($adapter, $renderer));
        $adapter->method('quoteInto')->willReturnCallback(
            static function (string $text, mixed $value): string {
                return match (true) {
                    is_int($value) => str_replace('?', (string) $value, $text),
                    is_array($value) => str_replace('?', "'SKU'", $text),
                    default => $text,
                };
            }
        );
        return $adapter;
    }
}
