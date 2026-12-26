<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Watchlist;

use Magento\Framework\Phrase;

class Labels
{
    /**
     * Describe a row-level outcome or summary count.
     *
     * @param string $status
     * @return Phrase
     */
    public function row(string $status): Phrase
    {
        return match ($status) {
            'new' => __('New watches'),
            'existing' => __('Already monitored'),
            'duplicate' => __('Duplicate requests'),
            'invalid' => __('Invalid requests'),
            'automatic_conflict' => __('Catalog watch conflicts'),
            'created' => __('Watches added'),
            default => __('Could not check'),
        };
    }

    /**
     * Describe whether an import can proceed and what was saved.
     *
     * @param string $status
     * @return Phrase
     */
    public function status(string $status): Phrase
    {
        return match ($status) {
            'ready' => __('Review the rows and confirm the import to add new watches.'),
            'unchanged' => __('All distinct requests are already monitored.'),
            'applied' => __('New watches and their first observations were saved.'),
            default => __('The import could not proceed. Review the details and preview again.'),
        };
    }

    /**
     * Explain a stable report error code using translatable text.
     *
     * @param string $code
     * @param int $limit
     * @return Phrase
     */
    public function error(string $code, int $limit): Phrase
    {
        return match ($code) {
            'invalid_header' => __('Use the exact header sku,website,qty,store,group.'),
            'empty_input' => __('Enter at least one watch request below the header.'),
            'invalid_csv' => __('Use five valid UTF-8 CSV fields on one line.'),
            'missing_sku_or_website' => __('Enter a SKU and a website code.'),
            'line_size_limit' => __('Keep each CSV line within 4,096 bytes.'),
            'input_size_limit' => __('Keep CSV input within 1 MiB.'),
            'input_read_failed' => __('The CSV input could not be read.'),
            'row_limit' => __('Use at most %1 data rows per import.', $limit),
            'watch_limit' => __('This import would exceed the limit of 500 manual watches.'),
            'monitor_busy' => __('The inventory monitor is busy. Try again after the active operation finishes.'),
            'invalid_diagnostic_input' => __('Verify the SKU, website, quantity, store view and customer group.'),
            'validation_failed' => __('This request could not be validated.'),
            'diagnostic_failed' => __('The first observation could not be collected.'),
            'confirmation_changed' => __('This request differs from the reviewed additions. Preview the list again.'),
            default => __('The watch list import could not be completed.'),
        };
    }
}
