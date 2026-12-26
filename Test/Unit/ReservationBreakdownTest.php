<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Hold\Access;
use KramKit\MsiInventoryDiagnostics\Model\ReservationBreakdown;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Db_Statement_Exception;

class ReservationBreakdownTest extends TestCase
{
    private const SKU = "ALP-'Ä-40";
    private const STOCK_ID = 3;
    private const TABLE = 'prefix_inventory_reservation';
    private const INDEX = 'INVENTORY_RESERVATION_STOCK_ID_SKU_QUANTITY';
    private const SCOPE = ['stock_id' => self::STOCK_ID, 'sku' => self::SKU];

    public function testDecisionStopsOnRow501WithoutReadingMetadataOrOrders(): void
    {
        $inventory = $this->inventory();
        $inventory->expects(self::once())->method('fetchCol')->with(
            'SELECT reservation_id FROM ' . self::quantityIndexFrom()
            . ' WHERE stock_id = :stock_id AND sku = :sku LIMIT 501',
            self::SCOPE
        )->willReturn(range(1, 501));
        $inventory->expects(self::never())->method('fetchAll');
        $inventory->expects(self::never())->method('fetchOne');
        $sales = $this->connection();
        $sales->expects(self::never())->method('fetchAll');

        self::assertSame(
            ['truncated' => true, 'sample_skipped' => true],
            $this->buildBreakdown($inventory, $sales)->forDecision(self::SKU, self::STOCK_ID)
        );
    }

    public function testDecisionStillGroupsEveryEventAtTheExactBoundary(): void
    {
        $inventory = $this->inventory();
        $inventory->expects(self::once())->method('fetchCol')->willReturn(range(1, 500));
        $inventory->expects(self::once())->method('fetchAll')->willReturn(
            array_fill(0, 500, ['quantity' => '-0.1250', 'metadata' => null])
        );
        $ledger = $this->buildBreakdown($inventory)->forDecision(self::SKU, self::STOCK_ID);
        self::assertFalse($ledger['truncated']);
        self::assertSame(500, $ledger['events']);
        self::assertSame(-62.5, $ledger['unknown_qty']);
    }

    public function testDecisionWithoutIndexNeverWalksTheGlobalWindow(): void
    {
        $inventory = $this->inventory(false);
        $inventory->expects(self::never())->method('fetchAll');
        $inventory->expects(self::never())->method('fetchOne');
        $inventory->expects(self::never())->method('fetchCol');
        self::assertTrue($this->buildBreakdown($inventory)->forDecision(self::SKU, self::STOCK_ID)['sample_skipped']);
    }

    public function testGroupsMixedReferencesAndCountsNonzeroFinalBalancesPerOrder(): void
    {
        $breakdown = $this->breakdown([
            $this->event('-2.5000', '', '000000007'),
            $this->event('0.5000', '7', '000000007'),
            $this->event('-0.1000', '8'),
            $this->event('-0.2000', 8),
            $this->event('0.3000', '8', 'order-8'),
            $this->event('-0.2500', '9'),
            $this->event('0.2500', '10'),
        ], [
            $this->order('7', '000000007', 'processing'),
            $this->order('8', 'order-8', 'canceled'),
            $this->order('9', 'order-9', 'complete'),
            $this->order('10', 'order-10', 'closed'),
        ], [
            ':entity_id_0' => 7,
            ':entity_id_1' => 8,
            ':entity_id_2' => 9,
            ':entity_id_3' => 10,
            ':increment_id_0' => '000000007',
        ]);

        self::assertSame([
            'events' => 7,
            'truncated' => false,
            'orders' => 4,
            'open_qty' => -2.0,
            'final_qty' => 0.0,
            'final_count' => 2,
            'unknown_qty' => 0.0,
            'unknown_events' => 0,
        ], $breakdown->execute(self::SKU, self::STOCK_ID));
    }

    public function testMissingMismatchedOrAmbiguousReferencesRemainUnknown(): void
    {
        $breakdown = $this->breakdown([
            ['quantity' => '1.0000', 'metadata' => null],
            ['quantity' => '1.0000', 'metadata' => '{'],
            $this->event('1.0000', '41', 'dup', 'invoice'),
            $this->event('1.0000', '41', 'different'),
            $this->event('1.0000', '99', 'dup'),
            $this->event('1.0000', '', 'dup'),
            $this->event('1.0000', '', 'variant'),
            $this->event('1.0000', '44'),
            $this->event('1.0000', '0041', 'dup'),
            $this->event('1.0000', ''),
            $this->event('-4.0000', '41', 'dup'),
            $this->event('-1.0000', '45'),
        ], [
            $this->order('41', 'dup', 'processing'),
            $this->order('42', 'dup', 'processing'),
            $this->order('43', 'Variant', 'processing'),
            $this->order('44', 'order-44', null),
            $this->order('45', null, 'new'),
        ], [
            ':entity_id_0' => 41,
            ':entity_id_1' => 99,
            ':entity_id_2' => 44,
            ':entity_id_3' => 45,
            ':increment_id_0' => 'dup',
            ':increment_id_1' => 'variant',
        ]);

        self::assertSame([
            'events' => 12,
            'truncated' => false,
            'orders' => 2,
            'open_qty' => -5.0,
            'final_qty' => 0.0,
            'final_count' => 0,
            'unknown_qty' => 10.0,
            'unknown_events' => 10,
        ], $breakdown->execute(self::SKU, self::STOCK_ID));
    }

    public function testTheExtraRowOnlyIndicatesTruncation(): void
    {
        $rows = array_fill(0, 500, ['quantity' => '0.0001', 'metadata' => null]);
        $rows[] = $this->event('-100.0000', '12');

        self::assertSame([
            'events' => 500,
            'truncated' => true,
            'orders' => 0,
            'open_qty' => 0.0,
            'final_qty' => 0.0,
            'final_count' => 0,
            'unknown_qty' => 0.05,
            'unknown_events' => 500,
        ], $this->breakdown($rows)->execute(self::SKU, self::STOCK_ID));
    }

    public function testTheFullProbeStillSelectsTheNewestFiveHundredCandidates(): void
    {
        $rows = array_fill(0, 500, ['quantity' => '0.0001', 'metadata' => null]);
        $rows = array_merge($rows, array_fill(0, 1500, $this->event('-1.0000', '12')));
        $report = $this->breakdown($rows)->execute(self::SKU, self::STOCK_ID);

        self::assertSame(500, $report['events']);
        self::assertTrue($report['truncated']);
        self::assertSame(0.05, $report['unknown_qty']);
    }

    public function testLargeSparseHistoryFindsEventsThroughTheQuantityIndex(): void
    {
        $inventory = $this->inventory();
        $ids = range(19500, 19001);
        $this->expectQuantitySample($inventory, ['-3.0000', '2.0000', '0.0000'], $ids);
        $rows = array_fill(0, 498, ['quantity' => '0.0000', 'metadata' => null]);
        $rows[] = ['quantity' => '-3.0000', 'metadata' => null];
        $rows[] = ['quantity' => '2.0000', 'metadata' => null];
        $this->expectInventoryRows($inventory, [$rows], [$ids], false);

        $report = $this->buildBreakdown($inventory)->execute(self::SKU, self::STOCK_ID);
        self::assertSame(500, $report['events']);
        self::assertTrue($report['truncated']);
        self::assertSame(-1.0, $report['unknown_qty']);
    }

    public function testQuantitySeeksStopAtSixteenBuckets(): void
    {
        $inventory = $this->inventory();
        $quantities = [];
        for ($i = 0; $i < 8; ++$i) {
            $quantities[] = (string) (-1000 + $i) . '.0001';
            $quantities[] = (string) (1000 - $i) . '.0001';
        }
        $ids = range(4000, 3501);
        $this->expectQuantitySample($inventory, $quantities, $ids);
        $rows = array_fill(0, 500, ['quantity' => '-1000.0001', 'metadata' => null]);
        $this->expectInventoryRows($inventory, [$rows], [$ids], false);

        $report = $this->buildBreakdown($inventory)->execute(self::SKU, self::STOCK_ID);
        self::assertSame(500, $report['events']);
        self::assertTrue($report['truncated']);
    }

    public function testAnEmptyBucketSearchAfterAnOverflowRemainsIncomplete(): void
    {
        $inventory = $this->inventory();
        $this->expectQuantitySample($inventory, [], []);
        $inventory->expects(self::never())->method('fetchAll');

        $report = $this->buildBreakdown($inventory)->execute(self::SKU, self::STOCK_ID);
        self::assertSame(0, $report['events']);
        self::assertTrue($report['truncated']);
    }

    public function testAMissingQuantityIndexUsesTheBoundedPrimaryWindow(): void
    {
        $inventory = $this->inventory(false);
        $inventory->expects(self::never())->method('fetchCol');
        $this->expectRecentWindow($inventory);

        $report = $this->buildBreakdown($inventory)->execute(self::SKU, self::STOCK_ID);
        self::assertSame(0, $report['events']);
        self::assertTrue($report['truncated']);
        self::assertSame(0.0, $report['final_qty']);
    }

    public function testAnInvisibleQuantityIndexUsesTheBoundedPrimaryWindow(): void
    {
        $inventory = $this->inventory();
        $cause = new PDOException();
        $cause->errorInfo = ['42000', 1176];
        $inventory->expects(self::once())->method('fetchCol')->willThrowException(
            new Zend_Db_Statement_Exception('Quantity index unavailable', 42000, $cause)
        );
        $this->expectRecentWindow($inventory);

        $report = $this->buildBreakdown($inventory)->execute(self::SKU, self::STOCK_ID);
        self::assertSame(0, $report['events']);
        self::assertTrue($report['truncated']);
    }

    public function testACandidateRemovedAfterTheProbeLeavesIncompleteEvidence(): void
    {
        $report = $this->breakdown([], missingAfterProbe: true)->execute(self::SKU, self::STOCK_ID);

        self::assertSame(0, $report['events']);
        self::assertTrue($report['truncated']);
    }

    public function testIncrementOnlyReferencesPreserveTheSignedFinalQuantity(): void
    {
        $breakdown = $this->breakdown(
            [$this->event('-1.2350', '', '1234567')],
            [$this->order('10', '1234567', 'closed')],
            [':increment_id_0' => '1234567']
        );

        self::assertSame([
            'events' => 1,
            'truncated' => false,
            'orders' => 1,
            'open_qty' => 0.0,
            'final_qty' => -1.235,
            'final_count' => 1,
            'unknown_qty' => 0.0,
            'unknown_events' => 0,
        ], $breakdown->execute(self::SKU, self::STOCK_ID));
    }

    public function testAnEmptyLedgerSkipsOrderLookup(): void
    {
        self::assertSame([
            'events' => 0,
            'truncated' => false,
            'orders' => 0,
            'open_qty' => 0.0,
            'final_qty' => 0.0,
            'final_count' => 0,
            'unknown_qty' => 0.0,
            'unknown_events' => 0,
        ], $this->breakdown([])->execute(self::SKU, self::STOCK_ID));
    }

    public function testHoldingOrdersPrioritizeFinalBalancesAndKeepStockWideEvidencePrivate(): void
    {
        $rows = [
            $this->event('-2.5000', '', '000000007'),
            $this->event('0.5000', 7, '000000007'),
            $this->event('0.2500', 8, 'dup'),
            $this->event('-0.2500', 9, 'dup'),
            $this->event('1.0000', '', 'dup'),
            $this->event('1.0000', 7, 'mismatch'),
            $this->event('-0.1000', 10),
            $this->event('-0.2000', 10),
            $this->event('0.3000', 10),
            $this->event('-1.0000', 7) + ['sku' => mb_strtolower(self::SKU)],
        ];
        $sales = [
            $this->order('7', '000000007', 'processing', '3'),
            $this->order('8', 'dup', 'complete', '3'),
            $this->order('9', 'dup', 'closed', '4'),
            $this->order('10', 'paid-10', 'canceled', '4'),
        ];
        $report = $this->breakdown($rows, $sales, [
            ':entity_id_0' => 7,
            ':entity_id_1' => 8,
            ':entity_id_2' => 9,
            ':entity_id_3' => 10,
            ':increment_id_0' => '000000007',
            ':increment_id_1' => 'dup',
        ], $rows)->getHoldingOrders(self::SKU, self::STOCK_ID);

        self::assertSame([
            'orders' => [
                ['increment_id' => 'dup', 'store_id' => 4, 'state' => 'closed', 'quantity' => -0.25, 'final' => true],
                ['increment_id' => 'dup', 'store_id' => 3, 'state' => 'complete', 'quantity' => 0.25, 'final' => true],
                [
                    'increment_id' => '000000007', 'store_id' => 3,
                    'state' => 'processing', 'quantity' => -2.0, 'final' => false,
                ],
            ],
            'sample_qty' => -1.0,
            'events' => 10,
            'truncated' => false,
            'order_lookup_truncated' => false,
            'changed' => false,
            'unknown_events' => 3,
            'unknown_qty' => 1.0,
            'sku_variants' => 1,
        ], $report);
    }

    public function testHoldingOrdersSignalRetainedLedgerChangesAndTruncation(): void
    {
        $before = array_fill(0, 501, ['quantity' => '0.0001', 'metadata' => null]);
        $after = $before;
        $after[4]['reservation_id'] = '9876';
        $report = $this->breakdown($before, [], [], $after)->getHoldingOrders(self::SKU, self::STOCK_ID);
        self::assertSame(500, $report['events']);
        self::assertTrue($report['truncated']);
        self::assertTrue($report['changed']);
        self::assertSame(0.05, $report['unknown_qty']);
        self::assertSame([], $report['orders']);
    }

    public function testHoldingOrdersNeverResolveAnIncrementThroughAnIncompleteOrderLookup(): void
    {
        $rows = [$this->event('-1.2345', '', 'duplicate')];
        $sales = [];
        for ($id = 1; $id <= 1001; ++$id) {
            $sales[] = $this->order((string) $id, 'duplicate', 'processing', (string) $id);
        }
        $report = $this->breakdown(
            $rows,
            $sales,
            [':increment_id_0' => 'duplicate'],
            $rows
        )->getHoldingOrders(self::SKU, self::STOCK_ID);
        self::assertTrue($report['order_lookup_truncated']);
        self::assertSame(1, $report['unknown_events']);
        self::assertSame(-1.2345, $report['unknown_qty']);
        self::assertSame([], $report['orders']);
    }

    private function breakdown(
        array $rows,
        array $orders = [],
        array $orderBindings = [],
        ?array $secondRead = null,
        bool $missingAfterProbe = false
    ): ReservationBreakdown {
        $detail = $secondRead !== null;
        $samples = $detail ? [$rows, $secondRead] : [$rows];
        $probeIds = array_map(static function (array $sample) use ($missingAfterProbe): array {
            $count = count($sample) + (int) $missingAfterProbe;
            return $count === 0 ? [] : range(1, $count);
        }, $samples);
        $inventory = $this->inventory();
        $inventory->expects(self::exactly(count($samples)))->method('fetchCol')->willReturnCallback(
            static function (string $select, array $bindings) use (&$probeIds): array {
                self::assertProbe($select, $bindings);
                return array_shift($probeIds);
            }
        );
        $inventory->expects(self::never())->method('fetchOne');
        $ids = array_map(static function (array $ids): array {
            return count($ids) > 500 ? array_slice(array_reverse($ids), 0, 500) : $ids;
        }, $probeIds);
        $this->expectInventoryRows($inventory, $samples, $ids, $detail);
        $sales = $this->connection();
        $sales->expects(self::exactly($orderBindings === [] ? 0 : ($detail ? 2 : 1)))
            ->method('fetchAll')->willReturnCallback(
                static function (Select $select, array $bindings) use ($orders, $orderBindings, $detail): array {
                    $parts = $select->getPart(Select::UNION);
                    $queries = $parts === [] ? [$select] : array_column($parts, 0);
                    $queriesByField = [];
                    foreach (array_keys($orderBindings) as $placeholder) {
                        $field = str_starts_with($placeholder, ':entity_id_') ? 'entity_id' : 'increment_id';
                        $queriesByField[$field][] = $placeholder;
                    }
                    self::assertCount(count($queriesByField), $queries);
                    foreach (array_keys($queriesByField) as $index => $field) {
                        $query = $queries[$index];
                        self::assertArrayHasKey('prefix_sales_order', $query->getPart(Select::FROM));
                        self::assertSame(
                            $detail
                                ? ['entity_id', 'increment_id', 'state', 'store_id', 'updated_at']
                                : ['entity_id', 'increment_id', 'state'],
                            array_column($query->getPart(Select::COLUMNS), 1)
                        );
                        $placeholders = implode(', ', $queriesByField[$field]);
                        self::assertSame(["($field IN ($placeholders))"], $query->getPart(Select::WHERE));
                    }
                    self::assertSame($orderBindings, $bindings);
                    if ($detail) {
                        self::assertSame(1001, $select->getPart(Select::LIMIT_COUNT));
                    }
                    return $orders;
                }
            );

        return $this->buildBreakdown($inventory, $sales);
    }

    private function expectInventoryRows(Mysql $inventory, array $samples, array $selectedIds, bool $detail): void
    {
        $reads = array_keys(array_filter($selectedIds));
        $inventory->expects(self::exactly(count($reads)))->method('fetchAll')->willReturnCallback(
            static function (string $select, array $bindings) use ($samples, $selectedIds, &$reads, $detail): array {
                $index = array_shift($reads);
                $columns = $detail ? 'reservation_id, sku, quantity, metadata' : 'quantity, metadata';
                $ids = implode(', ', $selectedIds[$index]);
                self::assertSame(
                    "SELECT $columns FROM `" . self::TABLE . "` FORCE INDEX (PRIMARY) WHERE reservation_id IN ($ids)"
                    . ' AND stock_id = :stock_id AND sku = :sku ORDER BY reservation_id DESC',
                    $select
                );
                self::assertSame(self::SCOPE, $bindings);
                $sample = array_slice($samples[$index], 0, 500);
                if ($detail) {
                    foreach ($sample as $position => &$row) {
                        $row += ['reservation_id' => (string) (501 - $position), 'sku' => self::SKU];
                    }
                }
                return $sample;
            }
        );
    }

    private function expectQuantitySample(Mysql $inventory, array $quantities, array $ids): void
    {
        $seeks = count($quantities) < 16 ? [...$quantities, false] : $quantities;
        $seek = 0;
        $inventory->expects(self::exactly(count($seeks)))->method('fetchOne')->willReturnCallback(
            static function (string $select, array $bindings) use ($seeks, &$seek): string|false {
                $ascending = $seek % 2 === 0;
                $from = self::quantityIndexFrom();
                $where = 'stock_id = :stock_id AND sku = :sku';
                $expectedBindings = self::SCOPE;
                if ($seek > 0) {
                    $where .= ' AND quantity > CAST(:lower AS DECIMAL(10,4))';
                    $expectedBindings['lower'] = $seeks[$seek - ($ascending ? 2 : 1)];
                }
                if ($seek > 1) {
                    $where .= ' AND quantity < CAST(:upper AS DECIMAL(10,4))';
                    $expectedBindings['upper'] = $seeks[$seek - ($ascending ? 1 : 2)];
                }
                $direction = $ascending ? 'ASC' : 'DESC';
                self::assertSame(
                    "SELECT quantity FROM $from WHERE $where ORDER BY quantity $direction LIMIT 1",
                    $select
                );
                self::assertSame($expectedBindings, $bindings);
                return $seeks[$seek++];
            }
        );
        $call = 0;
        $inventory->expects(self::exactly($quantities === [] ? 1 : 2))->method('fetchCol')->willReturnCallback(
            static function (string $select, array $bindings) use ($quantities, $ids, &$call): array {
                if ($call++ === 0) {
                    self::assertProbe($select, $bindings);
                    return range(1, 2001);
                }

                $branches = count($quantities);
                self::assertSame($branches - 1, substr_count($select, ') UNION ALL ('));
                self::assertSame($branches + (int) ($branches > 1), substr_count(
                    $select,
                    'ORDER BY reservation_id DESC LIMIT 500'
                ));
                self::assertSame($branches, substr_count($select, self::quantityIndexFrom()));
                self::assertStringEndsWith('ORDER BY reservation_id DESC LIMIT 500', $select);
                $expectedBindings = [];
                foreach ($quantities as $index => $quantity) {
                    self::assertStringContainsString(
                        "stock_id = :stock_$index AND sku = :sku_$index"
                        . " AND quantity = CAST(:quantity_$index AS DECIMAL(10,4))",
                        $select
                    );
                    $expectedBindings['stock_' . $index] = self::STOCK_ID;
                    $expectedBindings['sku_' . $index] = self::SKU;
                    $expectedBindings['quantity_' . $index] = $quantity;
                }
                self::assertSame($expectedBindings, $bindings);
                return $ids;
            }
        );
    }

    private function expectRecentWindow(Mysql $inventory): void
    {
        $inventory->expects(self::once())->method('fetchOne')->willReturnCallback(
            static function (Select $select): int {
                self::assertArrayHasKey(self::TABLE, $select->getPart(Select::FROM));
                self::assertSame([['reservation_id', 'DESC']], $select->getPart(Select::ORDER));
                self::assertSame(1, $select->getPart(Select::LIMIT_COUNT));
                return 30000;
            }
        );
        $inventory->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (string $select, array $bindings): array {
                self::assertSame(
                    'SELECT quantity, metadata FROM `' . self::TABLE . '` FORCE INDEX (PRIMARY)'
                    . ' WHERE reservation_id BETWEEN :first_id AND :last_id AND stock_id = :stock_id AND sku = :sku'
                    . ' ORDER BY reservation_id DESC LIMIT 500',
                    $select
                );
                self::assertSame(self::SCOPE + ['first_id' => 10001, 'last_id' => 30000], $bindings);
                return [];
            }
        );
    }

    private static function assertProbe(string $select, array $bindings): void
    {
        self::assertSame(
            'SELECT reservation_id FROM ' . self::quantityIndexFrom()
            . ' WHERE stock_id = :stock_id AND sku = :sku LIMIT 2001',
            $select
        );
        self::assertSame(self::SCOPE, $bindings);
    }

    private static function quantityIndexFrom(): string
    {
        return '`' . self::TABLE . '` FORCE INDEX (`' . self::INDEX . '`)';
    }

    private function inventory(bool $indexAvailable = true): Mysql&MockObject
    {
        $inventory = $this->connection();
        $inventory->expects(self::atLeastOnce())->method('getIndexList')->with(self::TABLE)->willReturn(
            $indexAvailable ? [self::INDEX => [
                'KEY_NAME' => self::INDEX,
                'COLUMNS_LIST' => ['stock_id', 'sku', 'quantity'],
                'INDEX_METHOD' => 'BTREE',
            ]] : []
        );
        $inventory->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => "`$name`");
        return $inventory;
    }

    private function buildBreakdown(Mysql $inventory, ?Mysql $sales = null): ReservationBreakdown
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturnMap([['default', $inventory], ['sales', $sales]]);
        $resource->method('getTableName')->willReturnMap([
            ['inventory_reservation', 'default', self::TABLE],
            ['sales_order', 'sales', 'prefix_sales_order'],
        ]);
        return new ReservationBreakdown($resource, $this->createStub(Access::class));
    }

    private function connection(): Mysql&MockObject
    {
        $connection = $this->createPartialMock(
            Mysql::class,
            ['select', 'quoteInto', 'quoteIdentifier', 'fetchAll', 'fetchCol', 'fetchOne', 'getIndexList']
        );
        $connection->method('select')->willReturnCallback(
            static fn (): Select => new Select($connection, new SelectRenderer([]))
        );
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $condition, mixed $value): string => is_array($value)
                ? str_replace('?', implode(', ', $value), $condition)
                : $condition
        );
        return $connection;
    }

    private function event(string $quantity, int|string $id, ?string $increment = null, string $type = 'order'): array
    {
        $metadata = ['event_type' => 'manual_compensation', 'object_type' => $type, 'object_id' => $id];
        if ($increment !== null) {
            $metadata['object_increment_id'] = $increment;
        }
        return ['quantity' => $quantity, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)];
    }

    private function order(string $id, ?string $increment, ?string $state, ?string $store = null): array
    {
        return ['entity_id' => $id, 'increment_id' => $increment, 'state' => $state, 'store_id' => $store];
    }
}
