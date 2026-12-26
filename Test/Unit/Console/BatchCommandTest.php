<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit\Console;

use KramKit\MsiInventoryDiagnostics\Console\BatchCommand;
use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnoseFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class BatchCommandTest extends TestCase
{
    private const HEADER = "sku,website,qty,store,group\n";

    public function testMixedRecordsKeepOrderDefaultsAndSafeErrors(): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $calls = [];
        $diagnose->expects(self::exactly(3))->method('execute')->willReturnCallback(
            function (...$arguments) use (&$calls): array {
                $calls[] = $arguments;
                return match ($arguments[0]) {
                    'UNKNOWN' => throw new InputException(new Phrase('Sensitive validation detail')),
                    default => $this->report($arguments[0], $arguments[0] === 'LAST' ? 'blocked' : 'pass'),
                };
            }
        );
        $csv = "\xEF\xBB\xBFsku,website,qty,store,group\r\n"
            . '"Café, ""Crème""",eu,2.75,fr,0' . "\r\n"
            . "MISSING,,,,\r\nUNKNOWN,eu,,,\r\nLAST,eu,,,";
        [$exit, $rows] = $this->runBatch($diagnose, $csv, 3, true);

        self::assertSame(2, $exit);
        self::assertSame([
            ['Café, "Crème"', 'eu', '2.75', 'fr', '0', false],
            ['UNKNOWN', 'eu', '1', '', '', false],
            ['LAST', 'eu', '1', '', '', false],
        ], $calls);
        self::assertSame([
            'schema_version' => 1,
            'line' => 2,
            'status' => 'pass',
            'sku' => 'Café, "Crème"',
            'website' => 'eu',
            'store' => 'fr',
            'customer_group_id' => 0,
            'requested_qty' => 2.75,
            'stock_id' => 7,
            'stock_qty' => 5,
            'source_qty' => 0,
            'reservation_qty' => -2,
            'salable_qty' => null,
            'finding_codes' => ['a_test', 'z_test'],
        ], $rows[0]);
        self::assertSame($this->error(3, 'missing_sku_or_website'), $rows[1]);
        self::assertSame($this->error(4, 'invalid_diagnostic_input'), $rows[2]);
        self::assertSame(5, $rows[3]['line']);
        self::assertSame('blocked', $rows[3]['status']);
    }

    public function testExecutionFailureHasPriorityAndLaterRowsStillRun(): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::exactly(3))->method('execute')->willReturnCallback(
            fn (string $sku): array => match ($sku) {
                'FAIL' => throw new RuntimeException('Sensitive execution detail'),
                'NONFINITE' => $this->report($sku, 'review', INF),
                default => $this->report($sku, 'unknown'),
            }
        );
        $csv = self::HEADER . "FAIL,eu,,,\nINVALID,,,,\nNONFINITE,eu,,,\nLAST,eu,,,\n";
        [$exit, $rows] = $this->runBatch($diagnose, $csv, 3, true);

        self::assertSame(1, $exit);
        self::assertSame($this->error(2, 'diagnostic_failed', 'error'), $rows[0]);
        self::assertSame($this->error(3, 'missing_sku_or_website'), $rows[1]);
        self::assertSame($this->error(4, 'diagnostic_failed', 'error'), $rows[2]);
        self::assertSame('unknown', $rows[3]['status']);
    }

    #[DataProvider('diagnosticStatuses')]
    public function testStrictTreatsEveryNonPassingDiagnosisAsExitThree(string $status, bool $strict, int $exit): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->willReturn($this->report('123', $status));
        [$actualExit, $rows] = $this->runBatch($diagnose, self::HEADER . '123,eu,,,', 1, $strict);

        self::assertSame($exit, $actualExit);
        self::assertSame($status, $rows[0]['status']);
        self::assertSame('123', $rows[0]['sku']);
    }

    public static function diagnosticStatuses(): iterable
    {
        yield 'pass' => ['pass', true, 0];
        yield 'review' => ['review', true, 3];
        yield 'blocked' => ['blocked', true, 3];
        yield 'unknown' => ['unknown', true, 3];
        yield 'ordinary mode' => ['blocked', false, 0];
    }

    #[DataProvider('invalidCsv')]
    public function testInvalidCsvNeverRunsDiagnosis(string $csv, int $line, string $error): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');
        [$exit, $rows] = $this->runBatch($diagnose, $csv, 0);

        self::assertSame(2, $exit);
        self::assertSame([$this->error($line, $error)], $rows);
    }

    public static function invalidCsv(): iterable
    {
        yield 'empty input' => ['', 1, 'invalid_header'];
        yield 'incorrect header' => ["sku,website,store,qty,group\nSKU,eu,,,\n", 1, 'invalid_header'];
        yield 'quoted header' => ["\"sku\",website,qty,store,group\n", 1, 'invalid_header'];
        yield 'missing column' => [self::HEADER . 'SKU,eu,,', 2, 'invalid_csv'];
        yield 'extra column' => [self::HEADER . 'SKU,eu,,,,', 2, 'invalid_csv'];
        yield 'blank record' => [self::HEADER . "\n", 2, 'invalid_csv'];
        yield 'invalid UTF-8' => [self::HEADER . "SK\xFF,eu,,,", 2, 'invalid_csv'];
        yield 'control character' => [self::HEADER . "SK\x00,eu,,,", 2, 'invalid_csv'];
        yield 'open quote' => [self::HEADER . '"SKU,eu,,,', 2, 'invalid_csv'];
        yield 'quote in unquoted value' => [self::HEADER . 'SK"U,eu,,,', 2, 'invalid_csv'];
        yield 'data after quote' => [self::HEADER . '"SKU"U,eu,,,', 2, 'invalid_csv'];
        yield 'missing SKU' => [self::HEADER . ',eu,,,', 2, 'missing_sku_or_website'];
    }

    public function testOversizedRecordIsDrainedBeforeTheNextRecord(): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('LAST', 'eu', '1', '', '', false)
            ->willReturn($this->report('LAST', 'pass'));
        $csv = self::HEADER . str_repeat('X', 9000) . ",eu,,,\nLAST,eu,,,\n";
        [$exit, $rows] = $this->runBatch($diagnose, $csv, 1);

        self::assertSame(2, $exit);
        self::assertCount(2, $rows);
        self::assertSame($this->error(2, 'line_size_limit'), $rows[0]);
        self::assertSame('LAST', $rows[1]['sku']);
        self::assertSame(3, $rows[1]['line']);
    }

    public function testRowLimitStopsBeforeAdditionalRows(): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');
        [$exit, $rows] = $this->runBatch($diagnose, self::HEADER . str_repeat(",,,,\n", 1003), 0);

        self::assertSame(2, $exit);
        self::assertCount(1001, $rows);
        self::assertSame($this->error(1001, 'missing_sku_or_website'), $rows[999]);
        self::assertSame($this->error(1002, 'row_limit'), $rows[1000]);
    }

    public function testInputLimitStopsWhileDrainingOneOversizedRecord(): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');
        $csv = self::HEADER . str_repeat('X', 1048576) . ",eu,,,\nLAST,eu,,,\n";
        [$exit, $rows] = $this->runBatch($diagnose, $csv, 0);

        self::assertSame(2, $exit);
        self::assertSame([$this->error(2, 'input_size_limit')], $rows);
    }

    private function runBatch(Diagnose $diagnose, string $csv, int $calls, bool $strict = false): array
    {
        $state = $this->createMock(State::class);
        $state->expects(self::exactly($calls))->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn (string $area, callable $callback): array => $callback());
        $factory = $this->createMock(DiagnoseFactory::class);
        $factory->expects(self::exactly($calls))->method('create')->willReturn($diagnose);
        $command = new BatchCommand($state, $factory, new CsvRows());
        $output = new BufferedOutput();
        $input = new ArrayInput($strict ? ['--strict' => true] : []);
        $stream = fopen('php://memory', 'w+');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $input->setStream($stream);
            $exit = $command->run($input, $output);
        } finally {
            fclose($stream);
        }
        $json = trim($output->fetch());
        $rows = $json === '' ? [] : array_map(
            static fn (string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", $json)
        );
        return [$exit, $rows];
    }

    private function error(int $line, string $code, string $status = 'invalid'): array
    {
        return ['schema_version' => 1, 'line' => $line, 'status' => $status, 'error' => $code];
    }

    private function report(string $sku, string $status, ?float $salable = null): array
    {
        return [
            'sku' => $sku,
            'customer_group_id' => 0,
            'requested_qty' => 2.75,
            'websites' => [[
                'website' => 'eu',
                'store' => 'fr',
                'status' => $status,
                'stock_id' => 7,
                'stock_qty' => 5.0,
                'source_qty' => 0.0,
                'reservation_qty' => -2.0,
                'salable_qty' => $salable,
                'findings' => [['code' => 'z_test', 'message' => 'Internal detail'], ['code' => 'a_test']],
            ]],
        ];
    }
}
