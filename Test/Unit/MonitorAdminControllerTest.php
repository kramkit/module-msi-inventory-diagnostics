<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Monitor\Dashboard;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Monitor\Index;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey\Validator;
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

class MonitorAdminControllerTest extends TestCase
{
    /** @var Http&MockObject */
    private Http $request;

    /** @var Validator&MockObject */
    private Validator $formKey;

    /** @var ManagerInterface&MockObject */
    private ManagerInterface $messages;

    /** @var Monitor&MockObject */
    private Monitor $monitor;

    /** @var PageFactory&MockObject */
    private PageFactory $pageFactory;

    /** @var RedirectFactory&MockObject */
    private RedirectFactory $redirectFactory;

    /** @var Index */
    private Index $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Http::class);
        $this->formKey = $this->createMock(Validator::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->monitor = $this->createMock(Monitor::class);
        $this->pageFactory = $this->createMock(PageFactory::class);
        $this->redirectFactory = $this->createMock(RedirectFactory::class);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $context->method('getFormKeyValidator')->willReturn($this->formKey);
        $context->method('getResultRedirectFactory')->willReturn($this->redirectFactory);
        $this->controller = new Index(
            $context,
            $this->pageFactory,
            $this->monitor,
            $this->createStub(LoggerInterface::class)
        );
    }

    public function testGetReadsOnlyDashboardAndAppliesFilterAndPage(): void
    {
        $this->request->method('isPost')->willReturn(false);
        $this->request->method('getQueryValue')->willReturnMap([['filter', '', 'open'], ['page', '1', '2']]);
        $this->request->expects(self::never())->method('getPostValue');
        $this->formKey->expects(self::never())->method('validate');
        $this->messages->expects(self::never())->method('addErrorMessage');
        $this->monitor->expects(self::never())->method('change');
        $this->monitor->expects(self::once())->method('view')->with('open', 2)->willReturn(['page' => 2]);
        $this->redirectFactory->expects(self::never())->method('create');
        $block = (new ReflectionClass(Dashboard::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.monitor', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('setActiveMenu')->with('KramKit_MsiInventoryDiagnostics::monitor');
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $this->pageFactory->expects(self::once())->method('create')->willReturn($page);

        self::assertSame($page, $this->controller->execute());
        self::assertSame(['page' => 2], $block->getData('dashboard'));
        self::assertSame('open', $block->getData('filter'));
    }

    public function testPostChangesOnceAndRedirectsBackToFilteredDashboard(): void
    {
        $redirect = $this->expectRedirect([
            'form_key' => 'valid-key', 'monitor_action' => 'watch',
            'sku' => '商品-É1', 'website' => 'europe', 'qty' => '1.25',
        ]);
        $this->formKey->expects(self::once())->method('validate')->with($this->request)->willReturn(true);
        $this->monitor->expects(self::once())->method('change')
            ->with('watch', [
                'sku' => '商品-É1', 'website' => 'europe', 'qty' => '1.25', 'id' => '', 'store' => '', 'group' => '',
            ])
            ->willReturn(['message' => 'Watch saved.']);
        $this->messages->expects(self::once())->method('addSuccessMessage')->with('Watch saved.');

        self::assertSame($redirect, $this->controller->execute());
    }

    public function testWorkloadPostSavesOnlyProfileWithoutRunningABatch(): void
    {
        $redirect = $this->expectRedirect([
            'form_key' => 'valid-key', 'monitor_action' => 'workload', 'profile' => 'quiet',
            'sku' => 'unused', 'website' => 'unused',
        ]);
        $this->formKey->expects(self::once())->method('validate')->with($this->request)->willReturn(true);
        $this->monitor->expects(self::once())->method('change')->with('workload', ['profile' => 'quiet'])
            ->willReturn(['message' => 'Workload profile saved.']);
        $this->messages->expects(self::once())->method('addSuccessMessage')->with('Workload profile saved.');
        self::assertSame($redirect, $this->controller->execute());
    }

    public function testInvalidWorkloadShowsServiceValidationAndPreservesSettings(): void
    {
        $redirect = $this->expectRedirect([
            'form_key' => 'valid-key', 'monitor_action' => 'workload', 'profile' => ['quiet'],
        ]);
        $this->formKey->expects(self::once())->method('validate')->willReturn(true);
        $this->monitor->expects(self::once())->method('change')->with('workload', ['profile' => ['quiet']])
            ->willThrowException(new InputException(__('Choose a valid workload profile.')));
        $this->messages->expects(self::once())->method('addErrorMessage')->with('Choose a valid workload profile.');
        self::assertSame($redirect, $this->controller->execute());
    }

    public function testQueryOnlyFormKeyCannotMutateMonitor(): void
    {
        $redirect = $this->expectRedirect(['monitor_action' => 'remove', 'id' => '123']);
        $this->formKey->expects(self::never())->method('validate');
        $this->monitor->expects(self::never())->method('change');
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with('Invalid Form Key. Please refresh the page.');

        self::assertSame($redirect, $this->controller->execute());
    }

    public function testRejectedItemActionReturnsValidationMessageAndRedirects(): void
    {
        $redirect = $this->expectRedirect(['form_key' => 'valid-key', 'monitor_action' => 'ack', 'id' => '5']);
        $this->formKey->expects(self::once())->method('validate')->willReturn(true);
        $this->monitor->expects(self::once())->method('change')
            ->with('ack', ['sku' => '', 'website' => '', 'qty' => '1', 'id' => '5'])
            ->willThrowException(new InputException(__('Only an open alert can be acknowledged.')));
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with('Only an open alert can be acknowledged.');

        self::assertSame($redirect, $this->controller->execute());
    }

    public function testFocusedPostCannotRecheckAnotherEntryAndPreservesTheSelection(): void
    {
        $redirect = $this->expectRedirect(['form_key' => 'valid-key', 'monitor_action' => 'recheck', 'id' => '6'], 5);
        $this->formKey->expects(self::once())->method('validate')->with($this->request)->willReturn(true);
        $this->monitor->expects(self::never())->method('change');
        $this->messages->expects(self::once())->method('addErrorMessage')
            ->with('Reopen the selected watch and try again.');
        self::assertSame($redirect, $this->controller->execute());
    }

    private function expectRedirect(array $body, ?int $focus = null): Redirect
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->method('getQueryValue')->willReturnMap([
            ['filter', '', 'open'], ['page', '1', '2'], ['watch_id', null, (string)$focus],
        ]);
        $this->request->method('getParam')->willReturnMap([['form_key', null, 'valid-key']]);
        $this->request->method('getPostValue')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $body[$key] ?? $default
        );
        $this->monitor->expects(self::never())->method('view');
        $this->pageFactory->expects(self::never())->method('create');
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')
            ->with('msidiagnostics/monitor/index', [
                '_query' => $focus === null ? ['filter' => 'open', 'page' => 2] : ['watch_id' => $focus],
            ]);
        $redirect->expects(self::once())->method('setHttpResponseCode')->with(303);
        $this->redirectFactory->expects(self::once())->method('create')->willReturn($redirect);

        return $redirect;
    }
}
