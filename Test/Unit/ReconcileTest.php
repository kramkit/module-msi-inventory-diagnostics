<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Inventory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReconcileTest extends TestCase
{
    public function testExactPairEvidenceAndSignedDeltas(): void
    {
        $input = "\xEF\xBB\xBF" . Csv::HEADER . "\r\n"
            . 'depot,"Café, ""Crème""",99999999.9999,1' . "\r\n"
            . "depot,SKU,0.0000,0\r\n"
            . "depot,sku,1,1\r\n"
            . "depot,SKU ,1,1\r\n"
            . "DEPOT,SKU,1,1\r\n"
            . "off,SKU,0,0\r\n"
            . "depot,NO-ITEM,1,1\r\n"
            . "depot,LESS,9.9999,1";
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::once())->method('read')->willReturn([
            'sources' => ['depot' => '1', 'off' => 0],
            'products' => ['Café, "Crème"' => true, 'SKU' => true, 'NO-ITEM' => true, 'LESS' => true],
            'items' => [
                'depot' => [
                    'Café, "Crème"' => ['quantity' => '-99999999.9999', 'status' => '0'],
                    'SKU' => ['quantity' => '0.0000', 'status' => 0],
                    'LESS' => ['quantity' => '10.0000', 'status' => 1],
                ],
                'off' => ['SKU' => ['quantity' => '0.0000', 'status' => 0]],
            ],
        ]);

        $report = $this->compare($inventory)->execute($input, Csv::CLI_ROWS);
        self::assertSame('differences', $report['status']);
        self::assertSame(['rows' => 8, 'matched' => 1, 'different' => 7, 'invalid' => 0], $report['totals']);
        self::assertSame(['depot', 'DEPOT', 'off'], array_column($report['sources'], 'source_code'));
        self::assertSame(['enabled', 'missing', 'disabled'], array_column($report['sources'], 'source_status'));
        self::assertSame([
            'source_code' => 'depot',
            'source_status' => 'enabled',
            'matched' => 1,
            'review' => 5,
            'invalid' => 0,
            'warehouse_lower' => 1,
            'warehouse_higher' => 1,
            'status_differences' => 1,
            'comparison_unavailable' => 3,
        ], $report['sources'][0]);
        self::assertSame([3, 1, 0], array_column($report['sources'], 'comparison_unavailable'));
        self::assertSame('Café, "Crème"', $report['rows'][0]['sku']);
        self::assertSame('+199999999.9998', $report['rows'][0]['quantity_delta']);
        self::assertSame('0.0000', $report['rows'][1]['quantity_delta']);
        self::assertNull($report['rows'][2]['quantity_delta']);
        self::assertSame('-0.0001', $report['rows'][7]['quantity_delta']);
        self::assertSame([
            ['quantity_difference', 'status_difference'],
            [],
            ['missing_sku'],
            ['missing_sku'],
            ['missing_source'],
            ['disabled_source'],
            ['missing_source_item'],
            ['quantity_difference'],
        ], array_column($report['rows'], 'finding_codes'));
    }

    public function testInvalidRowsAndEveryDuplicateAreExcludedFromReads(): void
    {
        $input = Csv::HEADER . "\n"
            . "depot,SKU,1,1\n"
            . "depot,SKU,1e5,2\n"
            . "depot,SECOND,12.00001,1\n"
            . "depot,THIRD, 12,1\n"
            . "depot,FOURTH,12, 1\n"
            . "depot,SK\xFFU,2,1\n"
            . "depot,\"UNTERMINATED,2,1\n"
            . str_repeat('x', 4097) . "\n"
            . "depot,商品,-0.1,0\n"
            . "invalid,ONLY-INVALID,1,2";
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::once())->method('read')->willReturnCallback(
            static function (array $rows): array {
                self::assertSame(['商品'], array_column($rows, 'sku'));
                return ['sources' => [], 'products' => [], 'items' => []];
            }
        );

        $report = $this->compare($inventory)->execute($input, Csv::ADMIN_ROWS);
        self::assertSame('invalid', $report['status']);
        self::assertSame(['rows' => 10, 'matched' => 0, 'different' => 1, 'invalid' => 9], $report['totals']);
        self::assertSame(['depot', null, 'invalid'], array_column($report['sources'], 'source_code'));
        self::assertSame(['missing', 'invalid', 'unverified'], array_column($report['sources'], 'source_status'));
        self::assertSame([5, 3, 1], array_column($report['sources'], 'invalid'));
        self::assertSame([6, 3, 1], array_column($report['sources'], 'comparison_unavailable'));
        self::assertSame(range(2, 11), array_column($report['rows'], 'line'));
        self::assertSame('-0.1000', $report['rows'][8]['feed_quantity']);
        self::assertSame([
            ['duplicate_pair'],
            ['invalid_quantity', 'invalid_status', 'duplicate_pair'],
            ['invalid_quantity'],
            ['invalid_quantity'],
            ['invalid_status'],
            ['invalid_csv'],
            ['invalid_csv'],
            ['line_size_limit'],
            ['missing_source', 'missing_sku'],
            ['invalid_status'],
        ], array_column($report['rows'], 'finding_codes'));
    }

    #[DataProvider('feedErrors')]
    public function testStructuralErrorsStopBeforeInventoryRead(string $input, string $error, ?int $line): void
    {
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::never())->method('read');
        $report = $this->compare($inventory)->execute($input, Csv::ADMIN_ROWS);
        self::assertSame('invalid', $report['status']);
        self::assertSame($error, $report['error']);
        self::assertSame($line, $report['error_line']);
        self::assertSame([], $report['rows']);
        self::assertSame([], $report['sources']);
    }

    public static function feedErrors(): iterable
    {
        yield 'empty' => ['', 'invalid_header', 1];
        yield 'header only' => [Csv::HEADER . "\r\n", 'no_data', null];
        yield 'wrong header' => [strtoupper(Csv::HEADER), 'invalid_header', 1];
        yield 'over admin row limit' => [
            Csv::HEADER . "\n" . str_repeat("depot,SKU,1,1\n", Csv::ADMIN_ROWS + 1),
            'row_limit',
            Csv::ADMIN_ROWS + 2,
        ];
        yield 'byte limit' => [str_repeat('A', Csv::MAX_BYTES + 1), 'input_size_limit', null];
    }

    private function compare(Inventory $inventory): Compare
    {
        $decimal = new Decimal();
        return new Compare(new Csv($decimal), $inventory, $decimal);
    }
}
