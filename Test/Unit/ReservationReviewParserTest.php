<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\RawReport;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReservationReviewParserTest extends TestCase
{
    public function testNativeRawFormattingAndExactIdentifiers(): void
    {
        $input = "000042:Échantillon:0.250100:1\r\n\r\n42:002 :-3,125000:4294967295\r\n";
        $rows = (new RawReport())->parse($input);

        self::assertSame([
            'status' => 'pending',
            'increment_id' => '000042',
            'sku' => 'Échantillon',
            'stock_id' => 1,
            'reported_units' => 250100,
            'line' => 1,
        ], $rows[0]);
        self::assertSame([
            'status' => 'pending',
            'increment_id' => '42',
            'sku' => '002 ',
            'stock_id' => 4294967295,
            'reported_units' => -3125000,
            'line' => 3,
        ], $rows[2]);
    }

    public function testDuplicateAndConflictingGroupsDoNotCollapseDifferentIdentifiers(): void
    {
        $input = "0002:SKU:+1.000000:1\n0002:SKU:1,000000:1\n0002:SKU:2.000000:2\n"
            . "0002:SKU:-2.000000:2\n2:SKU:1.000000:1\n0002:Sku:1.000000:1";

        self::assertSame(
            ['duplicate', 'duplicate', 'conflicting', 'conflicting', 'pending', 'pending'],
            array_column((new RawReport())->parse($input), 'status')
        );
    }

    public function testOnlyExactOppositesOnDistinctUnambiguousStocksAreLinked(): void
    {
        $input = "007:Z:+0.123456:1\n007:Z:-0,123456:2\n007:Z:-0.123456:3\n007:Z:0.123455:4\n"
            . "007:z:0.123456:5\n7:Z:0.123456:6\n007:Z:-0.123456:7\n007:Z:-0.123456:7\n"
            . "007:Z:0.123456:8\n007:Z:-0.123456:8";
        $rows = (new RawReport())->parse($input);

        self::assertSame([[2, 3], [1], [1]], array_column($rows, 'opposite_stocks'));
        self::assertSame('pending', $rows[0]['status']);
    }

    public function testZeroAtRawPrecisionDoesNotEnterComparison(): void
    {
        $rows = (new RawReport())->parse("0002:SKU:-0.000000:1\n0002:SKU:+0.000000:2");
        self::assertSame(['zero_reported', 'zero_reported'], array_column($rows, 'status'));
        self::assertSame([0, 0], array_column($rows, 'reported_units'));
    }

    #[DataProvider('invalidLines')]
    public function testInvalidOrAmbiguousLineKeepsOnlyItsNumber(string $input, string $status): void
    {
        self::assertSame([['status' => $status, 'line' => 1]], (new RawReport())->parse($input));
    }

    public static function invalidLines(): array
    {
        return [
            ['00042:SKU:Part:-1.000000:1', 'ambiguous_line'],
            ['EU:00042:SKU:1.000000:1', 'ambiguous_line'],
            ['No order inconsistencies were found', 'invalid'],
            ['42::1.000000:1', 'invalid'],
            ['42:SKU:1.0:1', 'invalid'],
            ['42:SKU:01.000000:1', 'invalid'],
            ['42:SKU:1e-04:1', 'invalid'],
            ['42:SKU:1.000000:0', 'invalid'],
            ['42:SKU:1.000000:01', 'invalid'],
            ['42:SKU:1.000000:4294967296', 'invalid'],
            ["42:\xFF:1.000000:1", 'invalid'],
            ["42:SKU\t:1.000000:1", 'invalid'],
            [str_repeat('É', 51) . ':SKU:1.000000:1', 'invalid'],
            ['42:' . str_repeat('茶', 65) . ':1.000000:1', 'invalid'],
        ];
    }

    #[DataProvider('overLimitPastes')]
    public function testRequestBounds(string $input, string $error): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage($error);
        (new RawReport())->parse($input);
    }

    public static function overLimitPastes(): array
    {
        $orders = array_map(static fn (int $index): string => "ORD-$index:SKU:1.000000:1", range(1, 11));
        return [
            [str_repeat('a', RawReport::MAX_BYTES + 1), 'Paste at most 65536 bytes'],
            [str_repeat("42:SKU:1.000000:1\n", RawReport::MAX_LINES + 1), 'Paste at most 100 lines'],
            [implode("\n", $orders), 'Review at most 10 distinct order numbers'],
            ["\r\n\n", 'Paste at least one raw discrepancy line'],
        ];
    }
}
