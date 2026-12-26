<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Comparison\Report;
use KramKit\MsiInventoryDiagnostics\Model\Demand\Access;
use KramKit\MsiInventoryDiagnostics\Plugin\Adminhtml\DemandMenu;
use Magento\Backend\Model\Menu\Item;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class OperatorAccessTest extends TestCase
{
    public static function roles(): iterable
    {
        yield 'monitor only' => [true, false, true, false];
        yield 'orders only' => [false, true, true, false];
        yield 'both permissions' => [true, true, true, true];
        yield 'menu denied upstream' => [true, true, false, false];
    }

    #[DataProvider('roles')]
    public function testDemandMenuRequiresBothGrantsAndPreservesOtherRestrictions(
        bool $monitor,
        bool $orders,
        bool $visible,
        bool $expected
    ): void {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(static fn ($key) => match ($key) {
            Access::RESOURCE => $monitor,
            'Magento_Sales::actions_view' => $orders,
            default => false,
        });
        $menu = new DemandMenu(new Access($auth));
        $item = $this->createStub(Item::class);
        $item->method('getId')->willReturn(Access::MENU_ID, 'unrelated');
        self::assertSame($expected, $menu->afterIsAllowed($item, $visible));
        if ($visible) {
            self::assertTrue($menu->afterIsAllowed($item, true));
        }
    }

    public function testPreviewTransfersOnlyWorseRequestsWithQuotedFieldsAndOriginalScope(): void
    {
        $block = $this->comparison(true);
        $rows = $block->watchRequests();
        self::assertSame(
            "sku,website,qty,store,group\n" . '"Café, ""L""","eu","1.2500","retail","0"',
            $rows
        );
    }

    public function testNoHandoffForReadersWithoutMonitorPermission(): void
    {
        self::assertSame('', $this->comparison(false)->watchRequests());
    }

    private function comparison(bool $allowed): Report
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(static fn ($key) => $allowed && $key === Access::RESOURCE);
        $block = (new ReflectionClass(Report::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Report::class, '_authorization'))->setValue($block, $auth);
        $block->setData('report', ['items' => [
            ['verdict' => 'regressed', 'sku' => 'Café, "L"', 'website' => 'eu', 'qty' => '1.2500',
                'store' => 'retail', 'group' => '0'],
            ['verdict' => 'improved'],
            ['verdict' => 'incomplete'],
            ['verdict' => 'unchanged'],
            ['verdict' => 'changed'],
        ]]);
        return $block;
    }
}
