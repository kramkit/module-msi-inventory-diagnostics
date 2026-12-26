<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

class ReservationSample
{
    private const MAX_STOCKS = 32;
    private const ROWS_PER_STOCK = 1000;
    private const EXTRA_ROWS = 9000;
    private const MAX_ROWS = self::ROWS_PER_STOCK * self::MAX_STOCKS;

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
     * Sample retained reservation rows on each stock independently.
     *
     * @param string[] $skus
     * @param int|null $currentStockId
     * @return array{rows: array, stocks_truncated: bool, rows_truncated: bool}
     */
    public function read(array $skus, ?int $currentStockId): array
    {
        $this->access->assertAllowed();
        $empty = ['rows' => [], 'stocks_truncated' => false, 'rows_truncated' => false];
        if ($skus === []) {
            return $empty;
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_reservation');
        // The native stock/SKU/quantity index also includes retained rows for deleted stocks.
        $stockIds = array_map('intval', $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($table, ['stock_id'])
                ->order('stock_id ASC')
                ->limit(self::MAX_STOCKS + 1)
        ));
        if ($stockIds === []) {
            return $empty;
        }
        $stocksTruncated = count($stockIds) > self::MAX_STOCKS;
        if ($stocksTruncated) {
            $stockIds = array_slice($stockIds, 0, self::MAX_STOCKS);
            if ($currentStockId !== null && !in_array($currentStockId, $stockIds, true)) {
                $stockIds[self::MAX_STOCKS - 1] = $currentStockId;
            }
        }

        $initial = $this->collect($stockIds, $skus, self::ROWS_PER_STOCK);
        $byStock = $initial['rows'];
        $limited = $initial['limited'];
        $rowCount = array_sum(array_map('count', $byStock));

        // Share spare capacity among busy stocks without dropping candidates from quieter stocks.
        if ($limited && !$stocksTruncated && $rowCount < self::MAX_ROWS) {
            $spare = min(self::EXTRA_ROWS, self::MAX_ROWS - $rowCount);
            $limit = self::ROWS_PER_STOCK + intdiv($spare, count($limited));
            if ($limit > self::ROWS_PER_STOCK) {
                $more = $this->collect(array_keys($limited), $skus, $limit);
                foreach ($limited as $id => $unused) {
                    $expanded = $more['rows'][$id] ?? [];
                    if (array_slice($expanded, 0, self::ROWS_PER_STOCK) !== $byStock[$id]) {
                        // A different prefix is not a safe continuation of the original read.
                        continue;
                    }
                    $byStock[$id] = $expanded;
                    if (!isset($more['limited'][$id])) {
                        unset($limited[$id]);
                    }
                }
            }
        }
        ksort($byStock, SORT_NUMERIC);
        return [
            'rows' => array_merge([], ...array_values($byStock)),
            'stocks_truncated' => $stocksTruncated,
            'rows_truncated' => (bool)$limited,
        ];
    }

    /**
     * Use a sentinel row for each stock and keep the complete ordered prefix for drift checks.
     *
     * @param int[] $stockIds
     * @param string[] $skus
     * @param int $limit
     */
    private function collect(array $stockIds, array $skus, int $limit): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_reservation');
        $queries = [];
        foreach ($stockIds as $stockId) {
            $queries[] = $connection->select()
                ->from($table, ['reservation_id', 'stock_id', 'sku', 'quantity', 'metadata'])
                ->where('stock_id = ?', $stockId)
                ->where('sku IN (?)', $skus)
                ->order(['sku ASC', 'quantity ASC', 'reservation_id ASC'])
                ->limit($limit + 1);
        }
        // Each stock has its own bound so a busy stock cannot consume another stock's sample.
        $select = count($queries) === 1 ? $queries[0] : $connection->select()->union(
            array_map(static fn (Select $query): string => '(' . $query->assemble() . ')', $queries),
            Select::SQL_UNION_ALL
        );
        $rows = $limited = [];
        foreach ($connection->fetchAll($select) as $row) {
            $stockId = (int)$row['stock_id'];
            if (count($rows[$stockId] ?? []) >= $limit) {
                $limited[$stockId] = true;
                continue;
            }
            $rows[$stockId][] = $row;
        }
        return ['rows' => $rows, 'limited' => $limited];
    }
}
