<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Product\EditShortcut;
use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Product\Picker;
use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Report;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Locator\LocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class ProductAdminActionsTest extends TestCase
{
    private const PERMISSION = 'KramKit_MsiInventoryDiagnostics::view';
    private const ROUTE = 'msidiagnostics/report/index';

    public function testAuthorizedSavedProductOpensPrefilledReport(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')->with(self::PERMISSION)->willReturn(true);
        $locator = $this->createStub(LocatorInterface::class);
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn('42');
        $locator->method('getProduct')->willReturn($product);
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')->with(self::ROUTE, [
            '_current' => false,
            '_query' => ['product_id' => 42],
        ])->willReturn('https://magento.example/admin/msidiagnostics/report/index/key/secret/?product_id=42');

        $data = (new EditShortcut($locator, $authorization, $url))->getButtonData();

        self::assertSame('MSI Inventory Diagnostics', (string)$data['label']);
        self::assertSame(
            'https://magento.example/admin/msidiagnostics/report/index/key/secret/?product_id=42',
            $data['url']
        );
    }

    public function testUnavailablePermissionHidesShortcut(): void
    {
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')->with(self::PERMISSION)->willReturn(false);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('getProduct');
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::never())->method('getUrl');

        self::assertSame([], (new EditShortcut($locator, $authorization, $url))->getButtonData());
    }

    public function testUnsavedProductHidesShortcut(): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        $locator = $this->createStub(LocatorInterface::class);
        $product = $this->createStub(ProductInterface::class);
        $product->method('getId')->willReturn(null);
        $locator->method('getProduct')->willReturn($product);
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::never())->method('getUrl');

        self::assertSame([], (new EditShortcut($locator, $authorization, $url))->getButtonData());
    }

    public function testPickerPostsComponentSkuAndEscapesScopedFields(): void
    {
        $report = (new ReflectionClass(Report::class))->newInstanceWithoutConstructor();
        $report->setData('inputs', [
            'sku' => 'parent', 'website' => 'europe', 'store' => 'fr', 'qty' => '2.75', 'group' => '0',
        ]);
        $report->setData('report', ['components' => [
            'type' => 'configurable',
            'items' => [['sku' => 'Café-"1"', 'name' => '<Veste>', 'options' => 'Couleur: Bleu', 'group' => '']],
            'truncated' => true,
        ]]);
        $block = $this->getMockBuilder(Picker::class)->disableOriginalConstructor()
            ->onlyMethods(['getParentBlock', 'getUrl', 'getFormKey'])->getMock();
        $block->method('getParentBlock')->willReturn($report);
        $block->expects(self::once())->method('getUrl')->with(self::ROUTE, ['_current' => false])
            ->willReturn('https://magento.example/admin/msidiagnostics/report/index/key/secret/');
        $block->expects(self::once())->method('getFormKey')->willReturn('native-form-key');
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'translateInline'))
            ->setValue($escaper, $this->createStub(InlineInterface::class));
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());

        ob_start();
        try {
            include dirname(__DIR__, 2) . '/view/adminhtml/templates/product/components.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('<form method="post"', $html);
        self::assertStringContainsString('name="form_key" value="native-form-key"', $html);
        self::assertMatchesRegularExpression('/name="website"\s+value="europe"/', $html);
        self::assertMatchesRegularExpression('/name="store"\s+value="fr"/', $html);
        self::assertMatchesRegularExpression('/name="qty"\s+value="2\.75"/', $html);
        self::assertMatchesRegularExpression('/name="group"\s+value="0"/', $html);
        self::assertStringContainsString('name="sku" required', $html);
        self::assertStringContainsString('option value="' . $escaper->escapeHtmlAttr('Café-"1"') . '"', $html);
        self::assertStringContainsString('&lt;Veste&gt;', $html);
        self::assertStringContainsString('Showing the first 100 linked selections.', $html);
    }
}
