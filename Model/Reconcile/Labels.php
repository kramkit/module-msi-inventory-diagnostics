<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Reconcile;

use Magento\Framework\Phrase;

/**
 * Human-readable findings and the next step for each comparison.
 */
class Labels
{
    /**
     * Translate a stable report finding code.
     *
     * @param string $code
     */
    public function finding(string $code): Phrase
    {
        return match ($code) {
            'input_size_limit' => __('Use a feed of up to 1 MiB.'),
            'invalid_header' => __('Use the exact header source_code,sku,quantity,status.'),
            'no_data' => __('Include at least one data row below the header.'),
            'row_limit' => __('Split the feed into smaller batches and compare each batch.'),
            'line_size_limit' => __('Use up to 4,096 bytes per line.'),
            'invalid_csv' => __('Use four valid UTF-8 CSV fields on one line, with no control characters.'),
            'invalid_source_code' => __('Enter a source code of up to 255 characters.'),
            'invalid_sku' => __('Enter a SKU of up to 64 characters.'),
            'invalid_quantity' => __('Use a quantity in Magento range with up to four decimal places.'),
            'invalid_status' => __('Use 1 for in stock or 0 for out of stock.'),
            'duplicate_pair' => __('Keep one row for this exact source and SKU pair.'),
            'disabled_source' => __('Source disabled. Review the source configuration in Magento.'),
            'missing_source' => __('Source missing. Check the exact source code in Magento.'),
            'missing_sku' => __('SKU missing. Check the exact product SKU in the Magento catalog.'),
            'missing_source_item' => __('Source item missing. Check the product assignment to this source.'),
            'quantity_difference' => __('Quantity differs. Check the warehouse export and source item quantity.'),
            'status_difference' => __('Status differs. Check the warehouse export and source item stock status.'),
            'input_read_failed' => __('The feed could not be read from standard input.'),
            default => __('Warehouse reconciliation could not be completed. Please try again.'),
        };
    }

    /**
     * Translate the source evidence available for a summary group.
     *
     * @param string $status
     */
    public function sourceStatus(string $status): Phrase
    {
        return match ($status) {
            'enabled' => __('Enabled'),
            'disabled' => __('Disabled'),
            'missing' => __('Missing from Magento'),
            'unverified' => __('Unverified source'),
            default => __('Invalid or unavailable source code'),
        };
    }

    /**
     * Translate the row outcome.
     *
     * @param string $status
     */
    public function status(string $status): Phrase
    {
        return match ($status) {
            'matched' => __('Matched'),
            'different' => __('Review'),
            default => __('Invalid'),
        };
    }
}
