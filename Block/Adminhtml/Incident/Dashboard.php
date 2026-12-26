<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Incident;

use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;

class Dashboard extends Template
{
    public const VERIFICATION = 'verification';
    private const GROUPS_PER_PAGE = 12;
    private const REQUESTS_PER_PAGE = 24;

    /**
     * @param Context $context
     * @param Signals $signals
     * @param array $data
     */
    public function __construct(Context $context, private readonly Signals $signals, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * Build a stable list or detail page from the already loaded report.
     *
     * @param array $report
     * @param string $selected
     * @param int $page
     * @return array
     */
    public function getListPage(array $report, string $selected, int $page): array
    {
        $group = null;
        $items = $report['groups'];
        $size = self::GROUPS_PER_PAGE;
        if ($selected !== '') {
            $group = array_column($items, null, 'id')[$selected] ?? null;
            $ids = $selected === self::VERIFICATION ? $report['verification_watch_ids'] : ($group['watch_ids'] ?? []);
            $items = array_intersect_key(array_column($report['requests'], null, 'watch_id'), array_flip($ids));
            $order = ['open' => 0, 'acknowledged' => 1, 'recovering' => 2, 'verifying' => 3];
            usort($items, static fn (array $left, array $right): int =>
                $order[$left['state']] <=> $order[$right['state']]
                ?: strcmp($left['opened_at'] ?? $left['checked_at'], $right['opened_at'] ?? $right['checked_at'])
                ?: $left['watch_id'] <=> $right['watch_id']);
            $size = self::REQUESTS_PER_PAGE;
        }
        $pages = max(1, (int)ceil(count($items) / $size));
        $page = min($pages, max(1, $page));

        return [
            'items' => array_slice($items, ($page - 1) * $size, $size),
            'group' => $group,
            'page' => $page,
            'pages' => $pages,
            'total' => count($items),
        ];
    }

    /**
     * Preserve only explicit filters and the detail selection when constructing Admin URLs.
     *
     * @param array $filters
     * @param string $group
     * @param int $page
     * @return string
     */
    public function getWorkspaceUrl(array $filters = [], string $group = '', int $page = 1): string
    {
        $query = $filters + ['group' => $group, 'page' => $page > 1 ? (string)$page : ''];
        return $this->getUrl('msidiagnostics/incident/index', [
            '_current' => false,
            '_query' => array_filter($query, static fn (string $value): bool => $value !== ''),
        ]);
    }

    /**
     * Open the selected saved watch or the full Monitor.
     *
     * @param int|null $watchId
     * @return string
     */
    public function getMonitorUrl(?int $watchId = null): string
    {
        return $this->getUrl('msidiagnostics/monitor/index', [
            '_current' => false,
            '_query' => $watchId === null ? [] : ['watch_id' => $watchId],
        ]);
    }

    /**
     * Open a recheck preview for the group within the currently selected filters.
     *
     * @param array $filters
     * @param string $group
     * @param int[] $watchIds
     * @return string
     */
    public function getRecheckUrl(array $filters, string $group, array $watchIds = []): string
    {
        $query = ['group' => $group, 'watch_ids' => implode(',', $watchIds)] + $filters;
        return $this->getUrl('msidiagnostics/recheck/index', [
            '_current' => false,
            '_query' => array_filter($query, static fn (string $value): bool => $value !== ''),
        ]);
    }

    /**
     * Provide the POST target only when the role can access Diagnose.
     *
     * @return string|null
     */
    public function getDiagnoseUrl(): ?string
    {
        return $this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::view')
            ? $this->getUrl('msidiagnostics/report/index', ['_current' => false]) : null;
    }

    /**
     * Label the group’s shared scope.
     *
     * @param array $scope
     * @return string
     */
    public function getScopeLabel(array $scope): string
    {
        if ($scope['type'] === 'stock') {
            return (string)__('Stock #%1', $scope['stock_id']);
        }
        $labels = [__('Website %1', $scope['website'])];
        if (array_key_exists('store', $scope)) {
            $labels[] = $scope['store'] === '' ? __('Default store view') : __('Store view %1', $scope['store']);
        }
        if (array_key_exists('customer_group_id', $scope)) {
            $labels[] = $scope['customer_group_id'] === null
                ? __('Default customer group') : __('Customer group %1', $scope['customer_group_id']);
        }

        return implode(' · ', $labels);
    }

    /**
     * Provide names for the request states shown in the workspace.
     *
     * @return array<string, Phrase>
     */
    public function getStateLabels(): array
    {
        return [
            'open' => __('Unacknowledged'),
            'acknowledged' => __('Acknowledged'),
            'recovering' => __('Recovering'),
            'verifying' => __('Verifying'),
        ];
    }

    /**
     * Provide translatable names and next checks for stored findings.
     *
     * @return Signals
     */
    public function getSignals(): Signals
    {
        return $this->signals;
    }
}
