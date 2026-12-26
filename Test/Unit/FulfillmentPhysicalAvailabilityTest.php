<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\PhysicalAvailability;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Quantity;
use PHPUnit\Framework\TestCase;

class FulfillmentPhysicalAvailabilityTest extends TestCase
{
    public function testOnlyPositiveLinkedEnabledInStockItemsCount(): void
    {
        $availability = new PhysicalAvailability(new Quantity());
        $line = $this->line($availability, 25000, [
            ['main', 2.0],
            ['negative', -50.0],
            ['zero', 0.0],
            ['disabled', 3.0, true, false],
            ['off', 4.0, true, true, false],
            ['outside', 5.0, false],
            ['absent', null, true, true, null],
        ]);

        self::assertSame('shortage', $line['physical']['status']);
        self::assertSame('0.5', $line['physical']['shortage_qty']);
        self::assertSame('2', $line['physical']['eligible_qty']);
        self::assertSame(
            ['eligible', 'non_positive', 'non_positive', 'disabled', 'out_of_stock', 'unlinked', 'missing_item'],
            array_column($line['physical']['sources'], 'state')
        );
        self::assertSame('shortage', $availability->basket([$line], false)['status']);
    }

    public function testSplitIncludesOnlySourcesOnSameStockAndNonphysicalSkusAreExcluded(): void
    {
        $availability = new PhysicalAvailability(new Quantity());
        $first = $this->line($availability, 10000, [['A', 1], ['B', 0]]);
        $second = $this->line($availability, 10000, [['A', 0], ['B', 1], ['outside', 99, false]]);
        $virtual = ['type' => 'virtual', 'physical' => ['status' => 'non_physical']];

        $split = $availability->basket([$first, $second, $virtual], false);
        self::assertSame('split_required', $split['status']);
        self::assertSame(2, $split['physical_line_count']);
        self::assertSame(['A', 'B'], array_column($split['source_coverage'], 'code'));
        self::assertSame('no_physical_lines', $availability->basket([$virtual], false)['status']);
    }

    public function testPartialOrChangedSourceEvidenceCannotProveSplit(): void
    {
        $availability = new PhysicalAvailability(new Quantity());
        $first = $this->line($availability, 10000, [['A', 1], ['B', 0]]);
        $second = $this->line($availability, 10000, [['A', null], ['B', 1]]);
        self::assertSame('covered', $second['physical']['status']);
        self::assertFalse($second['physical']['eligible_qty_complete']);
        self::assertSame('unknown', $availability->basket([$first, $second], false)['status']);
        $changed = $this->line($availability, 10000, [['A', 1, true, false], ['B', 1]]);
        self::assertSame('inconsistent', $availability->basket([$first, $changed], false)['status']);
    }

    private function line(PhysicalAvailability $availability, int $requested, array $sources): array
    {
        $rows = [];
        foreach ($sources as $source) {
            [$code, $qty, $linked, $enabled, $inStock] = $source + [2 => true, 3 => true, 4 => true];
            $rows[] = [
                'code' => $code, 'qty' => $qty, 'linked' => $linked, 'enabled' => $enabled, 'in_stock' => $inStock,
            ];
        }

        return [
            'type' => 'simple',
            'physical' => $availability->line(['source_qty' => 0.0, 'sources' => $rows], $requested),
        ];
    }
}
