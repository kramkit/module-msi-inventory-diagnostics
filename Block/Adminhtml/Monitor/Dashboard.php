<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Monitor;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\ScopeOptions;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Workload;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard extends Template
{
    /**
     * @param Context $context
     * @param StoreManagerInterface $storeManager
     * @param ScopeOptions $options
     * @param Signals $signals
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeOptions $options,
        private readonly Signals $signals,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return storefront websites by code.
     *
     * @return array<string, string>
     */
    public function getWebsiteOptions(): array
    {
        $options = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $options[$website->getCode()] = $website->getName();
        }

        return $options;
    }

    /**
     * Use the same storefront and group choices as the on-demand report.
     */
    public function getScopeOptions(): ScopeOptions
    {
        return $this->options;
    }

    /**
     * Check access to the standalone diagnosis action.
     *
     * @return bool
     */
    public function canDiagnose(): bool
    {
        return $this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::view');
    }

    /**
     * Link only to pages authorized for this monitor operator.
     */
    public function getWorkspaceLinks(): array
    {
        $links = [
            'incident' => __('Review incidents'),
            'sourcechanges' => __('Source changes'),
            'watchlist' => __('Import watch list'),
        ];
        if ($this->_authorization->isAllowed('Magento_Sales::actions_view')) {
            $links['demand'] = __('Review demand');
        }
        $result = [];
        foreach ($links as $controller => $label) {
            $result[] = [
                'url' => $this->getUrl('msidiagnostics/' . $controller . '/index', ['_current' => false]),
                'label' => $label,
            ];
        }
        return $result;
    }

    /**
     * Generate an Admin URL without carrying unrelated request parameters.
     *
     * @param string $filter
     * @param int $page
     * @param int|null $watchId
     * @return string
     */
    public function getDashboardUrl(string $filter = '', int $page = 1, ?int $watchId = null): string
    {
        return $this->getUrl('msidiagnostics/monitor/index', [
            '_current' => false,
            '_query' => $watchId === null
                ? array_filter(['filter' => $filter, 'page' => $page > 1 ? $page : null])
                : ['watch_id' => $watchId],
        ]);
    }

    /**
     * Provide the dashboard's filter options and state labels.
     *
     * @return array<string, Phrase>
     */
    public function getStateOptions(): array
    {
        return [
            'pending' => __('Pending'),
            'clear' => __('Clear'),
            'verifying' => __('Verifying'),
            'open' => __('Open'),
            'acknowledged' => __('Acknowledged'),
            'recovering' => __('Recovering'),
            'resolved' => __('Resolved'),
        ];
    }

    /**
     * Keep native select labels short on small Admin screens.
     *
     * @return array<string, Phrase>
     */
    public function getProfileLabels(): array
    {
        return ['quiet' => __('Quiet'), 'balanced' => __('Balanced'), 'extended' => __('Extended')];
    }

    /**
     * Describe shared workload limits for both manual and scheduled batches.
     *
     * @return array<string, Phrase>
     */
    public function getProfileOptions(): array
    {
        $labels = $this->getProfileLabels();
        $options = [];
        foreach (Workload::PROFILES as $profile => $caps) {
            $options[$profile] = __(
                '%1 — %2 s budget, up to %3 watches and %4 catalog products',
                $labels[$profile],
                $caps['seconds'],
                $caps['watches'],
                $caps['products']
            );
        }
        return $options;
    }

    /**
     * Explain scheduled work independently of the most recent manual batch.
     *
     * @param string $stop
     * @return array{label: Phrase, action: Phrase}
     */
    public function getScheduledStop(string $stop): array
    {
        $label = match ($stop) {
            'completed' => __('Completed'),
            'time_limit' => __('Time budget reached'),
            'paused' => __('Scheduled checks paused'),
            'probe_failures' => __('Stopped after repeated probe failures'),
            'host_busy' => __('Deferred by the host load limit'),
            'load_unavailable' => __('Host load check unavailable'),
            'slow_checks' => __('Deferred after three slow checks'),
            'item_limit' => __('Item limit reached'),
            default => __('Unavailable'),
        };
        $action = match ($stop) {
            'time_limit', 'item_limit' => __('Remaining work is deferred to the next batch. '
                . 'Wait for scheduled checks, run another batch, or select a larger workload profile.'),
            'paused' => __('Enable scheduled checks to resume automatic work.'),
            'probe_failures' => __('Check Magento logs and probe configuration before retrying.'),
            'host_busy' => __('The next scheduled pass will retry. Review load on the cron host.'),
            'load_unavailable' => __('Check Inventory configuration and PHP load average support on the cron host.'),
            'slow_checks' => __('Check database load and watch age. The next scheduled batch will retry.'),
            'completed' => __('The scheduled batch completed within its workload caps.'),
            default => __('No scheduled completion details are available.'),
        };
        return ['label' => $label, 'action' => $action];
    }

    /**
     * Format evidence values with an explicit meaning for missing data.
     *
     * @param bool|int|float|string|null $value
     * @return string|Phrase
     */
    public function formatValue(bool|int|float|string|null $value): string|Phrase
    {
        return match ($value) {
            null => __('Unavailable'),
            true => __('Yes'),
            false => __('No'),
            default => (string) $value,
        };
    }

    /**
     * Pair the evidence recorded in the most recent and previously distinct observations.
     *
     * @param array $item
     * @return list<array{label: Phrase|string, before: Phrase|string, after: Phrase|string}>
     */
    public function getEvidenceRows(array $item): array
    {
        $previous = $item['before'] ?? [];
        $latest = $item['last'] ?? [];
        $fields = [
            'status' => __('Website decision'),
            'stock_id' => __('Stock ID'),
            'stock_qty' => __('Stock data quantity'),
            'source_qty' => __('Source quantity'),
            'reservation_qty' => __('Net reservations'),
            'threshold' => __('Out-of-stock threshold'),
            'salable_qty' => __('Magento salable quantity'),
            'codes' => __('Findings'),
        ];
        $rows = [];
        foreach ($fields as $field => $label) {
            $rows[] = [
                'label' => $label,
                'before' => $this->formatMetric($field, $previous[$field] ?? null),
                'after' => $this->formatMetric($field, $latest[$field] ?? null),
            ];
        }
        $extraLabels = [
            'stock_salable' => __('Stock data salability flag'),
            'salable' => __('General salability'),
            'requested_salable' => __('Requested quantity salable'),
            'manage_stock' => __('Manage stock'),
            'backorders' => __('Backorders'),
            'min_sale_qty' => __('Minimum sale quantity'),
            'max_sale_qty' => __('Maximum sale quantity'),
            'qty_increment' => __('Quantity increment'),
            'decimal_qty' => __('Decimal quantities allowed'),
            'assigned' => __('Product assigned to website'),
            'enabled' => __('Product enabled in store view'),
        ];
        foreach ($item['changes'] as $change) {
            $field = $change['field'];
            if (!isset($fields[$field])) {
                $rows[] = [
                    'label' => $extraLabels[$field] ?? $field,
                    'before' => $this->formatValue($change['from']),
                    'after' => $this->formatValue($change['to']),
                ];
            }
        }

        return $rows;
    }

    /**
     * Use the same plain-language labels as the grouped incident report.
     *
     * @param string[] $codes
     */
    public function signalLabels(array $codes): string
    {
        return implode(', ', array_map(fn (string $code): Phrase => $this->signals->label($code), $codes));
    }

    /**
     * Translate observation states and findings.
     *
     * @param string $field
     * @param mixed $value
     * @return string|Phrase
     */
    private function formatMetric(string $field, mixed $value): string|Phrase
    {
        if ($field === 'status' && is_string($value)) {
            return match ($value) {
                'pass' => __('Pass'),
                'blocked' => __('Blocked'),
                'review' => __('Review'),
                default => __('Unknown'),
            };
        }
        if ($field === 'codes' && is_array($value)) {
            return $value ? $this->signalLabels($value) : __('None');
        }

        return $this->formatValue($value);
    }
}
