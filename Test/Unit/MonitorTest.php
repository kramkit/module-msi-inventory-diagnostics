<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Health\CronHealth;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class MonitorTest extends TestCase
{
    public function testPauseNeverContendsWithAnActiveCheck(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('configure')->with(['enabled' => 0]);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::never())->method('lock');
        $lock->expects(self::never())->method('unlock');
        $this->monitor($store, $lock)->change('pause', []);
    }

    public function testOverlappingJobNeverReleasesForeignLockOrExecutesWork(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('expire');
        $store->expects(self::never())->method('due');
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::exactly(2))->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(false);
        $lock->expects(self::never())->method('unlock');
        $monitor = $this->monitor($store, $lock);
        $monitor->scheduled();
        $this->expectException(InputException::class);
        $monitor->change('run', []);
    }

    public function testDisabledScheduleRunsOnlyRetention(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('expire');
        $store->expects(self::once())->method('settings')->willReturn(['enabled' => false]);
        $store->expects(self::never())->method('due');
        $this->monitor($store, $this->ownLock())->scheduled();
    }

    public function testDuplicateCronTickDoesNotRecheckOrReplaceLastEvidence(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('settings')->willReturn([
            'enabled' => true,
            'last_scheduled' => ['at' => gmdate('Y-m-d H:i:s', time() - 20), 'stop' => 'slow_checks'],
        ]);
        $store->expects(self::never())->method('expire');
        $store->expects(self::never())->method('due');
        $store->expects(self::never())->method('configure');
        $this->monitor($store, $this->ownLock())->scheduled();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('eligibleAges')]
    public function testOrdinaryCronOrClockCorrectionCanStillMakeProgress(int $age): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->method('settings')->willReturn([
            'enabled' => true, 'catalog' => '', 'catalog_limit' => 10,
            'last_scheduled' => ['at' => gmdate('Y-m-d H:i:s', time() - $age)],
        ]);
        $store->expects(self::once())->method('expire');
        $store->expects(self::once())->method('due')->willReturn([]);
        $store->expects(self::once())->method('configure');
        $this->monitor($store, $this->ownLock())->scheduled();
    }

    public static function eligibleAges(): iterable
    {
        yield 'end of gap' => [60];
        yield 'ordinary interval' => [300];
        yield 'future reading' => [-300];
    }

    public function testExceptionRestoresLockAndRejectsMalformedIds(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('remove');
        $this->expectException(InputException::class);
        $this->monitor($store, $this->ownLock())->change('remove', ['id' => ['wrong']]);
    }

    public function testDiscoveryRefusesAnUnboundedBatchBeforeSavingSettings(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('configure');
        $this->expectException(InputException::class);
        $this->monitor($store, $this->ownLock())->change('catalog', ['website' => '', 'catalog_limit' => '501']);
    }

    public function testSecondScheduledItemStopsAfterPause(): void
    {
        $watch = ['sku' => 'SKU', 'website' => 'base', 'qty' => '1.0000', 'automatic' => 0];
        $store = $this->createMock(WatchStore::class);
        $on = ['enabled' => true, 'catalog' => '', 'catalog_limit' => 10];
        $store->method('settings')->willReturn($on);
        $store->method('isEnabled')->willReturn(true, false);
        $store->method('due')->willReturn([$watch, $watch]);
        $store->expects(self::once())->method('record');
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('offline'));
        $this->monitor($store, $this->ownLock(), $diagnose)->scheduled();
    }

    public function testWaitingWatchGoesFirstAfterCatalogUsedThePreviousBudget(): void
    {
        $store = $this->createMock(WatchStore::class);
        $store->method('settings')->willReturn([
            'enabled' => true, 'profile' => 'quiet', 'catalog' => 'base', 'catalog_limit' => 5,
            'cursor' => 2, 'cycles' => 1, 'last_scheduled' => [
                'stop' => 'time_limit', 'checked' => 0, 'discovered' => 1,
                'at' => gmdate('Y-m-d H:i:s', time() - 300),
            ],
        ]);
        $store->method('isEnabled')->willReturn(true);
        $store->expects(self::once())->method('due')->willReturn([['sku' => 'WATCH', 'website' => 'base', 'qty' => '1', 'automatic' => 0]]);
        $store->method('catalog')->willReturn([['entity_id' => 3, 'sku' => 'CATALOG']]);
        $site = $this->createStub(WebsiteInterface::class);
        $site->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['base' => $site]);
        $order = [];
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturnCallback(static function (string $sku) use (&$order): array {
            $order[] = $sku;
            return ['websites' => [['status' => 'pass', 'findings' => []]]];
        });
        $monitor = new Monitor(
            $store, $this->ownLock(), $diagnose, new Observation(), $stores, $this->createStub(CronHealth::class)
        );
        $monitor->scheduled();
        self::assertSame(['WATCH', 'CATALOG'], $order);
    }

    public function testManualBatchInterleavesDiscoveryAndChecksMoreThanOnePageWhilePaused(): void
    {
        $watches = [];
        for ($i = 1; $i <= 100; ++$i) {
            $watches[] = [
                'id' => $i, 'sku' => "WATCH-$i", 'website' => 'base', 'qty' => '1.0000', 'automatic' => $i % 2,
            ];
        }
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('settings')->willReturn([
            'enabled' => false, 'profile' => 'balanced', 'catalog' => 'base', 'catalog_limit' => 3, 'cursor' => 0, 'cycles' => 0,
        ]);
        $store->expects(self::once())->method('due')->with(101, self::isString())->willReturn($watches);
        $store->expects(self::once())->method('catalog')->with(1, 0, 4)->willReturn([
            ['entity_id' => 1, 'sku' => 'DISCOVERY-A'],
            ['entity_id' => 2, 'sku' => 'WATCH-1'],
            ['entity_id' => 3, 'sku' => 'DISCOVERY-B'],
            ['entity_id' => 4, 'sku' => 'NEXT-BATCH'],
        ]);
        $store->expects(self::exactly(3))->method('find')->willReturnMap([
            ['WATCH-1', 'base', '1.0000', '', '', $watches[0]],
        ]);
        $store->expects(self::exactly(100))->method('record');
        $updates = [];
        $store->expects(self::once())->method('configure')
            ->willReturnCallback(static function (array $update) use (&$updates): void {
                $updates[] = $update;
            });
        $diagnosed = [];
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::exactly(102))->method('execute')
            ->willReturnCallback(static function (string $sku) use (&$diagnosed): array {
                $diagnosed[] = $sku;
                return ['websites' => [['status' => 'pass', 'findings' => []]]];
            });
        $site = $this->createStub(WebsiteInterface::class);
        $site->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['base' => $site]);
        $monitor = new Monitor($store, $this->ownLock(), $diagnose, new Observation(), $stores, $this->createStub(CronHealth::class));

        $result = $monitor->change('run', []);

        self::assertSame(100, $result['checked']);
        self::assertSame(3, $result['discovered']);
        self::assertSame(['DISCOVERY-A', 'WATCH-1', 'WATCH-2', 'WATCH-3', 'WATCH-4'], array_slice($diagnosed, 0, 5));
        self::assertSame('DISCOVERY-B', $diagnosed[9]);
        self::assertSame($diagnosed, array_values(array_unique($diagnosed)));
        self::assertSame(3, $updates[0]['cursor_id']);
        self::assertArrayHasKey('last_run', $updates[0]);
        self::assertArrayNotHasKey('last_scheduled', $updates[0]);
    }

    public function testCreateWatchPersistsCanonicalSkuAndExplicitGuestScope(): void
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $site = $this->createStub(WebsiteInterface::class);
        $site->method('getId')->willReturn(1);
        $stores->method('getWebsites')->willReturn(['base' => $site]);
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('find')->with('SKU', 'base', '1.0000', 'fr', '0')->willReturn(null);
        $store->expects(self::once())->method('record')->with(
            self::callback(static fn (array $watch): bool =>
                $watch['store_code'] === 'fr' && $watch['group_id'] === '0' && $watch['sku'] === 'SKU'),
            self::arrayHasKey('codes')
        );
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('sku', 'base', '1', 'fr', '0', false)
            ->willReturn([
                'sku' => 'SKU', 'requested_qty' => 1, 'websites' => [['status' => 'pass', 'findings' => []]],
            ]);
        $monitor = new Monitor($store, $this->ownLock(), $diagnose, new Observation(), $stores, $this->createStub(CronHealth::class));
        $monitor->change('watch', ['sku' => 'sku', 'website' => 'base', 'store' => 'fr', 'group' => '0']);
    }

    public function testRecheckUsesSavedStoreAndGuestGroup(): void
    {
        $watch = ['sku' => 'SKU', 'website' => 'base', 'qty' => '1.0000', 'automatic' => 0,
            'store_code' => 'default', 'group_id' => '0'];
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('get')->with(5)->willReturn($watch);
        $store->expects(self::once())->method('record')->with($watch, self::callback(
            static fn (array $sample): bool => $sample['status'] === 'pass' && $sample['codes'] === []
        ));
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('SKU', 'base', '1.0000', 'default', '0', false)
            ->willReturn(['websites' => [['status' => 'pass', 'findings' => []]]]);
        $this->monitor($store, $this->ownLock(), $diagnose)->change('recheck', ['id' => '5']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scheduleCases')]
    public function testScheduleSeparatesCronFromInventoryWork(
        bool $enabled,
        int $tracked,
        string $catalog,
        string $job,
        ?int $age,
        string $expected,
        string $stop = 'completed',
        int $skipped = 0
    ): void {
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('dashboard')->with('', 1, 30, 7)->willReturn(
            compact('enabled', 'tracked', 'catalog') + [
                'last_run' => gmdate('Y-m-d H:i:s'),
                'last_scheduled' => $age === null ? null : [
                    'stop' => $stop, 'at' => gmdate('Y-m-d H:i:s', time() - $age), 'history_skipped' => $skipped,
                ],
            ]
        );
        $cron = $this->createMock(CronHealth::class);
        $cron->expects(self::once())->method('execute')->with(
            'kramkit_msi_monitor',
            'Inventory Monitor',
            self::isInstanceOf(\DateTimeImmutable::class),
            'default'
        )->willReturn(['status' => $job, 'action' => 'Review the schedule.']);
        $service = new Monitor(
            $store,
            $this->createStub(LockManagerInterface::class),
            $this->createStub(Diagnose::class),
            new Observation(),
            $this->createStub(StoreManagerInterface::class),
            $cron
        );
        $view = $service->focus(7, 30);
        self::assertSame(7, $view['watch_id']);
        self::assertSame($expected, $view['schedule']['status']);
        self::assertSame($job, $view['schedule']['cron']['status']);
    }

    public static function scheduleCases(): iterable
    {
        yield 'manual run while paused' => [false, 1, '', 'ok', 1, 'paused'];
        yield 'no watches and no catalog' => [true, 0, '', 'ok', 10, 'idle'];
        yield 'failed schedule' => [true, 10, '', 'review', 1, 'cron_review'];
        yield 'no retained evidence' => [true, 10, '', 'unknown', 1, 'cron_unknown'];
        yield 'no batch evidence' => [true, 10, '', 'ok', null, 'batch_overdue'];
        yield 'old batch' => [true, 10, '', 'ok', 901, 'batch_overdue'];
        yield 'clock mismatch' => [true, 10, '', 'ok', -180, 'batch_overdue'];
        yield 'catalog only' => [true, 0, 'eu', 'ok', 300, 'ok'];
        yield 'busy' => [true, 20, '', 'ok', 1, 'host_busy', 'host_busy'];
        yield 'metric unavailable' => [true, 20, '', 'ok', 1, 'load_unavailable', 'load_unavailable'];
        yield 'deferred' => [true, 20, '', 'ok', 1, 'slow_checks', 'slow_checks'];
        yield 'partial coverage' => [true, 20, '', 'ok', 1, 'history_unavailable', 'item_limit', 2];
        yield 'recent batch and cron' => [true, 20, '', 'ok', 1, 'ok'];
    }

    private function ownLock(): LockManagerInterface
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_msi_monitor')->willReturn(true);
        return $lock;
    }

    private function monitor(WatchStore $store, LockManagerInterface $lock, ?Diagnose $diagnose = null): Monitor
    {
        return new Monitor(
            $store,
            $lock,
            $diagnose ?? $this->createStub(Diagnose::class),
            new Observation(),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(CronHealth::class)
        );
    }
}
