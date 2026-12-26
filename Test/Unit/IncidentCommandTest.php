<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\IncidentsCommand;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class IncidentCommandTest extends TestCase
{
    public function testStrictReturnsVersionedJsonAndUsesMatchingOpenRequests(): void
    {
        $data = [
            'schema_version' => 1,
            'summary' => ['states' => ['open' => 1, 'acknowledged' => 1, 'recovering' => 1, 'verifying' => 1]],
            'groups' => [],
        ];
        $reader = $this->createMock(Report::class);
        $reader->expects(self::once())->method('view')->with('ca', 'not_salable')->willReturn($data);
        $tester = new CommandTester(new IncidentsCommand($reader, new Signals()));
        self::assertSame(3, $tester->execute([
            '--website' => 'ca', '--signal' => 'not_salable', '--strict' => true, '--json' => true,
        ], ['capture_stderr_separately' => true]));
        self::assertSame($data, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testStrictAllowsAcknowledgedAndRecoveringRequests(): void
    {
        $reader = $this->createMock(Report::class);
        $reader->expects(self::once())->method('view')->with('', '')->willReturn([
            'schema_version' => 1,
            'summary' => ['states' => ['open' => 0, 'acknowledged' => 1, 'recovering' => 1, 'verifying' => 1]],
        ]);
        $tester = new CommandTester(new IncidentsCommand($reader, new Signals()));
        self::assertSame(Command::SUCCESS, $tester->execute(['--strict' => true, '--json' => true]));
    }

    public function testFailedReadReturnsErrorWithoutAnEmptySuccessReport(): void
    {
        $reader = $this->createMock(Report::class);
        $reader->expects(self::once())->method('view')
            ->willThrowException(new LocalizedException(__('Incomplete snapshot')));
        $tester = new CommandTester(new IncidentsCommand($reader, new Signals()));
        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true, '--json' => true]));
        self::assertSame(
            ['schema_version' => 1, 'error' => 'Incomplete snapshot'],
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)
        );
    }
}
