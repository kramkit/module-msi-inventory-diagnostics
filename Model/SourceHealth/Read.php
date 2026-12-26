<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\SourceHealth;

use Magento\Framework\App\ResourceConnection;

class Read
{
    public const MAX_SOURCES = 250;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read all relevant source facts in one query, with one extra row to identify incomplete coverage.
     *
     * @param int $stockId
     * @param string $sku
     */
    public function sources(int $stockId, string $sku): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()
            ->from(
                ['link' => $this->resource->getTableName('inventory_source_stock_link')],
                ['source_code', 'priority']
            )
            ->joinLeft(
                ['source' => $this->resource->getTableName('inventory_source')],
                'source.source_code = link.source_code',
                ['source_enabled' => 'enabled']
            )
            ->joinLeft(
                ['item' => $this->resource->getTableName('inventory_source_item')],
                'item.source_code = link.source_code AND ' . $db->quoteInto('item.sku = ?', $sku),
                ['source_item_id', 'quantity', 'item_status' => 'status']
            )
            ->joinLeft(
                ['notification' => $this->resource->getTableName('inventory_low_stock_notification_configuration')],
                'notification.source_code = item.source_code AND notification.sku = item.sku',
                ['source_threshold' => 'notify_stock_qty']
            )
            ->where('link.stock_id = ?', $stockId)
            ->order(['link.priority ASC', 'link.source_code ASC'])
            ->limit(self::MAX_SOURCES + 1);

        return $db->fetchAll($select);
    }

    /**
     * Read the shared product inventory settings from Magento's default stock item.
     *
     * @param int $productId
     * @param int $defaultStockId
     */
    public function productSettings(int $productId, int $defaultStockId): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()
            ->from(
                $this->resource->getTableName('cataloginventory_stock_item'),
                ['manage_stock', 'use_config_manage_stock', 'notify_stock_qty', 'use_config_notify_stock_qty']
            )
            ->where('product_id = ?', $productId)
            ->where('stock_id = ?', $defaultStockId)
            ->limit(1);

        return $db->fetchRow($select) ?: [];
    }
}
