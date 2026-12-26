<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\MonitorCommand;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class MonitorCommandTest extends TestCase
{
    public function testListByIdIgnoresPageOrderingButKeepsTheGlobalPolicy(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::never())->method('change');
        $monitor->expects(self::never())->method('view');
        $monitor->expects(self::exactly(2))->method('focus')->with(12, 60)
            ->willReturn(['watch_id' => 12, 'open' => 1, 'items' => [['id' => 12]]] + $this->view(), $this->view());
        $tester = $this->tester($monitor, 2);
        $input = ['--id' => '12', '--strict' => true, '--json' => true];
        self::assertSame(3, $tester->execute($input));
        self::assertSame(12, json_decode($tester->getDisplay(), true)['watch_id']);
        self::assertSame(2, $tester->execute($input));
    }

    public function testScheduleCanBeRequiredIndependentlyOfAlerts(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::exactly(2))->method('view')->willReturn(
            ['schedule' => ['status' => 'paused']] + $this->view(),
            ['schedule' => ['status' => 'ok']] + $this->view()
        );
        $tester = $this->tester($monitor, 2);
        $input = ['--require-schedule' => true, '--json' => true];
        self::assertSame(3, $tester->execute($input));
        self::assertSame(0, $tester->execute($input));
    }

    public function testStrictIncludesSkippedHistoryWithoutDependingOnVisibleItems(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $batch = ['checked' => 20, 'discovered' => 0, 'history_skipped' => 3, 'history_watch_id' => 123];
        $monitor->expects(self::once())->method('change')->with('run', [])
            ->willReturn(['message' => 'Skipped 3 watches.'] + $batch);
        $monitor->expects(self::once())->method('view')->willReturn($this->view());
        $tester = $this->tester($monitor, 2);
        self::assertSame(3, $tester->execute(['action' => 'run', '--strict' => true, '--json' => true]));
        self::assertSame($batch, json_decode($tester->getDisplay(), true)['batch']);
    }

    public function testStrictSignalsUnreadableEvidenceWithNoOpenAlert(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::once())->method('view')->willReturn(
            ['items' => [['id' => 12, 'history_unavailable' => true]]] + $this->view()
        );
        $tester = $this->tester($monitor, 1);
        self::assertSame(3, $tester->execute(['--strict' => true, '--json' => true]));
    }

    public function testDefaultListsMonitorInAdminArea(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::never())->method('change');
        $monitor->expects(self::once())->method('view')->with('', 1)->willReturn($this->view());
        $tester = $this->tester($monitor, 1);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Monitoring enabled | Catalog website disabled', $tester->getDisplay());
        self::assertStringContainsString('Unacknowledged alerts 0', $tester->getDisplay());
    }

    public function testStrictUsesGlobalAlertsWithFilteredJsonPage(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $view = ['open' => 1, 'page' => 2, 'pages' => 3] + $this->view();
        $monitor->expects(self::once())->method('view')->with('resolved', 2)->willReturn($view);
        $tester = $this->tester($monitor, 1);

        $options = ['--page' => '2', '--filter' => 'resolved', '--strict' => true, '--json' => true];
        self::assertSame(3, $tester->execute($options));
        self::assertSame(
            ['schema_version' => 1] + $view,
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)
        );
    }

    #[DataProvider('coverageGaps')]
    public function testStrictFreshnessUsesAllWatchesAndOnlyAppliesWithAnExplicitThreshold(
        int $stale,
        int $neverChecked,
        bool $strict,
        ?string $age,
        int $exit
    ): void {
        $view = ['tracked' => 70, 'page' => 2, 'pages' => 3, 'freshness' => [
            'max_age_minutes' => (int)($age ?? 60), 'stale' => $stale, 'never_checked' => $neverChecked,
            'fresh' => 70 - $stale - $neverChecked, 'oldest_checked_at' => null, 'oldest_age_seconds' => null,
        ]] + $this->view();
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::once())->method('view')->with('resolved', 2, (int)($age ?? 60))->willReturn($view);
        $tester = $this->tester($monitor, 1);
        $options = ['--page' => '2', '--filter' => 'resolved', '--strict' => $strict, '--json' => true];
        if ($age !== null) {
            $options['--max-age'] = $age;
        }

        self::assertSame($exit, $tester->execute($options));
        self::assertSame($view['freshness'], json_decode($tester->getDisplay(), true)['freshness']);
    }

    public static function coverageGaps(): iterable
    {
        yield 'stale outside visible page' => [1, 0, true, '30', 3];
        yield 'unchecked outside visible page' => [0, 1, true, '30', 3];
        yield 'explicit threshold with no gap' => [0, 0, true, '30', Command::SUCCESS];
        yield 'explicit threshold without strict' => [1, 1, false, '30', Command::SUCCESS];
        yield 'strict without explicit threshold' => [1, 1, true, null, Command::SUCCESS];
    }

    #[DataProvider('writeActions')]
    public function testWritesUseActionSpecificParameters(string $action, array $options, array $parameters): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::once())->method('change')->with($action, $parameters)
            ->willReturn(['message' => __('Monitor settings saved.'), 'checked' => 100, 'discovered' => 10]);
        $monitor->expects(self::once())->method('view')->with('', 1)->willReturn($this->view());
        $tester = $this->tester($monitor, 2);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => $action, '--json' => true] + $options));
        $result = json_decode($tester->getDisplay(), true);
        self::assertSame('Monitor settings saved.', $result['message']);
        if ($action === 'run') {
            self::assertSame(['checked' => 100, 'discovered' => 10], $result['batch']);
        }
    }

    public static function writeActions(): iterable
    {
        yield 'watch' => ['watch', ['--sku' => 'Café-商品', '--website' => 'eu', '--qty' => '2.75'],
            ['sku' => 'Café-商品', 'website' => 'eu', 'qty' => '2.75']];
        yield 'watch guest in store' => ['watch',
            ['--sku' => 'TRAIL', '--website' => 'eu', '--store' => 'fr', '--group' => '0'],
            ['sku' => 'TRAIL', 'website' => 'eu', 'qty' => '1', 'store' => 'fr', 'group' => '0']];
        yield 'watch default quantity' => ['watch', ['--sku' => 'TRAIL', '--website' => 'eu'],
            ['sku' => 'TRAIL', 'website' => 'eu', 'qty' => '1']];
        foreach (['remove', 'ack', 'recheck'] as $action) {
            yield $action => [$action, ['--id' => '12'], ['id' => '12']];
        }
        foreach (['pause', 'resume', 'run'] as $action) {
            yield $action => [$action, [], []];
        }
        foreach (['quiet', 'balanced', 'extended'] as $profile) {
            yield 'workload ' . $profile => ['workload', ['--profile' => $profile], ['profile' => $profile]];
        }
        yield 'catalog batch size' => ['catalog', ['--website' => 'eu', '--catalog-limit' => '300'],
            ['website' => 'eu', 'catalog_limit' => '300']];
        yield 'catalog enable' => ['catalog', ['--website' => 'eu'], ['website' => 'eu']];
        yield 'catalog disable' => ['catalog', ['--disable-catalog' => true], ['website' => '']];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidCliInputDoesNotReachMonitor(array $input, string $error): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::never())->method('change');
        $monitor->expects(self::never())->method('view');
        $tester = $this->tester($monitor, 0);

        self::assertSame(Command::INVALID, $tester->execute($input + ['--json' => true]));
        self::assertSame(['schema_version' => 1, 'error' => $error], json_decode($tester->getDisplay(), true));
    }

    public static function invalidInputs(): iterable
    {
        foreach ([['--id' => '0'], ['--id' => '4294967296'], ['--id' => '1', '--filter' => 'clear'],
            ['--id' => '2', '--page' => '2']] as $options) {
            yield [$options, 'Choose one positive watch ID without a page or state filter.'];
        }
        yield 'unknown action' => [['action' => 'delete'], 'Unknown monitor action "delete".'];
        yield 'bare workload' => [['action' => 'workload'], 'Enter a value for --profile.'];
        yield 'unknown profile' => [['action' => 'workload', '--profile' => 'large'],
            'Choose quiet, balanced, or extended for --profile.'];
        yield 'profile on run' => [['action' => 'run', '--profile' => 'quiet'],
            'The --profile option does not apply to run.'];
        yield 'bare catalog action' => [['action' => 'catalog'], 'Enter a value for --website.'];
        yield 'empty catalog website' => [['action' => 'catalog', '--website' => ' '], 'Enter a value for --website.'];
        yield 'ambiguous catalog action' => [['action' => 'catalog', '--website' => 'eu', '--disable-catalog' => true],
            'Choose either --website or --disable-catalog.'];
        yield 'missing entry id' => [['action' => 'ack'], 'Enter a value for --id.'];
        yield 'filter on write action' => [['action' => 'pause', '--filter' => 'open'],
            'The --filter option does not apply to pause.'];
        yield 'invalid page' => [['--page' => '0'], 'Enter a positive page number.'];
        foreach (['0', '60.5', '43201'] as $age) {
            yield 'invalid age ' . $age => [
                ['action' => 'pause', '--max-age' => $age], 'Enter a whole number from 1 to 43200 for --max-age.',
            ];
        }
    }

    public function testValidationErrorFromMonitorUsesInvalidExitCode(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::once())->method('view')->with('bad-filter', 1)
            ->willThrowException(new InputException(__('Choose a monitor state.')));
        $tester = $this->tester($monitor, 1);

        self::assertSame(Command::INVALID, $tester->execute(['--filter' => 'bad-filter']));
        self::assertStringContainsString('Choose a monitor state.', $tester->getDisplay());
    }

    public function testReportsSuccessfulWriteWhenStatusLookupFails(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::once())->method('change')->with('pause', [])
            ->willReturn(['message' => __('Monitoring paused.')]);
        $monitor->expects(self::once())->method('view')->willThrowException(new RuntimeException('Private detail'));
        $tester = $this->tester($monitor, 2);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'pause', '--json' => true]));
        self::assertSame([
            'schema_version' => 1,
            'error' => 'The monitor operation failed. Verify the Magento configuration.',
            'message' => 'Monitoring paused.',
        ], json_decode($tester->getDisplay(), true));
    }

    public function testTextDisplaysEvidenceAndPreservesZeroValues(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $view = ['items' => [[
            'id' => 27,
            'sku' => "TRAIL\x1b",
            'website' => 'eu',
            'qty' => '2',
            'state' => 'open',
            'auto' => true,
            'checked_at' => '2026-12-26 07:00:00',
            'freshness' => 'stale',
            'opened_at' => '2026-12-26 07:00:00',
            'last' => [
                'status' => 'blocked', 'codes' => ['no_linked_item'], 'stock_qty' => 0, 'salable_qty' => 0,
                'reservation_qty' => 0, 'source_qty' => null,
            ],
            'before' => null,
            'changes' => [['field' => 'stock_qty', 'from' => 5, 'to' => 0]],
        ]]] + $this->view();
        $monitor->expects(self::once())->method('view')->willReturn($view);
        $tester = $this->tester($monitor, 1);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringNotContainsString("\x1b", $tester->getDisplay());
        self::assertStringContainsString('#27 [OPEN] TRAIL', $tester->getDisplay());
        self::assertStringContainsString('Findings no_linked_item', $tester->getDisplay());
        self::assertStringContainsString(
            'Stock 0 | Salable 0 | Net reservations 0 | Linked sources -',
            $tester->getDisplay()
        );
        self::assertStringContainsString('stock_qty 5 -> 0', $tester->getDisplay());
        self::assertStringContainsString('Freshness stale', $tester->getDisplay());
    }

    public function testTextShowsIndependentScheduledActivityAndEffectiveCaps(): void
    {
        $monitor = $this->createMock(Monitor::class);
        $view = [
            'capacity' => [
                'minimum_passes' => 10, 'interval_minutes' => 5,
                'minimum_rotation_minutes' => 50, 'within_age_limit' => false,
            ],
            'profile' => 'extended', 'catalog_limit' => 125, 'last_run' => '2026-12-26 12:00:00',
            'last_scheduled' => [
                'history_skipped' => 8, 'history_watch_id' => 123,
                'at' => '2026-12-26 11:55:00', 'profile' => 'quiet', 'elapsed_ms' => 1002,
                'checked' => 4, 'discovered' => 0, 'failed' => 1, 'stop' => 'time_limit',
            ],
        ] + $this->view();
        $monitor->expects(self::once())->method('view')->willReturn($view);
        $tester = $this->tester($monitor, 1);
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $text = $tester->getDisplay();
        self::assertStringContainsString('Workload extended | Batch budget 12 s, up to 100 watch checks and '
            . '125 catalog products', $text);
        self::assertStringContainsString('Last scheduled activity (UTC) 2026-12-26 11:55:00', $text);
        self::assertStringContainsString('Profile quiet | 1002 ms | Checked 4 | Discovered 0 | Failed 1', $text);
        self::assertStringContainsString('Remaining work is deferred.', $text);
        self::assertStringContainsString('Review watch #123', $text);
        self::assertStringContainsString('50 minutes per full rotation', $text);
        self::assertStringContainsString('cannot meet this age target', $text);
    }

    private function tester(Monitor $monitor, int $areaCalls): CommandTester
    {
        $state = $this->createMock(State::class);
        $state->expects(self::exactly($areaCalls))->method('emulateAreaCode')->with(Area::AREA_ADMINHTML)
            ->willReturnCallback(static fn (string $area, callable $callback): array => $callback());

        return new CommandTester(new MonitorCommand($state, $monitor));
    }

    private function view(): array
    {
        return [
            'profile' => 'balanced', 'last_scheduled' => null,
            'enabled' => true, 'catalog' => '', 'cursor' => 0, 'cycles' => 0, 'last_run' => null,
            'total' => 0, 'open' => 0, 'tracked' => 0, 'page' => 1, 'pages' => 1, 'items' => [],
            'freshness' => [
                'max_age_minutes' => 60, 'fresh' => 0, 'stale' => 0, 'never_checked' => 0,
                'oldest_checked_at' => null, 'oldest_age_seconds' => null,
            ],
        ];
    }
}
