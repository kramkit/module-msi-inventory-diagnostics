<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\HoldQueue;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Zend_Db_Expr;

class Candidates
{
    public const PAGE_SIZE = 4;
    public const SKU_WINDOW = 1024;
    private const FIELDS = ['entity_id', 'increment_id', 'store_id', 'state', 'created_at'];
    private const OPEN = [
        Order::STATE_NEW, Order::STATE_PENDING_PAYMENT, Order::STATE_PROCESSING,
        Order::STATE_HOLDED, Order::STATE_PAYMENT_REVIEW,
    ];
    private const FINAL = [Order::STATE_COMPLETE, Order::STATE_CLOSED, Order::STATE_CANCELED];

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
     * Read eligible orders newest first and find exact persisted order item SKU matches.
     *
     * @param int[] $storeIds
     * @param string $lifecycle
     * @param string $cutoff UTC creation timestamp
     * @param array|null $before Creation timestamp and entity ID of the last examined order.
     * @param string $sku
     */
    public function read(array $storeIds, string $lifecycle, string $cutoff, ?array $before, string $sku): array
    {
        $this->access->assertAllowed();
        if ($storeIds === []) {
            return [];
        }

        $states = match ($lifecycle) {
            'open' => self::OPEN,
            'final' => self::FINAL,
            default => [...self::OPEN, ...self::FINAL],
        };
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()->from(
            $this->resource->getTableName('sales_order', 'sales'),
            self::FIELDS
        )->where('store_id IN (?)', $storeIds)
            ->where('state IN (?)', $states)
            ->where('created_at <= :cutoff')
            ->order(['created_at DESC', 'entity_id DESC'])
            ->limit(($sku === '' ? self::PAGE_SIZE : self::SKU_WINDOW) + 1);
        $bind = ['cutoff' => $cutoff];
        if ($before !== null) {
            $select->where('created_at < :before_date OR (created_at = :same_date AND entity_id < :before_id)');
            $bind += [
                'before_date' => $before['created_at'],
                'same_date' => $before['created_at'],
                'before_id' => $before['entity_id'],
            ];
        }
        if ($sku !== '') {
            // Limit the materialized order window before doing indexed item lookups by order ID.
            $matchingItem = $connection->select()->from(
                ['items' => $this->resource->getTableName('sales_order_item', 'sales')],
                new Zend_Db_Expr('1')
            )->where('items.order_id = eligible.entity_id')
                ->where('CAST(items.sku AS BINARY) = CAST(:exact_sku AS BINARY)');
            $select = $connection->select()->from(['eligible' => $select], self::FIELDS)
                ->columns(['has_sku' => new Zend_Db_Expr('EXISTS (' . $matchingItem->assemble() . ')')])
                ->order(['created_at DESC', 'entity_id DESC']);
            $bind['exact_sku'] = $sku;
        }

        return $connection->fetchAll($select, $bind);
    }
}
