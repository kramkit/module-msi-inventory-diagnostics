<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Sourcehealth\Results;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Sourcehealth\Index;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report;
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

class SourceHealthControllerTest extends TestCase
{
    /**
     * The product report shortcut posts the selected SKU, website and store.
     */
    public function testGetRendersFormAndValidPostChecksSourceHealth(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturnOnConsecutiveCalls(false, true);
        $request->expects(self::exactly(4))->method('getPostValue')->willReturnMap([
            ['form_key', null, 'session-key'],
            ['sku', '', 'SKU'],
            ['website', '', 'base'],
            ['store', '', 'outlet'],
        ]);
        $result = ['schema_version' => 1];
        $report = $this->createMock(Report::class);
        $report->expects(self::once())->method('execute')->with('SKU', 'base', 'outlet')->willReturn($result);
        [$controller, $block, $page] = $this->controller($request, $report);
        $page->expects(self::exactly(2))->method('setActiveMenu')->with('KramKit_MsiInventoryDiagnostics::view');
        $page->expects(self::exactly(2))->method('setHeader')->with('Cache-Control', 'private, no-store', true);

        self::assertSame($page, $controller->execute());
        self::assertNull($block->getData('report'));
        self::assertSame($page, $controller->execute());
        self::assertSame($result, $block->getData('report'));
    }

    /**
     * Form key must be a valid scalar in the POST body.
     */
    public function testInvalidPostedFormKeyStopsCheckingInventory(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn(['session-key']);
        $report = $this->createMock(Report::class);
        $report->expects(self::never())->method('execute');
        [$controller, $block, $page] = $this->controller($request, $report);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400);

        $controller->execute();

        self::assertNull($block->getData('report'));
        self::assertNotEmpty($block->getData('error'));
    }

    /**
     * Wire the block, request, session form key, and resulting page.
     *
     * @param Http $request
     * @param Report $report
     */
    private function controller(Http $request, Report $report): array
    {
        $block = (new ReflectionClass(Results::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.sourcehealth', $block]]);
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

        return [new Index($context, $pageFactory, $formKey, $report, new NullLogger()), $block, $page];
    }
}
