<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Fulfillment\Results;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Fulfillment\Index;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Check;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

class FulfillmentControllerTest extends TestCase
{
    public function testPostRequiresPostedSessionFormKeyBeforeCheckingInventory(): void
    {
        foreach ([null, 'incorrect', ['session-key']] as $invalid) {
            $request = $this->createMock(Http::class);
            $request->method('isPost')->willReturn(true);
            $request->expects(self::never())->method('getParam');
            $request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn($invalid);
            $check = $this->createMock(Check::class);
            $check->expects(self::never())->method('execute');
            [$controller, $block, $page] = $this->controller($request, $check);
            $page->expects(self::once())->method('setHttpResponseCode')->with(400);

            $controller->execute();

            self::assertNull($block->getData('report'));
            self::assertNotEmpty($block->getData('error'));
        }
    }

    public function testValidPostReceivesReportAndGetOnlyRendersForm(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturnOnConsecutiveCalls(false, true);
        $request->expects(self::exactly(6))->method('getPostValue')->willReturnMap([
            ['form_key', null, 'session-key'],
            ['website', '', 'base'],
            ['store', '', 'default'],
            ['group', '', '0'],
            ['items', '', "SWITCH,1\n"],
            ['exclude_source', '', '0'],
        ]);
        $result = ['schema_version' => 1];
        $check = $this->createMock(Check::class);
        $check->expects(self::once())->method('execute')
            ->with("SWITCH,1\n", 'base', 'default', '0', '0')->willReturn($result);
        [$controller, $block, $page] = $this->controller($request, $check);
        $page->expects(self::exactly(2))->method('setHeader')->with('Cache-Control', 'private, no-store', true);

        $controller->execute();
        self::assertNull($block->getData('report'));
        $controller->execute();
        self::assertSame($result, $block->getData('report'));
    }

    public function testNetworkShortcutPreparesTheScopeWithoutRunningAProbe(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getPostValue')->willReturnCallback(static fn ($key, $default = null) => [
            'form_key' => 'session-key', 'website' => 'base', 'exclude_source' => '0', 'prepare' => 'outage',
        ][$key] ?? $default);
        $check = $this->createMock(Check::class);
        $check->expects(self::never())->method('execute');
        [$controller, $block, $page] = $this->controller($request, $check);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $controller->execute();
        self::assertSame('0', $block->getData('inputs')['exclude_source']);
        self::assertSame('base', $block->getData('inputs')['website']);
        self::assertNull($block->getData('error'));
        self::assertNull($block->getData('report'));
    }

    private function controller(Http $request, Check $check): array
    {
        $block = (new ReflectionClass(Results::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.fulfillment', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $pageFactory = $this->createStub(PageFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('session-key');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        return [new Index($context, $pageFactory, $formKey, $check, new NullLogger()), $block, $page];
    }
}
