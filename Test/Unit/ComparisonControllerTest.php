<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Comparison\Report;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Comparison\Index;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ComparisonControllerTest extends TestCase
{
    public static function rejectedRequests(): iterable
    {
        yield 'wrong key' => [['form_key' => 'wrong', 'operation' => 'capture', 'requests' => 'a']];
        yield 'array key' => [['form_key' => ['key'], 'operation' => 'capture', 'requests' => 'a']];
        yield 'array input' => [['operation' => 'capture', 'requests' => ['a']]];
        yield 'untrusted path' => [['operation' => 'compare', 'snapshot' => __FILE__]];
        yield 'invalid upload' => [['operation' => 'compare'], ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__]];
        yield 'partial upload' => [['operation' => 'compare'], ['error' => UPLOAD_ERR_PARTIAL]];
        yield 'unknown operation' => [['operation' => 'invalid', 'requests' => 'a']];
        yield 'extra row' => [[
            'operation' => 'single', 'sku' => "SKU\nOTHER", 'website' => 'base', 'qty' => '2', 'store' => '', 'group' => '0',
        ]];
    }

    #[DataProvider('rejectedRequests')]
    public function testInvalidPostCannotRunInventoryChecksOrReturnAFile(array $post, ?array $upload = null): void
    {
        $compare = $this->createMock(Compare::class);
        $compare->expects(self::never())->method('capture');
        $compare->expects(self::never())->method('execute');
        $files = $this->createMock(RawFactory::class);
        $files->expects(self::never())->method('create');
        [$controller, $block, $page] = $this->controller($post, $compare, $files, $upload);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        self::assertSame($page, $controller->execute());
        self::assertNull($block->getData('report'));
        self::assertNotEmpty($block->getData('error'));
    }

    public function testProductShortcutQuotesSkuPreservesGuestScopeAndReturnsPrivateDownload(): void
    {
        $post = [
            'operation' => 'single', 'sku' => 'Café, "L"', 'website' => 'base',
            'qty' => '2.5', 'store' => '', 'group' => '0', 'facts' => 'untrusted',
        ];
        $compare = $this->createMock(Compare::class);
        $compare->expects(self::once())->method('capture')
            ->with("sku,website,qty,store,group\n" . '"Café, ""L""","base","2.5","","0"', 50)
            ->willReturn('{"schema_version":1}');
        $raw = $this->createMock(Raw::class);
        $headers = [];
        $raw->expects(self::exactly(4))->method('setHeader')->willReturnCallback(
            static function ($name, $value, $replace) use (&$headers, $raw) {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $raw;
            }
        );
        $raw->expects(self::once())->method('setContents')->with('{"schema_version":1}');
        $files = $this->createStub(RawFactory::class);
        $files->method('create')->willReturn($raw);
        [$controller, , $page] = $this->controller($post, $compare, $files);
        $page->expects(self::never())->method('setHeader');
        self::assertSame($raw, $controller->execute());
        self::assertSame('application/json; charset=UTF-8', $headers['Content-Type']);
        self::assertSame('attachment; filename="inventory-snapshot.json"', $headers['Content-Disposition']);
        self::assertSame('private, no-store', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    private function controller(array $post, Compare $compare, RawFactory $files, ?array $upload = null): array
    {
        $post += ['form_key' => 'key'];
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getPostValue')->willReturnCallback(static fn ($field) => $post[$field] ?? null);
        $request->method('getFiles')->willReturn($upload);
        $block = (new ReflectionClass(Report::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.comparison', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn('key');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        return [new Index($context, $factory, $files, $key, $compare), $block, $page];
    }
}
