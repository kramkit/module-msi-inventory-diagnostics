<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Network;

use Magento\InventoryCatalogApi\Api\DefaultSourceProviderInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;

class Report
{
    /**
     * @param ReadTopology $reader
     * @param DefaultStockProviderInterface $defaultStock
     * @param DefaultSourceProviderInterface $defaultSource
     */
    public function __construct(
        private readonly ReadTopology $reader,
        private readonly DefaultStockProviderInterface $defaultStock,
        private readonly DefaultSourceProviderInterface $defaultSource
    ) {
    }

    /**
     * Describe inventory routing and configuration exposure.
     */
    public function execute(): array
    {
        $snapshot = $this->reader->execute();
        $report = [
            'schema_version' => 1,
            'status' => $snapshot['status'],
            'limits' => $snapshot['limits'],
            'limited_datasets' => $snapshot['limited_datasets'],
            'summary' => null,
            'websites' => [],
            'stocks' => [],
            'sources' => [],
            'findings' => [],
        ];
        if ($report['status'] !== 'complete') {
            return $report;
        }

        $rows = $snapshot['rows'];
        $defaultStockId = $this->defaultStock->getId();
        $defaultSourceCode = $this->defaultSource->getCode();
        $stocks = [];
        foreach ($rows['stocks'] as $row) {
            $stockId = (int)$row['entity_id'];
            $stocks[$stockId] = [
                'id' => $stockId,
                'name' => $row['label'],
                'is_default' => $stockId === $defaultStockId,
                'website_codes' => [],
                'active_website_codes' => [],
                'source_links' => [],
                'enabled_source_count' => 0,
                'sole_source_code' => null,
            ];
        }

        $sources = [];
        foreach ($rows['sources'] as $row) {
            $sources[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['label'],
                'enabled' => (int)$row['value'] === 1,
                'is_default' => $row['code'] === $defaultSourceCode,
                'stock_ids' => [],
                'sole_website_codes' => [],
            ];
        }

        $findings = [];
        $this->mapSourceLinks($rows['source_links'], $stocks, $sources, $findings);
        $websites = $this->mapWebsites($rows, $stocks, $findings);
        $this->reviewStocks($stocks, $sources, $findings, $defaultSourceCode);
        foreach ($websites as &$website) {
            $stock = $website['stock_id'] === null ? null : ($stocks[$website['stock_id']] ?? null);
            $website['sole_source_code'] = $stock['sole_source_code'] ?? null;
        }
        unset($website);

        ksort($stocks, SORT_NUMERIC);
        ksort($sources, SORT_STRING);
        ksort($websites, SORT_STRING);
        foreach ($sources as &$source) {
            sort($source['stock_ids'], SORT_NUMERIC);
            sort($source['sole_website_codes'], SORT_STRING);
        }
        unset($source);

        $sharedStocks = array_filter($stocks, fn (array $stock) => count($stock['website_codes']) > 1);
        $sharedSources = array_filter($sources, fn (array $source) => count($source['stock_ids']) > 1);
        $critical = array_filter($findings, fn (array $finding) => $finding['severity'] === 'critical');
        return array_replace($report, [
            'summary' => [
                'websites' => count($websites),
                'stocks' => count($stocks),
                'sources' => count($sources),
                'shared_stocks' => count($sharedStocks),
                'shared_sources' => count($sharedSources),
                'disabled_sources' => count(array_filter($sources, fn (array $source) => !$source['enabled'])),
                'unlinked_sources' => count(array_filter($sources, fn (array $source) => !$source['stock_ids'])),
                'orphan_stocks' => count(array_filter($stocks, fn (array $stock) => !$stock['website_codes'])),
                'critical' => count($critical),
                'warning' => count(array_filter($findings, fn (array $finding) => $finding['severity'] === 'warning')),
            ],
            'websites' => array_values($websites),
            'stocks' => array_values($stocks),
            'sources' => array_values($sources),
            'findings' => $findings,
        ]);
    }

    /**
     * Track each source-to-stock link once and preserve missing endpoints for review.
     *
     * @param array $links
     * @param array $stocks
     * @param array $sources
     * @param array $findings
     */
    private function mapSourceLinks(array $links, array &$stocks, array &$sources, array &$findings): void
    {
        foreach ($links as $row) {
            $stockId = (int)$row['entity_id'];
            $code = $row['label'] ?? $row['code'];
            $state = $row['label'] === null ? 'missing' : ($sources[$code]['enabled'] ? 'enabled' : 'disabled');
            if (!isset($stocks[$stockId])) {
                $findings[] = $this->finding('warning', 'source_link_missing_stock', $stockId, $code);
                continue;
            }
            $stocks[$stockId]['source_links'][] = [
                'code' => $code,
                'priority' => (int)$row['value'],
                'state' => $state,
            ];
            if ($state === 'missing') {
                $findings[] = $this->finding('warning', 'missing_source', $stockId, $code);
            } else {
                $sources[$code]['stock_ids'][] = $stockId;
            }
        }
    }

    /**
     * Link storefront websites to stocks and count only non-Admin active store views.
     *
     * @param array $rows
     * @param array $stocks
     * @param array $findings
     */
    private function mapWebsites(array $rows, array &$stocks, array &$findings): array
    {
        $views = array_count_values(array_column($rows['active_store_views'], 'entity_id'));
        $websiteStocks = [];
        foreach ($rows['website_links'] as $row) {
            $stockId = (int)$row['entity_id'];
            if ($row['label'] === null) {
                $findings[] = $this->finding('warning', 'missing_website', $stockId, $row['code']);
                continue;
            }
            $websiteStocks[$row['label']] = $stockId;
        }

        $websites = [];
        foreach ($rows['websites'] as $row) {
            $code = $row['code'];
            $stockId = $websiteStocks[$code] ?? null;
            $activeViewCount = $views[$row['entity_id']] ?? 0;
            $severity = $activeViewCount > 0 ? 'critical' : 'warning';
            $status = 'linked';
            if ($stockId === null) {
                $status = 'missing_link';
                $findings[] = $this->finding($severity, 'missing_stock_link', null, $code);
            } elseif (!isset($stocks[$stockId])) {
                $status = 'missing_stock';
                $findings[] = $this->finding($severity, 'missing_stock', $stockId, $code);
            } else {
                $stocks[$stockId]['website_codes'][] = $code;
                if ($activeViewCount > 0) {
                    $stocks[$stockId]['active_website_codes'][] = $code;
                }
            }
            if ($activeViewCount === 0) {
                $findings[] = $this->finding('info', 'no_active_store_views', $stockId, $code);
            }
            $websites[$code] = [
                'id' => (int)$row['entity_id'],
                'code' => $code,
                'name' => $row['label'],
                'active_store_view_count' => $activeViewCount,
                'stock_id' => $stockId,
                'stock_status' => $status,
            ];
        }
        return $websites;
    }

    /**
     * Sort linked sources and assess each stock once, including those shared by websites.
     *
     * @param array $stocks
     * @param array $sources
     * @param array $findings
     * @param string $defaultSourceCode
     */
    private function reviewStocks(array &$stocks, array &$sources, array &$findings, string $defaultSourceCode): void
    {
        foreach ($stocks as &$stock) {
            usort(
                $stock['source_links'],
                fn (array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: strcmp($a['code'], $b['code'])
            );
            sort($stock['website_codes'], SORT_STRING);
            sort($stock['active_website_codes'], SORT_STRING);
            $enabled = array_values(array_filter(
                $stock['source_links'],
                fn (array $link) => $link['state'] === 'enabled'
            ));
            $stock['enabled_source_count'] = count($enabled);
            if (!$stock['website_codes']) {
                $findings[] = $this->finding('info', 'orphan_stock', $stock['id']);
            }
            if ($stock['enabled_source_count'] === 0 && $stock['website_codes']) {
                $severity = $stock['active_website_codes'] ? 'critical' : 'warning';
                $findings[] = $this->finding($severity, 'no_enabled_sources', $stock['id']);
            }
            if ($stock['enabled_source_count'] !== 1) {
                continue;
            }

            $code = $enabled[0]['code'];
            $stock['sole_source_code'] = $code;
            array_push($sources[$code]['sole_website_codes'], ...$stock['website_codes']);
            if ($stock['active_website_codes'] && !($stock['is_default'] && $code === $defaultSourceCode)) {
                $findings[] = $this->finding('warning', 'sole_enabled_source', $stock['id'], $code);
            }
        }
        unset($stock);
    }

    /**
     * Record a machine-readable finding with the relevant stock and identifier.
     *
     * @param string $severity
     * @param string $code
     * @param int|null $stockId
     * @param string|null $subject
     */
    private function finding(string $severity, string $code, ?int $stockId, ?string $subject = null): array
    {
        return ['severity' => $severity, 'code' => $code, 'stock_id' => $stockId, 'subject' => $subject];
    }
}
