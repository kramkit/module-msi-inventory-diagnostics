<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use DateTimeImmutable;
use KramKit\MsiInventoryDiagnostics\Model\Health\CronHealth;
use Magento\Cron\Model\Schedule;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HealthCronTest extends TestCase
{
    public function testRecentAndOverdueSuccessRemainDistinct(): void
    {
        $recent = $this->probe([
            'status' => Schedule::STATUS_SUCCESS,
            'scheduled_at' => '2026-12-26 11:44:00',
            'finished_at' => '2026-12-26 11:45:00',
        ]);
        $stale = $this->probe([
            'status' => Schedule::STATUS_SUCCESS,
            'scheduled_at' => '2026-12-26 11:44:00',
            'finished_at' => '2026-12-26 11:44:59',
        ]);

        self::assertSame('cron.indexer_update_all_views', $recent['code']);
        self::assertSame('ok', $recent['status']);
        self::assertSame('review', $stale['status']);
        self::assertStringContainsString('older than 15 minutes', $stale['evidence']);
    }

    public function testMissedAndFailedRunsRequireReview(): void
    {
        foreach ([Schedule::STATUS_ERROR => 'failed', Schedule::STATUS_MISSED => 'missed'] as $status => $description) {
            $result = $this->probe([
                'status' => $status,
                'scheduled_at' => '2026-12-26 11:58:00',
                'finished_at' => null,
            ]);
            self::assertSame('review', $result['status']);
            self::assertStringContainsString($description, $result['evidence']);
        }
    }

    public function testMissingHistoryAndReadFailuresAreUnknown(): void
    {
        $missing = $this->probe(false);
        $failure = $this->probe(new RuntimeException('Restricted cron connection detail'));

        self::assertSame('unknown', $missing['status']);
        self::assertSame('unknown', $failure['status']);
        self::assertStringContainsString('retained cron history', $missing['evidence']);
        self::assertStringNotContainsString('Restricted cron connection detail', $failure['evidence']);
    }

    private function probe(array|false|RuntimeException $result): array
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with('prefix_cron_schedule', ['scheduled_at', 'finished_at', 'status'])
            ->willReturnSelf();
        $select->expects(self::exactly(3))->method('where')->willReturnCallback(
            static function (string $condition, string|array $value) use ($select): Select {
                $expected = [
                    'job_code = ?' => 'indexer_update_all_views',
                    'status IN (?)' => [Schedule::STATUS_SUCCESS, Schedule::STATUS_ERROR, Schedule::STATUS_MISSED],
                    'scheduled_at <= ?' => '2026-12-26 12:00:00',
                ];
                self::assertSame($expected[$condition], $value);

                return $select;
            }
        );
        $select->method('order')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(1)->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $fetch = $connection->expects(self::once())->method('fetchRow')->with($select);
        if ($result instanceof RuntimeException) {
            $fetch->willThrowException($result);
        } else {
            $fetch->willReturn($result);
        }
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturn('prefix_cron_schedule');

        return (new CronHealth($resource))->execute(
            'indexer_update_all_views',
            'Scheduled index updates',
            new DateTimeImmutable('2026-12-26T12:00:00Z')
        );
    }
}
