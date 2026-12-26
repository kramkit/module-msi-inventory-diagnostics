<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

class TextReport
{
    /**
     * Format website results for a terminal without interpreting merchant data as markup.
     *
     * @param array $report
     */
    public function render(array $report): string
    {
        $lines = [
            sprintf(
                '%s (%s) | Requested %s | %s',
                $report['sku'],
                $report['product_type'],
                $report['requested_qty'],
                $report['generated_at']
            ),
            'Website results can share stock. Inventory checks do not guarantee checkout. A dash means unavailable.',
        ];
        if (isset($report['customer_group_id'])) {
            $lines[] = 'Customer group for inventory limits ' . $report['customer_group_id'];
        }
        foreach ($report['websites'] as $row) {
            $lines[] = '';
            $lines[] = sprintf(
                '[%s] %s | Stock %s (%s) | Store %s',
                strtoupper($row['status']),
                $row['website'],
                $row['stock_id'] ?? '-',
                $row['stock_name'] ?? '-',
                $row['store'] ?? '-'
            );
            $lines[] = sprintf(
                '  Assigned %s | Enabled %s | Salable %s | Requested quantity accepted %s',
                $this->flag($row['assigned']),
                $this->flag($row['enabled']),
                $this->flag($row['salable']),
                $this->flag($row['requested_salable'])
            );
            $lines[] = sprintf(
                '  Eligible sources %s | Stock %s + reservations (%s) - threshold (%s) = %s | Magento salable %s',
                $row['source_qty'] ?? '-',
                $row['stock_qty'] ?? '-',
                $row['reservation_qty'] ?? '-',
                $row['threshold'] ?? '-',
                $row['calculated_qty'] ?? '-',
                $row['salable_qty'] ?? '-'
            );
            foreach ($row['findings'] as $finding) {
                $lines[] = sprintf(
                    '  %s [%s] %s',
                    strtoupper($finding['severity']),
                    $finding['code'],
                    $finding['message']
                );
                $lines[] = '    ' . $finding['action'];
            }
            if (isset($row['alternative_qty'])) {
                $lines[] = sprintf('  Magento accepted a separate quantity check for %s.', $row['alternative_qty']);
            }
            foreach ($row['errors'] as $error) {
                $lines[] = sprintf('  Magento [%s] %s', $error['code'], $error['message']);
            }
            foreach ($row['sources'] as $source) {
                $lines[] = sprintf(
                    '  Source %s | Linked %s | Enabled %s | In stock %s | Quantity %s',
                    $source['code'],
                    $this->flag($source['linked']),
                    $this->flag($source['enabled']),
                    $this->flag($source['in_stock']),
                    $source['qty'] ?? '-'
                );
            }
            if ($row['reservations'] !== null) {
                $sample = $row['reservations'];
                $lines[] = sprintf(
                    '  Events %s%s | Open balance %s | Finished balance %s | Unresolved balance %s',
                    $sample['events'],
                    $sample['truncated'] ? ' (partial)' : '',
                    $sample['open_qty'],
                    $sample['final_qty'],
                    $sample['unknown_qty']
                );
            }
        }
        if (isset($report['components'])) {
            $lines[] = 'Component SKUs' . ($report['components']['truncated'] ? ' (partial)' : '');
            foreach ($report['components']['items'] as $item) {
                $lines[] = implode(' | ', [$item['sku'], $item['name'], $item['group'], $item['options']]);
            }
        }
        if (isset($report['health'])) {
            $lines[] = 'Operations [' . $report['health']['status'] . ']';
            foreach ($report['health']['checks'] as $check) {
                $lines[] = sprintf('  [%s] %s | %s', $check['status'], $check['label'], $check['evidence']);
                if ($check['status'] !== 'ok') {
                    $lines[] = '    ' . $check['action'];
                }
            }
        }
        // Strip terminal controls from catalog labels and extension-provided messages.
        return implode(PHP_EOL, array_map(
            static fn (string $line): string => (string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $line),
            $lines
        ));
    }

    /**
     * Keep unavailable flags distinct from a measured negative.
     *
     * @param bool|null $value
     */
    private function flag(?bool $value): string
    {
        return $value === null ? '-' : ($value ? 'yes' : 'no');
    }
}
