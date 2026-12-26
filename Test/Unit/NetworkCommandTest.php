<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\NetworkCommand;
use KramKit\MsiInventoryDiagnostics\Model\Network\Presentation;
use KramKit\MsiInventoryDiagnostics\Model\Network\Report;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class NetworkCommandTest extends TestCase
{
    public function testVersionedJsonAndStrictCodes(): void
    {
        $complete = $this->command('complete', ['critical' => 1, 'warning' => 0]);
        self::assertSame(0, $complete->execute(['--json' => true]));
        self::assertSame(1, json_decode($complete->getDisplay(), true)['schema_version']);
        self::assertSame(3, $complete->execute(['--json' => true, '--strict' => true]));

        $expected = $this->command('complete', ['critical' => 0, 'warning' => 0]);
        self::assertSame(0, $expected->execute(['--json' => true, '--strict' => true]));

        $incomplete = $this->command('read_failed', null);
        self::assertSame(1, $incomplete->execute(['--json' => true]));
        self::assertSame(1, $incomplete->execute(['--json' => true, '--strict' => true]));
        self::assertNull(json_decode($incomplete->getDisplay(), true)['summary']);
    }

    public function testTextDescribesTheLimitAndWithholdsTopology(): void
    {
        $command = $this->command('limit_exceeded', null);
        self::assertSame(1, $command->execute(['--strict' => true]));
        self::assertStringContainsString('Stock-to-source links (limit 4096)', $command->getDisplay());
        self::assertStringNotContainsString('0 websites', $command->getDisplay());
    }

    /**
     * Build a CLI tester using a controlled report response.
     *
     * @param string $status
     * @param array|null $summary
     */
    private function command(string $status, ?array $summary): CommandTester
    {
        $report = $this->createStub(Report::class);
        $report->method('execute')->willReturn([
            'schema_version' => 1,
            'status' => $status,
            'summary' => $summary,
            'limits' => ['source_links' => 4096],
            'limited_datasets' => $status === 'limit_exceeded' ? ['source_links'] : [],
        ]);
        return new CommandTester(new NetworkCommand($report, new Presentation()));
    }
}
