<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Network\ReadTopology;
use KramKit\MsiInventoryDiagnostics\Model\Network\Report;
use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use PHPUnit\Framework\TestCase;

class NetworkReportTest extends TestCase
{
    public function testSharedStocksAndSourcesAreCountedOnceWithOrderedAndSoleDependencies(): void
    {
        $report = $this->report([
            'websites' => [$this->row(1, 'eu', 'Europa'), $this->row(2, 'asia', '東京'), $this->row(3, 'us', 'US')],
            'active_store_views' => [$this->row(1), $this->row(1), $this->row(2), $this->row(3)],
            'website_links' => [$this->row(2, 'eu', 'eu'), $this->row(2, 'asia', 'asia'), $this->row(3, 'us', 'us')],
            'stocks' => [$this->row(2, null, 'Shared'), $this->row(3, null, 'US')],
            'sources' => [
                $this->row(null, 'main', 'Main', 1),
                $this->row(null, 'disabled', 'Disabled', 0),
                $this->row(null, 'independent', 'Independent', 1),
                $this->row(null, 'unlinked', 'Unlinked', 0),
            ],
            'source_links' => [
                $this->row(2, 'main', 'main', 4),
                $this->row(2, 'disabled', 'disabled', 1),
                $this->row(3, 'independent', 'independent', 5),
                $this->row(3, 'main', 'main', 0),
            ],
        ]);

        self::assertSame(1, $report['summary']['shared_stocks']);
        self::assertSame(1, $report['summary']['shared_sources']);
        self::assertSame(2, $report['summary']['disabled_sources']);
        self::assertSame(1, $report['summary']['unlinked_sources']);
        self::assertSame(1, $report['summary']['warning']);
        self::assertSame([1, 2, 1], array_column($report['websites'], 'active_store_view_count'));
        self::assertSame('東京', $report['websites'][0]['name']);
        self::assertSame(['disabled', 'main'], array_column($report['stocks'][0]['source_links'], 'code'));
        self::assertSame(['disabled', 'enabled'], array_column($report['stocks'][0]['source_links'], 'state'));
        $source = array_column($report['sources'], null, 'code')['main'];
        self::assertSame([2, 3], $source['stock_ids']);
        self::assertSame(['asia', 'eu'], $source['sole_website_codes']);
        self::assertSame('main', $report['websites'][1]['sole_source_code']);
        self::assertNull($report['websites'][2]['sole_source_code']);
    }

    public function testDefaultStockAndSourceAreExpected(): void
    {
        $report = $this->report([
            'websites' => [$this->row(1, 'base', 'Website')],
            'active_store_views' => [$this->row(1)],
            'website_links' => [$this->row(1, 'base', 'base')],
            'stocks' => [$this->row(1, null, 'Default Stock')],
            'sources' => [$this->row(null, 'default', 'Default Source', 1)],
            'source_links' => [$this->row(1, 'default', 'default', 1)],
        ]);

        self::assertSame([], $report['findings']);
        self::assertSame('default', $report['websites'][0]['sole_source_code']);
        self::assertSame(['base'], $report['sources'][0]['sole_website_codes']);
    }

    public function testMissingAndInactiveAssignmentsAreReportedWithAppropriateSeverity(): void
    {
        $report = $this->report([
            'websites' => [
                $this->row(1, 'active', 'Active'),
                $this->row(2, 'inactive', 'Inactive'),
                $this->row(3, 'no-source', 'No source'),
            ],
            'active_store_views' => [$this->row(1), $this->row(3)],
            'website_links' => [
                $this->row(9, 'inactive', 'inactive'),
                $this->row(4, 'no-source', 'no-source'),
                $this->row(3, 'removed', null),
            ],
            'stocks' => [$this->row(3, null, 'Orphaned'), $this->row(4, null, 'Uncovered')],
            'source_links' => [$this->row(4, 'gone', null, 1), $this->row(10, 'gone', null, 1)],
        ]);

        self::assertSame(2, $report['summary']['critical']);
        self::assertSame(4, $report['summary']['warning']);
        self::assertSame(1, $report['summary']['orphan_stocks']);
        self::assertSame(
            ['missing_link', 'missing_stock', 'linked'],
            array_column($report['websites'], 'stock_status')
        );
        self::assertSame('missing', $report['stocks'][1]['source_links'][0]['state']);
        self::assertSame([
            'missing_source' => 'warning',
            'source_link_missing_stock' => 'warning',
            'missing_website' => 'warning',
            'missing_stock_link' => 'critical',
            'missing_stock' => 'warning',
            'no_active_store_views' => 'info',
            'orphan_stock' => 'info',
            'no_enabled_sources' => 'critical',
        ], array_column($report['findings'], 'severity', 'code'));
    }

    public function testIncompleteDataNeverLooksLikeAnEmptyHealthyNetwork(): void
    {
        foreach (['read_failed', 'limit_exceeded'] as $status) {
            $report = $this->report(['websites' => [$this->row(1, 'partial', 'Partial')]], $status);
            self::assertSame($status, $report['status']);
            self::assertNull($report['summary']);
            self::assertSame([], $report['websites']);
            self::assertSame([], $report['findings']);
        }
    }

    /**
     * Build a bounded raw row with database string values.
     *
     * @param int|null $id
     * @param string|null $code
     * @param string|null $label
     * @param int|null $value
     */
    private function row(?int $id, ?string $code = null, ?string $label = null, ?int $value = null): array
    {
        return [
            'entity_id' => $id === null ? null : (string)$id,
            'code' => $code,
            'label' => $label,
            'value' => $value === null ? null : (string)$value,
        ];
    }

    /**
     * Run the real analysis against a raw snapshot.
     *
     * @param array $rows
     * @param string $status
     */
    private function report(array $rows, string $status = 'complete'): array
    {
        $reader = $this->createStub(ReadTopology::class);
        $reader->method('execute')->willReturn([
            'status' => $status,
            'limits' => ReadTopology::LIMITS,
            'limited_datasets' => $status === 'limit_exceeded' ? ['sources'] : [],
            'rows' => array_replace(array_fill_keys(array_keys(ReadTopology::LIMITS), []), $rows),
        ]);
        $stock = $this->createStub(DefaultStockProviderInterface::class);
        $stock->method('getId')->willReturn(1);
        $source = $this->createStub(DefaultSourceProviderInterface::class);
        $source->method('getCode')->willReturn('default');

        return (new Report($reader, $stock, $source))->execute();
    }
}
