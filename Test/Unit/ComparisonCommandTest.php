<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\CompareCommand;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Baseline;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ComparisonCommandTest extends TestCase
{
    public static function policies(): iterable
    {
        yield 'informational' => ['regressed', [], 0];
        yield 'regressed' => ['regressed', ['--strict' => true], 3];
        yield 'recovered' => ['improved', ['--strict' => true], 0];
        yield 'existing issue' => ['unchanged', ['--strict' => true], 0];
        yield 'changed' => ['changed', ['--strict' => true], 0];
        yield 'any change' => ['improved', ['--fail-on-change' => true], 3];
        yield 'unavailable' => ['incomplete', [], 1];
        yield 'missing takes priority' => ['incomplete', ['--strict' => true, '--fail-on-change' => true], 1];
    }

    #[DataProvider('policies')]
    public function testExitPoliciesRetainTheFullReport(string $result, array $options, int $expected): void
    {
        $counts = array_fill_keys(['improved', 'regressed', 'incomplete', 'changed', 'unchanged'], 0);
        $counts[$result]++;
        $report = ['totals' => $counts, 'items' => [['verdict' => $result]]];
        $compare = $this->createMock(Compare::class);
        $compare->expects(self::once())->method('execute')->with("{}\n", Baseline::CLI_ROWS)->willReturn($report);
        $tester = $this->tester($compare);
        self::assertSame($expected, $tester->execute(['--json' => true] + $options));
        self::assertSame($report, json_decode($tester->getDisplay(), true));
    }

    public function testCaptureWritesOnlyThePortableDocument(): void
    {
        $compare = $this->createMock(Compare::class);
        $compare->expects(self::never())->method('execute');
        $compare->expects(self::once())->method('capture')->with("{}\n", Baseline::CLI_ROWS)
            ->willReturn('{"requests":[{"sku":"<info>×</info>"}]}');
        $tester = $this->tester($compare);
        self::assertSame(0, $tester->execute(['--capture' => true]));
        self::assertSame('{"requests":[{"sku":"<info>×</info>"}]}', trim($tester->getDisplay()));
    }

    public function testRejectsAmbiguousCapturePolicyBeforeReadingMagento(): void
    {
        $compare = $this->createMock(Compare::class);
        $compare->expects(self::never())->method('capture');
        $compare->expects(self::never())->method('execute');
        $tester = $this->tester($compare);
        self::assertSame(2, $tester->execute(['--capture' => true, '--strict' => true]));
        self::assertSame('invalid_input', json_decode($tester->getDisplay(), true)['error']);
    }

    public function testInvalidInputAndServiceFailureHaveDifferentCodes(): void
    {
        foreach ([1 => new \RuntimeException('private database message'), 2 => new InputException(__('Invalid'))] as $exit => $error) {
            $compare = $this->createStub(Compare::class);
            $compare->method('execute')->willThrowException($error);
            $tester = $this->tester($compare);
            self::assertSame($exit, $tester->execute(['--json' => true]));
            self::assertStringNotContainsString('private', $tester->getDisplay());
            self::assertArrayHasKey('error', json_decode($tester->getDisplay(), true));
        }
    }

    private function tester(Compare $compare): CommandTester
    {
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(static function (string $area, callable $callback) {
            self::assertSame(Area::AREA_ADMINHTML, $area);
            return $callback();
        });
        $tester = new CommandTester(new CompareCommand($state, $compare));
        $tester->setInputs(['{}']);
        return $tester;
    }
}
