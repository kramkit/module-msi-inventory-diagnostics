<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Read bounded persisted source evidence without hydrating MSI entities.
 */
class SourceStatus
{
    public const MAX_ROWS = 500;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Retain priority order and incomplete links even when the source record is missing.
     *
     * @param int $stockId
     * @return array<string|int, bool|null>
     * @throws \OverflowException
     */
    public function linked(int $stockId): array
    {
        $db = $this->resource->getConnection();
        // Bound the link scan before ordering or loading source flags.
        $links = $db->select()
            ->from($this->resource->getTableName('inventory_source_stock_link'), ['source_code', 'priority'])
            ->where('stock_id = ?', $stockId)
            ->limit(self::MAX_ROWS + 1);
        $query = $db->select()
            ->from(['link' => $links], ['source_code'])
            ->joinLeft(
                ['source' => $this->resource->getTableName('inventory_source')],
                'source.source_code = link.source_code',
                ['enabled']
            )
            ->order(['link.priority ASC', 'link.source_code ASC']);
        $flags = $this->requireComplete($db->fetchPairs($query));
        return array_map(static fn ($flag) => $flag === null ? null : (bool)$flag, $flags);
    }

    /**
     * Read the item quantity and status and the flag for its exact source code.
     *
     * @param string $sku
     * @throws \OverflowException
     */
    public function items(string $sku): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()
            ->from(
                ['item' => $this->resource->getTableName('inventory_source_item')],
                ['source_code', 'quantity', 'status']
            )
            ->joinLeft(
                ['source' => $this->resource->getTableName('inventory_source')],
                'source.source_code = item.source_code'
                    . ' AND CAST(source.source_code AS BINARY) = CAST(item.source_code AS BINARY)',
                ['enabled']
            )
            ->where('item.sku = ?', $sku)
            ->limit(self::MAX_ROWS + 1);
        return $this->requireComplete($db->fetchAll($query));
    }

    /**
     * Reject incomplete evidence when the extra row is present.
     *
     * @param array $rows
     */
    private function requireComplete(array $rows): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new \OverflowException('The source evidence limit was exceeded.');
        }
        return $rows;
    }
}
