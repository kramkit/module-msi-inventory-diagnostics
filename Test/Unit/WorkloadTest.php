<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Health\CronHealth;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Alert;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\AlertSignal;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\LoadGuard;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Workload;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkloadTest extends TestCase
{
    public function testBusyHostPreservesQueueAndLastCompletedRun(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->method('settings')->willReturn([
            'enabled' => true, 'profile' => 'extended', 'catalog' => 'base', 'catalog_limit' => 100,
        ]);
        $store->expects(self::once())->method('expire');
        $store->expects(self::never())->method('due');
        $store->expects(self::never())->method('catalog');
        $store->expects(self::never())->method('record');
        $store->expects(self::once())->method('configure')->with(self::callback(
            static function (array $changes): bool {
                self::assertSame(['last_scheduled'], array_keys($changes));
                $scheduled = (new Workload())->lastScheduled($changes['last_scheduled']);
                self::assertSame('host_busy', $scheduled['stop']);
                self::assertSame('extended', $scheduled['profile']);
                self::assertSame(0, $scheduled['checked'] + $scheduled['discovered'] + $scheduled['failed']);
                return true;
            }
        ));
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');
        $guard = $this->createMock(LoadGuard::class);
        $guard->expects(self::once())->method('stopReason')->willReturn('host_busy');
        $monitor = new Monitor(
            $store, $this->lock(), $diagnose, new Observation(), $this->createStub(StoreManagerInterface::class),
            $this->createStub(CronHealth::class), null, $guard
        );
        $monitor->scheduled();
    }

    public function testFirstSaveDefaultsToQuietButPauseNeverOverwritesAPreviousChoice(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('insertOnDuplicate')->with(
            'kramkit_msi_schedule', ['id' => 1, 'enabled' => 0, 'profile' => 'quiet'], ['enabled']
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        (new WatchStore($resource, new Observation(), new Workload()))->configure(['enabled' => 0]);
    }

    public function testPausedCronWithoutExpiredRowsDoesNotStartWrites(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('orWhere')->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(1)->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->expects(self::once())->method('fetchOne')->with($select)->willReturn(false);
        $db->expects(self::never())->method('delete');
        $db->expects(self::never())->method('update');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        (new WatchStore($resource, new Observation(), new Workload()))->expire();
    }

    public function testBannerDoesNotLoadAnythingForRestrictedRole(): void
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(false);
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('load');
        self::assertFalse((new Alert($auth, new AlertSignal($cache)))->isDisplayed());
    }

    public function testBannerConsumesOnlyAFiniteCacheFlagAndFailsQuietly(): void
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $key = 'kramkit_msi_open_alert';
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('save')->with('1', $key, [], 900)->willReturn(true);
        $cache->expects(self::once())->method('remove')->with($key)->willReturn(true);
        $cache->expects(self::exactly(4))->method('load')->with($key)
            ->willReturn('1', '1', false, self::throwException(new \RuntimeException()));
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::exactly(2))->method('hasOpenAlert')->willReturn(true, false);
        $signal = new AlertSignal($cache);
        $banner = new Alert($auth, $signal);
        $signal->refresh($store);
        self::assertTrue($banner->isDisplayed());
        $signal->refresh($store);
        self::assertFalse($banner->isDisplayed());
        self::assertFalse($banner->isDisplayed());
    }

    public function testBrokenCacheDoesNotHideSavedResultsOrHoldWorkerLock(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')->willThrowException(new \RuntimeException());
        $cache->method('load')->willThrowException(new \RuntimeException());
        $store = $this->createMock(WatchStore::class);
        $store->method('hasOpenAlert')->willReturn(true);
        $store->expects(self::once())->method('configure')->with(['profile' => 'quiet']);
        $store->expects(self::never())->method('due');
        $signal = new AlertSignal($cache);
        self::assertFalse($signal->isOpen());
        $monitor = new Monitor(
            $store, $this->lock(), $this->createStub(Diagnose::class), new Observation(),
            $this->createStub(StoreManagerInterface::class), $this->createStub(CronHealth::class), $signal
        );
        self::assertArrayHasKey('message', $monitor->change('workload', ['profile' => 'quiet']));
    }

    public function testInvalidProfileNeverChangesSettings(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('configure');
        $this->expectException(InputException::class);
        $this->worker($store, $this->createStub(Diagnose::class))->change('workload', ['profile' => 'invalid']);
    }

    public function testMalformedScheduledDataCannotPopulateTheDashboard(): void
    {
        $workload = new Workload();
        foreach ([null, '{', '[]', '0', str_repeat('a', 513), '{"profile":[]}', '{"at":"now"}'] as $bad) {
            self::assertNull($workload->lastScheduled($bad));
        }
        $data = [
            'at' => '2026-12-26 12:00:00', 'profile' => 'quiet', 'stop' => 'completed',
            'elapsed_ms' => 28, 'checked' => 5, 'discovered' => 1, 'failed' => 0,
        ];
        self::assertSame($data, $workload->lastScheduled(json_encode($data + ['payload' => 'private'])));
        foreach (['profile' => 'remote', 'stop' => 'bogus', 'elapsed_ms' => -1, 'failed' => '10'] as $key => $bad) {
            self::assertNull($workload->lastScheduled(json_encode([$key => $bad] + $data)));
        }
    }

    public function testManualRetryUsesCompletionTimeWithoutTouchingTheQueue(): void
    {
        $now = 1800000000;
        self::assertSame(0, (new Workload())->retryAfter(null, $now));
        foreach ([-60 => 0, 0 => 10, 3 => 7, 9 => 1, 10 => 0, 3600 => 0] as $age => $expected) {
            self::assertSame($expected, (new Workload())->retryAfter(gmdate('Y-m-d H:i:s', $now - $age), $now));
        }
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('settings')->willReturn(['last_run' => gmdate('Y-m-d H:i:s')]);
        foreach (['configure', 'due', 'catalog', 'record', 'hasOpenAlert'] as $method) {
            $store->expects(self::never())->method($method);
        }
        $monitor = new Monitor(
            $store, $this->lock(), $this->createStub(Diagnose::class), new Observation(),
            $this->createStub(StoreManagerInterface::class), $this->createStub(CronHealth::class),
            new AlertSignal($this->createStub(CacheInterface::class))
        );
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('A batch just finished.');
        $monitor->change('run', []);
    }

    public function testCapacityUsesWholeCronIntervalsAndRoundsUpAPartialBatch(): void
    {
        foreach ([
            ['quiet', 0, 1, 0, true],
            ['quiet', 1, 4, 1, false],
            ['quiet', 240, 60, 12, true],
            ['quiet', 241, 60, 13, false],
            ['quiet', 1000, 60, 50, false],
            ['balanced', 1000, 50, 10, true],
            ['extended', 1000, 49, 10, false],
        ] as [$profile, $tracked, $maxAge, $passes, $within]) {
            self::assertSame([
                'interval_minutes' => 5,
                'minimum_passes' => $passes,
                'minimum_rotation_minutes' => $passes * 5,
                'within_age_limit' => $within,
            ], (new Workload())->capacity($profile, $tracked, $maxAge));
        }
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/etc/crontab.xml');
        self::assertSame('*/5 * * * *', (string)$xml->group->job->schedule);
    }

    public function testSkippedHistoryEvidencePreservesTheBatchStopAndRejectsIncompleteSnapshots(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->method('settings')->willReturn([
            'enabled' => true, 'catalog' => '', 'catalog_limit' => 10,
        ]);
        $store->method('due')->willReturn([]);
        $store->method('skippedHistoryCount')->willReturn(4);
        $store->method('firstSkippedHistoryId')->willReturn(520);
        $store->expects(self::once())->method('configure')->with(self::callback(
            static function (array $changes): bool {
                $workload = new Workload();
                $result = $workload->lastScheduled($changes['last_scheduled']);
                self::assertSame(4, $result['history_skipped']);
                self::assertSame(520, $result['history_watch_id']);
                self::assertSame('completed', $result['stop']);
                self::assertSame(0, $result['checked']);
                foreach ([
                    'history_skipped' => [0, 1001, null, '7'],
                    'history_watch_id' => [0, 4294967296, null, '1'],
                ] as $key => $invalid) {
                    foreach ($invalid as $value) {
                        self::assertNull($workload->lastScheduled(json_encode([$key => $value] + $result)));
                    }
                    $missing = $result;
                    unset($missing[$key]);
                    self::assertNull($workload->lastScheduled(json_encode($missing)));
                }
                return true;
            }
        ));
        $this->worker($store, $this->createStub(Diagnose::class))->scheduled();
    }

    public static function stops(): iterable
    {
        yield 'hard item cap with a sentinel' => [21, 20, 'item_limit', 0, false];
        yield 'exactly full with no sentinel' => [20, 20, 'completed', 0, false];
        yield 'yield after sustained latency' => [10, 3, 'slow_checks', 0, false, [100, 120, 110]];
        yield 'one fast item resets the streak' => [5, 5, 'completed', 0, false, [100, 101, 99, 100, 100]];
        yield 'no work left to defer' => [3, 3, 'completed', 0, false, [100, 100, 100]];
        yield 'deadline wins over latency' => [8, 3, 'time_limit', 0, false, [100, 100, 800]];
        yield 'failure wins over latency' => [8, 3, 'probe_failures', 3, false, [100, 100, 100]];
        yield 'bad upstream' => [10, 3, 'probe_failures', 3, false];
        yield 'one slow check' => [10, 1, 'time_limit', 0, true];
        yield 'success resets failure streak' => [5, 5, 'completed', 4, false];
    }

    #[DataProvider('stops')]
    public function testScheduledStopsAndStoresOnlyACompactSummary(
        int $available,
        int $expected,
        string $reason,
        int $failures,
        bool $slow,
        array $times = []
    ): void {
        $store = $this->createMock(WatchStore::class);
        $store->method('settings')->willReturn([
            'enabled' => true, 'profile' => 'quiet', 'catalog' => '', 'catalog_limit' => 500,
        ]);
        $store->method('isEnabled')->willReturn(true);
        $watch = ['sku' => 'PRODUCT', 'website' => 'base', 'qty' => '1.0000', 'automatic' => 0];
        $store->expects(self::once())->method('due')->with(21, self::isString())
            ->willReturn(array_fill(0, $available, $watch));
        $store->expects(self::exactly($expected))->method('record');
        $store->expects(self::once())->method('configure')->with(self::callback(
            static function ($changes) use ($reason, $expected, $failures, $slow, $times): bool {
                self::assertSame(['last_run', 'last_scheduled'], array_keys($changes));
                $record = (new Workload())->lastScheduled($changes['last_scheduled']);
                self::assertSame($changes['last_run'], $record['at']);
                self::assertSame('quiet', $record['profile']);
                self::assertSame($reason, $record['stop']);
                self::assertSame($expected, $record['checked']);
                self::assertSame($failures, $record['failed']);
                self::assertSame($slow ? 1250 : array_sum($times), $record['elapsed_ms']);
                self::assertStringNotContainsString('PRODUCT', $changes['last_scheduled']);
                return true;
            }
        ));
        $clock = $calls = 0;
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::exactly($expected))->method('execute')->willReturnCallback(
            static function () use (&$clock, &$calls, $slow, $failures, $times): array {
                $clock += $slow ? 1250000000 : ($times[$calls] ?? 0) * 1000000;
                ++$calls;
                if ($failures === 3 || ($failures === 4 && $calls !== 3)) {
                    throw new \RuntimeException('Unavailable');
                }
                return ['websites' => [['status' => 'pass', 'findings' => []]]];
            }
        );
        $monitor = $this->getMockBuilder(Monitor::class)->setConstructorArgs([
            $store, $this->lock(), $diagnose, new Observation(),
            $this->createStub(StoreManagerInterface::class), $this->createStub(CronHealth::class),
        ])->onlyMethods(['nowNs'])->getMock();
        $monitor->expects(self::atLeastOnce())->method('nowNs')->willReturnCallback(
            static function () use (&$clock): int {
                return $clock;
            }
        );
        $monitor->scheduled();
    }

    private function lock(): LockManagerInterface
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_msi_monitor')->willReturn(true);
        return $lock;
    }

    private function worker(WatchStore $store, Diagnose $diagnose): Monitor
    {
        return new Monitor(
            $store, $this->lock(), $diagnose, new Observation(),
            $this->createStub(StoreManagerInterface::class), $this->createStub(CronHealth::class)
        );
    }
}
