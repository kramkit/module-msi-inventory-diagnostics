<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Health\CronHealth;
use KramKit\MsiInventoryDiagnostics\Model\Incident\ReadWatches;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RecheckSelectionTest extends TestCase
{
    private const GROUP = 'stock:4:::source_stock_difference';
    private const SIGNAL = 'source_stock_difference';

    public function testPreviewUsesFiltersAndOversizedGroupsRequireAnExplicitSubset(): void
    {
        $read = $this->createStub(ReadWatches::class);
        $rows = array_map($this->watch(...), range(1, 28));
        $rows[] = $this->watch(29, 'eu');
        $read->method('iterate')->willReturn($rows);
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::never())->method('recheckSelection');
        $service = new Selection($this->report($read), $monitor);

        $preview = $service->preview(self::GROUP, 'base', self::SIGNAL)['report'];
        self::assertSame('selection_required', $preview['status']);
        self::assertSame([], $preview['requests']);
        self::assertSame(range(1, 28), $preview['member_watch_ids']);

        $selected = $service->preview(self::GROUP, 'base', self::SIGNAL, ['28', '26'])['report'];
        self::assertSame('preview', $selected['status']);
        self::assertSame([26, 28], $selected['watch_ids']);
        self::assertSame('2.5000', $selected['requests'][1]['requested_qty']);
        self::assertArrayNotHasKey('revision', $selected['requests'][1]);
    }

    public static function invalidIds(): iterable
    {
        yield 'duplicate' => [['1', 1]];
        yield 'foreign' => [['99']];
        yield 'malformed' => [['01']];
        yield 'too many' => [range(1, 26)];
    }

    /**
     * @param array $ids
     */
    #[DataProvider('invalidIds')]
    public function testPreviewRejectsInvalidSelections(array $ids): void
    {
        $read = $this->createStub(ReadWatches::class);
        $read->method('iterate')->willReturn([$this->watch(1)]);
        $service = new Selection($this->report($read), $this->createStub(Monitor::class));

        $this->expectException(InputException::class);
        $service->preview(self::GROUP, 'base', self::SIGNAL, $ids);
    }

    public function testApplyRefusesToReadOrWriteWhileTheMonitorIsBusy(): void
    {
        $read = $this->createMock(ReadWatches::class);
        $read->expects(self::never())->method('iterate');
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(false);
        $lock->expects(self::never())->method('unlock');
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('record');

        $this->expectException(InputException::class);
        $this->service($read, $store, $lock)->apply(self::GROUP);
    }

    public function testApplyRejectsAnOversizedGroupWithoutAnExplicitSubset(): void
    {
        $read = $this->createStub(ReadWatches::class);
        $read->method('iterate')->willReturn(array_map($this->watch(...), range(1, 26)));
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('get');
        $store->expects(self::never())->method('record');

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('specific watches');
        $this->service($read, $store, $this->ownedLock())->apply(self::GROUP);
    }

    public function testSignedApplyCannotFallBackToAllWatchesWhenNoIdsArePresent(): void
    {
        $read = $this->createStub(ReadWatches::class);
        $read->method('iterate')->willReturn([$this->watch(1)]);
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('get');
        $store->expects(self::never())->method('record');
        $service = $this->service($read, $store, $this->ownedLock());
        $preview = $service->preview(self::GROUP);

        $this->expectException(InputException::class);
        $service->apply(self::GROUP, '', '', [], $preview['revision']);
    }

    public static function driftTypes(): iterable
    {
        yield 'same-second observation drift' => [false];
        yield 'additional matching member' => [true];
    }

    /**
     * @param bool $newMember
     */
    #[DataProvider('driftTypes')]
    public function testConfirmedApplyRejectsMembershipOrEvidenceDrift(bool $newMember): void
    {
        $watch = $this->watch(1);
        $changed = array_replace($watch, ['observations' => str_replace('2.5', '2.6', $watch['observations'])]);
        $read = $this->createMock(ReadWatches::class);
        $read->expects(self::exactly(2))->method('iterate')->willReturn(
            [$watch],
            $newMember ? [$watch, $this->watch(2)] : [$changed]
        );
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('get');
        $store->expects(self::never())->method('record');
        $service = $this->service($read, $store, $this->ownedLock());
        $preview = $service->preview(self::GROUP);

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('changed');
        $service->apply(self::GROUP, '', '', [1], $preview['revision']);
    }

    public function testApplyUsesSavedScopeAndRecordsOnlyOneSamplePerSelectedWatch(): void
    {
        $rows = [$this->watch(1), $this->watch(2), $this->watch(3)];
        $read = $this->createMock(ReadWatches::class);
        $locked = false;
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_msi_monitor', 0)
            ->willReturnCallback(static function () use (&$locked): bool {
                $locked = true;
                return true;
            });
        $lock->expects(self::once())->method('unlock')->with('kramkit_msi_monitor')
            ->willReturnCallback(static function () use (&$locked): bool {
                self::assertTrue($locked);
                $locked = false;
                return true;
            });
        $read->expects(self::once())->method('iterate')->willReturnCallback(
            static function () use (&$locked, $rows): array {
                self::assertTrue($locked);
                return $rows;
            }
        );
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::exactly(2))->method('execute')->willReturnCallback(
            static function (
                string $sku,
                string $website,
                string $qty,
                string $store,
                string $group,
                bool $all
            ): array {
                self::assertContains($sku, ['sample-1', 'sample-3']);
                self::assertSame(['base', '2.5000', 'en_us', '0', false], [$website, $qty, $store, $group, $all]);
                if ($sku === 'sample-3') {
                    throw new RuntimeException('Unavailable probe');
                }
                return ['websites' => [['status' => 'pass', 'findings' => []]]];
            }
        );
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::never())->method('configure');
        $store->expects(self::never())->method('due');
        $store->expects(self::never())->method('catalog');
        $store->expects(self::exactly(4))->method('get')->willReturnCallback(
            static function (int $id) use (&$rows): array {
                self::assertContains($id, [1, 3]);
                return $rows[$id - 1];
            }
        );
        $store->expects(self::exactly(2))->method('record')->willReturnCallback(
            static function (array $watch, array $sample) use (&$locked, &$rows): int {
                self::assertTrue($locked);
                self::assertSame($watch['id'] === 1 ? [] : ['probe_failed'], $sample['codes']);
                $data = (new Observation())->advance($watch, json_decode($watch['observations'], true), $sample);
                $rows[$watch['id'] - 1] = array_replace($watch, $data);
                return $watch['id'];
            }
        );

        $result = $this->service($read, $store, $lock, $diagnose)->apply(self::GROUP, 'base', self::SIGNAL, [3, 1]);
        self::assertSame('partial', $result['status']);
        self::assertSame([
            ['watch_id' => 1, 'status' => 'recorded', 'before_state' => 'open', 'after_state' => 'recovering'],
            ['watch_id' => 3, 'status' => 'probe_failed', 'before_state' => 'open', 'after_state' => 'open'],
        ], $result['results']);
        self::assertFalse($locked);
    }

    public function testRecordingFailureIsReportedAndDoesNotRetryTheObservation(): void
    {
        $watch = $this->watch(1);
        $read = $this->createStub(ReadWatches::class);
        $read->method('iterate')->willReturn([$watch]);
        $store = $this->createMock(WatchStore::class);
        $store->expects(self::once())->method('get')->with(1)->willReturn($watch);
        $store->expects(self::once())->method('record')->willThrowException(new RuntimeException('Database failure'));
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->willThrowException(new RuntimeException('Probe failure'));

        $result = $this->service($read, $store, $this->ownedLock(), $diagnose)->apply(self::GROUP);
        self::assertSame('partial', $result['status']);
        self::assertSame([
            ['watch_id' => 1, 'status' => 'record_failed', 'before_state' => 'open', 'after_state' => null],
        ], $result['results']);
    }

    /**
     * Build a reported watch with a confirmed stock signal.
     *
     * @param int $id
     * @param string $website
     * @return array
     */
    private function watch(int $id, string $website = 'base'): array
    {
        $at = '2026-12-25 08:00:00';
        return [
            'id' => $id,
            'sku' => 'sample-' . $id,
            'website' => $website,
            'store_code' => 'en_us',
            'group_id' => '0',
            'qty' => '2.5000',
            'automatic' => 0,
            'state' => 'open',
            'opened_at' => $at,
            'checked_at' => $at,
            'observations' => json_encode([
                'last' => ['codes' => [self::SIGNAL], 'stock_id' => 4, 'at' => $at, 'salable_qty' => 2.5],
                'confirmed' => [self::SIGNAL],
                'confirmed_stock_id' => 4,
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param ReadWatches $read
     * @return Report
     */
    private function report(ReadWatches $read): Report
    {
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2026-12-25 08:30:00 UTC'));
        return new Report($read, new Signals(), $clock);
    }

    /**
     * @param ReadWatches $read
     * @param WatchStore $store
     * @param LockManagerInterface $lock
     * @param Diagnose|null $diagnose
     * @return Selection
     */
    private function service(
        ReadWatches $read,
        WatchStore $store,
        LockManagerInterface $lock,
        ?Diagnose $diagnose = null
    ): Selection {
        return new Selection($this->report($read), new Monitor(
            $store,
            $lock,
            $diagnose ?? $this->createStub(Diagnose::class),
            new Observation(),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(CronHealth::class)
        ));
    }

    /**
     * @return LockManagerInterface
     */
    private function ownedLock(): LockManagerInterface
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_msi_monitor');
        return $lock;
    }
}
