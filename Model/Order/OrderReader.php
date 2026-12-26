<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\InputException;

class OrderReader
{
    private const ITEM_LIMIT = 150;
    private const ORDER_FIELDS = ['entity_id', 'increment_id', 'store_id', 'state', 'status', 'updated_at'];
    private const ITEM_FIELDS = [
        'item_id', 'parent_item_id', 'product_id', 'product_type', 'sku', 'is_virtual',
        'qty_ordered', 'qty_canceled', 'qty_refunded', 'qty_shipped', 'qty_invoiced',
    ];

    /**
     * @param Access $access
     * @param ResourceConnection $resource
     * @param Product $productResource
     */
    public function __construct(
        private readonly Access $access,
        private readonly ResourceConnection $resource,
        private readonly Product $productResource
    ) {
    }

    /**
     * Resolve one sales order and test whether the increment alone can identify it.
     *
     * @param string $incrementId
     * @param int|null $storeId
     * @return array{order: array, unique_increment: bool}
     */
    public function find(string $incrementId, ?int $storeId): array
    {
        $this->access->assertAllowed();
        $connection = $this->resource->getConnection('sales');
        $table = $this->resource->getTableName('sales_order', 'sales');
        $bind = ['increment' => $incrementId, 'exact' => $incrementId];
        $matching = $connection->select()->from($table, self::ORDER_FIELDS)
            ->where('increment_id = :increment')
            ->where('CAST(increment_id AS BINARY) = CAST(:exact AS BINARY)')
            ->limit(2);
        $lookup = clone $matching;
        if ($storeId !== null) {
            $lookup->where('store_id = :store_id');
        }
        $matches = $connection->fetchAll($lookup, $storeId === null ? $bind : $bind + ['store_id' => $storeId]);
        if ($matches === []) {
            throw new InputException(__('No order matches that order number and store filter.'));
        }
        if (count($matches) > 1) {
            throw new InputException(__('That order number matches multiple orders. Select its store view and retry.'));
        }

        $order = $matches[0];
        $unique = $storeId === null || !$connection->fetchOne(
            $matching->reset(Select::COLUMNS)
                ->columns('entity_id')
                ->where('entity_id <> :entity_id')
                ->limit(1),
            $bind + ['entity_id' => (int) $order['entity_id']]
        );

        return ['order' => $order, 'unique_increment' => $unique];
    }

    /**
     * Read only the item fields needed to trace inventory quantities.
     *
     * @param int $orderId
     * @return array{rows: array, truncated: bool}
     */
    public function getItems(int $orderId): array
    {
        $this->access->assertAllowed();
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from($this->resource->getTableName('sales_order_item', 'sales'), self::ITEM_FIELDS)
            ->where('order_id = :order_id')
            ->order('item_id ASC')
            ->limit(self::ITEM_LIMIT + 1);
        $rows = $connection->fetchAll($select, ['order_id' => $orderId]);
        $truncated = count($rows) > self::ITEM_LIMIT;
        if ($truncated) {
            array_pop($rows);
        }
        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * Find catalog SKUs by stored product ID even when some products have been deleted.
     *
     * @param int[] $productIds
     * @return array<int, string[]>
     */
    public function getCatalogSkus(array $productIds): array
    {
        $this->access->assertAllowed();
        if ($productIds === []) {
            return [];
        }

        $skus = [];
        foreach ($this->productResource->getProductsSku($productIds) as $product) {
            $sku = (string) $product['sku'];
            $skus[(int) $product['entity_id']][$sku] = $sku;
        }
        return array_map('array_values', $skus);
    }
}
