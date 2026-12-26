<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\ReconcileCommand;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Inventory;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Labels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ReconcileCommandTest extends TestCase
{
    #[DataProvider('exitStatuses')]
    public function testJsonAndExitStatus(string $records, bool $strict, int $exit, string $status): void
    {
        $inventory = $this->createStub(Inventory::class);
        $inventory->method('read')->willReturn([
            'sources' => ['default' => '1'],
            'products' => ['SKU' => true],
            'items' => ['default' => ['SKU' => ['quantity' => '1.0000', 'status' => '1']]],
        ]);

        [$actualExit, $report] = $this->runCommand($inventory, Csv::HEADER . "\n" . $records, $strict);
        self::assertSame($exit, $actualExit);
        self::assertSame($status, $report['status']);
        self::assertSame(1, $report['schema_version']);
        self::assertSame('default', $report['sources'][0]['source_code']);
        self::assertSame('enabled', $report['sources'][0]['source_status']);
    }

    public static function exitStatuses(): iterable
    {
        yield 'matched' => ['default,SKU,1,1', true, 0, 'pass'];
        yield 'different' => ['default,SKU,0,0', false, 0, 'differences'];
        yield 'strict difference' => ['default,SKU,0,0', true, 3, 'differences'];
        yield 'invalid takes precedence' => ["default,SKU,0,0\nbad row", true, 2, 'invalid'];
    }

    public function testDatabaseFailureProducesOnlySafeJson(): void
    {
        $inventory = $this->createStub(Inventory::class);
        $inventory->method('read')->willThrowException(new RuntimeException('Sensitive SQL and input'));
        [$exit, $report] = $this->runCommand($inventory, Csv::HEADER . "\ndefault,SKU,1,1", true);
        self::assertSame(1, $exit);
        self::assertSame([
            'schema_version' => 1,
            'status' => 'error',
            'error' => 'reconciliation_failed',
        ], $report);
    }

    private function runCommand(Inventory $inventory, string $data, bool $strict): array
    {
        $decimal = new Decimal();
        $command = new ReconcileCommand(new Compare(new Csv($decimal), $inventory, $decimal), new Labels());
        $options = ['--json' => true];
        if ($strict) {
            $options['--strict'] = true;
        }
        $input = new ArrayInput($options);
        $stream = fopen('php://memory', 'r+');
        try {
            fwrite($stream, $data);
            rewind($stream);
            $input->setStream($stream);
            $output = new BufferedOutput();
            $exit = $command->run($input, $output);
            return [$exit, json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR)];
        } finally {
            fclose($stream);
        }
    }
}
