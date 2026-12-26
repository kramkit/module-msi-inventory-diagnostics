<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Support;

/**
 * Build a new allowlisted document. No merchant identifier or arbitrary label is copied into the result.
 */
class OrderEvidence
{
    public const SCHEMA_VERSION = 1;

    private const STATUS = [
        'incomplete', 'review_balance', 'review_stock', 'no_retained', 'review_lifecycle', 'outstanding', 'balanced',
    ];
    private const COVERAGE = [
        'items', 'stocks', 'reservations', 'references', 'order_changed', 'reservations_changed',
        'catalog_changed', 'mapping_differs', 'sku_limit', 'sku_collation', 'sku_unavailable',
    ];
    private const EVENTS = [
        'order_placed', 'order_canceled', 'order_place_failed', 'shipment_created',
        'creditmemo_created', 'invoice_created', 'manual_compensation',
    ];

    /**
     * Assign aliases afresh on each export and retain the signed quantity precision of the trace.
     *
     * @param array $report
     * @param array $history
     */
    public function export(array $report, array $history): array
    {
        $aliases = [];
        $current = $this->alias($aliases, 'stock', $report['current_stock']['id'] ?? null);
        $balances = $movements = [];
        foreach ($report['balances'] as $balance) {
            $balances[] = [
                'sku' => $this->alias($aliases, 'sku', $balance['sku']),
                'stock' => $this->alias($aliases, 'stock', $balance['stock_id']),
                'events' => (int)$balance['events'],
                'observed' => $this->quantity($balance['net']),
                'expected' => $this->quantity($balance['expected']),
                'difference' => !$report['coverage'] ? $this->quantity($balance['difference']) : null,
            ];
        }
        foreach ($report['movements'] as $movement) {
            $movements[] = [
                'sku' => $this->alias($aliases, 'sku', $movement['sku']),
                'stock' => $this->alias($aliases, 'stock', $movement['stock_id']),
                'event' => $this->code($movement['event'], self::EVENTS),
                'reference' => $this->code($movement['reference'], ['increment', 'entity', 'both']),
                'quantity' => $this->quantity($movement['quantity']),
            ];
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'kind' => 'order_reservations',
            'lifecycle' => $this->code($report['lifecycle'], ['open', 'final', 'unknown']),
            'status' => $this->code($report['status'], self::STATUS),
            'current_stock' => $current,
            'coverage' => array_values(array_map(
                fn ($code): string => $this->code($code, self::COVERAGE),
                $report['coverage']
            )),
            'unresolved_count' => (int)$report['unresolved_count'],
            'balance_count' => (int)$report['balance_count'],
            'movement_count' => (int)$report['movement_count'],
            'balances' => $balances,
            'movements' => $movements,
            'fulfillment' => $this->fulfillment($history, $aliases),
        ];
    }

    /**
     * Preserve document boundaries without order numbers, dates, payment details or raw document IDs.
     *
     * @param array $history
     * @param array $aliases
     */
    private function fulfillment(array $history, array &$aliases): array
    {
        if (($history['status'] ?? null) !== 'ready') {
            return ['status' => $this->code($history['status'] ?? null, ['changed', 'unavailable'])];
        }
        $data = ['status' => 'ready', 'sources_available' => $history['sources_available'] === true];
        foreach (['invoice', 'shipment', 'creditmemo'] as $type) {
            $sample = $history['types'][$type];
            $documents = [];
            foreach ($sample['documents'] as $document) {
                $lines = [];
                foreach ($document['lines'] as $line) {
                    $quantity = $line['quantity'];
                    $lines[] = [
                        'sku' => $this->alias($aliases, 'sku', $line['sku']),
                        'order_sku' => $this->alias($aliases, 'sku', $line['order_sku']),
                        'matched' => $line['order_item_matched'] === true,
                        'child' => $line['order_item_matched'] ? $line['order_parent_id'] !== null : null,
                        'quantity' => is_string($quantity) && preg_match('/\A-?[0-9]{1,12}\.[0-9]{4}\z/', $quantity)
                            ? $quantity : null,
                    ];
                }
                $documents[] = [
                    'state' => $type === 'shipment' ? null : $this->code(
                        $document['state'],
                        ['open', 'paid', 'refunded', 'canceled', 'unknown']
                    ),
                    'source' => $type === 'shipment' ? $this->alias($aliases, 'source', $document['source']) : null,
                    'lines' => $lines,
                ];
            }
            $data[$type] = [
                'documents_truncated' => (bool)$sample['documents_truncated'],
                'lines_truncated' => (bool)$sample['lines_truncated'],
                'documents' => $documents,
            ];
        }
        return $data;
    }

    /**
     * Use exact string identities so leading zeros survive matching.
     *
     * @param array $aliases
     * @param string $type
     * @param string|int|null $value
     */
    private function alias(array &$aliases, string $type, string|int|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $aliases[$type] ??= [];
        return $aliases[$type][':' . $value] ??= $type . '-' . (count($aliases[$type]) + 1);
    }

    /**
     * Reject custom event, status and coverage strings.
     *
     * @param mixed $value
     * @param string[] $allowed
     */
    private function code(mixed $value, array $allowed): string
    {
        return in_array($value, $allowed, true) ? $value : 'other';
    }

    /**
     * Format the integer ten-thousandths from the order trace without floating point conversion.
     *
     * @param int|null $units
     */
    private function quantity(?int $units): ?string
    {
        if ($units === null) {
            return null;
        }
        $absolute = abs($units);
        return ($units < 0 ? '-' : '') . sprintf('%d.%04d', intdiv($absolute, 10000), $absolute % 10000);
    }
}
