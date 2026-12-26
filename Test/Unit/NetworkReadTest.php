<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Network\ReadTopology;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class NetworkReadTest extends TestCase
{
    public function testExactLimitIsCompleteAndTheNextRowMakesTheReportIncomplete(): void
    {
        $rows = array_fill(0, ReadTopology::LIMITS['websites'], ['kind' => 'websites']);
        $complete = $this->read($rows);
        self::assertSame('complete', $complete['status']);
        self::assertCount(ReadTopology::LIMITS['websites'], $complete['rows']['websites']);

        $rows[] = ['kind' => 'websites'];
        $partial = $this->read($rows);
        self::assertSame('limit_exceeded', $partial['status']);
        self::assertSame(['websites'], $partial['limited_datasets']);
        self::assertSame([], $partial['rows']);
    }

    public function testReadErrorDoesNotExposeConnectionDetailsOrPartialRows(): void
    {
        $report = $this->read(new RuntimeException('Restricted connection detail'));
        self::assertSame('read_failed', $report['status']);
        self::assertSame([], $report['rows']);
        self::assertStringNotContainsString('Restricted', json_encode($report));
    }

    /**
     * Exercise the read boundary and verify a single bounded union query.
     *
     * @param array|RuntimeException $result
     */
    private function read(array|RuntimeException $result): array
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $expectedLimits = array_values(ReadTopology::LIMITS);
        $select->expects(self::exactly(count($expectedLimits)))->method('limit')->willReturnCallback(
            function (int $limit) use (&$expectedLimits, $select): Select {
                self::assertSame(array_shift($expectedLimits) + 1, $limit);
                return $select;
            }
        );
        $select->expects(self::once())->method('union')
            ->with(array_fill(0, count(ReadTopology::LIMITS), $select), Select::SQL_UNION_ALL)
            ->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quote')->willReturn("'dataset'");
        $fetch = $connection->expects(self::once())->method('fetchAll')->with($select);
        if ($result instanceof RuntimeException) {
            $fetch->willThrowException($result);
        } else {
            $fetch->willReturn($result);
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);

        return (new ReadTopology($resource, new NullLogger()))->execute();
    }
}
