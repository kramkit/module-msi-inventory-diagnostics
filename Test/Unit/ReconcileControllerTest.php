<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Reconcile\Report;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Reconcile\Index;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Labels;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ReconcileControllerTest extends TestCase
{
    #[DataProvider('validity')]
    public function testOnlyPostWithMatchingBodyFormKeyCompares(bool $post, mixed $key, bool $valid): void
    {
        $input = Csv::HEADER . "\nstock,PRIVATE-SKU,1,1";
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($post);
        $request->method('getParam')->willReturn('real-key');
        $request->method('getPostValue')->willReturnCallback(
            static fn (string $field): mixed => $field === 'form_key' ? $key : $input
        );
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('real-key');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $block = (new ReflectionClass(Report::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.reconcile', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('setActiveMenu')
            ->with('KramKit_MsiInventoryDiagnostics::reconcile');
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $pageFactory = $this->createStub(PageFactory::class);
        $pageFactory->method('create')->willReturn($page);
        $compare = $this->createMock(Compare::class);
        if ($valid) {
            $compare->expects(self::once())->method('execute')->with($input, Csv::ADMIN_ROWS)
                ->willReturn(['status' => 'pass']);
        } else {
            $compare->expects(self::never())->method('execute');
        }

        $controller = new Index($context, $pageFactory, $formKey, $compare, new Labels());
        self::assertSame($page, $controller->execute());
        self::assertSame($valid ? ['status' => 'pass'] : null, $block->getData('report'));
        self::assertNull($block->getData('csv'));
    }

    public static function validity(): iterable
    {
        yield 'GET' => [false, 'real-key', false];
        yield 'no body key' => [true, null, false];
        yield 'incorrect key' => [true, 'wrong', false];
        yield 'array shape' => [true, ['real-key'], false];
        yield 'valid POST' => [true, 'real-key', true];
    }
}
