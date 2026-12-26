<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Demand;

use Magento\Catalog\Model\Product\Type;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    public const DEFAULT_DAYS = 7;
    public const MAX_DAYS = 30;
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 50;
    public const WATCH_QUANTITY = '1';
    public const WATCH_GROUP = 0;
    public const MAX_CANDIDATE_ORDERS = 10000;
    public const MAX_CANDIDATE_ITEMS = 50000;
    private const SECONDS_PER_DAY = 86400;
    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * @param StoreManagerInterface $stores
     * @param ResourceConnection $resources
     * @param DateTime $clock
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resources,
        private readonly DateTime $clock
    ) {
    }

    /**
     * Rank SKU demand and inspect the current watch scope without modifying either dataset.
     *
     * @param mixed $website
     * @param mixed $days
     * @param mixed $limit
     */
    public function execute(mixed $website, mixed $days = null, mixed $limit = null): array
    {
        $days = $this->wholeNumber($days ?? self::DEFAULT_DAYS, self::MAX_DAYS, __('Days'));
        $limit = $this->wholeNumber($limit ?? self::DEFAULT_LIMIT, self::MAX_LIMIT, __('Result limit'));
        $websites = $this->stores->getWebsites(false, true);
        if (!is_string($website) || $website === '' || !isset($websites[$website])) {
            throw new InputException(__('Select a valid storefront website code.'));
        }
        $websiteId = (int)$websites[$website]->getId();
        $storeIds = [];
        foreach ($this->stores->getStores() as $view) {
            $storeId = (int)$view->getId();
            if ($storeId > 0 && (int)$view->getWebsiteId() === $websiteId) {
                $storeIds[] = $storeId;
            }
        }

        $now = $this->clock->gmtTimestamp();
        $from = gmdate(self::FORMAT, $now - $days * self::SECONDS_PER_DAY);
        $to = gmdate(self::FORMAT, $now);
        $rows = $storeIds === [] ? [] : $this->rank($website, $websiteId, $storeIds, $from, $to, $limit);
        return [
            'schema_version' => 1,
            'status' => 'complete',
            'website' => $website,
            'days' => $days,
            'limit' => $limit,
            'from_utc' => $from,
            'to_utc' => $to,
            'scope' => ['qty' => self::WATCH_QUANTITY, 'store' => null, 'customer_group_id' => self::WATCH_GROUP],
            'items' => array_map(fn (array $row): array => [
                'sku' => (string)$row['sku'],
                'order_count' => (int)$row['order_count'],
                'ordered_qty' => (string)$row['ordered_qty'],
                'latest_order_at_utc' => $row['latest_order_at_utc'],
                'watched' => $row['guest_watch'] !== null,
                'watch_origin' => $this->watchOrigin($row['guest_watch']),
                'default_context_watch_origin' => $this->watchOrigin($row['default_context_watch']),
            ], $rows),
        ];
    }

    /**
     * Validate a positive whole number before building the report query.
     *
     * @param mixed $value
     * @param int $max
     * @param Phrase $label
     */
    private function wholeNumber(mixed $value, int $max, Phrase $label): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]?\z/', (string)$value)
            || (int)$value > $max
        ) {
            throw new InputException(__('%1 must be a whole number from 1 to %2.', $label, $max));
        }
        return (int)$value;
    }

    /**
     * Count each order once per eligible SKU and join watches only after limiting the rank.
     *
     * @param string $website
     * @param int $websiteId
     * @param int[] $storeIds
     * @param string $from
     * @param string $to
     * @param int $limit
     */
    private function rank(string $website, int $websiteId, array $storeIds, string $from, string $to, int $limit): array
    {
        $db = $this->resources->getConnection('sales');
        $orderTable = $db->quoteIdentifier($this->resources->getTableName('sales_order', 'sales'));
        $itemTable = $db->quoteIdentifier($this->resources->getTableName('sales_order_item', 'sales'));
        $catalogTable = $db->quoteIdentifier($this->resources->getTableName('catalog_product_entity'));
        $websiteTable = $db->quoteIdentifier($this->resources->getTableName('catalog_product_website'));
        $watchTable = $db->quoteIdentifier($this->resources->getTableName('kramkit_msi_watch'));
        $storeFilter = $db->quoteInto('placed.store_id IN (?)', $storeIds);
        $orderBudget = self::MAX_CANDIDATE_ORDERS;
        $itemBudget = self::MAX_CANDIDATE_ITEMS;
        $orderProbeLimit = $orderBudget + 1;
        $itemProbeLimit = $itemBudget + 1;
        $quantity = 'item.qty_ordered - GREATEST(COALESCE(item.qty_canceled, 0), COALESCE(parent.qty_canceled, 0))';
        // The limited CTEs keep the probes and ranking in the same statement snapshot.
        // Drive both item reads from bounded candidates, with a count gate before each read.
        // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql -- The select builder cannot express CTEs.
        $sql = <<<SQL
            WITH candidate_orders AS (
                SELECT placed.entity_id, placed.created_at
                FROM $orderTable AS placed
                WHERE $storeFilter
                    AND placed.created_at >= :from_utc AND placed.created_at <= :to_utc
                    AND (placed.state IS NULL OR placed.state <> :canceled)
                LIMIT $orderProbeLimit
            ),
            order_budget AS (
                SELECT COUNT(*) AS candidate_order_count FROM candidate_orders
            ),
            candidate_items AS (
                SELECT raw_item.item_id, placed.created_at
                FROM order_budget
                STRAIGHT_JOIN candidate_orders AS placed
                    ON order_budget.candidate_order_count BETWEEN 1 AND $orderBudget
                STRAIGHT_JOIN $itemTable AS raw_item ON raw_item.order_id = placed.entity_id
                LIMIT $itemProbeLimit
            ),
            item_budget AS (
                SELECT COUNT(*) AS candidate_item_count FROM candidate_items
            ),
            ranked AS (
                SELECT STRAIGHT_JOIN
                    product.sku, COUNT(DISTINCT item.order_id) AS order_count,
                    SUM($quantity) AS ordered_qty, MAX(candidate.created_at) AS latest_order_at_utc
                FROM item_budget
                INNER JOIN candidate_items AS candidate ON item_budget.candidate_item_count BETWEEN 1 AND $itemBudget
                INNER JOIN $itemTable AS item ON item.item_id = candidate.item_id
                LEFT JOIN $itemTable AS parent
                    ON parent.item_id = item.parent_item_id AND parent.order_id = item.order_id
                INNER JOIN $catalogTable AS product
                    ON product.entity_id = item.product_id AND CAST(item.sku AS BINARY) = CAST(product.sku AS BINARY)
                INNER JOIN $websiteTable AS assignment
                    ON assignment.product_id = product.entity_id AND assignment.website_id = :website_id
                WHERE item.product_type = :historical_simple
                    AND (item.parent_item_id IS NULL
                        OR (parent.product_type = :configurable AND parent.parent_item_id IS NULL))
                    AND product.type_id = :current_simple
                    AND CHAR_LENGTH(TRIM(product.sku)) > 0 AND product.sku NOT REGEXP '[[:cntrl:]]'
                    AND $quantity > 0
                GROUP BY product.sku, CAST(product.sku AS BINARY)
                ORDER BY order_count DESC, latest_order_at_utc DESC, CAST(product.sku AS BINARY)
                LIMIT $limit
            )
            SELECT order_budget.candidate_order_count, item_budget.candidate_item_count,
                ranked.sku, ranked.order_count, ranked.ordered_qty, ranked.latest_order_at_utc,
                guest.automatic AS guest_watch, context_watch.automatic AS default_context_watch
            FROM order_budget
            CROSS JOIN item_budget
            LEFT JOIN ranked ON TRUE
            LEFT JOIN $watchTable AS guest
                ON guest.sku = ranked.sku AND guest.website = :guest_website AND guest.qty = :guest_qty
                    AND guest.store_code = '' AND guest.group_id = :guest_group
            LEFT JOIN $watchTable AS context_watch
                ON context_watch.sku = ranked.sku AND context_watch.website = :context_website
                    AND context_watch.qty = :context_qty AND context_watch.store_code = ''
                    AND context_watch.group_id = ''
            ORDER BY ranked.order_count DESC, ranked.latest_order_at_utc DESC, CAST(ranked.sku AS BINARY)
            SQL;
        // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql

        $rows = $db->fetchAll($sql, [
            'website_id' => $websiteId,
            'from_utc' => $from,
            'to_utc' => $to,
            'canceled' => Order::STATE_CANCELED,
            'historical_simple' => Type::TYPE_SIMPLE,
            'current_simple' => Type::TYPE_SIMPLE,
            'configurable' => Configurable::TYPE_CODE,
            'guest_website' => $website,
            'guest_qty' => self::WATCH_QUANTITY,
            'guest_group' => (string)self::WATCH_GROUP,
            'context_website' => $website,
            'context_qty' => self::WATCH_QUANTITY,
        ]);
        // The two count rows survive even when the ranking has no eligible rows.
        $this->assertCandidateLimit((int)$rows[0]['candidate_order_count'], $orderBudget, __('orders'));
        $this->assertCandidateLimit((int)$rows[0]['candidate_item_count'], $itemBudget, __('order lines'));
        return $rows[0]['sku'] === null ? [] : $rows;
    }

    /**
     * Report an overflow detected by one of the capped SQL probes.
     *
     * @param int $count
     * @param int $maximum
     * @param Phrase $records
     * @return void
     * @throws InputException
     */
    private function assertCandidateLimit(int $count, int $maximum, Phrase $records): void
    {
        if ($count > $maximum) {
            throw new InputException(__(
                'The selected window exceeds the report safety limit of %1 %2. '
                . 'Reduce Days and run the report again. No partial ranking was returned.',
                $maximum,
                $records
            ));
        }
    }

    /**
     * Decode the monitor's nullable join flag without losing manual watches represented by zero.
     *
     * @param int|string|null $flag
     */
    private function watchOrigin(int|string|null $flag): ?string
    {
        return $flag === null ? null : ((int)$flag === 1 ? 'automatic' : 'manual');
    }
}
