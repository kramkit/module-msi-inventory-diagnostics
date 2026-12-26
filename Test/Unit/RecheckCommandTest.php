<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\RecheckCommand;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RecheckCommandTest extends TestCase
{
    public function testPreviewPassesExactFiltersAndIdsWithoutApplying(): void
    {
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::once())->method('preview')->with('stock:4:::signal', 'base', 'signal', ['5', '2'])
            ->willReturn(['report' => ['schema_version' => 1, 'status' => 'preview', 'watch_ids' => [2, 5]]]);
        $selection->expects(self::never())->method('apply');
        $tester = $this->tester($selection);

        self::assertSame(Command::SUCCESS, $tester->execute([
            '--group' => 'stock:4:::signal',
            '--website' => 'base',
            '--signal' => 'signal',
            '--watch-id' => ['5', '2'],
            '--json' => true,
        ]));
        self::assertSame(
            ['schema_version' => 1, 'status' => 'preview', 'watch_ids' => [2, 5]],
            json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR)
        );
    }

    public function testApplyReportsPartialFailureInJsonAndExitCode(): void
    {
        $result = [
            'schema_version' => 1,
            'status' => 'partial',
            'results' => [
                ['watch_id' => 5, 'status' => 'probe_failed', 'before_state' => 'open', 'after_state' => 'open'],
            ],
        ];
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::never())->method('preview');
        $selection->expects(self::once())->method('apply')
            ->with('stock:4:::signal', '', '', ['5'])->willReturn($result);
        $tester = $this->tester($selection);

        self::assertSame(Command::FAILURE, $tester->execute([
            '--group' => 'stock:4:::signal',
            '--watch-id' => ['5'],
            '--apply' => true,
            '--json' => true,
        ]));
        self::assertSame($result, json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR));
    }

    public function testMissingGroupProducesVersionedErrorWithoutApply(): void
    {
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::once())->method('preview')->with('', '', '', [])
            ->willThrowException(new InputException(__('Choose an exact incident group ID.')));
        $selection->expects(self::never())->method('apply');
        $tester = $this->tester($selection);

        self::assertSame(Command::INVALID, $tester->execute(['--json' => true]));
        self::assertSame(
            ['schema_version' => 1, 'error' => 'Choose an exact incident group ID.'],
            json_decode($tester->getDisplay(), true, 8, JSON_THROW_ON_ERROR)
        );
    }

    public function testTextApplyShowsBeforeAndAfterState(): void
    {
        $result = [
            'status' => 'applied',
            'group_id' => 'stock:4:::signal',
            'watch_ids' => [5],
            'member_watch_ids' => [5],
            'requests' => [[
                'watch_id' => 5, 'sku' => 'sample', 'website' => 'base', 'store' => '', 'customer_group_id' => 0,
                'requested_qty' => '2.5000', 'state' => 'open',
            ]],
            'results' => [
                ['watch_id' => 5, 'status' => 'recorded', 'before_state' => 'open', 'after_state' => 'recovering'],
            ],
        ];
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::once())->method('apply')->willReturn($result);
        $tester = $this->tester($selection);

        self::assertSame(Command::SUCCESS, $tester->execute(['--group' => 'stock:4:::signal', '--apply' => true]));
        self::assertStringContainsString('recorded | open → recovering', $tester->getDisplay());
    }

    /**
     * @param Selection $selection
     * @return CommandTester
     */
    private function tester(Selection $selection): CommandTester
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')->with(Area::AREA_ADMINHTML, self::isCallable())
            ->willReturnCallback(static fn (string $area, callable $operation): array => $operation());
        return new CommandTester(new RecheckCommand($selection, $state));
    }
}
