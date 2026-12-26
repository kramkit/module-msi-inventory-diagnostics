<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\DiagnoseCommand;
use KramKit\MsiInventoryDiagnostics\Console\TextReport;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnoseFactory;
use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class SupportDiagnoseCommandTest extends TestCase
{
    #[DataProvider('statuses')]
    public function testRedactedImpliesJsonAndPreservesStrictExit(string $status, bool $strict, int $expectedExit): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('PRIVATE-SKU', 'site', '2', 'view', '0')
            ->willReturn([
                'sku' => 'PRIVATE-SKU',
                'schema_version' => 2,
                'requested_qty' => 2,
                'websites' => [['website' => 'site', 'status' => $status, 'stock_id' => 999]],
            ]);
        [$exit, $body] = $this->runCommand($diagnose, ['--redacted' => true, '--strict' => $strict]);

        self::assertSame($expectedExit, $exit);
        self::assertStringNotContainsString('PRIVATE-SKU', $body);
        $report = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['schema_version']);
        self::assertSame(2, $report['requested_qty']);
        self::assertSame($status, $report['websites'][0]['status']);
        self::assertSame('stock-1', $report['websites'][0]['stock']);
    }

    public static function statuses(): iterable
    {
        yield 'pass' => ['pass', true, 0];
        yield 'blocked' => ['blocked', true, 3];
        yield 'review' => ['review', true, 3];
        yield 'unknown' => ['unknown', true, 3];
        yield 'without strict' => ['blocked', false, 0];
    }

    #[DataProvider('failures')]
    public function testRedactedErrorsNeverPrintExceptionDetails(
        \Throwable $exception,
        int $expectedExit,
        string $code
    ): void {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->willThrowException($exception);
        [$exit, $body] = $this->runCommand($diagnose, ['--redacted' => true, '--strict' => true]);

        self::assertSame($expectedExit, $exit);
        self::assertSame(
            ['schema_version' => 1, 'error' => $code],
            json_decode($body, true, flags: JSON_THROW_ON_ERROR)
        );
    }

    public static function failures(): iterable
    {
        yield 'input' => [new InputException(new Phrase('PRIVATE-SKU')), 2, 'invalid_diagnostic_input'];
        yield 'execution' => [new \RuntimeException('PRIVATE-connection'), 1, 'diagnostic_failed'];
    }

    public function testOrdinaryJsonStillUsesTheOriginalReport(): void
    {
        $report = ['sku' => 'PRIVATE-SKU', 'schema_version' => 2, 'websites' => []];
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->willReturn($report);
        [$exit, $body] = $this->runCommand($diagnose, ['--json' => true]);

        self::assertSame(0, $exit);
        self::assertSame($report, json_decode($body, true, flags: JSON_THROW_ON_ERROR));
    }

    private function runCommand(Diagnose $diagnose, array $options): array
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn (string $area, callable $callback): array => $callback());
        $factory = $this->createMock(DiagnoseFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($diagnose);
        $command = new DiagnoseCommand($state, $factory, new TextReport(), new Evidence());
        $output = new BufferedOutput();
        $input = new ArrayInput($options + [
            'sku' => 'PRIVATE-SKU',
            '--website' => 'site',
            '--qty' => '2',
            '--store' => 'view',
            '--group' => '0',
        ]);

        return [$command->run($input, $output), $output->fetch()];
    }
}
