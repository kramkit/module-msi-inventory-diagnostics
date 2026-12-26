<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\LoadGuard;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoadGuardTest extends TestCase
{
    public static function inputs(): iterable
    {
        yield 'absent' => [null, false, null, null];
        yield 'blank' => ['', false, null, null];
        yield 'disabled' => ['0', false, null, null];
        yield 'invalid' => ['-3', false, null, 'load_unavailable'];
        yield 'out of range' => ['100000', false, null, 'load_unavailable'];
        yield 'below limit' => ['8', true, 7.99, null];
        yield 'at limit' => ['8', true, 8.0, 'host_busy'];
        yield 'above limit' => ['8', true, 12.0, 'host_busy'];
        yield 'no OS signal' => ['8', true, null, 'load_unavailable'];
        yield 'negative' => ['8', true, -1.0, 'load_unavailable'];
        yield 'not finite' => ['8', true, NAN, 'load_unavailable'];
    }

    #[DataProvider('inputs')]
    public function testSamplingIsOptInAndBounded(?string $limit, bool $read, ?float $load, ?string $stop): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('cataloginventory/kramkit_msi_monitor/max_load')->willReturn($limit);
        $guard = $this->getMockBuilder(LoadGuard::class)->setConstructorArgs([$config])
            ->onlyMethods(['oneMinuteAverage'])->getMock();
        $guard->expects($read ? self::once() : self::never())->method('oneMinuteAverage')->willReturn($load);
        self::assertSame($stop, $guard->stopReason());
    }
}
