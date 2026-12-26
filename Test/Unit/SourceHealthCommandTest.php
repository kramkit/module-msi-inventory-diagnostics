<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\SourceHealthCommand;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Labels;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

class SourceHealthCommandTest extends TestCase
{
    /**
     * Provide results with and without enforcement.
     */
    public static function strictCases(): iterable
    {
        yield ['review', false, 0];
        yield ['review', true, 3];
        yield ['pass', true, 0];
        yield ['not_applicable', true, 0];
    }

    /**
     * JSON remains complete when a review finding triggers a nonzero exit code.
     *
     * @param string $status
     * @param bool $strict
     * @param int $exitCode
     */
    #[DataProvider('strictCases')]
    public function testReturnsJsonForEveryStrictOutcome(string $status, bool $strict, int $exitCode): void
    {
        $result = ['schema_version' => 1, 'sku' => 'A<&', 'status' => $status];
        $tester = $this->tester($result);
        self::assertSame($exitCode, $tester->execute([
            '--sku' => 'A<&', '--website' => 'base', '--store' => 'outlet', '--json' => true, '--strict' => $strict,
        ]));
        self::assertSame($result, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * An invalid SKU and a failed read have distinct statuses and exit codes.
     */
    public function testReportsInvalidAndSanitizesReadFailures(): void
    {
        $options = ['--sku' => 'A<&', '--website' => 'base', '--store' => 'outlet', '--json' => true];
        $invalid = $this->tester(new InputException(__('Invalid SKU.')));
        self::assertSame(2, $invalid->execute($options));
        self::assertSame('invalid', json_decode($invalid->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);

        $error = $this->tester(new \RuntimeException('Sensitive connection details'));
        self::assertSame(1, $error->execute($options));
        self::assertSame('error', json_decode($error->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertStringNotContainsString('Sensitive', $error->getDisplay());
    }

    /**
     * Run the report in the intended application area with unmodified identifiers.
     *
     * @param array|Throwable $result
     */
    private function tester(array|Throwable $result): CommandTester
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn (string $area, callable $callback): array => $callback());
        $report = $this->createMock(Report::class);
        $execution = $report->expects(self::once())->method('execute')->with('A<&', 'base', 'outlet');
        if ($result instanceof Throwable) {
            $execution->willThrowException($result);
        } else {
            $execution->willReturn($result);
        }
        return new CommandTester(new SourceHealthCommand($state, $report, new Labels()));
    }
}
