<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Plugin\Adminhtml\ReportCapacity;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ReportCapacityTest extends TestCase
{
    public function testSaturationNeverRunsAReportOrUnlocksAnotherSession(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $slots = [];
        $locks->expects(self::exactly(2))->method('lock')->willReturnCallback(
            static function (string $name, int $timeout) use (&$slots): bool {
                self::assertSame(0, $timeout);
                self::assertNotContains($name, $slots);
                self::assertNotSame('kramkit_msi_monitor', $name);
                $slots[] = $name;
                return false;
            }
        );
        $locks->expects(self::never())->method('unlock');
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('Two inventory reports');
        (new ReportCapacity($locks))->aroundExecute(new stdClass(), static fn () => self::fail('Ran a busy report.'));
    }

    public function testOpenSlotPreservesArgumentsAndResult(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_msi_report_1', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_msi_report_1')->willReturn(true);
        $actual = (new ReportCapacity($locks))->aroundExecute(
            new stdClass(), static fn ($sku, $qty) => [$sku, $qty], 'Café', 3
        );
        self::assertSame(['Café', 3], $actual);
    }

    public function testExceptionReleasesOnlyTheAcquiredSlot(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly(2))->method('lock')->with(self::isString(), 0)->willReturn(false, true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_msi_report_2')->willReturn(true);
        $this->expectException(RuntimeException::class);
        (new ReportCapacity($locks))->aroundExecute(new stdClass(), static fn () => throw new RuntimeException());
    }
}
