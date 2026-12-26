<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Report\Download;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class DownloadTest extends TestCase
{
    private const INPUT = [
        'form_key' => 'testkey', 'sku' => 'secret-sku', 'website' => 'eu', 'qty' => '2',
        'store' => 'fr', 'group' => '0', 'report' => 'untrusted',
    ];

    private Diagnose&MockObject $diagnose;
    private Raw&MockObject $result;

    protected function setUp(): void
    {
        $this->diagnose = $this->createMock(Diagnose::class);
        $this->result = $this->createMock(Raw::class);
    }

    public function testExportRunsFreshCheckAndProtectsTheResponse(): void
    {
        $headers = [];
        $this->result->expects(self::exactly(4))->method('setHeader')->willReturnCallback(
            function ($name, $value, $replace) use (&$headers) {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $this->result;
            }
        );
        $this->diagnose->expects(self::once())->method('execute')
            ->with('secret-sku', 'eu', '2', 'fr', '0')
            ->willReturn(['sku' => 'secret-sku', 'requested_qty' => 2, 'websites' => [
                ['status' => 'pass', 'stock_id' => 99, 'label' => 'private'],
            ]]);
        $this->result->expects(self::once())->method('setContents')->with(self::callback(
            static function (string $json): bool {
                $row = json_decode($json, true, 10, JSON_THROW_ON_ERROR)['websites'][0];
                self::assertDoesNotMatchRegularExpression('/secret-sku|private|untrusted|stock_id/', $json);
                return $row['stock'] === 'stock-1' && $row['status'] === 'pass';
            }
        ));
        self::assertSame($this->result, $this->controller(self::INPUT)->execute());
        self::assertSame('private, no-store', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('attachment; filename="inventory-evidence.json"', $headers['Content-Disposition']);
        self::assertSame('application/json; charset=UTF-8', $headers['Content-Type']);
    }

    public static function invalidRequests(): iterable
    {
        yield 'GET' => [false, [], 403];
        yield 'bad key' => [true, ['form_key' => 'invalid'], 403];
        yield 'nested key' => [true, ['form_key' => ['testkey']], 403];
        yield 'nested SKU' => [true, ['sku' => ['test']], 400];
        yield 'missing scope' => [true, ['group' => null], 400];
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsBadInputBeforeLookup(bool $post, array $overrides, int $status): void
    {
        $this->diagnose->expects(self::never())->method('execute');
        $this->result->expects(self::once())->method('setHttpResponseCode')->with($status);
        $this->result->expects(self::once())->method('setContents')->with(self::callback(
            static fn (string $json): bool => json_decode($json, true)['error'] ===
                ($status === 403 ? 'invalid_form_key' : 'invalid_diagnostic_input')
        ));
        $this->controller($overrides + self::INPUT, $post)->execute();
    }

    public function testNeverPrintsProviderFailures(): void
    {
        $this->diagnose->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('private'));
        $this->result->expects(self::once())->method('setHttpResponseCode')->with(500);
        $this->result->expects(self::once())->method('setContents')
            ->with('{"schema_version":1,"error":"diagnostic_failed"}');
        $this->controller(self::INPUT)->execute();
    }

    private function controller(array $data, bool $post = true): Download
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($post);
        $request->method('getPostValue')->willReturnCallback(static fn ($key) => $data[$key] ?? null);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('testkey');
        $factory = $this->createStub(RawFactory::class);
        $factory->method('create')->willReturn($this->result);
        return new Download($context, $formKey, $this->diagnose, new Evidence(), $factory);
    }
}
