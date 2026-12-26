<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\PhysicalAvailability;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Quantity;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\SourceAllocation;
use PHPUnit\Framework\TestCase;

class FulfillmentAllocationTest extends TestCase
{
    private const COVERAGE = [
        'C' => [2 => 1, 3 => 1, 5 => 1],
        'A' => [0 => 1, 1 => 1, 2 => 1, 3 => 1],
        'B' => [0 => 1, 1 => 1, 4 => 1],
    ];

    public function testExactSearchFindsTwoSourcesWhenGreedyWouldSelectThree(): void
    {
        $result = $this->suggest(array_fill(0, 6, '1'), self::COVERAGE);
        self::assertSame('minimum_sources', $result['method']);
        self::assertSame(2, $result['source_count']);
        self::assertSame(['B', 'C'], $result['sources']);
        self::assertSame([
            ['sku' => 'SKU-0', 'assignments' => [['source' => 'B', 'qty' => '1']]],
            ['sku' => 'SKU-1', 'assignments' => [['source' => 'B', 'qty' => '1']]],
            ['sku' => 'SKU-2', 'assignments' => [['source' => 'C', 'qty' => '1']]],
            ['sku' => 'SKU-3', 'assignments' => [['source' => 'C', 'qty' => '1']]],
            ['sku' => 'SKU-4', 'assignments' => [['source' => 'B', 'qty' => '1']]],
            ['sku' => 'SKU-5', 'assignments' => [['source' => 'C', 'qty' => '1']]],
        ], $result['lines']);
    }

    public function testLargePoolUsesDeterministicBoundedGreedySelection(): void
    {
        $sources = self::COVERAGE;
        for ($index = 0; $index < 8; ++$index) {
            $sources['Extra-' . $index] = [0 => 1];
        }
        $requested = array_fill(0, 6, '1');
        $result = $this->suggest($requested, $sources);
        self::assertSame('greedy', $result['method']);
        self::assertSame(['A', 'B', 'C'], $result['sources']);
        self::assertSame($result, $this->suggest($requested, array_reverse($sources, true)));
    }

    public function testCommonSourceIsPreferredAndExcludedStockIsNeverAssigned(): void
    {
        $result = $this->suggest(
            ['1.0001', '0.0001'],
            [
                'Z' => [1.0001, 0.0001],
                'AA-disabled' => [['qty' => 999, 'enabled' => false], ['qty' => 999, 'enabled' => false]],
                'AB-out' => [['qty' => 999, 'in_stock' => false], ['qty' => 999, 'in_stock' => false]],
                'AC-unlinked' => [['qty' => 999, 'linked' => false], ['qty' => 999, 'linked' => false]],
                'AD-negative' => [-1, -1],
                'M' => [1.0001, 0.0001],
            ]
        );
        self::assertSame('single_source', $result['method']);
        self::assertSame(['M'], $result['sources']);
        self::assertSame([
            ['sku' => 'SKU-0', 'assignments' => [['source' => 'M', 'qty' => '1.0001']]],
            ['sku' => 'SKU-1', 'assignments' => [['source' => 'M', 'qty' => '0.0001']]],
        ], $result['lines']);
    }

    public function testKeepsEachSkuTogetherWhenSelectedSourcesCoverDifferentLines(): void
    {
        $report = $this->suggest(['6', '6'], ['north' => [8, 1], 'south' => [1, 8]]);
        self::assertSame([['source' => 'north', 'qty' => '6']], $report['lines'][0]['assignments']);
        self::assertSame([['source' => 'south', 'qty' => '6']], $report['lines'][1]['assignments']);
    }

    public function testWholeUnitsCannotBeSplitAcrossFractionalBalances(): void
    {
        $stock = ['a' => [1.5], 'b' => [0.5]];
        self::assertNull($this->suggest(['2'], $stock, 'accepted', ['decimal_qty' => false]));
        self::assertNull($this->suggest(['2'], $stock, 'accepted', ['decimal_qty' => null]));
        self::assertNull($this->suggest(['1'], $stock, 'accepted', ['messages' => [['severity' => 'warning']]]));
        $report = $this->suggest(['2'], ['a' => [1.5], 'b' => [1.2]], 'accepted', ['decimal_qty' => false]);
        self::assertSame(['1', '1'], array_column($report['lines'][0]['assignments'], 'qty'));
    }

    public function testSuppressionWhenEvidenceIsUncertainOrRequestCannotBeCovered(): void
    {
        self::assertNull($this->suggest(['1'], ['A' => [0.9999]]));
        self::assertNull($this->suggest(['1'], ['A' => [1], 'B' => [['qty' => 2, 'in_stock' => null]]]));
        self::assertNull($this->suggest(['1'], ['A' => [1]], 'blocked'));
        self::assertNull($this->suggest(['1'], ['A' => [1]], 'unknown'));
        self::assertNull($this->suggest(['1'], ['A' => [1]], 'accepted', ['salable_qty' => null]));
        self::assertNull($this->suggest(['1'], ['A' => [1]], 'accepted', ['reservation_qty' => null]));
        self::assertNull($this->suggest([], ['A' => [1]]));
    }

    public function testGreedyDoesNotReturnPartialAllocationWhenLimited(): void
    {
        $sources = [];
        for ($index = 0; $index < 65; ++$index) {
            $sources['Source-' . $index] = [0.0001];
        }
        self::assertNull($this->suggest(['0.0065'], $sources));
    }

    private function suggest(
        array $requested,
        array $capacities,
        string $salesStatus = 'accepted',
        array $sales = []
    ): ?array {
        $quantity = new Quantity();
        $availability = new PhysicalAvailability($quantity);
        $lines = [];
        foreach ($requested as $index => $qty) {
            $sources = [];
            foreach ($capacities as $code => $units) {
                $amount = $units[$index] ?? 0;
                $source = is_array($amount) ? $amount : ['qty' => $amount];
                $sources[] = $source + ['code' => $code, 'linked' => true, 'enabled' => true, 'in_stock' => true];
            }
            $lines[] = [
                'sku' => 'SKU-' . $index,
                'type' => 'simple',
                'requested_qty' => $qty,
                'physical' => $availability->line(['source_qty' => 0.0, 'sources' => $sources], $quantity->parse($qty)),
                'sales' => $sales + [
                    'requested_salable' => true, 'reservation_qty' => 0.0, 'salable_qty' => 1.0, 'decimal_qty' => true,
                ],
            ];
        }

        return (new SourceAllocation($quantity))->suggest($availability->basket($lines, false), $salesStatus, $lines);
    }
}
