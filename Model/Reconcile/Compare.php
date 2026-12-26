<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Reconcile;

use UnexpectedValueException;

/**
 * Compare feed rows against persisted inventory without updating Magento.
 */
class Compare
{
    /**
     * @param Csv $csv
     * @param Inventory $inventory
     * @param Decimal $decimal
     */
    public function __construct(
        private readonly Csv $csv,
        private readonly Inventory $inventory,
        private readonly Decimal $decimal
    ) {
    }

    /**
     * Compare accepted records from a bounded feed and classify each input line.
     *
     * @param string $input
     * @param int $maxRows
     * @return array
     */
    public function execute(string $input, int $maxRows): array
    {
        $report = [
            'schema_version' => 1,
            'status' => 'pass',
            'error' => null,
            'error_line' => null,
            'totals' => ['rows' => 0, 'matched' => 0, 'different' => 0, 'invalid' => 0],
            'rows' => [],
            'sources' => [],
        ];

        $feed = $this->csv->parse($input, $maxRows);
        if (isset($feed['error'])) {
            $report['status'] = 'invalid';
            $report['error'] = $feed['error'];
            $report['error_line'] = $feed['line'];
            return $report;
        }

        $validRows = array_filter($feed['rows'], static fn (array $row): bool => !$row['finding_codes']);
        $evidence = $this->inventory->read($validRows);
        foreach ($feed['rows'] as $row) {
            $row += [
                'source_enabled' => null,
                'sku_exists' => null,
                'magento_quantity' => null,
                'quantity_delta' => null,
                'magento_status' => null,
            ];
            $row['status'] = $row['finding_codes'] ? 'invalid' : $this->compareRow($row, $evidence);
            ++$report['totals'][$row['status']];
            $report['rows'][] = $row;
        }
        $report['totals']['rows'] = count($report['rows']);
        $report['sources'] = $this->summarizeSources($report['rows']);
        $report['status'] = match (true) {
            $report['totals']['invalid'] > 0 => 'invalid',
            $report['totals']['different'] > 0 => 'differences',
            default => 'pass',
        };

        return $report;
    }

    /**
     * Count outcomes per exact source instead of combining quantities across SKUs.
     *
     * @param array $rows
     * @return array
     */
    private function summarizeSources(array $rows): array
    {
        $sources = [];
        foreach ($rows as $row) {
            $code = $row['source_code'];
            $key = $code === null ? 'invalid' : 'source:' . $code;
            $sources[$key] ??= [
                'source_code' => $code,
                'source_status' => $code === null ? 'invalid' : 'unverified',
                'matched' => 0,
                'review' => 0,
                'invalid' => 0,
                'warehouse_lower' => 0,
                'warehouse_higher' => 0,
                'status_differences' => 0,
                'comparison_unavailable' => 0,
            ];
            $outcome = $row['status'] === 'different' ? 'review' : $row['status'];
            ++$sources[$key][$outcome];
            if ($outcome !== 'invalid') {
                $sources[$key]['source_status'] = match ($row['source_enabled']) {
                    true => 'enabled',
                    false => 'disabled',
                    null => 'missing',
                };
            }

            $delta = $row['quantity_delta'];
            if ($delta === null) {
                ++$sources[$key]['comparison_unavailable'];
                continue;
            }
            if (str_starts_with($delta, '-')) {
                ++$sources[$key]['warehouse_lower'];
            } elseif (str_starts_with($delta, '+')) {
                ++$sources[$key]['warehouse_higher'];
            }
            if ($row['feed_status'] !== $row['magento_status']) {
                ++$sources[$key]['status_differences'];
            }
        }

        return array_values($sources);
    }

    /**
     * Add source, catalog and source item evidence to a validated row.
     *
     * @param array $row
     * @param array $evidence
     */
    private function compareRow(array &$row, array $evidence): string
    {
        $source = $row['source_code'];
        $sku = $row['sku'];
        if (array_key_exists($source, $evidence['sources'])) {
            $row['source_enabled'] = $this->nativeFlag($evidence['sources'][$source]) === 1;
            if (!$row['source_enabled']) {
                $row['finding_codes'][] = 'disabled_source';
            }
        } else {
            $row['finding_codes'][] = 'missing_source';
        }

        $row['sku_exists'] = isset($evidence['products'][$sku]);
        if (!$row['sku_exists']) {
            $row['finding_codes'][] = 'missing_sku';
        }

        $item = $evidence['items'][$source][$sku] ?? null;
        if ($item !== null) {
            $this->compareItem($row, $item);
        } elseif ($row['source_enabled'] !== null && $row['sku_exists']) {
            $row['finding_codes'][] = 'missing_source_item';
        }

        return $row['finding_codes'] ? 'different' : 'matched';
    }

    /**
     * Calculate an exact signed delta and check the persisted item status.
     *
     * @param array $row
     * @param array $item
     */
    private function compareItem(array &$row, array $item): void
    {
        $quantity = $item['quantity'];
        $units = is_string($quantity) || is_int($quantity) ? $this->decimal->units((string)$quantity) : null;
        if ($units === null) {
            throw new UnexpectedValueException('Unexpected persisted source item quantity.');
        }

        $delta = $this->decimal->units($row['feed_quantity']) - $units;
        $row['magento_quantity'] = $this->decimal->format($units);
        $row['quantity_delta'] = $this->decimal->format($delta, true);
        $row['magento_status'] = $this->nativeFlag($item['status']);
        if ($delta !== 0) {
            $row['finding_codes'][] = 'quantity_difference';
        }
        if ($row['feed_status'] !== $row['magento_status']) {
            $row['finding_codes'][] = 'status_difference';
        }
    }

    /**
     * Accept native MySQL adapter representations of Magento MSI flags.
     *
     * @param mixed $value
     */
    private function nativeFlag(mixed $value): int
    {
        return match ($value) {
            0, '0' => 0,
            1, '1' => 1,
            default => throw new UnexpectedValueException('Unexpected persisted inventory flag.'),
        };
    }
}
