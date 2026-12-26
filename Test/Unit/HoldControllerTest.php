<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Hold\Listing;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Hold\Index;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Access;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access as OrderAccess;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

class HoldControllerTest extends TestCase
{
    private const KEY = 'sessionFormKey';
    private const SKU = 'ÄLP-40';
    private const WEBSITE = 'eu';

    /**
     * @var Http&MockObject
     */
    private Http $request;
    /**
     * @var Investigate&MockObject
     */
    private Investigate $investigate;
    /** @var Listing */
    private Listing $block;

    #[DataProvider('missingPermission')]
    public function testEachPermissionIsRequiredForTheHoldingOrdersReport(string $resource): void
    {
        $access = $this->access($resource);
        self::assertFalse($access->isAllowed());
        $this->expectException(AuthorizationException::class);
        $access->assertAllowed();
    }

    public static function missingPermission(): array
    {
        return [
            ['KramKit_MsiInventoryDiagnostics::view'],
            ['KramKit_MsiInventoryDiagnostics::orders'],
            ['Magento_Sales::actions_view'],
        ];
    }

    public function testGetCannotReadParametersOrExecuteLookup(): void
    {
        $controller = $this->controller($this->access());
        self::assertInstanceOf(HttpPostActionInterface::class, $controller);
        $this->request->expects(self::once())->method('isPost')->willReturn(false);
        $this->request->expects(self::never())->method('getPostValue');
        $this->investigate->expects(self::never())->method('execute');

        $controller->execute();
    }

    public function testMissingPermissionGuardsTheControllerEntryPoint(): void
    {
        $controller = $this->controller($this->access('Magento_Sales::actions_view'));
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::never())->method('getPostValue');
        $this->investigate->expects(self::never())->method('execute');

        $controller->execute();
    }

    #[DataProvider('invalidFormKeys')]
    public function testPostRequiresTheActualBodyFormKeyBeforeReadingSku(mixed $value): void
    {
        $controller = $this->controller($this->access());
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn($value);
        $this->request->expects(self::never())->method('getParam');
        $this->investigate->expects(self::never())->method('execute');

        $controller->execute();

        self::assertSame('Invalid Form Key. Please refresh the page.', $this->block->getData('error'));
    }

    public static function invalidFormKeys(): array
    {
        return [[null], ['wrong'], [[self::KEY]]];
    }

    public function testValidPostPreservesSkuAndWebsite(): void
    {
        $controller = $this->controller($this->access());
        $post = ['form_key' => self::KEY, 'sku' => self::SKU, 'website' => self::WEBSITE];
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::exactly(3))->method('getPostValue')->willReturnCallback(
            static fn (string $key, mixed $fallback = null): mixed => $post[$key] ?? $fallback
        );
        $this->request->expects(self::never())->method('getParam');
        $report = ['sku' => self::SKU];
        $this->investigate->expects(self::once())->method('execute')
            ->with(self::SKU, self::WEBSITE)->willReturn($report);

        $controller->execute();

        self::assertSame($report, $this->block->getData('report'));
    }

    private function controller(Access $access): Index
    {
        $this->request = $this->createMock(Http::class);
        $this->investigate = $this->createMock(Investigate::class);
        $this->block = (new ReflectionClass(Listing::class))->newInstanceWithoutConstructor();
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($this->block);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn(self::KEY);

        return new Index(
            $context,
            $factory,
            $access,
            $formKey,
            $this->investigate,
            $this->createStub(LoggerInterface::class)
        );
    }

    private function access(?string $excluded = null): Access
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== $excluded
        );
        return new Access(new OrderAccess($authorization), $authorization);
    }
}
