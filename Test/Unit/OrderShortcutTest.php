<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Order\Shortcut;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Block\Adminhtml\Order\View\Tab\Info;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class OrderShortcutTest extends TestCase
{
    public function testForbiddenRoleDoesNotResolveTheNativeOrder(): void
    {
        $shortcut = $this->shortcut(false);
        $shortcut->expects(self::never())->method('getLayout');
        self::assertNull($shortcut->getTraceRequest());
    }

    public function testMissingOrderInfoBlockIsIgnored(): void
    {
        $shortcut = $this->shortcut(true);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn(false);
        $shortcut->expects(self::once())->method('getLayout')->willReturn($layout);
        self::assertNull($shortcut->getTraceRequest());
    }

    #[DataProvider('orderCases')]
    public function testOnlyTheDisplayedOrderAndItsStoreAreSubmitted(
        ?int $entity,
        ?int $store,
        string $increment,
        ?array $expected
    ): void {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getEntityId')->willReturn($entity);
        $order->method('getStoreId')->willReturn($store);
        $order->method('getIncrementId')->willReturn($increment);
        $info = $this->createStub(Info::class);
        $info->method('getOrder')->willReturn($order);
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('getBlock')->with('order_tab_info')->willReturn($info);
        $shortcut = $this->shortcut(true);
        $shortcut->expects(self::once())->method('getLayout')->willReturn($layout);
        self::assertSame($expected, $shortcut->getTraceRequest());
    }

    public static function orderCases(): array
    {
        return [
            'storefront' => [52, 2, '00017-A', ['increment_id' => '00017-A', 'store_id' => 2]],
            'admin store' => [61, 0, '0', ['increment_id' => '0', 'store_id' => 0]],
            'deleted store' => [52, null, '00017-A', null],
            'unsaved' => [null, 2, '00017-A', null],
            'missing number' => [52, 2, ' ', null],
        ];
    }

    private function shortcut(bool $allowed): Shortcut&\PHPUnit\Framework\MockObject\MockObject
    {
        $access = $this->createStub(Access::class);
        $access->method('isAllowed')->willReturn($allowed);
        $shortcut = $this->createPartialMock(Shortcut::class, ['getLayout']);
        (new ReflectionProperty(Shortcut::class, 'access'))->setValue($shortcut, $access);
        return $shortcut;
    }
}
