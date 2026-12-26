<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Holdqueue\Results;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Holdqueue\Index;
use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Queue;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

class HoldQueueControllerTest extends TestCase
{
    private const KEY = 'currentSessionFormKey';

    /** @var Http&MockObject */
    private Http $request;

    /** @var Queue&MockObject */
    private Queue $queue;

    /** @var Results */
    private Results $block;

    #[DataProvider('invalidRequests')]
    public function testGetMissingPermissionOrInvalidBodyKeyCannotReadQueue(
        bool $isPost,
        ?string $deniedResource,
        mixed $submittedKey
    ): void {
        $controller = $this->controller($deniedResource);
        $this->request->expects(self::once())->method('isPost')->willReturn($isPost);
        $this->request->expects(self::never())->method('getParam');
        $this->queue->expects(self::never())->method('execute');
        if ($isPost && $deniedResource === null) {
            $this->request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn($submittedKey);
        } else {
            $this->request->expects(self::never())->method('getPostValue');
        }

        $controller->execute();
        self::assertNull($this->block->getData('report'));
    }

    public static function invalidRequests(): array
    {
        return [
            [false, null, self::KEY],
            [true, 'Magento_Sales::actions_view', self::KEY],
            [true, Access::RESOURCE, self::KEY],
            [true, null, null],
            [true, null, 'invalid'],
            [true, null, [self::KEY]],
        ];
    }

    public function testValidPostPassesOnlyExpectedFieldsToTheQueue(): void
    {
        $controller = $this->controller();
        self::assertInstanceOf(HttpGetActionInterface::class, $controller);
        self::assertInstanceOf(HttpPostActionInterface::class, $controller);
        $body = [
            'website' => 'europe',
            'age_hours' => '96',
            'lifecycle' => 'open',
            'sku' => 'ÄLP-40',
            'as_of' => '1798286400',
            'before_date' => '2026-12-19 08:20:14',
            'before_id' => '43',
        ];
        $post = $body + ['form_key' => self::KEY, 'unexpected' => 'ignored'];
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::exactly(8))->method('getPostValue')->willReturnCallback(
            static fn (string $field): mixed => $post[$field] ?? null
        );
        $this->request->expects(self::never())->method('getParam');
        $report = ['rows' => []];
        $this->queue->expects(self::once())->method('execute')->with($body)->willReturn($report);

        $controller->execute();

        self::assertSame($report, $this->block->getData('report'));
    }

    private function controller(?string $deniedResource = null): Index
    {
        $this->request = $this->createMock(Http::class);
        $this->queue = $this->createMock(Queue::class);
        $this->block = (new ReflectionClass(Results::class))->newInstanceWithoutConstructor();
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn($this->block);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setActiveMenu')->with(Access::RESOURCE);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn(self::KEY);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== $deniedResource
        );

        return new Index(
            $context,
            $factory,
            new Access($authorization),
            $formKey,
            $this->queue,
            $this->createStub(LoggerInterface::class)
        );
    }
}
