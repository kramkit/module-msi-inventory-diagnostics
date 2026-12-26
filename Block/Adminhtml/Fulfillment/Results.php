<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Fulfillment;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Report;
use Magento\Framework\Phrase;

class Results extends Report
{
    /**
     * Explain the outcome for the physical basket.
     *
     * @param string $status
     */
    public function physicalOutcome(string $status): Phrase
    {
        return match ($status) {
            'single_source' => __('One source can cover all physical lines'),
            'split_required' => __('Multiple sources are needed'),
            'shortage' => __('Eligible stock is insufficient'),
            'inconsistent' => __('Stock or source data changed during the check'),
            'no_physical_lines' => __('No physical lines to source'),
            default => __('Physical coverage could not be confirmed'),
        };
    }

    /**
     * Give the next step for each physical result.
     *
     * @param string $status
     */
    public function nextStep(string $status): Phrase
    {
        return match ($status) {
            'single_source' => __('Review the matching sources and confirm stock before scheduling shipment.'),
            'split_required' =>
                __('Review eligible quantities by source and confirm whether split fulfillment is allowed.'),
            'shortage' =>
                __('Review the short lines below and check replenishment or reduce the requested quantities.'),
            'inconsistent' => __('Wait for inventory or website updates to finish, then repeat the check.'),
            'no_physical_lines' => __('Review the Magento sales checks below for these items.'),
            default => __('Resolve the lines marked for review and repeat the check.'),
        };
    }

    /**
     * Explain a line's physical result, including product and evidence limits.
     *
     * @param array $line
     */
    public function physicalLine(array $line): Phrase
    {
        return match (true) {
            $line['issue'] === 'unknown_sku' => __('SKU not found. Check the catalog SKU.'),
            $line['issue'] === 'read_failed' => __('Check unavailable. Repeat the check for this SKU.'),
            default => match ($line['physical']['status']) {
                'covered' => __('Eligible stock covers the quantity'),
                'shortage' => __('Short by %1', $line['physical']['shortage_qty']),
                'composite' => __('Enter the selected variant or physical component SKUs.'),
                'unsupported' => __('Review sourcing for this product type directly.'),
                'non_physical' => __('Non-physical item'),
                default => __('Review this SKU’s source assignments and stock links.'),
            },
        };
    }

    /**
     * Translate the independent sales outcome.
     *
     * @param string $status
     */
    public function salesOutcome(string $status): Phrase
    {
        return match ($status) {
            'accepted' => __('Accepted'),
            'blocked' => __('Blocked'),
            default => __('Unconfirmed'),
        };
    }

    /**
     * Describe the source selection method used by the illustrative allocation.
     *
     * @param array $allocation
     */
    public function allocationSummary(array $allocation): Phrase
    {
        return match ($allocation['method']) {
            'single_source' => __('One source covers every physical line.'),
            'minimum_sources' => __(
                '%1 sources, the fewest that can cover the physical lines.',
                $allocation['source_count']
            ),
            default => __(
                '%1 sources selected by a heuristic that may use more sources than necessary.',
                $allocation['source_count']
            ),
        };
    }

    /**
     * Translate a source row's physical eligibility.
     *
     * @param string $state
     */
    public function sourceState(string $state): Phrase
    {
        return match ($state) {
            'eligible' => __('Eligible'),
            'unlinked' => __('Outside this stock'),
            'disabled' => __('Source disabled'),
            'out_of_stock' => __('Item out of stock'),
            'missing_item' => __('Source item missing'),
            'non_positive' => __('No positive quantity'),
            default => __('Eligibility unavailable'),
        };
    }
}
