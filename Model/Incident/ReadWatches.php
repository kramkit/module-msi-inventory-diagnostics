<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Incident;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use PDO;

class ReadWatches
{
    public const LIMIT = 1000;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read the same snapshot for coverage, filters and groups.
     *
     * @return list<array>
     * @throws LocalizedException
     */
    public function all(): array
    {
        return iterator_to_array($this->iterate(), false);
    }

    /**
     * Read one bounded snapshot without retaining every observation payload in a PHP row array.
     *
     * @return iterable<array>
     * @throws LocalizedException
     */
    public function iterate(): iterable
    {
        return $this->read([
            'id', 'sku', 'website', 'store_code', 'group_id', 'qty', 'automatic',
            'state', 'checked_at', 'opened_at', 'observations',
        ]);
    }

    /**
     * Keep all watch identities in the bounded snapshot and transfer evidence only for matching watches.
     *
     * @param string $sku
     * @param string $website
     * @return iterable<array>
     * @throws LocalizedException
     */
    public function forSourceChanges(string $sku, string $website): iterable
    {
        $columns = ['id', 'sku', 'website', 'store_code', 'state', 'qty'];
        $conditions = $bind = [];
        foreach (['sku' => $sku, 'website' => $website] as $column => $value) {
            if ($value !== '') {
                // Compare UTF-8 bytes, including trailing spaces, as PHP does for exact identifiers.
                $conditions[] = "CAST(CONVERT(`$column` USING utf8mb4) AS BINARY) = CAST(? AS BINARY)";
                $bind[] = $value;
            }
        }
        if ($conditions) {
            $predicate = implode(' AND ', $conditions);
            $columns['observations'] = new Expression("CASE WHEN $predicate THEN `observations` END");
        } else {
            $columns[] = 'observations';
        }

        return $this->read($columns, $bind);
    }

    /**
     * Count the complete result, including rows without evidence, before a report can return.
     *
     * @param array $columns
     * @param list<string> $bind
     * @return iterable<array>
     * @throws LocalizedException
     */
    private function read(array $columns, array $bind = []): iterable
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($this->resource->getTableName('kramkit_msi_watch'), $columns)
            ->order('id ASC')->limit(self::LIMIT + 1);
        $statement = $connection->query($select, $bind);
        try {
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (++$count > self::LIMIT) {
                    throw new LocalizedException(__(
                        'Inventory incidents could not be compiled because the monitor contains more than %1 watches.',
                        self::LIMIT
                    ));
                }
                yield $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }
}
