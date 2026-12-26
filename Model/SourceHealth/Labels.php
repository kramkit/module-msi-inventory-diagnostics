<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\SourceHealth;

use Magento\Framework\Phrase;

class Labels
{
    /**
     * Label the overall result.
     *
     * @param string $status
     */
    public function result(string $status): Phrase
    {
        return match ($status) {
            'pass' => __('No below-threshold findings'),
            'review' => __('Source health needs review'),
            'not_applicable' => __('Source threshold check does not apply'),
            default => __('Unavailable'),
        };
    }

    /**
     * Describe report-level findings and applicability.
     *
     * @param string $issue
     */
    public function issue(string $issue): Phrase
    {
        return match ($issue) {
            'stock_unavailable' => __('The website stock could not be resolved.'),
            'source_limit' => __(
                'The first %1 linked sources were inspected. Additional sources exist.',
                Read::MAX_SOURCES
            ),
            'product_status_unavailable' => __('The product status could not be determined for the store view.'),
            'no_linked_sources' => __('No sources are linked to the website stock.'),
            'no_eligible_sources' => __('No enabled linked source has an in-stock item for the SKU.'),
            'no_assigned_sources' => __('No linked source has an item for the SKU.'),
            'source_evidence_unavailable' => __('At least one source has missing or invalid evidence.'),
            'unsupported_product_type' => __('This product type does not manage source items directly.'),
            'product_not_assigned' => __('The product is not assigned to the website.'),
            'product_disabled' => __('The product is disabled in this store view.'),
            'manage_stock_disabled' => __('Manage Stock is disabled for the product in this store view.'),
            default => __('Unavailable'),
        };
    }

    /**
     * Label the physical source row result.
     *
     * @param string $status
     */
    public function source(string $status): Phrase
    {
        return match ($status) {
            'source_disabled' => __('Source disabled'),
            'missing_item' => __('Source item missing'),
            'item_out_of_stock' => __('Source item out of stock'),
            'no_threshold' => __('No threshold configured'),
            'below_threshold' => __('Below threshold'),
            'at_threshold' => __('At threshold'),
            'above_threshold' => __('Above threshold'),
            'not_applicable' => __('Not evaluated'),
            default => __('Evidence unavailable'),
        };
    }

    /**
     * Describe which setting supplied the threshold.
     *
     * @param string|null $origin
     */
    public function thresholdOrigin(?string $origin): Phrase
    {
        return match ($origin) {
            'source_override' => __('Source override'),
            'product_override' => __('Default-source product override'),
            'store_configuration' => __('Store configuration'),
            default => __('Unavailable'),
        };
    }
}
