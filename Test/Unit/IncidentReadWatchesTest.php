<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Incident\ReadWatches;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use PDO;
use Zend_Db_Statement_Interface;

class IncidentReadWatchesTest extends TestCase
{
    public function testReadsOnePrefixedQueryAndAcceptsAFullWatchList(): void
    {
        $rows = array_fill(0, 1000, ['id' => 1]);
        self::assertSame($rows, $this->reader($rows)->all());
    }

    public function testRefusesToAggregateAPartialSnapshot(): void
    {
        $rows = array_fill(0, 1001, ['id' => 1]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('more than 1000 watches');
        $this->reader($rows)->all();
    }

    public function testIteratorReadsRowsLazilyAndClosesAnAbandonedCursor(): void
    {
        $statement = $this->createMock(Zend_Db_Statement_Interface::class);
        $statement->expects(self::once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['id' => 42]);
        $statement->expects(self::once())->method('closeCursor');
        $select = $this->createStub(Select::class);
        foreach (['from', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('query')->willReturn($statement);
        $connection->expects(self::never())->method('fetchAll');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturn('kramkit_msi_watch');
        $reader = new ReadWatches($resource);
        $iterator = $reader->iterate();
        self::assertSame(['id' => 42], $iterator->current());
        unset($iterator);
    }

    public function testSourceSnapshotBindsExactIdentifiersAndKeepsNonmatchingWatchesInTheLimit(): void
    {
        $sku = "Café-7;'? ";
        $website = 'regional';
        $rows = [
            ['id' => 1, 'sku' => $sku, 'website' => $website, 'observations' => '{}'],
            ['id' => 2, 'sku' => 'CAFÉ-7', 'website' => $website, 'observations' => null],
        ];
        $projection = 'CASE WHEN CAST(CONVERT(`sku` USING utf8mb4) AS BINARY) = CAST(? AS BINARY) AND '
            . 'CAST(CONVERT(`website` USING utf8mb4) AS BINARY) = CAST(? AS BINARY) THEN `observations` END';
        $reader = $this->reader($rows, [$sku, $website], $projection);

        self::assertSame($rows, iterator_to_array($reader->forSourceChanges($sku, $website), false));
    }

    public function testSourceSnapshotRejectsMoreThanTheWatchLimitEvenWithNoMatchingEvidence(): void
    {
        $rows = array_fill(0, 1001, ['id' => 1, 'sku' => 'known', 'website' => 'base', 'observations' => null]);
        $projection = 'CASE WHEN CAST(CONVERT(`website` USING utf8mb4) AS BINARY) = CAST(? AS BINARY) '
            . 'THEN `observations` END';
        $reader = $this->reader($rows, ['missing'], $projection);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('more than 1000 watches');
        iterator_to_array($reader->forSourceChanges('', 'missing'), false);
    }

    private function reader(array $rows, array $bind = [], ?string $projection = null): ReadWatches
    {
        $select = $this->createMock(Select::class);
        $columns = [
            'id', 'sku', 'website', 'store_code', 'group_id', 'qty', 'automatic',
            'state', 'checked_at', 'opened_at', 'observations',
        ];
        if ($projection !== null) {
            $columns = [
                'id', 'sku', 'website', 'store_code', 'state', 'qty',
                'observations' => new Expression($projection),
            ];
        }
        $select->expects(self::once())->method('from')->with('pref_kramkit_msi_watch', $columns)->willReturnSelf();
        $select->expects(self::once())->method('order')->with('id ASC')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(1001)->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('select')->willReturn($select);
        $statement = $this->createMock(Zend_Db_Statement_Interface::class);
        $position = 0;
        $statement->expects(self::exactly(count($rows) > 1000 ? 1001 : count($rows) + 1))
            ->method('fetch')->with(PDO::FETCH_ASSOC)->willReturnCallback(
                static function () use ($rows, &$position) {
                    return $rows[$position++] ?? false;
                }
            );
        $statement->expects(self::once())->method('closeCursor');
        $connection->expects(self::once())->method('query')->with($select, $bind)->willReturn($statement);
        $connection->expects(self::never())->method('fetchAll');
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('update');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::never())->method('delete');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::once())->method('getConnection')->willReturn($connection);
        $resource->expects(self::once())->method('getTableName')
            ->with('kramkit_msi_watch')->willReturn('pref_kramkit_msi_watch');

        return new ReadWatches($resource);
    }
}
