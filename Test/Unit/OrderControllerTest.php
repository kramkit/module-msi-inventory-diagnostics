<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Order\Trace;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Order\Index;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

final class OrderControllerTest extends TestCase
{
    private const FORM_KEY = 'sessionFormKey';

    private Http&MockObject $request;
    private Investigate&MockObject $investigate;
    private ManagerInterface&MockObject $messages;
    private Trace $block;
    private Index $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Http::class);
        $this->investigate = $this->createMock(Investigate::class);
        $this->messages = $this->createMock(ManagerInterface::class);
        $this->block = (new ReflectionClass(Trace::class))->newInstanceWithoutConstructor();
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messages);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.order', $this->block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn(self::FORM_KEY);

        $this->controller = new Index(
            $context,
            $factory,
            $this->createStub(Access::class),
            $key,
            $this->investigate,
            $this->createStub(LoggerInterface::class)
        );
    }

    public function testGetCannotReadOrderParametersOrExecuteLookup(): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(false);
        $this->request->expects(self::never())->method('getPostValue');
        $this->request->expects(self::never())->method('getParam');
        $this->investigate->expects(self::never())->method('execute');
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller->execute();
    }

    public function testPostRequiresTheActualBodyFormKeyBeforeReadingAnOrder(): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn(null);
        $this->request->expects(self::never())->method('getParam');
        $this->investigate->expects(self::never())->method('execute');
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller->execute();
        self::assertSame('Invalid Form Key. Please refresh the page.', $this->block->getData('error'));
    }

    public function testValidPostPassesExactUnicodeOrderNumberAndOptionalStoreFilter(): void
    {
        $post = ['form_key' => self::FORM_KEY, 'increment_id' => 'ÉU-000042', 'store_id' => '12'];
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::exactly(3))->method('getPostValue')->willReturnCallback(
            static fn (string $key, mixed $fallback = null): mixed => $post[$key] ?? $fallback
        );
        $this->request->expects(self::never())->method('getParam');
        $report = ['order' => ['increment_id' => 'ÉU-000042']];
        $this->investigate->expects(self::once())->method('execute')->with('ÉU-000042', '12')->willReturn($report);
        $this->messages->expects(self::never())->method('addErrorMessage');

        $this->controller->execute();

        self::assertSame($report, $this->block->getData('report'));
        self::assertSame(
            ['increment_id' => 'ÉU-000042', 'store_id' => '12'],
            $this->block->getData('inputs')
        );
    }
}
