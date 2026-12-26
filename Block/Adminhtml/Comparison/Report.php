<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Comparison;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Report extends Template
{
    /**
     * Present urgent results first. Preserve input order within each group.
     */
    public function groups(): array
    {
        $groups = array_fill_keys(['regressed', 'incomplete', 'changed', 'improved', 'unchanged'], []);
        foreach ($this->getData('report')['items'] as $item) {
            $groups[$item['verdict']][] = $item;
        }
        return array_filter($groups);
    }

    /**
     * Prepare only deteriorated requests for explicit review by a monitor operator.
     *
     * CSV is kept inside a protected form. Every field remains a separate quoted value.
     */
    public function watchRequests(): string
    {
        if (!$this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::monitor')) {
            return '';
        }
        $lines = ['sku,website,qty,store,group'];
        foreach ($this->groups()['regressed'] ?? [] as $row) {
            $fields = [];
            foreach (['sku', 'website', 'qty', 'store', 'group'] as $key) {
                $fields[] = '"' . str_replace('"', '""', $row[$key]) . '"';
            }
            $lines[] = implode(',', $fields);
        }
        return count($lines) === 1 ? '' : implode("\n", $lines);
    }

    /**
     * Translate decision, metric and error labels.
     *
     * @param string|null $key
     */
    public function label(?string $key): Phrase
    {
        return match ($key) {
            'regressed' => __('Worse'),
            'incomplete' => __('Incomplete'),
            'changed' => __('Same decision, new evidence'),
            'improved' => __('Improved'),
            'unchanged' => __('Unchanged'),
            'pass' => __('Pass'),
            'blocked' => __('Blocked'),
            'review' => __('Review'),
            'unknown' => __('Unknown'),
            'status' => __('Decision'),
            'effective_store' => __('Effective store view'),
            'stock_id' => __('Stock ID'),
            'backorders' => __('Backorders mode'),
            'enabled' => __('Enabled'),
            'assigned' => __('Assigned to website'),
            'stock_salable' => __('Stock salable flag'),
            'salable' => __('Salable'),
            'requested_salable' => __('Requested quantity salable'),
            'manage_stock' => __('Manage stock'),
            'decimal_qty' => __('Decimal quantities'),
            'stock_qty' => __('Stock data quantity'),
            'source_qty' => __('Eligible source total'),
            'reservation_qty' => __('Net reservations'),
            'salable_qty' => __('Salable quantity'),
            'threshold' => __('Out-of-stock threshold'),
            'min_sale_qty' => __('Minimum sale quantity'),
            'max_sale_qty' => __('Maximum sale quantity'),
            'qty_increment' => __('Quantity increment'),
            'findings' => __('Finding codes'),
            'linked' => __('Linked to stock'),
            'in_stock' => __('Item in stock'),
            'qty' => __('Source quantity'),
            'request_unavailable' => __('Check whether the product, website, store view or group still exists.'),
            'identity_changed' => __('The current SKU differs from the saved SKU. Verify the catalog identity.'),
            'incomplete_evidence' => __('Some evidence is unavailable. Run a full diagnosis to investigate.'),
            'probe_failed' => __('Live lookup failed. Retry this request.'),
            default => __('Unavailable'),
        };
    }

    /**
     * Render zero, missing data, flags and lists as distinct values.
     *
     * @param string $field
     * @param mixed $value
     */
    public function display(string $field, mixed $value): Phrase|string
    {
        return match (true) {
            $value === null => __('Unavailable'),
            $value === true => __('Yes'),
            $value === false => __('No'),
            $field === 'status' => $this->label($value),
            is_array($value) => $value ? implode(', ', $value) : __('None'),
            default => (string)$value,
        };
    }
}
