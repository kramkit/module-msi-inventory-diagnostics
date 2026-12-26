<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory;

use InvalidArgumentException;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Invoice;

class Reader
{
    public const DOCUMENT_LIMIT = 25;
    public const LINE_LIMIT = 150;

    private const TYPES = [
        'invoice' => 'sales_invoice',
        'shipment' => 'sales_shipment',
        'creditmemo' => 'sales_creditmemo',
    ];

    private const DOCUMENT_FIELDS = ['entity_id', 'increment_id', 'created_at', 'updated_at'];
    private const LINE_FIELDS = ['entity_id', 'parent_id', 'order_item_id', 'sku', 'qty'];

    /**
     * @param Access $access
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly Access $access,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Read fulfillment documents for the entity ID already resolved by the order trace.
     *
     * @param int $orderId
     */
    public function execute(int $orderId): array
    {
        $this->access->assertAllowed();
        if ($orderId < 1) {
            throw new InvalidArgumentException('A confirmed order entity ID is required.');
        }

        $snapshot = $this->read($orderId);
        if ($snapshot !== $this->read($orderId)) {
            return ['status' => 'changed'];
        }

        $types = [];
        foreach ($snapshot['types'] as $type => $sample) {
            $documents = [];
            foreach ($sample['headers'] as $row) {
                $id = (int) $row['entity_id'];
                $documents[$id] = [
                    'number' => $row['increment_id'],
                    'created_at' => $row['created_at'],
                    'state' => $this->getState($type, $row['state'] ?? null),
                    'source' => $type === 'shipment' ? ($snapshot['sources'][$id] ?? null) : null,
                    'lines' => [],
                ];
            }
            foreach ($sample['lines'] as $line) {
                $documents[(int) $line['parent_id']]['lines'][] = [
                    'sku' => $line['sku'],
                    'order_item_id' => $line['order_item_id'] === null ? null : (int) $line['order_item_id'],
                    'order_item_matched' => $line['matched_item_id'] !== null,
                    'order_sku' => $line['order_sku'],
                    'order_parent_id' => $line['order_parent_id'] === null ? null : (int) $line['order_parent_id'],
                    'quantity' => $line['qty'] === null ? null : number_format((float) $line['qty'], 4, '.', ''),
                ];
            }
            $types[$type] = [
                'documents' => $documents,
                'documents_truncated' => $sample['documents_truncated'],
                'lines_truncated' => $sample['lines_truncated'],
            ];
        }

        return [
            'status' => 'ready',
            'types' => $types,
            'sources_available' => $snapshot['sources_available'],
        ];
    }

    /**
     * Compare two bounded snapshots before displaying evidence from independent resources.
     *
     * @param int $orderId
     */
    private function read(int $orderId): array
    {
        $connection = $this->resource->getConnection('sales');
        $types = [];
        foreach (self::TYPES as $type => $table) {
            $types[$type] = $this->readType($connection, $orderId, $table, $type !== 'shipment');
        }
        $shipmentIds = array_map('intval', array_column($types['shipment']['headers'], 'entity_id'));
        $sources = $this->readSources($shipmentIds);
        return ['types' => $types, 'sources' => $sources ?? [], 'sources_available' => $sources !== null];
    }

    /**
     * Sample document headers and their items with deterministic ordering and independent limits.
     *
     * @param AdapterInterface $connection
     * @param int $orderId
     * @param string $table
     * @param bool $hasState
     */
    private function readType(AdapterInterface $connection, int $orderId, string $table, bool $hasState): array
    {
        $documentTable = $this->resource->getTableName($table, 'sales');
        $bind = ['order_id' => $orderId];
        $select = $connection->select()
            ->from($documentTable, $hasState ? [...self::DOCUMENT_FIELDS, 'state'] : self::DOCUMENT_FIELDS)
            ->where('order_id = :order_id')
            ->order('entity_id DESC')
            ->limit(self::DOCUMENT_LIMIT + 1);
        $headers = $connection->fetchAll($select, $bind);
        $documentsTruncated = count($headers) > self::DOCUMENT_LIMIT;
        $headers = array_slice($headers, 0, self::DOCUMENT_LIMIT);

        $lines = [];
        if ($headers !== []) {
            $lineTable = $this->resource->getTableName($table . '_item', 'sales');
            $orderItemTable = $this->resource->getTableName('sales_order_item', 'sales');
            $select = $connection->select()
                ->from(['doc_item' => $lineTable], self::LINE_FIELDS)
                ->joinInner(['doc' => $documentTable], 'doc.entity_id = doc_item.parent_id', [])
                ->joinLeft(
                    ['order_item' => $orderItemTable],
                    'order_item.item_id = doc_item.order_item_id AND order_item.order_id = doc.order_id',
                    ['matched_item_id' => 'item_id', 'order_sku' => 'sku', 'order_parent_id' => 'parent_item_id']
                )
                ->where('doc.order_id = :order_id')
                ->where('doc_item.parent_id IN (?)', array_map('intval', array_column($headers, 'entity_id')))
                ->order(['doc_item.parent_id DESC', 'doc_item.entity_id ASC'])
                ->limit(self::LINE_LIMIT + 1);
            $lines = $connection->fetchAll($select, $bind);
        }

        return [
            'headers' => $headers,
            'lines' => array_slice($lines, 0, self::LINE_LIMIT),
            'documents_truncated' => $documentsTruncated,
            'lines_truncated' => count($lines) > self::LINE_LIMIT,
        ];
    }

    /**
     * Read the persisted MSI associations on the default resource for the sampled shipments.
     *
     * @param int[] $shipmentIds
     * @return array<int, string>|null
     */
    private function readSources(array $shipmentIds): ?array
    {
        if ($shipmentIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_shipment_source');
        if (!$connection->isTableExists($table)) {
            return null;
        }
        $select = $connection->select()
            ->from($table, ['shipment_id', 'source_code'])
            ->where('shipment_id IN (?)', $shipmentIds)
            ->order('shipment_id ASC')
            ->limit(count($shipmentIds));
        return $connection->fetchPairs($select);
    }

    /**
     * Classify persisted invoice and credit memo states using Magento's native definitions.
     *
     * @param string $type
     * @param int|string|null $state
     */
    private function getState(string $type, int|string|null $state): ?string
    {
        return match ($type) {
            'invoice' => match ((int) $state) {
                Invoice::STATE_OPEN => 'open',
                Invoice::STATE_PAID => 'paid',
                Invoice::STATE_CANCELED => 'canceled',
                default => 'unknown',
            },
            'creditmemo' => match ((int) $state) {
                Creditmemo::STATE_OPEN => 'open',
                Creditmemo::STATE_REFUNDED => 'refunded',
                Creditmemo::STATE_CANCELED => 'canceled',
                default => 'unknown',
            },
            default => null,
        };
    }
}
