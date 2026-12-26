<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory\Reader;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\AuthorizationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FulfillmentHistoryReaderTest extends TestCase
{
    public function testTwoScopedReadsKeepDocumentQuantitiesAndOnlyShipmentSource(): void
    {
        $sales = $this->adapter();
        $sales->expects(self::exactly(12))->method('fetchAll')->willReturnCallback(
            function (Select $select, array $bind): array {
                self::assertSame(['order_id' => 42], $bind);
                $from = $select->getPart(Select::FROM);
                $columns = array_column($select->getPart(Select::COLUMNS), 1);
                if (isset($from['doc_item'])) {
                    self::assertSame(
                        ['entity_id', 'parent_id', 'order_item_id', 'sku', 'qty', 'item_id', 'sku', 'parent_item_id'],
                        $columns
                    );
                    self::assertSame('pref_sales_order_item', $from['order_item']['tableName']);
                    self::assertStringContainsString(
                        'order_item.order_id = doc.order_id',
                        $from['order_item']['joinCondition']
                    );
                    self::assertContains('(doc.order_id = :order_id)', $select->getPart(Select::WHERE));
                    self::assertContains('AND (doc_item.parent_id IN (22))', $select->getPart(Select::WHERE));
                    self::assertSame(151, $select->getPart(Select::LIMIT_COUNT));
                    self::assertSame(
                        [['doc_item.parent_id', 'DESC'], ['doc_item.entity_id', 'ASC']],
                        $select->getPart(Select::ORDER)
                    );
                    return [$this->line()];
                }

                $table = array_key_first($from);
                $fields = ['entity_id', 'increment_id', 'created_at', 'updated_at'];
                if ($table !== 'pref_sales_shipment') {
                    $fields[] = 'state';
                }
                self::assertSame($fields, $columns);
                self::assertContains('(order_id = :order_id)', $select->getPart(Select::WHERE));
                self::assertSame(26, $select->getPart(Select::LIMIT_COUNT));
                self::assertSame([['entity_id', 'DESC']], $select->getPart(Select::ORDER));
                return [$this->document(22, $table === 'pref_sales_invoice' ? 3 : 2)];
            }
        );
        $inventory = $this->adapter();
        $inventory->expects(self::exactly(2))->method('isTableExists')->with('pref_inventory_shipment_source')
            ->willReturn(true);
        $inventory->expects(self::exactly(2))->method('fetchPairs')->willReturnCallback(
            static function (Select $select): array {
                self::assertSame(['pref_inventory_shipment_source'], array_keys($select->getPart(Select::FROM)));
                self::assertSame(['shipment_id', 'source_code'], array_column($select->getPart(Select::COLUMNS), 1));
                self::assertContains('(shipment_id IN (22))', $select->getPart(Select::WHERE));
                self::assertSame(1, $select->getPart(Select::LIMIT_COUNT));
                return [22 => 'warehouse-a'];
            }
        );

        $result = $this->reader($sales, $inventory)->execute(42);

        self::assertSame('ready', $result['status']);
        self::assertTrue($result['sources_available']);
        $invoice = $result['types']['invoice']['documents'][22];
        $shipment = $result['types']['shipment']['documents'][22];
        $creditmemo = $result['types']['creditmemo']['documents'][22];
        self::assertSame('canceled', $invoice['state']);
        self::assertSame('refunded', $creditmemo['state']);
        self::assertNull($shipment['state']);
        self::assertNull($invoice['source']);
        self::assertNull($creditmemo['source']);
        self::assertSame('warehouse-a', $shipment['source']);
        self::assertSame('000022', $shipment['number']);
        self::assertSame('2026-12-01 09:00:00', $shipment['created_at']);
        self::assertSame(
            [
                'sku' => 'Échantillon-22',
                'order_item_id' => 55,
                'order_item_matched' => true,
                'order_sku' => 'Échantillon-55',
                'order_parent_id' => 54,
                'quantity' => '0.3750',
            ],
            $shipment['lines'][0]
        );
    }

    public function testCapsDocumentAndLineCoverageAndKeepsMissingQuantityUnknown(): void
    {
        $sales = $this->adapter();
        $sales->expects(self::exactly(8))->method('fetchAll')->willReturnCallback(
            function (Select $select): array {
                $from = $select->getPart(Select::FROM);
                $table = reset($from)['tableName'];
                return match ($table) {
                    'pref_sales_invoice' => array_map($this->document(...), range(100, 75)),
                    'pref_sales_invoice_item' => array_fill(
                        0,
                        151,
                        ['parent_id' => 100, 'qty' => null] + $this->line()
                    ),
                    default => [],
                };
            }
        );
        $inventory = $this->adapter();
        $inventory->expects(self::never())->method('isTableExists');

        $result = $this->reader($sales, $inventory)->execute(42);
        $sample = $result['types']['invoice'];
        self::assertTrue($sample['documents_truncated']);
        self::assertTrue($sample['lines_truncated']);
        self::assertSame(range(100, 76), array_keys($sample['documents']));
        self::assertCount(150, $sample['documents'][100]['lines']);
        self::assertNull($sample['documents'][100]['lines'][0]['quantity']);
    }

    public function testMissingSourceStorageKeepsShipmentEvidence(): void
    {
        $sales = $this->adapter();
        $sales->expects(self::exactly(8))->method('fetchAll')->willReturnCallback(
            fn (Select $select): array => array_key_first($select->getPart(Select::FROM)) === 'pref_sales_shipment'
                ? [$this->document(22)]
                : []
        );
        $inventory = $this->adapter();
        $inventory->expects(self::exactly(2))->method('isTableExists')->willReturn(false);
        $inventory->expects(self::never())->method('fetchPairs');

        $result = $this->reader($sales, $inventory)->execute(42);
        self::assertSame('ready', $result['status']);
        self::assertFalse($result['sources_available']);
        self::assertNull($result['types']['shipment']['documents'][22]['source']);
    }

    public function testSourceChangesDuringReadSuppressTheSample(): void
    {
        $sales = $this->adapter();
        $sales->expects(self::exactly(8))->method('fetchAll')->willReturnOnConsecutiveCalls(
            [],
            [$this->document(22)],
            [$this->line()],
            [],
            [],
            [$this->document(22)],
            [$this->line()],
            []
        );
        $inventory = $this->adapter();
        $inventory->expects(self::exactly(2))->method('isTableExists')->willReturn(true);
        $inventory->expects(self::exactly(2))->method('fetchPairs')->willReturnOnConsecutiveCalls(
            [],
            [22 => 'warehouse-a']
        );

        self::assertSame(['status' => 'changed'], $this->reader($sales, $inventory)->execute(42));
    }

    public function testReaderRequiresNativeSalesOrderPermissionBeforeDatabaseAccess(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([
            [Access::RESOURCE, null, true],
            ['Magento_Sales::actions_view', null, false],
        ]);

        $this->expectException(AuthorizationException::class);
        (new Reader(new Access($authorization), $resource))->execute(42);
    }

    private function document(int $id, int $state = 1): array
    {
        return [
            'entity_id' => (string) $id,
            'increment_id' => sprintf('%06d', $id),
            'created_at' => '2026-12-01 09:00:00',
            'updated_at' => '2026-12-01 10:00:00',
            'state' => $state,
        ];
    }

    private function line(): array
    {
        return [
            'entity_id' => '77',
            'parent_id' => '22',
            'order_item_id' => '55',
            'sku' => 'Échantillon-22',
            'qty' => '0.3750',
            'matched_item_id' => '55',
            'order_sku' => 'Échantillon-55',
            'order_parent_id' => '54',
        ];
    }

    private function reader(Mysql $sales, Mysql $inventory): Reader
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturnCallback(
            static fn (string $name = 'default'): Mysql => $name === 'sales' ? $sales : $inventory
        );
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pref_' . $table);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturn(true);
        return new Reader(new Access($authorization), $resource);
    }

    private function adapter(): Mysql&MockObject
    {
        $adapter = $this->createMock(Mysql::class);
        $renderer = new SelectRenderer([]);
        $adapter->method('select')->willReturnCallback(static fn (): Select => new Select($adapter, $renderer));
        $adapter->method('quoteInto')->willReturnCallback(
            static fn (string $condition, mixed $value): string => is_array($value)
                ? str_replace('?', implode(', ', $value), $condition)
                : $condition
        );
        return $adapter;
    }
}
