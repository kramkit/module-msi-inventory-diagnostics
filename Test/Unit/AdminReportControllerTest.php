<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Report;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Report\Index;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;

final class AdminReportControllerTest extends TestCase
{
    private Http&MockObject $request;
    private Report $report;
    private Diagnose&MockObject $diagnose;
    private ManagerInterface&MockObject $messages;
    private LoggerInterface&MockObject $logger;
    private Index $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Http::class);
        $this->diagnose = $this->createMock(Diagnose::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->report = (new ReflectionClass(Report::class))->newInstanceWithoutConstructor();

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.report', $this->report]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setActiveMenu')->with('KramKit_MsiInventoryDiagnostics::view');
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $pageFactory = $this->createStub(PageFactory::class);
        $pageFactory->method('create')->willReturn($page);

        $this->controller = new Index($context, $pageFactory, $this->diagnose, $this->logger);
    }

    public function testGetDoesNotReadInputsOrRunDiagnosis(): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(false);
        $this->request->expects(self::never())->method('getPostValue');
        $this->request->expects(self::never())->method('getParam');
        $this->diagnose->expects(self::never())->method('execute');
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertNull($this->report->getData('inputs'));
        self::assertNull($this->report->getData('report'));
    }

    public function testPostPassesExactInputAndRendersReport(): void
    {
        $inputs = ['sku' => 'Café-商品', 'website' => 'europe', 'qty' => '2.75', 'store' => 'fr', 'group' => '0'];
        $this->submit($inputs);
        $this->request->expects(self::never())->method('getParam');
        $result = ['sku' => $inputs['sku'], 'requested_qty' => 2.75];
        $this->diagnose->expects(self::once())->method('execute')->with('Café-商品', 'europe', '2.75', 'fr', '0')
            ->willReturn($result);
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertSame($inputs, $this->report->getData('inputs'));
        self::assertSame($result, $this->report->getData('report'));
    }

    public function testArrayInputCannotReachDiagnosis(): void
    {
        $this->submit(['sku' => ['SKU-1']]);
        $this->diagnose->expects(self::never())->method('execute');
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertSame('Enter a SKU, select a website, and enter a valid requested quantity.', $this->report->getData('error'));
        self::assertNull($this->report->getData('report'));
    }

    public function testValidationDetailsAreShownWithoutLogging(): void
    {
        $this->submit(['sku' => 'missing']);
        $this->diagnose->expects(self::once())->method('execute')->with('missing', '', '1')
            ->willThrowException(new InputException(__('No product was found for this SKU.')));
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertSame('No product was found for this SKU.', $this->report->getData('error'));
        self::assertNull($this->report->getData('report'));
    }

    public function testUnexpectedDetailsAreLoggedAndHiddenFromAdmin(): void
    {
        $this->submit(['sku' => 'SKU-1']);
        $exception = new RuntimeException('Internal service failure');
        $this->diagnose->expects(self::once())->method('execute')->willThrowException($exception);
        $this->logger->expects(self::once())->method('error')
            ->with('MSI inventory diagnosis failed.', ['type' => RuntimeException::class]);
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller->execute();

        self::assertSame('The diagnosis could not be completed. Please try again.', $this->report->getData('error'));
        self::assertNull($this->report->getData('report'));
    }

    private function submit(array $inputs): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->method('getPostValue')
            ->willReturnCallback(static fn ($key, $default) => $inputs[$key] ?? $default);
    }
}
