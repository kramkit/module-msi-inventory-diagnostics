<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Support;

class Evidence
{
    public const SCHEMA_VERSION = 1;

    private const WEBSITE_STATUSES = ['pass', 'blocked', 'review', 'unknown'];
    private const HEALTH_STATUSES = ['ok', 'review', 'unknown'];

    private const FINDING_SEVERITIES = [
        'website_not_assigned' => 'blocker',
        'product_disabled' => 'blocker',
        'store_status_unknown' => 'warning',
        'website_stock_missing' => 'blocker',
        'incomplete_evidence' => 'warning',
        'quantity_unsupported' => 'info',
        'not_salable' => 'blocker',
        'quantity_rejected' => 'blocker',
        'stock_unmanaged' => 'info',
        'backorders_allowed' => 'info',
        'stock_flag_off' => 'warning',
        'salable_balance_differs' => 'warning',
        'no_linked_item' => 'warning',
        'sources_excluded' => 'warning',
        'source_stock_difference' => 'warning',
        'stock_data_missing' => 'warning',
        'positive_reservation_balance' => 'warning',
        'reservation_sample' => 'warning',
        'reservation_snapshot_changed' => 'warning',
        'final_order_balance' => 'warning',
        'unresolved_events' => 'warning',
        'open_order_holds' => 'info',
    ];

    private const HEALTH_CODES = [
        'indexer.inventory',
        'changelog.inventory',
        'indexer.cataloginventory_stock',
        'changelog.cataloginventory_stock',
        'cron.indexer_update_all_views',
        'cron.indexer_reindex_all_invalid',
        'consumer.reservations_salability',
    ];

    /**
     * Project a diagnostic report onto the shareable evidence schema.
     *
     * @param array $report
     */
    public function export(array $report): array
    {
        $stocks = [];
        $sources = [];
        $websites = [];
        foreach ($this->records($report['websites'] ?? null) as $row) {
            $websites[] = $this->website($row, $stocks, $sources);
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'requested_qty' => $this->number($report['requested_qty'] ?? null),
            'websites' => $websites,
            'health' => $this->health($report['health'] ?? null),
        ];
    }

    /**
     * Copy safe inventory signals and assign a report-local alias to the stock.
     *
     * @param array $row
     * @param array $stocks
     * @param array $sources
     */
    private function website(array $row, array &$stocks, array &$sources): array
    {
        $stockId = $row['stock_id'] ?? null;
        $stock = is_int($stockId) && $stockId > 0
            ? ($stocks[$stockId] ??= 'stock-' . (count($stocks) + 1)) : null;
        $status = $row['status'] ?? null;
        $safe = [
            'stock' => $stock,
            'status' => in_array($status, self::WEBSITE_STATUSES, true) ? $status : 'unknown',
        ];
        foreach ([
            'assigned', 'enabled', 'default_stock', 'salable', 'requested_salable', 'stock_salable',
            'manage_stock', 'decimal_qty',
        ] as $key) {
            $safe[$key] = $this->flag($row[$key] ?? null);
        }
        foreach ([
            'alternative_qty', 'salable_qty', 'stock_qty', 'source_qty', 'reservation_qty', 'threshold',
            'calculated_qty', 'min_sale_qty', 'max_sale_qty', 'qty_increment',
        ] as $key) {
            $safe[$key] = $this->number($row[$key] ?? null);
        }
        $backorders = $row['backorders'] ?? null;
        $safe['backorders'] = in_array($backorders, [0, 1, 2], true) ? $backorders : null;
        $safe['sources'] = $this->sources($row['sources'] ?? null, $sources);
        $safe['reservations'] = $this->reservations($row['reservations'] ?? null);
        $safe['findings'] = $this->findings($row['findings'] ?? null);

        return $safe;
    }

    /**
     * Keep source observations and preserve repeated links across websites.
     *
     * @param mixed $records
     * @param array $aliases
     */
    private function sources(mixed $records, array &$aliases): array
    {
        $safe = [];
        foreach ($this->records($records) as $row) {
            $code = $row['code'] ?? null;
            $alias = is_string($code) && $code !== ''
                ? ($aliases[$code] ??= 'source-' . (count($aliases) + 1)) : null;
            $safe[] = [
                'source' => $alias,
                'linked' => $this->flag($row['linked'] ?? null),
                'enabled' => $this->flag($row['enabled'] ?? null),
                'in_stock' => $this->flag($row['in_stock'] ?? null),
                'qty' => $this->number($row['qty'] ?? null),
            ];
        }

        return $safe;
    }

    /**
     * Keep numeric reservation totals and the sample completeness flag.
     *
     * @param mixed $row
     */
    private function reservations(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $safe = ['truncated' => $this->flag($row['truncated'] ?? null)];
        foreach (['events', 'orders', 'final_count', 'unknown_events'] as $key) {
            $value = $row[$key] ?? null;
            $safe[$key] = is_int($value) && $value >= 0 ? $value : null;
        }
        foreach (['open_qty', 'final_qty', 'unknown_qty'] as $key) {
            $safe[$key] = $this->number($row[$key] ?? null);
        }

        return $safe;
    }

    /**
     * Keep only recognized findings with their fixed severity.
     *
     * @param mixed $records
     */
    private function findings(mixed $records): array
    {
        $safe = [];
        foreach ($this->records($records) as $row) {
            $code = $row['code'] ?? null;
            if (is_string($code) && isset(self::FINDING_SEVERITIES[$code])) {
                $safe[] = ['code' => $code, 'severity' => self::FINDING_SEVERITIES[$code]];
            }
        }

        return $safe;
    }

    /**
     * Retain only known installation checks and normalized statuses.
     *
     * @param mixed $health
     */
    private function health(mixed $health): array
    {
        $health = is_array($health) ? $health : [];
        $checks = [];
        foreach ($this->records($health['checks'] ?? null) as $row) {
            $code = $row['code'] ?? null;
            if (in_array($code, self::HEALTH_CODES, true)) {
                $checks[] = ['code' => $code, 'status' => $this->healthStatus($row['status'] ?? null)];
            }
        }

        return ['status' => $this->healthStatus($health['status'] ?? null), 'checks' => $checks];
    }

    /**
     * Normalize an unknown health status.
     *
     * @param mixed $value
     */
    private function healthStatus(mixed $value): string
    {
        return in_array($value, self::HEALTH_STATUSES, true) ? $value : 'unknown';
    }

    /**
     * Ignore malformed members before reading fields from report rows.
     *
     * @param mixed $value
     */
    private function records(mixed $value): array
    {
        return is_array($value) ? array_filter($value, 'is_array') : [];
    }

    /**
     * Preserve measured numeric values, including zero, and reject non-finite values.
     *
     * @param mixed $value
     */
    private function number(mixed $value): int|float|null
    {
        return is_int($value) || (is_float($value) && is_finite($value)) ? $value : null;
    }

    /**
     * Preserve observed booleans without interpreting other values.
     *
     * @param mixed $value
     */
    private function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }
}
