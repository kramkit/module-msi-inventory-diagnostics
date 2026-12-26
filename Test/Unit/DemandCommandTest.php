<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Demand\Dashboard;
use KramKit\MsiInventoryDiagnostics\Console\DemandCommand;
use KramKit\MsiInventoryDiagnostics\Model\Demand\Report;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

class DemandCommandTest extends TestCase
{
    public function testJsonPreservesScopeVolumeAndNonAsciiSku(): void
    {
        $payload = [
            'schema_version' => 1,
            'status' => 'complete',
            'scope' => ['qty' => '1', 'store' => null, 'customer_group_id' => 0],
            'items' => [
                ['sku' => 'ÉU-0001', 'order_count' => 3, 'ordered_qty' => '4.5000', 'watched' => false],
            ],
        ];
        $report = $this->createMock(Report::class);
        $report->expects(self::once())->method('execute')->with('base', '7', '20')->willReturn($payload);
        $command = new CommandTester(new DemandCommand($report));

        $exitCode = $command->execute(['--website' => 'base', '--days' => '7', '--limit' => '20', '--json' => true]);
        self::assertSame(0, $exitCode);
        self::assertSame($payload, json_decode($command->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testJsonSeparatesInvalidInputFromReadFailureAndSuppressesDatabaseDetails(): void
    {
        $report = $this->createStub(Report::class);
        $report->method('execute')->willThrowException(
            new InputException(__('Select a valid storefront website code.'))
        );
        $invalid = new CommandTester(new DemandCommand($report));
        self::assertSame(2, $invalid->execute(['--json' => true]));
        self::assertStringContainsString('Select a valid storefront website code.', $invalid->getDisplay());

        $broken = $this->createStub(Report::class);
        $broken->method('execute')->willThrowException(new RuntimeException('private database credentials'));
        $failed = new CommandTester(new DemandCommand($broken));
        self::assertSame(1, $failed->execute(['--website' => 'base', '--json' => true]));
        self::assertSame([
            'schema_version' => 1,
            'status' => 'error',
            'error' => 'Inventory demand could not be read. Verify the Magento configuration.',
        ], json_decode($failed->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testWatchlistHandoffKeepsExactCsvFields(): void
    {
        $block = (new ReflectionClass(Dashboard::class))->newInstanceWithoutConstructor();
        $sku = '  01, "ÉU" \\ ';
        $row = $block->getPreviewRow($sku, 'base');
        self::assertSame([$sku, 'base', '1', '', '0'], str_getcsv($row, ',', '"', ''));
    }
}
