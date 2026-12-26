<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use KramKit\MsiInventoryDiagnostics\Model\Hold\Access;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use PDOException;
use Zend_Db_Statement_Exception;

class ReservationBreakdown
{
    private const EVENT_LIMIT = 500;
    private const EVENT_PROBE_LIMIT = 2000;
    private const QUANTITY_BUCKET_LIMIT = 16;
    private const QUANTITY_INDEX_COLUMNS = ['stock_id', 'sku', 'quantity'];
    private const RECENT_ID_WINDOW = 20000;
    private const ORDER_MATCH_LIMIT = 1000;
    private const QUANTITY_SCALE = 10000;
    private const FINAL_STATES = [Order::STATE_COMPLETE, Order::STATE_CLOSED, Order::STATE_CANCELED];
    private const OPEN_STATES = [
        Order::STATE_NEW,
        Order::STATE_PENDING_PAYMENT,
        Order::STATE_PROCESSING,
        Order::STATE_HOLDED,
        Order::STATE_PAYMENT_REVIEW,
    ];

    /**
     * @param ResourceConnection $resource
     * @param Access $holdAccess
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Access $holdAccess
    ) {
    }

    /**
     * Group recent events by the current state of each resolved order.
     *
     * @param string $sku
     * @param int $stockId
     * @return array<string, int|float|bool>
     */
    public function execute(string $sku, int $stockId): array
    {
        return $this->summarize($this->read($sku, $stockId, false));
    }

    /**
     * Background and batch checks only need order states when the ledger can be fully grouped.
     *
     * @param string $sku
     * @param int $stockId
     */
    public function forDecision(string $sku, int $stockId): array
    {
        $sample = $this->read($sku, $stockId, false, true);
        if ($sample['truncated']) {
            return ['truncated' => true, 'sample_skipped' => true];
        }
        return $this->summarize($sample);
    }

    /**
     * Sum only resolved balances and keep unknown events separate.
     *
     * @param array $sample
     */
    private function summarize(array $sample): array
    {
        [$orderTotals, $unknownQty, $unknownEvents] = $this->group($sample);

        $openQty = 0;
        $finalQty = 0;
        $finalCount = 0;
        foreach ($orderTotals as ['quantity' => $quantity, 'final' => $final]) {
            if ($final) {
                $finalQty += $quantity;
                $finalCount += (int) ($quantity !== 0);
            } else {
                $openQty += $quantity;
            }
        }

        return [
            'events' => count($sample['events']),
            'truncated' => $sample['truncated'],
            'orders' => count($orderTotals),
            'open_qty' => (float) ($openQty / self::QUANTITY_SCALE),
            'final_qty' => (float) ($finalQty / self::QUANTITY_SCALE),
            'final_count' => $finalCount,
            'unknown_qty' => (float) ($unknownQty / self::QUANTITY_SCALE),
            'unknown_events' => $unknownEvents,
        ];
    }

    /**
     * Read signed nonzero balances with order identities for an authorized Admin request.
     *
     * @param string $sku
     * @param int $stockId
     */
    public function getHoldingOrders(string $sku, int $stockId): array
    {
        $this->holdAccess->assertAllowed();
        $sample = $this->read($sku, $stockId, true);
        [$totals, $unknownQty, $unknownEvents] = $this->group($sample);
        $changed = $sample !== $this->read($sku, $stockId, true);

        $nonzero = array_filter($totals, static fn (array $total): bool => $total['quantity'] !== 0);
        // Put final-state balances first, then negative reservations and positive movements.
        uasort($nonzero, static function (array $left, array $right): int {
            return [(int) !$left['final'], (int) ($left['quantity'] > 0), -abs($left['quantity'])]
                <=> [(int) !$right['final'], (int) ($right['quantity'] > 0), -abs($right['quantity'])];
        });
        $orders = [];
        foreach ($nonzero as $entityId => $total) {
            $order = $sample['by_entity'][$entityId];
            $orders[] = [
                'increment_id' => $order['increment_id'],
                'store_id' => $order['store_id'] === null ? null : (int) $order['store_id'],
                'state' => $order['state'],
                'quantity' => (float) ($total['quantity'] / self::QUANTITY_SCALE),
                'final' => $total['final'],
            ];
        }

        return [
            'orders' => $orders,
            'sample_qty' => (float) (array_sum(array_column($sample['events'], 1)) / self::QUANTITY_SCALE),
            'events' => count($sample['events']),
            'truncated' => $sample['truncated'],
            'order_lookup_truncated' => $sample['order_lookup_truncated'],
            'changed' => $changed,
            'unknown_events' => $unknownEvents,
            'unknown_qty' => (float) ($unknownQty / self::QUANTITY_SCALE),
            'sku_variants' => $sample['sku_variants'],
        ];
    }

    /**
     * Fetch recent reservation movements and resolve their order references in bulk.
     *
     * @param string $sku
     * @param int $stockId
     * @param bool $detail
     * @param bool $decisionOnly
     */
    private function read(string $sku, int $stockId, bool $detail, bool $decisionOnly = false): array
    {
        [$rows, $truncated] = $this->readRows($sku, $stockId, $detail, $decisionOnly);
        if ($decisionOnly && $truncated) {
            return ['truncated' => true];
        }
        [$events, $entityIds, $incrementIds, $variants] = $this->readEvents($rows, $detail ? $sku : null);
        [$byEntity, $byIncrement, $lookupTruncated] = $this->getOrders($entityIds, $incrementIds, $detail);
        return [
            'events' => $events,
            'truncated' => $truncated,
            'sku_variants' => $variants,
            'by_entity' => $byEntity,
            'by_increment' => $byIncrement,
            'order_lookup_truncated' => $lookupTruncated,
            'rows' => $detail ? $rows : [],
        ];
    }

    /**
     * Select the newest events from a bounded set of candidates.
     *
     * @param string $sku
     * @param int $stockId
     * @param bool $detail
     * @param bool $decisionOnly
     */
    private function readRows(string $sku, int $stockId, bool $detail, bool $decisionOnly): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('inventory_reservation');
        $bindings = ['stock_id' => $stockId, 'sku' => $sku];
        $fields = $detail ? ['reservation_id', 'sku', 'quantity', 'metadata'] : ['quantity', 'metadata'];
        $index = $this->getQuantityIndex($table);
        if ($index === null) {
            return [$decisionOnly ? [] : $this->readRecentRows($table, $bindings, $fields), true];
        }

        $quotedTable = $connection->quoteIdentifier($table);
        $quotedIndex = $connection->quoteIdentifier($index);
        $from = "$quotedTable FORCE INDEX ($quotedIndex)";
        // The select builder cannot express index hints. This covering probe needs no metadata reads.
        // phpcs:ignore Magento2.SQL.RawQuery
        $probe = "SELECT reservation_id FROM $from WHERE stock_id = :stock_id AND sku = :sku LIMIT "
            . (($decisionOnly ? self::EVENT_LIMIT : self::EVENT_PROBE_LIMIT) + 1);
        try {
            $ids = $connection->fetchCol($probe, $bindings);
            $truncated = count($ids) > self::EVENT_LIMIT;
            if ($decisionOnly && $truncated) {
                return [[], true];
            }
            if (count($ids) > self::EVENT_PROBE_LIMIT) {
                $ids = $this->readNewestIdsByQuantity($from, $bindings);
            } elseif ($truncated) {
                rsort($ids, SORT_NUMERIC);
                $ids = array_slice($ids, 0, self::EVENT_LIMIT);
            }
        } catch (Zend_Db_Statement_Exception $exception) {
            $cause = $exception->getPrevious();
            // An invisible or recently removed index can still appear in the adapter's index list.
            if (!$cause instanceof PDOException || (int) ($cause->errorInfo[1] ?? 0) !== 1176) {
                throw $exception;
            }
            return [$decisionOnly ? [] : $this->readRecentRows($table, $bindings, $fields), true];
        }
        if ($ids === []) {
            return [[], $truncated];
        }

        $columns = implode(', ', $fields);
        $idList = implode(', ', array_map('intval', $ids));
        // phpcs:ignore Magento2.SQL.RawQuery
        $sql = "SELECT $columns FROM $quotedTable FORCE INDEX (PRIMARY) WHERE reservation_id IN ($idList)"
            . ' AND stock_id = :stock_id AND sku = :sku ORDER BY reservation_id DESC';
        $rows = $connection->fetchAll($sql, $bindings);
        return [$rows, $truncated || count($rows) !== count($ids)];
    }

    /**
     * Find Magento's reservation quantity index on the resolved table.
     *
     * @param string $table
     */
    private function getQuantityIndex(string $table): ?string
    {
        foreach ($this->resource->getConnection()->getIndexList($table) as $index) {
            if ($index['COLUMNS_LIST'] === self::QUANTITY_INDEX_COLUMNS && $index['INDEX_METHOD'] === 'BTREE') {
                return $index['KEY_NAME'];
            }
        }
        return null;
    }

    /**
     * Seek both ends of the remaining quantity range, then merge the newest IDs in the sampled buckets.
     *
     * @param string $from Quoted table and quantity index hint.
     * @param array $bindings Stock ID and SKU.
     * @return array
     */
    private function readNewestIdsByQuantity(string $from, array $bindings): array
    {
        $connection = $this->resource->getConnection();
        $range = [];
        $queries = [];
        $bucketBindings = [];
        for ($bucket = 0; $bucket < self::QUANTITY_BUCKET_LIMIT; ++$bucket) {
            $direction = $bucket % 2 === 0 ? 'ASC' : 'DESC';
            $where = 'stock_id = :stock_id AND sku = :sku';
            if (isset($range['lower'])) {
                $where .= ' AND quantity > CAST(:lower AS DECIMAL(10,4))';
            }
            if (isset($range['upper'])) {
                $where .= ' AND quantity < CAST(:upper AS DECIMAL(10,4))';
            }
            // phpcs:ignore Magento2.SQL.RawQuery
            $seek = "SELECT quantity FROM $from WHERE $where ORDER BY quantity $direction LIMIT 1";
            $quantity = $connection->fetchOne($seek, $bindings + $range);
            if ($quantity === false) {
                break;
            }
            $range[$direction === 'ASC' ? 'lower' : 'upper'] = $quantity;

            // With the three index columns fixed, InnoDB can read reservation IDs backward within the bucket.
            // phpcs:ignore Magento2.SQL.RawQuery
            $queries[] = "SELECT reservation_id FROM $from WHERE stock_id = :stock_$bucket AND sku = :sku_$bucket"
                . " AND quantity = CAST(:quantity_$bucket AS DECIMAL(10,4))"
                . ' ORDER BY reservation_id DESC LIMIT ' . self::EVENT_LIMIT;
            $bucketBindings['stock_' . $bucket] = $bindings['stock_id'];
            $bucketBindings['sku_' . $bucket] = $bindings['sku'];
            $bucketBindings['quantity_' . $bucket] = $quantity;
        }

        if ($queries === []) {
            return [];
        }
        $select = $queries[0];
        if (count($queries) > 1) {
            $select = '(' . implode(') UNION ALL (', $queries) . ') ORDER BY reservation_id DESC LIMIT '
                . self::EVENT_LIMIT;
        }
        return $connection->fetchCol($select, $bucketBindings);
    }

    /**
     * Walk a fixed-width primary-key range rather than sorting the matching history.
     *
     * @param string $table
     * @param array $bindings
     * @param string[] $fields
     */
    private function readRecentRows(string $table, array $bindings, array $fields): array
    {
        $connection = $this->resource->getConnection();
        $latest = $connection->select()
            ->from($table, ['reservation_id'])
            ->order('reservation_id DESC')
            ->limit(1);
        $lastId = (int) $connection->fetchOne($latest);
        if ($lastId === 0) {
            return [];
        }

        $columns = implode(', ', $fields);
        $quotedTable = $connection->quoteIdentifier($table);
        $bindings['first_id'] = max(1, $lastId - self::RECENT_ID_WINDOW + 1);
        $bindings['last_id'] = $lastId;
        // The select builder cannot express index hints. Keep the range on the native primary key.
        // phpcs:ignore Magento2.SQL.RawQuery
        $sql = "SELECT $columns FROM $quotedTable FORCE INDEX (PRIMARY)"
            . ' WHERE reservation_id BETWEEN :first_id AND :last_id AND stock_id = :stock_id AND sku = :sku'
            . ' ORDER BY reservation_id DESC LIMIT ' . self::EVENT_LIMIT;
        return $connection->fetchAll($sql, $bindings);
    }

    /**
     * Convert four-place MSI quantities into integer units and collect distinct references.
     *
     * @param array $rows
     * @param string|null $exactSku
     */
    private function readEvents(array $rows, ?string $exactSku): array
    {
        $events = [];
        $entityIds = [];
        $incrementIds = [];
        $variants = 0;
        foreach ($rows as $row) {
            $otherSku = $exactSku !== null && $row['sku'] !== $exactSku;
            $variants += (int) $otherSku;
            $reference = $otherSku ? null : $this->getOrderReference($row['metadata']);
            if ($reference !== null) {
                [$entityId, $incrementId] = $reference;
                if ($entityId !== null) {
                    $entityIds[$entityId] = $entityId;
                } else {
                    $incrementIds[$incrementId] = $incrementId;
                }
            }
            $events[] = [$reference, (int) round((float) $row['quantity'] * self::QUANTITY_SCALE)];
        }
        return [$events, array_values($entityIds), array_values($incrementIds), $variants];
    }

    /**
     * Aggregate exact signed balances by order and retain unresolved events separately.
     *
     * @param array $sample
     */
    private function group(array $sample): array
    {
        $orderTotals = [];
        $unknownQty = 0;
        $unknownEvents = 0;
        foreach ($sample['events'] as [$reference, $quantity]) {
            $order = $this->resolveOrder($reference, $sample['by_entity'], $sample['by_increment']);
            $state = $order['state'] ?? null;
            $final = in_array($state, self::FINAL_STATES, true);
            if (!$final && !in_array($state, self::OPEN_STATES, true)) {
                $unknownQty += $quantity;
                ++$unknownEvents;
                continue;
            }

            $entityId = (int) $order['entity_id'];
            $orderTotals[$entityId] ??= ['quantity' => 0, 'final' => $final];
            $orderTotals[$entityId]['quantity'] += $quantity;
        }

        return [$orderTotals, $unknownQty, $unknownEvents];
    }

    /**
     * Read only recognized order references and preserve leading zeros in increment IDs.
     *
     * @param string|null $rawMetadata
     * @return array{?int, ?string}|null
     */
    private function getOrderReference(?string $rawMetadata): ?array
    {
        $metadata = json_decode($rawMetadata ?? '', true);
        if (!is_array($metadata)
            || ($metadata['object_type'] ?? null) !== 'order'
            || !is_string($metadata['event_type'] ?? null)
            || $metadata['event_type'] === ''
        ) {
            return null;
        }

        $entity = $metadata['object_id'] ?? '';
        $increment = $metadata['object_increment_id'] ?? '';
        if (!is_string($increment) || (!is_string($entity) && !is_int($entity))) {
            return null;
        }
        if ($entity === '') {
            return $increment === '' ? null : [null, $increment];
        }

        $entityId = filter_var($entity, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1,
            'max_range' => 4294967295,
        ]]);
        if ($entityId === false || (string) $entityId !== (string) $entity) {
            return null;
        }

        return [$entityId, $increment === '' ? null : $increment];
    }

    /**
     * Resolve both kinds of reference in bulk and flag ambiguous increment IDs.
     *
     * @param int[] $entityIds
     * @param string[] $incrementIds
     * @param bool $detail
     */
    private function getOrders(array $entityIds, array $incrementIds, bool $detail): array
    {
        if ($entityIds === [] && $incrementIds === []) {
            return [[], [], false];
        }

        $connection = $this->resource->getConnection('sales');
        $table = $this->resource->getTableName('sales_order', 'sales');
        $queries = [];
        $bindings = [];
        $fields = ['entity_id', 'increment_id', 'state'];
        if ($detail) {
            array_push($fields, 'store_id', 'updated_at');
        }
        foreach (['entity_id' => $entityIds, 'increment_id' => $incrementIds] as $field => $values) {
            if ($values === []) {
                continue;
            }

            $placeholders = [];
            foreach ($values as $index => $value) {
                $placeholder = ':' . $field . '_' . $index;
                $bindings[$placeholder] = $value;
                $placeholders[] = $placeholder;
            }
            $in = implode(', ', $placeholders);
            $queries[] = $connection->select()
                ->from($table, $fields)
                ->where("$field IN ($in)");
        }

        // Read both sets in one statement so each matching order has a single observed state.
        $select = count($queries) === 1 ? $queries[0] : $connection->select()->union($queries);
        if ($detail) {
            $select->order('entity_id ASC')->limit(self::ORDER_MATCH_LIMIT + 1);
        }
        $matches = $connection->fetchAll($select, $bindings);
        $truncated = $detail && count($matches) > self::ORDER_MATCH_LIMIT;
        if ($truncated) {
            array_pop($matches);
        }
        $byEntity = [];
        $byIncrement = [];
        $requestedIncrements = array_fill_keys($incrementIds, true);
        foreach ($matches as $order) {
            $byEntity[(int) $order['entity_id']] = $order;
            $incrementId = $order['increment_id'];
            if (!$truncated && is_string($incrementId) && isset($requestedIncrements[$incrementId])) {
                // Increment IDs can repeat across stores. The metadata carries no store ID.
                $byIncrement[$incrementId] = array_key_exists($incrementId, $byIncrement) ? null : $order;
            }
        }

        return [$byEntity, $byIncrement, $truncated];
    }

    /**
     * Require both identifiers to agree when the event supplies both.
     *
     * @param array|null $reference
     * @param array $byEntity
     * @param array $byIncrement
     */
    private function resolveOrder(?array $reference, array $byEntity, array $byIncrement): ?array
    {
        if ($reference === null) {
            return null;
        }

        [$entityId, $incrementId] = $reference;
        if ($entityId === null) {
            return $byIncrement[$incrementId] ?? null;
        }

        $order = $byEntity[$entityId] ?? null;
        if ($incrementId !== null && ($order['increment_id'] ?? null) !== $incrementId) {
            return null;
        }

        return $order;
    }
}
