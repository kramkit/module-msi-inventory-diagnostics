<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\FulfillmentCommand;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Check;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\CheckFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class FulfillmentCommandTest extends TestCase
{
    public static function modeCases(): iterable
    {
        yield 'informational' => ['blocked', 'shortage', 0, [], 0];
        yield 'sales rejected' => ['blocked', 'single_source', 0, ['--strict' => true], 3];
        yield 'unknown' => ['unknown', 'unknown', 0, ['--strict' => true], 3];
        yield 'physical warning' => ['accepted', 'single_source', 0, ['--strict' => true], 3];
        yield 'split' => ['accepted', 'split_required', 2, ['--strict' => true], 0];
        yield 'no split' => ['accepted', 'split_required', 2, ['--require-single-source' => true], 3];
        yield 'common' => ['accepted', 'single_source', 1, ['--require-single-source' => true], 0];
        yield 'virtual' => ['accepted', 'no_physical_lines', 0, ['--strict' => true], 0];
        yield 'virtual only' => ['accepted', 'no_physical_lines', 0, ['--require-single-source' => true], 3];
    }

    #[DataProvider('modeCases')]
    public function testReturnsCompleteJsonEvenWhenTheRequestedPolicyFails(
        string $sales,
        string $physical,
        int $count,
        array $options,
        int $exit
    ): void {
        $report = [
            'physical' => ['status' => $physical], 'sales_status' => $sales,
            'allocation' => $count === 0 ? null : ['source_count' => $count],
        ];
        $tester = $this->tester($report);
        self::assertSame($exit, $tester->execute($options + ['--website' => 'base', '--json' => true]));
        self::assertSame($report, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTextOutputShowsPhysicalAssignmentAndDoesNotInterpretFormatTags(): void
    {
        $tester = $this->tester([
            'website' => 'base', 'physical' => ['status' => 'single_source', 'common_sources' => ['A']],
            'sales_status' => 'accepted', 'lines' => [],
            'allocation' => [
                'source_count' => 1, 'method' => 'single_source',
                'lines' => [['sku' => '<info>Blue</info>', 'assignments' => [['source' => 'A', 'qty' => '2']]]],
            ],
        ]);
        self::assertSame(0, $tester->execute(['--website' => 'base']));
        self::assertStringContainsString('Illustrative only.', $tester->getDisplay());
        self::assertStringContainsString('2 × <info>Blue</info> from A', $tester->getDisplay());
    }

    public static function outagePolicyCases(): iterable
    {
        yield 'shortage informational' => ['shortage', 0, [], 0];
        yield 'shortage strict' => ['shortage', 0, ['--strict' => true], 3];
        yield 'split strict' => ['split_required', 2, ['--strict' => true], 0];
        yield 'split one-source' => ['split_required', 2, ['--require-single-source' => true], 3];
        yield 'fallback one-source' => ['single_source', 1, ['--require-single-source' => true], 0];
    }

    public function testTextOutputListsOutageShortageSeparatelyFromLiveSales(): void
    {
        $tester = $this->tester([
            'website' => 'base',
            'physical' => ['status' => 'single_source', 'common_sources' => ['hub']],
            'sales_status' => 'accepted',
            'lines' => [],
            'allocation' => null,
            'outage' => [
                'excluded_source' => 'hub',
                'physical' => ['status' => 'shortage', 'common_sources' => []],
                'lost_common_sources' => ['hub'],
                'short_lines' => [['sku' => 'Blue', 'shortage_qty' => '0.1']],
                'allocation' => null,
            ],
        ], 'hub');
        self::assertSame(0, $tester->execute(['--website' => 'base', '--exclude-source' => 'hub']));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Physical coverage single_source | Magento sales accepted', $display);
        self::assertStringContainsString('Outage rehearsal with hub offline | Physical coverage shortage', $display);
        self::assertStringContainsString('Magento sales checks reflect live conditions only.', $display);
        self::assertStringContainsString('Lost common sources hub', $display);
        self::assertStringContainsString('Blue | Short by 0.1', $display);
    }

    #[DataProvider('outagePolicyCases')]
    public function testOutagePolicyPreservesBothJsonSnapshots(
        string $physical,
        int $count,
        array $options,
        int $exit
    ): void {
        $report = [
            'physical' => ['status' => 'single_source'],
            'sales_status' => 'accepted',
            'allocation' => ['source_count' => 1],
            'outage' => [
                'excluded_source' => '0',
                'physical' => ['status' => $physical],
                'allocation' => $count === 0 ? null : ['source_count' => $count],
            ],
        ];
        $tester = $this->tester($report, '0');
        self::assertSame($exit, $tester->execute($options + [
            '--website' => 'base',
            '--exclude-source' => ['0'],
            '--json' => true,
        ]));
        self::assertSame($report, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testRejectsMissingAndRepeatedExclusionValuesBeforeReadingInventory(): void
    {
        $state = $this->createMock(State::class);
        $state->expects(self::never())->method('emulateAreaCode');
        $tester = new CommandTester(new FulfillmentCommand($state, $this->createStub(CheckFactory::class)));
        foreach ([[''], ['A', 'B']] as $values) {
            self::assertSame(2, $tester->execute([
                '--website' => 'base',
                '--exclude-source' => $values,
                '--json' => true,
            ]));
            self::assertSame('invalid', json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        }
    }

    private function tester(array $report, ?string $excluded = null): CommandTester
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn (string $area, callable $callback): array => $callback());
        $checks = $this->createMock(Check::class);
        $checks->expects(self::once())->method('execute')
            ->with(self::anything(), 'base', '', '', $excluded)->willReturn($report);
        $factory = $this->createStub(CheckFactory::class);
        $factory->method('create')->willReturn($checks);
        $tester = new CommandTester(new FulfillmentCommand($state, $factory));
        $tester->setInputs(['Blue,2']);
        return $tester;
    }
}
