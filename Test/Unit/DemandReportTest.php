<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Demand\Access;
use KramKit\MsiInventoryDiagnostics\Model\Demand\Report;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DemandReportTest extends TestCase
{
    public function testBoundedAggregateKeepsNumericSkusAndExactGuestCoverage(): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchAll')->with(
            self::callback(static function (string $sql): bool {
                $sql = preg_replace('/\s+/', ' ', $sql);
                foreach ([
                    'WITH candidate_orders AS ( SELECT placed.entity_id, placed.created_at',
                    '`prefix_sales_order` AS placed',
                    'placed.store_id IN (2, 3)',
                    'placed.created_at >= :from_utc AND placed.created_at <= :to_utc',
                    '(placed.state IS NULL OR placed.state <> :canceled)',
                    'LIMIT 10001 ), order_budget AS (',
                    'SELECT COUNT(*) AS candidate_order_count FROM candidate_orders',
                    'FROM order_budget STRAIGHT_JOIN candidate_orders AS placed',
                    'ON order_budget.candidate_order_count BETWEEN 1 AND 10000',
                    'STRAIGHT_JOIN `prefix_sales_order_item` AS raw_item ON raw_item.order_id = placed.entity_id'
                        . ' LIMIT 50001',
                    'SELECT COUNT(*) AS candidate_item_count FROM candidate_items',
                    'ranked AS ( SELECT STRAIGHT_JOIN product.sku, COUNT(DISTINCT item.order_id)',
                    'MAX(candidate.created_at)',
                    'SUM(item.qty_ordered - GREATEST(COALESCE(item.qty_canceled, 0), '
                        . 'COALESCE(parent.qty_canceled, 0)))',
                    'FROM item_budget INNER JOIN candidate_items AS candidate',
                    'ON item_budget.candidate_item_count BETWEEN 1 AND 50000',
                    '`prefix_sales_order_item` AS item ON item.item_id = candidate.item_id',
                    '`prefix_sales_order_item` AS parent ON parent.item_id = item.parent_item_id'
                        . ' AND parent.order_id = item.order_id',
                    '`prefix_catalog_product_entity` AS product ON product.entity_id = item.product_id'
                        . ' AND CAST(item.sku AS BINARY) = CAST(product.sku AS BINARY)',
                    '`prefix_catalog_product_website` AS assignment',
                    'assignment.website_id = :website_id',
                    'WHERE item.product_type = :historical_simple AND (item.parent_item_id IS NULL'
                        . ' OR (parent.product_type = :configurable AND parent.parent_item_id IS NULL))',
                    "AND product.type_id = :current_simple AND CHAR_LENGTH(TRIM(product.sku)) > 0"
                        . " AND product.sku NOT REGEXP '[[:cntrl:]]'",
                    'AND item.qty_ordered - GREATEST(COALESCE(item.qty_canceled, 0),'
                        . ' COALESCE(parent.qty_canceled, 0)) > 0',
                    'GROUP BY product.sku, CAST(product.sku AS BINARY)',
                    'ORDER BY order_count DESC, latest_order_at_utc DESC, CAST(product.sku AS BINARY) LIMIT 50',
                    'FROM order_budget CROSS JOIN item_budget LEFT JOIN ranked ON TRUE',
                    '`prefix_kramkit_msi_watch` AS guest',
                    "guest.store_code = '' AND guest.group_id = :guest_group",
                    '`prefix_kramkit_msi_watch` AS context_watch',
                    "context_watch.group_id = ''",
                    'ORDER BY ranked.order_count DESC, ranked.latest_order_at_utc DESC, CAST(ranked.sku AS BINARY)',
                ] as $fragment) {
                    self::assertStringContainsString($fragment, $sql);
                }
                self::assertStringNotContainsString('ORDER BY placed.', $sql);
                self::assertSame(1, substr_count($sql, ' IN ('));
                return true;
            }),
            [
                'website_id' => 8,
                'from_utc' => '2026-12-19 10:00:00',
                'to_utc' => '2026-12-26 10:00:00',
                'canceled' => 'canceled',
                'historical_simple' => 'simple',
                'current_simple' => 'simple',
                'configurable' => 'configurable',
                'guest_website' => 'outlet',
                'guest_qty' => '1',
                'guest_group' => '0',
                'context_website' => 'outlet',
                'context_qty' => '1',
            ]
        )->willReturn([
            [
                'candidate_order_count' => '5', 'candidate_item_count' => '8',
                'sku' => '0001', 'order_count' => '4', 'ordered_qty' => '9.5000',
                'latest_order_at_utc' => '2026-12-25 11:00:00', 'guest_watch' => '0', 'default_context_watch' => null,
            ],
            [
                'candidate_order_count' => '5', 'candidate_item_count' => '8',
                'sku' => '1', 'order_count' => '3', 'ordered_qty' => '5.0000',
                'latest_order_at_utc' => '2026-12-25 12:00:00', 'guest_watch' => null, 'default_context_watch' => '1',
            ],
        ]);
        $report = (new Report($this->stores(), $this->resource($db), $this->clock()))->execute('outlet', null, '50');

        self::assertSame(['qty' => '1', 'store' => null, 'customer_group_id' => 0], $report['scope']);
        self::assertSame(['0001', '1'], array_column($report['items'], 'sku'));
        self::assertSame([4, 3], array_column($report['items'], 'order_count'));
        self::assertSame(['9.5000', '5.0000'], array_column($report['items'], 'ordered_qty'));
        self::assertSame([true, false], array_column($report['items'], 'watched'));
        self::assertSame(['manual', null], array_column($report['items'], 'watch_origin'));
        self::assertSame([null, 'automatic'], array_column($report['items'], 'default_context_watch_origin'));
    }

    /**
     * Every input candidate counts towards the safety budget, including unsupported product lines.
     *
     * @param int $orders
     * @param int $items
     * @param string $error
     */
    #[DataProvider('candidateBudgets')]
    public function testCandidateBudgetsControlEmptyResultsAndOverflow(int $orders, int $items, string $error): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchAll')->willReturn([[
            'candidate_order_count' => (string)$orders,
            'candidate_item_count' => (string)$items,
            'sku' => null,
        ]]);
        if ($error !== '') {
            $this->expectException(InputException::class);
            $this->expectExceptionMessageMatches(
                '/' . preg_quote($error, '/') . '.*Reduce Days.*No partial ranking/'
            );
        }
        $report = (new Report($this->stores(), $this->resource($db), $this->clock()))->execute('outlet', '30');
        self::assertSame('complete', $report['status']);
        self::assertSame([], $report['items']);
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function candidateBudgets(): array
    {
        return [
            'order overflow' => [Report::MAX_CANDIDATE_ORDERS + 1, 0, '10000 orders'],
            'line overflow in one order' => [1, Report::MAX_CANDIDATE_ITEMS + 1, '50000 order lines'],
            'no orders' => [0, 0, ''],
            'no order lines' => [1, 0, ''],
            'no eligible demand' => [1, 1, ''],
        ];
    }

    public function testExactCandidateLimitsAreAccepted(): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchAll')->willReturn([[
            'candidate_order_count' => (string)Report::MAX_CANDIDATE_ORDERS,
            'candidate_item_count' => (string)Report::MAX_CANDIDATE_ITEMS,
            'sku' => '0',
            'order_count' => '1',
            'ordered_qty' => '1.0000',
            'latest_order_at_utc' => '2026-12-25 11:00:00',
            'guest_watch' => null,
            'default_context_watch' => null,
        ]]);
        $report = (new Report($this->stores(), $this->resource($db), $this->clock()))->execute('outlet');
        self::assertSame('complete', $report['status']);
        self::assertSame(['0'], array_column($report['items'], 'sku'));
    }

    public function testWebsiteWithoutStoreViewsReturnsEmptyUsingDefaultLimits(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $report = (new Report($this->stores(false), $resource, $this->clock()))->execute('outlet');

        self::assertSame('complete', $report['status']);
        self::assertSame([], $report['items']);
        self::assertSame(7, $report['days']);
        self::assertSame(20, $report['limit']);
    }

    public function testInvalidFiltersNeverQueryOrders(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $report = new Report($this->stores(), $resource, $this->clock());
        foreach ([
            [null, '7', '20'], [['outlet'], '7', '20'], ['Outlet', '7', '20'],
            ['outlet', '31', '20'], ['outlet', '1.5', '20'], ['outlet', '7', '51'], ['outlet', '7', ['20']],
        ] as $input) {
            try {
                $report->execute(...$input);
                self::fail('Invalid filters were accepted.');
            } catch (InputException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * @param bool $monitor
     * @param bool $sales
     * @param bool $allowed
     */
    #[DataProvider('permissions')]
    public function testAdminRequiresBothPermissions(bool $monitor, bool $sales, bool $allowed): void
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnMap([
            [Access::RESOURCE, null, $monitor],
            ['Magento_Sales::actions_view', null, $sales],
        ]);
        self::assertSame($allowed, (new Access($authorization))->isAllowed());
    }

    /**
     * Roles with single and combined access.
     *
     * @return array<array{bool, bool, bool}>
     */
    public static function permissions(): array
    {
        return [[false, false, false], [true, false, false], [false, true, false], [true, true, true]];
    }

    /**
     * Keep the report reads isolated from any database.
     *
     * @return Mysql
     */
    private function database(): Mysql
    {
        $db = $this->getMockBuilder(Mysql::class)->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchCol', 'quoteInto'])->getMock();
        $db->expects(self::never())->method('fetchCol');
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $sql, mixed $values): string => str_replace('?', implode(', ', (array)$values), $sql)
        );
        return $db;
    }

    /**
     * @param Mysql $db
     * @return ResourceConnection
     */
    private function resource(Mysql $db): ResourceConnection
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::once())->method('getConnection')->with('sales')->willReturn($db);
        $resource->method('getTableName')->willReturnMap([
            ['sales_order', 'sales', 'prefix_sales_order'],
            ['sales_order_item', 'sales', 'prefix_sales_order_item'],
            ['catalog_product_entity', ResourceConnection::DEFAULT_CONNECTION, 'prefix_catalog_product_entity'],
            ['catalog_product_website', ResourceConnection::DEFAULT_CONNECTION, 'prefix_catalog_product_website'],
            ['kramkit_msi_watch', ResourceConnection::DEFAULT_CONNECTION, 'prefix_kramkit_msi_watch'],
        ]);
        return $resource;
    }

    /**
     * Use the same fixed UTC window in the bound query and reported period.
     */
    private function clock(): DateTime
    {
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2026-12-26 10:00:00 UTC'));
        return $clock;
    }

    /**
     * Provide active and inactive storefront views plus a different website and the Admin store.
     *
     * @param bool $withStores
     */
    private function stores(bool $withStores = true): StoreManagerInterface
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getId')->willReturn(8);
        $views = [];
        foreach ([[2, 8, true], [3, 8, false], [4, 9, true], [0, 8, true]] as [$id, $websiteId, $active]) {
            $view = $this->createStub(StoreInterface::class);
            $view->method('getId')->willReturn($id);
            $view->method('getWebsiteId')->willReturn($websiteId);
            $view->method('getIsActive')->willReturn($active);
            $views[] = $view;
        }
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getWebsites')->willReturnMap([[false, true, ['outlet' => $website]]]);
        $manager->method('getStores')->willReturn($withStores ? $views : []);
        return $manager;
    }
}
