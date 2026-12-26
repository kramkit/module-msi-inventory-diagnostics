<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\UnreadableHistory;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Workload;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MonitorWatchStoreTest extends TestCase
{
    public function testFreshnessIsGlobalAcrossFilteredPagesAndUsesAnExclusiveCutoff(): void
    {
        $aggregate = $this->createMock(Select::class);
        $aggregate->expects(self::once())->method('from')
            ->with('prefix_kramkit_msi_watch', self::callback(static function (array $columns): bool {
                return (string)$columns['checked'] === 'COUNT(checked_at)'
                    && (string)$columns['oldest'] === 'MIN(checked_at)'
                    && str_starts_with((string)$columns['stale'], 'SUM(checked_at < ');
            }))
            ->willReturnSelf();
        $aggregate->expects(self::never())->method('where');
        $aggregate->expects(self::never())->method('limit');
        $page = $this->createMock(Select::class);
        $page->method('from')->willReturnSelf();
        $page->expects(self::once())->method('where')->with('state = ?', 'pending')->willReturnSelf();
        $page->method('order')->willReturnSelf();
        $page->expects(self::once())->method('limitPage')->with(2, 25)->willReturnSelf();
        $other = $this->createStub(Select::class);
        $other->method('from')->willReturnSelf();
        $other->method('where')->willReturnSelf();

        $cutoff = '';
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($aggregate, $other, $page, $other, $other);
        $connection->expects(self::once())->method('quoteInto')->with('SUM(checked_at < ?)', self::isString())
            ->willReturnCallback(static function (string $sql, string $value) use (&$cutoff): string {
                $cutoff = $value;
                return str_replace('?', "'" . $value . "'", $sql);
            });
        $connection->method('fetchRow')->willReturnMap([
            [$aggregate, [], null, ['tracked' => '80', 'checked' => '79', 'stale' => '53',
                'oldest' => '2000-01-01 00:00:00']],
            [$other, [], null, ['enabled' => '0']],
        ]);
        $connection->method('fetchOne')->willReturn('53', '0');
        $connection->expects(self::once())->method('fetchAll')->with($page)
            ->willReturnCallback(static function () use (&$cutoff): array {
                $older = gmdate('Y-m-d H:i:s', strtotime($cutoff . ' UTC') - 1);
                $row = ['website' => 'base', 'qty' => '1.0000', 'store_code' => '', 'group_id' => '',
                    'automatic' => '0', 'state' => 'pending', 'opened_at' => null];
                return [
                    ['id' => '26', 'sku' => 'EQUAL', 'checked_at' => $cutoff] + $row,
                    ['id' => '27', 'sku' => 'OLDER', 'checked_at' => $older] + $row,
                    ['id' => '28', 'sku' => 'UNCHECKED', 'checked_at' => null] + $row,
                ];
            });
        $result = $this->store($connection)->dashboard('pending', 2, 30);

        self::assertArrayNotHasKey('source_history', $result['items'][0]);
        self::assertFalse($result['enabled']);
        self::assertNull($result['last_run']);
        self::assertSame(80, $result['tracked']);
        self::assertSame(53, $result['total']);
        self::assertSame(3, $result['pages']);
        self::assertSame(2, $result['page']);
        self::assertSame(['fresh', 'stale', 'never_checked'], array_column($result['items'], 'freshness'));
        self::assertSame([
            'max_age_minutes' => 30, 'fresh' => 26, 'stale' => 53, 'never_checked' => 1,
            'oldest_checked_at' => '2000-01-01 00:00:00',
            'oldest_age_seconds' => strtotime($cutoff . ' UTC') + 1800 - 946684800,
        ], $result['freshness']);
    }

    public function testSelectionStartsWithUncheckedThenOldestAndExcludesTheCurrentSecond(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects(self::once())->method('where')
            ->with('checked_at IS NULL OR checked_at < ?', '2026-12-26 10:00:00')->willReturnSelf();
        $orders = [];
        $select->expects(self::exactly(2))->method('order')
            ->willReturnCallback(static function (string $order) use (&$orders, $select): Select {
                $orders[] = $order;
                return $select;
            });
        $select->expects(self::once())->method('limit')->with(100)->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->with($select)->willReturn([]);

        self::assertSame([], $this->store($connection)->due(100, '2026-12-26 10:00:00'));
        self::assertSame(['checked_at ASC', 'id ASC'], $orders);
    }

    public function testDashboardKeepsReadableNeighborsAndWithholdsCorruptEvidence(): void
    {
        $sample = ['at' => '2000-01-01 00:00:00', 'status' => 'pass', 'codes' => []];
        $connection = $this->dashboardConnection([
            $this->row(1, '{"last":{"codes":[["damaged"]]}}'),
            $this->row(2, json_encode(['last' => $sample, 'source_history' => ['version' => 0]], JSON_THROW_ON_ERROR)),
            $this->row(3, null),
            $this->row(4, '{}'),
            $this->row(5, '[]'),
        ]);
        $items = $this->store($connection)->dashboard('', 1)['items'];

        self::assertSame([1, 2, 3, 4, 5], array_column($items, 'id'));
        self::assertTrue($items[0]['history_unavailable']);
        self::assertArrayNotHasKey('observations', $items[0]);
        self::assertSame('stale', $items[0]['freshness']);
        self::assertNull($items[0]['last']);
        self::assertNull($items[0]['before']);
        self::assertSame([], $items[0]['timeline']);
        self::assertSame([], $items[0]['changes']);
        self::assertSame($sample, $items[1]['last']);
        foreach (array_slice($items, 1) as $item) {
            self::assertArrayNotHasKey('history_unavailable', $item);
        }
        self::assertSame([null, null, null], array_column(array_slice($items, 2), 'last'));
    }

    public function testFocusedWatchKeepsItsIdAndReturnsAnEmptySourceHistory(): void
    {
        $connection = $this->dashboardConnection([
            $this->row(7, '{"source_history":{"version":1,"changes":[false]}}'),
        ]);
        $item = $this->store($connection)->dashboard('', 1, 60, 7)['items'][0];

        self::assertSame(7, $item['id']);
        self::assertTrue($item['history_unavailable']);
        self::assertSame(
            ['status' => 'unavailable', 'sampled_at' => null, 'changes' => []],
            $item['source_history']
        );
    }

    public function testFocusedWatchReturnsSavedCurrentSourceEvidence(): void
    {
        $at = gmdate('Y-m-d H:i:s', time() - 120);
        $later = gmdate('Y-m-d H:i:s', time() - 60);
        $watch = array_replace($this->row(7, null, null), ['state' => 'pending']);
        $observation = new Observation();
        $report = [
            'status' => 'pass', 'stock_id' => 2, 'source_qty' => 5.0, 'findings' => [],
            'sources' => [['code' => 'west', 'linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 5.0]],
        ];
        $first = $observation->advance($watch, [], $observation->capture($report, false, $at));
        $report['sources'][0]['qty'] = $report['source_qty'] = 4.5;
        $history = json_decode($first['observations'], true, flags: JSON_THROW_ON_ERROR);
        $second = $observation->advance($first + $watch, $history, $observation->capture($report, false, $later));
        $connection = $this->dashboardConnection([$second + $watch]);

        $item = $this->store($connection)->dashboard('', 1, 60, 7)['items'][0];

        self::assertArrayNotHasKey('history_unavailable', $item);
        self::assertSame(5.0, $item['before']['source_qty']);
        self::assertSame(4.5, $item['last']['source_qty']);
        self::assertSame('tracking', $item['source_history']['status']);
        self::assertSame(['west'], array_column($item['source_history']['changes'], 'source_code'));
        self::assertSame(4.5, $item['source_history']['changes'][0]['after']['qty']);
    }

    #[DataProvider('damagedHistory')]
    public function testDamagedObservationBlocksRechecksAndAcknowledgmentButAllowsRemoval(string $history): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('update');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::once())->method('delete')->with('prefix_kramkit_msi_watch', ['id = ?' => 42]);
        $store = $this->store($connection);
        $row = $this->row(42, $history);
        $sample = (new Observation())->failure('2026-12-26 12:00:00');

        foreach ([fn () => $store->record($row, $sample), fn () => $store->acknowledge($row)] as $action) {
            try {
                $action();
                self::fail('A watch with damaged observations must reject updates.');
            } catch (UnreadableHistory $exception) {
                self::assertSame('Saved observations for this watch could not be read.', $exception->getMessage());
            }
        }
        $store->remove(42);
    }

    public static function damagedHistory(): array
    {
        return [
            'invalid JSON' => ['{private content'],
            'encoded null' => ['null'],
            'scalar' => ['12'],
            'list' => ['[{}]'],
            'bad sample' => ['{"before":false}'],
            'bad codes' => ['{"confirmed":[true]}'],
            'bad timeline' => ['{"timeline":[false]}'],
            'bad source baseline' => ['{"source_history":{"version":1,"sampled_at":false,"changes":[]}}'],
            'bad source events' => ['{"source_history":{"version":1,"changes":[false]}}'],
        ];
    }

    public function testAcknowledgmentRetainsExistingHistoryAndUnknownLegacySourceVersion(): void
    {
        $at = gmdate('Y-m-d H:i:s', time() - 60);
        $sample = ['at' => $at, 'codes' => ['stock_data_missing'], 'stock_id' => 2, 'salable_qty' => 5.0];
        $history = [
            'last' => $sample,
            'timeline' => [['at' => $at, 'state' => 'open', 'codes' => $sample['codes']]],
            'source_history' => ['version' => 0, 'rows' => ['west' => ['qty' => 3]]],
        ];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with(
            'prefix_kramkit_msi_watch',
            self::callback(static function (array $data) use ($history): bool {
                self::assertSame('acknowledged', $data['state']);
                $saved = json_decode($data['observations'], true, flags: JSON_THROW_ON_ERROR);
                self::assertTrue($saved['ack']);
                self::assertSame($history['last'], $saved['last']);
                self::assertSame($history['source_history'], $saved['source_history']);
                self::assertSame($history['timeline'][0], $saved['timeline'][0]);
                self::assertSame('acknowledged', $saved['timeline'][1]['state']);
                return true;
            }),
            ['id = ?' => 3]
        );

        $this->store($connection)->acknowledge($this->row(3, json_encode(
            $history,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        )));
    }

    public function testDuePagesPastDamagedUncheckedAndCheckedRows(): void
    {
        $before = '2026-12-26 10:00:00';
        $checked = '2000-01-01 00:00:00';
        $unchecked = $this->createMock(Select::class);
        $checkedOnly = $this->createMock(Select::class);
        $later = $this->createMock(Select::class);
        foreach ([$unchecked, $checkedOnly, $later] as $select) {
            $select->method('from')->willReturnSelf();
            $select->method('order')->willReturnSelf();
        }
        $unchecked->expects(self::once())->method('limit')->with(2)->willReturnSelf();
        $unchecked->expects(self::once())->method('where')->with('checked_at IS NULL OR checked_at < ?', $before)
            ->willReturnSelf();
        $checkedOnly->expects(self::once())->method('limit')->with(25)->willReturnSelf();
        $later->expects(self::once())->method('limit')->with(25)->willReturnSelf();
        $where = [];
        $checkedOnly->method('where')->willReturnCallback(
            static function (string $condition, string|int $value) use (&$where, $checkedOnly): Select {
                $where[] = [$condition, $value];
                return $checkedOnly;
            }
        );
        $later->method('where')->willReturnCallback(
            static function (string $condition, string|int $value) use (&$where, $later): Select {
                $where[] = [$condition, $value];
                return $later;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($unchecked, $checkedOnly, $later);
        $connection->expects(self::once())->method('quoteInto')->with('id > ?', 27)->willReturn('id > 27');
        $connection->expects(self::exactly(3))->method('fetchAll')->willReturn(
            [$this->row(1, 'false', null), $this->row(2, 'false', null)],
            array_map(fn (int $id): array => $this->row($id, 'false', $checked), range(3, 27)),
            [$this->row(28, '{}', $checked), $this->row(29, null, $checked)]
        );
        $connection->expects(self::never())->method('update');
        $store = $this->store($connection);

        self::assertSame([28, 29], array_column($store->due(2, $before), 'id'));
        self::assertSame(27, $store->skippedHistoryCount());
        self::assertSame(1, $store->firstSkippedHistoryId());
        self::assertSame([
            ['checked_at IS NULL OR checked_at < ?', $before],
            ['(checked_at IS NULL AND id > ?) OR checked_at IS NOT NULL', 2],
            ['checked_at IS NULL OR checked_at < ?', $before],
            ['checked_at > ? OR (checked_at = ? AND id > 27)', $checked],
        ], $where);
        self::assertSame([], $store->due(0, $before));
        self::assertSame(0, $store->skippedHistoryCount());
        self::assertNull($store->firstSkippedHistoryId());
    }

    public function testDueScansAtMostTheSupportedNumberOfWatches(): void
    {
        $size = 0;
        $count = 0;
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->expects(self::exactly(10))->method('limit')->willReturnCallback(
            static function (int $limit) use (&$size, $select): Select {
                $size = $limit;
                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::exactly(10))->method('fetchAll')->willReturnCallback(
            static function () use (&$size, &$count): array {
                $ids = range($count + 1, $count + $size);
                $count += $size;
                return array_map(static fn (int $id): array => [
                    'id' => $id, 'observations' => 'malformed', 'checked_at' => null,
                ], $ids);
            }
        );
        $store = $this->store($connection);

        self::assertSame([], $store->due(101, '2026-12-26 10:00:00'));
        self::assertSame(1000, $count);
        self::assertSame(1000, $store->skippedHistoryCount());
    }

    private function dashboardConnection(array $rows): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limitPage')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn([
            'tracked' => count($rows), 'checked' => count($rows), 'stale' => count($rows),
            'oldest' => '2000-01-01 00:00:00',
        ], false);
        $connection->method('quoteInto')->willReturn('SUM(checked_at < "2000-01-01 01:00:00")');
        $connection->method('fetchAll')->willReturn($rows);
        $connection->expects(self::never())->method('update');
        $connection->expects(self::never())->method('delete');
        return $connection;
    }

    private function row(int $id, ?string $history, ?string $checked = '2000-01-01 00:00:00'): array
    {
        return [
            'id' => $id, 'sku' => 'SKU-' . $id, 'website' => 'base', 'qty' => '1.0000', 'store_code' => '',
            'group_id' => '', 'automatic' => 0, 'state' => 'open', 'opened_at' => $checked, 'checked_at' => $checked,
            'observations' => $history,
        ];
    }

    private function store(AdapterInterface $connection): WatchStore
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'prefix_' . $table);

        return new WatchStore($resource, new Observation(), new Workload());
    }
}
