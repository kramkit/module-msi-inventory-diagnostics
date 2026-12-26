<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Network;

use Magento\Framework\Phrase;

class Presentation
{
    /**
     * Label the kind of configuration impact.
     *
     * @param string $severity
     */
    public function severity(string $severity): Phrase
    {
        return match ($severity) {
            'critical' => __('Critical'),
            'warning' => __('Warning'),
            default => __('Information'),
        };
    }

    /**
     * Explain observed source availability.
     *
     * @param string $state
     */
    public function sourceState(string $state): Phrase
    {
        return match ($state) {
            'enabled' => __('Enabled'),
            'disabled' => __('Disabled'),
            default => __('Missing'),
        };
    }

    /**
     * Label a bounded metadata dataset.
     *
     * @param string $dataset
     */
    public function dataset(string $dataset): Phrase
    {
        return match ($dataset) {
            'websites' => __('Websites'),
            'active_store_views' => __('Active store views'),
            'stocks' => __('Stocks'),
            'sources' => __('Sources'),
            'website_links' => __('Website-to-stock links'),
            default => __('Stock-to-source links'),
        };
    }

    /**
     * Explain why conclusions are unavailable.
     *
     * @param array $report
     */
    public function incomplete(array $report): Phrase
    {
        if ($report['status'] === 'limit_exceeded') {
            $limits = [];
            foreach ($report['limited_datasets'] as $dataset) {
                $limits[] = (string)__('%1 (limit %2)', $this->dataset($dataset), $report['limits'][$dataset]);
            }
            return __(
                'Inventory network report is incomplete. Limits exceeded for %1. Review assignments in Magento Admin.',
                implode(', ', $limits)
            );
        }

        return __(
            'Inventory network data could not be read. Refresh the report and check Magento logs if it persists.'
        );
    }

    /**
     * Give the observed condition and a next step for a finding.
     *
     * @param array $finding
     */
    public function finding(array $finding): array
    {
        $stockId = $finding['stock_id'];
        $subject = $finding['subject'];

        return match ($finding['code']) {
            'missing_stock_link' => [
                __('Website %1 has no assigned stock.', $subject),
                __('Review the website’s sales channel assignment in Stores > Inventory > Stocks.'),
            ],
            'missing_stock' => [
                __('Website %1 points to missing stock #%2.', $subject, $stockId),
                __('Verify the website’s stock assignment and review recent inventory configuration changes.'),
            ],
            'missing_website' => [
                __('Stock #%1 has a sales channel for missing website %2.', $stockId, $subject),
                __('Review the stock’s sales channels and verify whether the website was removed or renamed.'),
            ],
            'missing_source' => [
                __('Stock #%1 links to missing source %2.', $stockId, $subject),
                __('Review the stock’s assigned sources and verify recent source configuration changes.'),
            ],
            'source_link_missing_stock' => [
                __('Source link %1 points to missing stock #%2.', $subject, $stockId),
                __('Review recent stock changes and verify the stock-to-source assignments.'),
            ],
            'no_enabled_sources' => [
                __('Stock #%1 has no enabled sources.', $stockId),
                __('Review its assigned sources and confirm which sources should be enabled for these websites.'),
            ],
            'sole_enabled_source' => [
                __('Stock #%1 relies on one enabled source, %2.', $stockId, $subject),
                __('Review the stock’s websites and confirm the backup plan if this source becomes unavailable.'),
            ],
            'no_active_store_views' => [
                __('Website %1 has no active store views.', $subject),
                __('Verify whether the website is intentionally inactive in Stores > All Stores.'),
            ],
            'orphan_stock' => [
                __('Stock #%1 is unassigned to storefront websites.', $stockId),
                __('Confirm whether the stock is staged, reserved for other channels, or needs a website assignment.'),
            ],
        };
    }
}
