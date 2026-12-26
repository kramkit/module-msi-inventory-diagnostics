<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Fulfillmenthistory\Panel;
use KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory\Reader;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

class FulfillmentHistoryPanelTest extends TestCase
{
    public function testPanelEscapesIdentityFieldsAndLabelsMissingEvidence(): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::once())->method('execute')->with(42)->willReturn([
            'status' => 'ready',
            'sources_available' => true,
            'types' => [
                'shipment' => [
                    'documents_truncated' => false,
                    'lines_truncated' => true,
                    'documents' => [
                        10 => [
                            'number' => '<shipment>',
                            'created_at' => '2026-12-01 09:00:00',
                            'state' => null,
                            'source' => '<source>',
                            'lines' => [[
                                'sku' => '<document-sku>',
                                'order_item_id' => 5,
                                'order_item_matched' => true,
                                'order_sku' => '<order-sku>',
                                'order_parent_id' => 4,
                                'quantity' => '1.2345',
                            ]],
                        ],
                        9 => [
                            'number' => '00009',
                            'created_at' => '2026-12-01 08:00:00',
                            'state' => null,
                            'source' => null,
                            'lines' => [],
                        ],
                    ],
                ],
            ],
        ]);

        $panel = $this->createPanel($reader, $this->createStub(LoggerInterface::class));
        $panel->setData('report', ['order' => ['entity_id' => 42]]);
        $output = $this->render($panel);

        foreach (['shipment', 'source', 'document-sku', 'order-sku'] as $field) {
            self::assertStringContainsString('&lt;' . $field . '&gt;', $output);
            self::assertStringNotContainsString('<' . $field . '>', $output);
        }
        self::assertStringContainsString('No source association recorded', $output);
        self::assertStringContainsString('This sample reached a document or line limit.', $output);
        self::assertStringContainsString('Parent item ID 4', $output);
        self::assertStringContainsString('datetime="2026-12-01T09:00:00Z"', html_entity_decode($output));
        self::assertStringContainsString('1.2345', $output);
        self::assertStringContainsString('<details', $output);
        self::assertStringContainsString('aria-labelledby="kramkit-history-lines-shipment-10"', $output);
    }

    public function testPanelLogsOnlyExceptionClassAndShowsGenericFailure(): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::once())->method('execute')->with(42)
            ->willThrowException(new RuntimeException('Private database error detail'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Order fulfillment history could not be loaded.',
            ['type' => RuntimeException::class]
        );
        $panel = $this->createPanel($reader, $logger);

        $panel->setData('report', ['order' => ['entity_id' => '0000042']]);
        self::assertNull($panel->getHistory());
        $panel->setData('report', ['order' => ['entity_id' => 42]]);
        $output = $this->render($panel);

        self::assertStringContainsString('Fulfillment history is unavailable.', $output);
        self::assertStringNotContainsString('Private database error detail', $output);
    }

    private function createPanel(Reader $reader, LoggerInterface $logger): Panel
    {
        $panel = (new ReflectionClass(Panel::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Panel::class, 'reader'))->setValue($panel, $reader);
        (new ReflectionProperty(Panel::class, '_logger'))->setValue($panel, $logger);
        return $panel;
    }

    private function render(Panel $block): string
    {
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/fulfillmenthistory/panel.phtml';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
