<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Decimal;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Read;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SourceHealthReportTest extends TestCase
{
    public function testKeepsSourceAndProductThresholdsAndAppliesOnlyScopedFallback(): void
    {
        $rows = [
            $this->source('default', quantity: '5.0000'),
            $this->source('west', '0.0000', '0.0000'),
            $this->source('east', '2.4999'),
            $this->source('south', '2.5000'),
            $this->source('north', '2.5001'),
        ];
        $report = $this->report($rows, productSettings: [
            'use_config_manage_stock' => '0',
            'manage_stock' => '1',
            'use_config_notify_stock_qty' => '0',
            'notify_stock_qty' => '8.0000',
        ])->execute('Widget-Québec', 'base', 'outlet');

        self::assertSame('WIDGET-Québec', $report['sku']);
        self::assertSame('outlet', $report['store']);
        self::assertSame(4, $report['stock_id']);
        self::assertSame('review', $report['status']);
        self::assertSame(['sources' => 5, 'evaluated' => 5, 'below_threshold' => 2], $report['summary']);
        self::assertSame(
            [
                'product_override', 'source_override', 'store_configuration', 'store_configuration',
                'store_configuration',
            ],
            array_column($report['sources'], 'threshold_origin')
        );
        self::assertSame(
            ['below_threshold', 'at_threshold', 'below_threshold', 'at_threshold', 'above_threshold'],
            array_column($report['sources'], 'status')
        );
        self::assertSame(['3.0000', null, '0.0001', null, null], array_column($report['sources'], 'shortfall'));
        self::assertSame('0.0000', $report['sources'][1]['threshold']);
        self::assertSame('0.0000', $report['sources'][1]['quantity']);
    }

    public function testExplicitDefaultSourceOverrideTakesPrecedenceOverLegacyOverride(): void
    {
        $report = $this->report([$this->source('default', '1.0000', '1.0000')], productSettings: [
            'use_config_manage_stock' => '1',
            'manage_stock' => '0',
            'use_config_notify_stock_qty' => '0',
            'notify_stock_qty' => '8.0000',
        ])->execute('Widget-Québec', 'base');
        self::assertSame('outlet', $report['store']);
        self::assertSame('source_override', $report['sources'][0]['threshold_origin']);
        self::assertSame('pass', $report['status']);
    }

    public function testDisabledMissingOutOfStockAndUnsetThresholdHaveDistinctResults(): void
    {
        $rows = [
            $this->source('main', '0.0000'),
            array_replace($this->source('disabled', '0.0000', '5.0000'), ['source_enabled' => '0']),
            array_replace($this->source('new'), ['source_item_id' => null, 'item_status' => null, 'quantity' => null]),
            array_replace($this->source('empty', '0.0000', '5.0000'), ['item_status' => '0']),
        ];
        $report = $this->report($rows, '')->execute('Widget-Québec', 'base');
        self::assertSame('pass', $report['status']);
        self::assertSame(
            ['no_threshold', 'source_disabled', 'missing_item', 'item_out_of_stock'],
            array_column($report['sources'], 'status')
        );
        self::assertSame([null, null, null, null], array_column($report['sources'], 'below_threshold'));
        self::assertNull($report['sources'][2]['quantity']);
        self::assertFalse($report['sources'][1]['source_enabled']);
        self::assertFalse($report['sources'][3]['item_in_stock']);
    }

    public function testUnknownOrInvalidEvidenceAndTruncationRequireReview(): void
    {
        $rows = array_fill(0, Read::MAX_SOURCES, $this->source('main'));
        $rows[0]['source_enabled'] = null;
        $rows[] = $this->source('outside-limit');
        $report = $this->report($rows, 'bad config value')->execute('Widget-Québec', 'base');
        self::assertCount(Read::MAX_SOURCES, $report['sources']);
        self::assertSame('review', $report['status']);
        self::assertSame(['source_limit', 'source_evidence_unavailable'], $report['issues']);
        self::assertSame('evidence_unavailable', $report['sources'][0]['status']);
        self::assertSame('evidence_unavailable', $report['sources'][1]['status']);
        self::assertNull($report['sources'][1]['threshold']);
    }

    public function testMissingAllSourceAssignmentsIsAStockLevelFinding(): void
    {
        $row = array_replace($this->source('new'), [
            'source_item_id' => null,
            'item_status' => null,
            'quantity' => null,
        ]);
        $report = $this->report([$row])->execute('Widget-Québec', 'base');
        self::assertSame('review', $report['status']);
        self::assertSame(['no_assigned_sources'], $report['issues']);
    }

    public function testEverySourceExcludedRequiresReviewWithoutInventingAShortfall(): void
    {
        $rows = [
            array_replace($this->source('east'), ['source_enabled' => '0']),
            array_replace($this->source('west'), ['item_status' => '0']),
        ];
        $report = $this->report($rows)->execute('Widget-Québec', 'base');
        self::assertSame('review', $report['status']);
        self::assertSame(['no_eligible_sources'], $report['issues']);
        self::assertSame(0, $report['summary']['below_threshold']);
        self::assertSame([null, null], array_column($report['sources'], 'shortfall'));
    }

    public function testMissingStockIsIncomplete(): void
    {
        $report = $this->report([], missingStock: true)->execute('Widget-Québec', 'base');
        self::assertSame('review', $report['status']);
        self::assertSame(['stock_unavailable'], $report['issues']);
    }

    public static function inactiveProductCases(): iterable
    {
        yield 'unmanaged' => [true, true, false, 'manage_stock_disabled'];
        yield 'disabled' => [true, false, true, 'product_disabled'];
        yield 'not assigned' => [false, true, true, 'product_not_assigned'];
    }

    #[DataProvider('inactiveProductCases')]
    public function testInactiveProductDoesNotGenerateLowQuantityFindings(
        bool $assigned,
        bool $enabled,
        bool $manageStock,
        string $reason
    ): void {
        $report = $this->report(
            [$this->source('main', '0.0000', '5.0000')],
            assigned: $assigned,
            enabled: $enabled,
            productSettings: ['manage_stock' => (int)$manageStock, 'use_config_manage_stock' => 0]
        )->execute('Widget-Québec', 'base');
        self::assertSame($reason, $report['applicability']);
        self::assertSame('not_applicable', $report['status']);
        self::assertSame('5.0000', $report['sources'][0]['threshold']);
        self::assertNull($report['sources'][0]['below_threshold']);
    }

    public function testRejectsStoreFromAnotherWebsite(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('different website');
        $this->report([], storeWebsite: 2)->execute('Widget-Québec', 'base', 'outlet');
    }

    public function testRequiresWebsiteEvenWhenStoreIsExplicit(): void
    {
        $this->expectException(InputException::class);
        $this->report([])->execute('Widget-Québec', '', 'outlet');
    }

    /**
     * Build raw source evidence just as the data adapter returns it.
     *
     * @param string $code
     * @param string $quantity
     * @param string|null $threshold
     */
    private function source(string $code, string $quantity = '10.0000', ?string $threshold = null): array
    {
        return [
            'source_code' => $code, 'priority' => '1', 'source_enabled' => '1', 'source_item_id' => '2',
            'item_status' => '1', 'quantity' => $quantity, 'source_threshold' => $threshold,
        ];
    }

    /**
     * Stub stored and scoped settings independently of any ambient store.
     *
     * @param array $sources
     * @param string $scopedThreshold
     * @param array $productSettings
     * @param bool $assigned
     * @param bool $enabled
     * @param int $storeWebsite
     * @param bool $missingStock
     */
    private function report(
        array $sources,
        string $scopedThreshold = '2.5000',
        array $productSettings = [],
        bool $assigned = true,
        bool $enabled = true,
        int $storeWebsite = 1,
        bool $missingStock = false
    ): Report {
        $site = $this->createStub(WebsiteInterface::class);
        $site->method('getId')->willReturn(1);
        $site->method('getDefaultGroupId')->willReturn(2);
        $view = $this->createStub(StoreInterface::class);
        $view->method('getId')->willReturn(3);
        $view->method('getWebsiteId')->willReturn($storeWebsite);
        $view->method('getCode')->willReturn('outlet');
        $view->method('getIsActive')->willReturn(1);
        $group = $this->createStub(GroupInterface::class);
        $group->method('getDefaultStoreId')->willReturn(3);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['base' => $site]);
        $stores->method('getStores')->willReturn(['outlet' => $view]);
        $stores->method('getGroup')->willReturn($group);
        $stores->method('getStore')->willReturn($view);
        $stores->expects(self::never())->method('setCurrentStore');

        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn([
            'sku' => 'WIDGET-Québec', 'id' => 21, 'type' => 'simple', 'website_ids' => $assigned ? [1] : [2],
        ]);
        $products->method('enabled')->willReturn($enabled);

        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            ['cataloginventory/item_options/notify_stock_qty', 'store', 3, $scopedThreshold],
        ]);
        $config->method('isSetFlag')->willReturnMap([
            ['cataloginventory/item_options/manage_stock', 'store', 3, true],
        ]);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(4);
        $stock->method('getName')->willReturn('Stock');
        $stocks = $this->createStub(StockResolverInterface::class);
        $selection = $stocks->method('execute');
        if ($missingStock) {
            $selection->willThrowException(new NoSuchEntityException(__('Missing stock')));
        } else {
            $selection->willReturnMap([['website', 'base', $stock]]);
        }
        $defaultStock = $this->createStub(DefaultStockProviderInterface::class);
        $defaultStock->method('getId')->willReturn(1);
        $defaultSource = $this->createStub(DefaultSourceProviderInterface::class);
        $defaultSource->method('getCode')->willReturn('default');
        $sourceManagement = $this->createStub(IsSourceItemManagementAllowedForProductTypeInterface::class);
        $sourceManagement->method('execute')->willReturn(true);
        $read = $this->createStub(Read::class);
        $read->method('productSettings')->willReturnMap([[21, 1, $productSettings]]);
        $read->method('sources')->willReturnMap([[4, 'WIDGET-Québec', $sources]]);

        return new Report(
            new DiagnosticInput(),
            $stores,
            $products,
            $config,
            $stocks,
            $defaultStock,
            $defaultSource,
            $sourceManagement,
            $read,
            new Decimal()
        );
    }
}
