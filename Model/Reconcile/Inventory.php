<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Reconcile;

use Magento\Framework\App\ResourceConnection;

/**
 * Read source, product and source item evidence for the requested identifier pairs.
 */
class Inventory
{
    private const BATCH_SIZE = 100;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Return evidence keyed by identifiers as stored, retaining exact case, accents and spaces.
     *
     * @param array $rows
     * @return array
     */
    public function read(array $rows): array
    {
        $evidence = ['sources' => [], 'products' => [], 'items' => []];
        if (!$rows) {
            return $evidence;
        }

        $connection = $this->resource->getConnection();
        $sourceTable = $this->resource->getTableName('inventory_source');
        $productTable = $this->resource->getTableName('catalog_product_entity');
        $itemTable = $this->resource->getTableName('inventory_source_item');

        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            $sources = array_values(array_unique(array_column($batch, 'source_code'), SORT_STRING));
            $skus = array_values(array_unique(array_column($batch, 'sku'), SORT_STRING));
            $sourceQuery = $connection->select()->from($sourceTable, ['source_code', 'enabled'])
                ->where('source_code IN (?)', $sources);
            $productQuery = $connection->select()->from($productTable, ['sku'])
                ->where('sku IN (?)', $skus);

            // Indexed SQL predicates may match aliases under the database collation.
            // Use the stored values as exact PHP keys when comparing each requested pair.
            foreach ($connection->fetchPairs($sourceQuery) as $code => $enabled) {
                $evidence['sources'][$code] = $enabled;
            }
            foreach ($connection->fetchCol($productQuery) as $sku) {
                $evidence['products'][$sku] = true;
            }

            $pairs = [];
            foreach ($batch as $row) {
                if (array_key_exists($row['source_code'], $evidence['sources'])) {
                    $pairs[$row['source_code']][] = $row['sku'];
                }
            }
            if (!$pairs) {
                continue;
            }
            $predicates = [];
            foreach ($pairs as $source => $sourceSkus) {
                $predicates[] = '(' . $connection->quoteInto('source_code = ?', (string)$source)
                    . ' AND ' . $connection->quoteInto('sku IN (?)', $sourceSkus) . ')';
            }
            $itemQuery = $connection->select()->from($itemTable, ['source_code', 'sku', 'quantity', 'status'])
                ->where(implode(' OR ', $predicates));
            foreach ($connection->fetchAll($itemQuery) as $item) {
                $evidence['items'][$item['source_code']][$item['sku']] = $item;
            }
        }

        return $evidence;
    }
}
