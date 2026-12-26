<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Check;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\CsvInput;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Outage;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\PhysicalAvailability;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Quantity;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\SourceAllocation;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Scope;
use KramKit\MsiInventoryDiagnostics\Model\SourceStatus;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class FulfillmentCheckTest extends TestCase
{
    public function testCsvPreservesQuotedUnicodeSkusAndExactQuantities(): void
    {
        $input = new CsvInput(new DiagnosticInput(), new Quantity());
        self::assertSame(
            [['sku' => 'Café,"箱"', 'units' => 1], ['sku' => ' SKU  ', 'units' => 999999999999]],
            $input->parse("\xEF\xBB\xBF\"sku\",\"qty\"\r\n\"Café,\"\"箱\"\"\",\"0.0001\"\r\n SKU  ,99999999.9999\n")
        );

        foreach (["X,0\n", "X,-1", "X,0.00001", '"SKU,2', 'A,2,3', str_repeat("A,1\n", 21)] as $invalid) {
            try {
                $input->parse($invalid);
                self::fail('Invalid CSV was accepted.');
            } catch (InputException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testDuplicatesUseCanonicalSkuAndSalesBlockRemainsIndependent(): void
    {
        $products = $this->createMock(CatalogEvidence::class);
        $products->expects(self::exactly(2))->method('identify')
            ->willReturn(['id' => 1, 'sku' => 'Café', 'type' => 'simple']);
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('Café', 'base', '1.0001', 'default', '0', false)
            ->willReturn($this->report('Café', [
                'status' => 'blocked',
                'requested_salable' => false,
                'reservation_qty' => -2.0,
                'source_qty' => 1.0001,
                'decimal_qty' => true,
                'sources' => [$this->source('main', 1.0001)],
            ]));

        $result = $this->check($products, $diagnose)->execute(
            "cafe,0.0001\nCafé,0.9999\ncafe,0.0001",
            'base',
            'default',
            '0'
        );
        self::assertSame('single_source', $result['physical']['status']);
        self::assertSame(['main'], $result['physical']['common_sources']);
        self::assertSame('blocked', $result['sales_status']);
        self::assertNull($result['allocation']);
        self::assertSame(0, $result['customer_group_id']);
        self::assertSame(3, $result['lines'][0]['row_count']);
        self::assertSame(-2.0, $result['lines'][0]['sales']['reservation_qty']);
        self::assertArrayNotHasKey('outage', $result);
    }

    public function testAcceptedAliasesUseExactCombinedQuantityInAllocation(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'Café', 'type' => 'simple']);
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('Café', 'base', '1.0001', '', '', false)
            ->willReturn($this->report('Café', [
                'source_qty' => 1.0001,
                'decimal_qty' => true,
                'sources' => [$this->source('Z', 0.0001), $this->source('A', 1.0)],
            ]));

        $result = $this->check($products, $diagnose)->execute("cafe,0.0001\nCafé,1", 'base');
        self::assertSame('minimum_sources', $result['allocation']['method']);
        self::assertSame(2, $result['allocation']['source_count']);
        self::assertSame(['A', 'Z'], $result['allocation']['sources']);
        self::assertSame([
            ['sku' => 'Café', 'assignments' => [['source' => 'A', 'qty' => '1'], ['source' => 'Z', 'qty' => '0.0001']]],
        ], $result['allocation']['lines']);
    }

    public function testRejectsAggregateOverflowBeforeNativeChecks(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'SKU', 'type' => 'simple']);
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');

        $this->expectException(InputException::class);
        $this->expectExceptionMessage('The combined quantity for SKU exceeds 99999999.9999.');
        $this->check($products, $diagnose)->execute("SKU,99999999.9999\nsku,0.0001", 'base');
    }

    public function testUnknownCompositeAndFailedLinesDoNotPreventIndependentEvidence(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturnCallback(static fn (string $sku): array => match ($sku) {
            'PARENT' => ['id' => 1, 'sku' => $sku, 'type' => 'configurable'],
            'CHECKED' => ['id' => 2, 'sku' => $sku, 'type' => 'simple'],
            'FAILED' => ['id' => 3, 'sku' => $sku, 'type' => 'simple'],
            default => throw NoSuchEntityException::singleField('sku', $sku),
        });
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturnCallback(fn (string $sku): array => match ($sku) {
            'PARENT' => $this->report($sku, ['status' => 'unknown'], 'configurable'),
            'CHECKED' => $this->report($sku, ['source_qty' => 2.0, 'sources' => [$this->source('main', 2.0)]]),
            default => throw new RuntimeException('Internal service failure'),
        });

        $result = $this->check($products, $diagnose)->execute("MISSING,1\nPARENT,1\nFAILED,1\nCHECKED,1", 'base');
        self::assertSame('unknown', $result['physical']['status']);
        self::assertNull($result['allocation']);
        self::assertSame('unknown_sku', $result['lines'][0]['issue']);
        self::assertSame('composite', $result['lines'][1]['physical']['status']);
        self::assertSame('read_failed', $result['lines'][2]['issue']);
        self::assertSame('covered', $result['lines'][3]['physical']['status']);
        self::assertSame(1, $result['physical']['source_coverage'][0]['unknown_lines']);
    }

    public function testSharedSourceComparisonRejectsDifferentStocks(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturnMap([
            ['A', ['id' => 1, 'sku' => 'A', 'type' => 'simple']],
            ['B', ['id' => 2, 'sku' => 'B', 'type' => 'simple']],
        ]);
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturnCallback(fn (string $sku): array => $this->report($sku, [
            'stock_id' => $sku === 'A' ? 1 : 2,
            'source_qty' => 5.0,
            'sources' => [$this->source('main', 5.0)],
        ]));

        $result = $this->check($products, $diagnose)->execute("A,1\nB,1", 'base');
        self::assertSame('inconsistent', $result['physical']['status']);
        self::assertNull($result['allocation']);
        self::assertSame([], $result['physical']['common_sources']);
        self::assertNull($result['stock_id']);
    }

    public function testOutageUsesCombinedAliasesAndDoesNotChangeLiveSalesOrAllocation(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'Café', 'type' => 'simple']);
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::once())->method('execute')->with('Café', 'base', '1.0001', '', '', false)
            ->willReturn($this->report('Café', [
                'source_qty' => 2.0001,
                'decimal_qty' => true,
                'sources' => [$this->source('0', 1.0001), $this->source('00', 1.0)],
            ]));

        $result = $this->check($products, $diagnose, ['0' => true, '00' => true])
            ->execute("cafe,0.0001\nCafé,1", 'base', excludedSource: '0');
        self::assertSame('accepted', $result['sales_status']);
        self::assertSame(['0'], $result['physical']['common_sources']);
        self::assertSame(['0'], $result['allocation']['sources']);
        self::assertSame('0', $result['outage']['excluded_source']);
        self::assertSame('shortage', $result['outage']['physical']['status']);
        self::assertSame(['0'], $result['outage']['lost_common_sources']);
        self::assertSame(1, $result['outage']['short_line_count']);
        self::assertSame([['sku' => 'Café', 'shortage_qty' => '0.0001']], $result['outage']['short_lines']);
        self::assertNull($result['outage']['allocation']);
        self::assertArrayNotHasKey('sales_status', $result['outage']);
    }

    public static function outageCases(): iterable
    {
        yield 'split fallback' => [1, true, true, 'accepted', 'split_required', ['east', 'west']];
        yield 'linked but disabled' => [1, false, false, 'accepted', 'split_required', ['east', 'west']];
        yield 'stock changed' => [2, true, true, 'accepted', 'inconsistent', null];
        yield 'source state changed' => [1, false, true, 'accepted', 'inconsistent', null];
        yield 'sales rejected' => [1, true, true, 'blocked', 'split_required', null];
    }

    #[DataProvider('outageCases')]
    public function testOutageAllocationRequiresCompatibleStockEvidenceAndLiveSales(
        int $lineStock,
        bool $eastHubLinkEnabled,
        bool $eastHubObservedEnabled,
        string $salesStatus,
        string $physicalStatus,
        ?array $remainingSources
    ): void {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'SKU', 'type' => 'simple']);
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturn($this->report('SKU', [
            'stock_id' => $lineStock,
            'source_qty' => 2.0,
            'status' => $salesStatus,
            'sources' => [
                ['enabled' => $eastHubObservedEnabled] + $this->source('hub', 2.0),
                $this->source('east', 1.0),
                $this->source('west', 1.0),
            ],
        ]));

        $result = $this->check($products, $diagnose, ['hub' => $eastHubLinkEnabled, 'east' => true, 'west' => true])
            ->execute('SKU,2', 'base', excludedSource: 'hub');
        self::assertSame($physicalStatus, $result['outage']['physical']['status']);
        self::assertSame($remainingSources, $result['outage']['allocation']['sources'] ?? null);
        self::assertSame([], $result['outage']['short_lines']);
    }

    public function testUncertainRemainingQuantitySuppressesAllocationEvenWithAKnownCommonSource(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'SKU', 'type' => 'simple']);
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturn($this->report('SKU', [
            'sources' => [
                $this->source('hub', 1.0),
                $this->source('east', 1.0),
                ['qty' => null] + $this->source('west', 1.0),
            ],
        ]));

        $result = $this->check($products, $diagnose, ['hub' => true, 'east' => true, 'west' => true])
            ->execute('SKU,1', 'base', excludedSource: 'hub');
        self::assertSame(['hub', 'east'], $result['physical']['common_sources']);
        self::assertSame(['east'], $result['outage']['physical']['common_sources']);
        self::assertSame(['hub'], $result['outage']['lost_common_sources']);
        self::assertSame([], $result['outage']['short_lines']);
        self::assertNull($result['outage']['allocation']);
    }

    public function testVirtualBasketCanValidateAnExclusionWithoutAnySourceItemEvidence(): void
    {
        $products = $this->createStub(CatalogEvidence::class);
        $products->method('identify')->willReturn(['id' => 1, 'sku' => 'VIRTUAL', 'type' => 'virtual']);
        $diagnose = $this->createStub(Diagnose::class);
        $diagnose->method('execute')->willReturn($this->report('VIRTUAL', [], 'virtual'));

        $result = $this->check($products, $diagnose, ['hub' => true])
            ->execute('VIRTUAL,1', 'base', excludedSource: 'hub');
        self::assertSame('accepted', $result['sales_status']);
        self::assertSame('no_physical_lines', $result['outage']['physical']['status']);
        self::assertSame(0, $result['outage']['short_line_count']);
        self::assertNull($result['outage']['allocation']);
    }

    public function testOutageRefusesIncompleteSourceLinksBeforeDiagnosing(): void
    {
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(7);
        $stocks = $this->createStub(StockResolverInterface::class);
        $stocks->method('execute')->willReturn($stock);
        $sources = $this->createStub(SourceStatus::class);
        $sources->method('linked')->willThrowException(new \OverflowException());
        $outage = new Outage(
            $stocks, $sources, new PhysicalAvailability(new Quantity()), new SourceAllocation(new Quantity())
        );
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('up to 500 source links');
        $outage->resolve('base', 'hub');
    }

    public static function invalidExclusions(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown' => ['outside'];
        yield 'case mismatch' => ['HUB'];
        yield 'multiple codes' => ['hub,other'];
        yield 'linked but record missing' => ['missing'];
        yield 'space' => [' hub'];
        yield 'control' => ["hub\n"];
        yield 'invalid UTF-8' => ["\xFF"];
        yield 'too long' => [str_repeat('a', 256)];
    }

    #[DataProvider('invalidExclusions')]
    public function testRejectsUnknownUnlinkedAndMalformedExclusions(string $code): void
    {
        $diagnose = $this->createMock(Diagnose::class);
        $diagnose->expects(self::never())->method('execute');
        $this->expectException(InputException::class);
        $this->check($this->createStub(CatalogEvidence::class), $diagnose, ['hub' => true, 'missing' => null])
            ->execute('SKU,1', 'base', excludedSource: $code);
    }

    private function check(CatalogEvidence $products, Diagnose $diagnose, array $links = []): Check
    {
        $quantity = new Quantity();
        $input = new DiagnosticInput();
        $scope = $this->createStub(Scope::class);
        $scope->method('resolve')->willReturn(['base', 1]);
        $scope->method('group')->willReturnMap([['0', 0], ['', null]]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['base' => $this->createStub(WebsiteInterface::class)]);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(1);
        $stocks = $this->createStub(StockResolverInterface::class);
        $stocks->method('execute')->willReturnMap([['website', 'base', $stock]]);
        $sources = $this->createStub(SourceStatus::class);
        $sources->method('linked')->willReturnMap([[1, $links]]);
        $physical = new PhysicalAvailability($quantity);
        $allocation = new SourceAllocation($quantity);
        return new Check(
            new CsvInput($input, $quantity),
            $input,
            $scope,
            $stores,
            $products,
            $diagnose,
            $quantity,
            $physical,
            $allocation,
            new NullLogger(),
            new Outage($stocks, $sources, $physical, $allocation)
        );
    }

    private function report(string $sku, array $row, string $type = 'simple'): array
    {
        return [
            'sku' => $sku,
            'product_type' => $type,
            'websites' => [$row + [
                'website' => 'base',
                'stock_id' => 1,
                'store' => 'default',
                'status' => 'pass',
                'requested_salable' => true,
                'salable_qty' => 1.0,
                'reservation_qty' => 0.0,
                'source_qty' => null,
                'sources' => [],
                'findings' => [],
                'errors' => [],
            ]],
        ];
    }

    private function source(string $code, float $qty): array
    {
        return ['code' => $code, 'qty' => $qty, 'linked' => true, 'enabled' => true, 'in_stock' => true];
    }
}
