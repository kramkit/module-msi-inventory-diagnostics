<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use DateTimeImmutable;
use KramKit\MsiInventoryDiagnostics\Model\Health\ReservationConsumerHealth;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HealthReservationConsumerTest extends TestCase
{
    private const OBSERVED_AT = '2026-12-26T12:00:00Z';

    public function testAnEmptyOrMissingQueueLeavesConsumerHealthUnknown(): void
    {
        $missing = $this->databaseReport(false);
        $empty = $this->databaseReport('17', false, false, false);

        self::assertSame('unknown', $missing['status']);
        self::assertSame('unknown', $empty['status']);
        self::assertStringContainsString('absent from the database', $missing['evidence']);
        self::assertStringContainsString('No acknowledgment', $empty['evidence']);
    }

    public function testRecentAcknowledgmentProvidesHistoricalActivityEvidence(): void
    {
        $report = $this->databaseReport('17', false, false, '2026-12-26 11:56:00');

        self::assertSame('consumer.reservations_salability', $report['code']);
        self::assertSame('ok', $report['status']);
        self::assertStringContainsString('recorded a message acknowledgment', $report['evidence']);
        self::assertStringNotContainsString('running', $report['evidence']);
    }

    public function testOverdueMessagesAndRecentErrorsMeritReview(): void
    {
        $overdue = $this->databaseReport('17', '2026-12-26 11:15:00');
        $error = $this->databaseReport('17', false, '2026-12-26 11:57:00');

        self::assertSame('review', $overdue['status']);
        self::assertStringContainsString('awaits processing', $overdue['evidence']);
        self::assertSame('review', $error['status']);
        self::assertStringContainsString('error state', $error['evidence']);
    }

    public function testExternalAndUnresolvedTransportsSkipDatabaseAndKeepConnectionNamePrivate(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $type = $this->createMock(ConnectionTypeResolver::class);
        $type->expects(self::exactly(2))->method('getConnectionType')->with('private_connection')->willReturnCallback(
            static function () {
                static $first = true;
                if ($first) {
                    $first = false;
                    return 'broker';
                }
                throw new RuntimeException('private_connection');
            }
        );
        $probe = new ReservationConsumerHealth($this->consumerConfig(), $type, $resource);
        $now = new DateTimeImmutable(self::OBSERVED_AT);

        foreach ([$probe->execute($now), $probe->execute($now)] as $result) {
            self::assertSame('unknown', $result['status']);
            self::assertStringNotContainsString('private_connection', $result['evidence']);
        }
    }

    private function databaseReport(string|false ...$values): array
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::exactly(count($values)))->method('fetchOne')
            ->willReturnOnConsecutiveCalls(...$values);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $type = $this->createStub(ConnectionTypeResolver::class);
        $type->method('getConnectionType')->willReturn('db');

        return (new ReservationConsumerHealth($this->consumerConfig(), $type, $resource))
            ->execute(new DateTimeImmutable(self::OBSERVED_AT));
    }

    private function consumerConfig(): ConfigInterface
    {
        $consumer = $this->createStub(ConsumerConfigItemInterface::class);
        $consumer->method('getQueue')->willReturn('private_reservation_queue');
        $consumer->method('getConnection')->willReturn('private_connection');
        $config = $this->createMock(ConfigInterface::class);
        $config->expects(self::atLeastOnce())->method('getConsumer')
            ->with('inventory.reservations.updateSalabilityStatus')->willReturn($consumer);

        return $config;
    }
}
