<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Order\Download;
use KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory\Reader;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Support\OrderEvidence;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderDownloadTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'get' => ['get', 403, 0, 'invalid_form_key'];
        yield 'invalid key' => ['key', 403, 0, 'invalid_form_key'];
        yield 'bad inputs' => ['bad', 400, 0, 'invalid_order_request'];
        yield 'missing order' => ['missing', 400, 1, 'invalid_order_request'];
        yield 'document drift' => ['documents', 409, 1, 'order_evidence_changed'];
        yield 'order drift' => ['order', 409, 2, 'order_evidence_changed'];
        yield 'read failure' => ['failure', 500, 1, 'order_evidence_unavailable'];
        yield 'success' => ['stable', 200, 2, ''];
    }

    #[DataProvider('cases')]
    public function testFreshSnapshotAndFailurePrivacy(string $case, int $status, int $calls, string $error): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($case !== 'get');
        $request->method('getPostValue')->willReturnMap([
            ['form_key', null, $case === 'key' ? 'wrong' : 'valid'],
            ['increment_id', null, $case === 'bad' ? ['bad'] : 'private'],
            ['store_id', '', '2'],
        ]);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn('valid');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $trace = $this->createMock(Investigate::class);
        $report = ['order' => ['entity_id' => 77]];
        $call = $trace->expects(self::exactly($calls))->method('execute')->with('private', '2');
        if ($case === 'missing') {
            $call->willThrowException(new InputException(__('private')));
        } elseif ($case === 'failure') {
            $call->willThrowException(new \RuntimeException('private database error'));
        } else {
            $call->willReturn($report, $case === 'order' ? $report + ['new' => true] : $report);
        }
        $history = $this->createMock(Reader::class);
        $history->expects(self::exactly($calls === 2 || $case === 'documents' ? 1 : 0))
            ->method('execute')->with(77)->willReturn(['status' => $case === 'documents' ? 'changed' : 'ready']);
        $evidence = $this->createMock(OrderEvidence::class);
        $evidence->expects(self::exactly($status === 200 ? 1 : 0))->method('export')
            ->with($report, ['status' => 'ready'])->willReturn(['schema_version' => 1]);
        $raw = $this->createMock(Raw::class);
        $headers = [];
        $raw->expects(self::exactly($status === 200 ? 4 : 3))->method('setHeader')
            ->willReturnCallback(static function ($name, $value, $replace) use (&$headers, $raw) {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $raw;
            });
        $raw->expects(self::exactly($status === 200 ? 0 : 1))->method('setHttpResponseCode')->with($status);
        $raw->expects(self::once())->method('setContents')->with(self::callback(
            static fn (string $json): bool => !str_contains($json, 'private')
                && (json_decode($json, true, flags: JSON_THROW_ON_ERROR)['error'] ?? '') === $error
        ));
        $factory = $this->createStub(RawFactory::class);
        $factory->method('create')->willReturn($raw);
        $controller = new Download($context, $this->createStub(Access::class), $key, $trace, $history, $evidence, $factory);
        self::assertSame($raw, $controller->execute());
        self::assertSame('private, no-store', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        if ($status === 200) {
            self::assertSame('attachment; filename="order-inventory-evidence.json"', $headers['Content-Disposition']);
        }
    }
}
