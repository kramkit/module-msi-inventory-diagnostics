<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

/**
 * Persist a small allowlist. Full reports can include labels and messages supplied by other extensions.
 */
class Observation
{
    private const METRICS = [
        'status', 'stock_id', 'stock_qty', 'source_qty', 'reservation_qty', 'threshold', 'salable_qty',
        'stock_salable', 'salable', 'requested_salable', 'manage_stock', 'backorders', 'min_sale_qty',
        'max_sale_qty', 'qty_increment', 'decimal_qty', 'assigned', 'enabled',
    ];

    private const AUTOMATIC_SIGNALS = [
        'website_stock_missing', 'store_status_unknown', 'incomplete_evidence', 'source_stock_difference',
        'stock_data_missing', 'positive_reservation_balance', 'reservation_snapshot_changed',
        'final_order_balance', 'unresolved_events', 'salable_balance_differs', 'stock_flag_off', 'no_linked_item',
    ];

    /** @var SourceHistory */
    private readonly SourceHistory $sourceHistory;

    /**
     * @param SourceHistory|null $sourceHistory
     */
    public function __construct(?SourceHistory $sourceHistory = null)
    {
        $this->sourceHistory = $sourceHistory ?? new SourceHistory();
    }

    /**
     * Catalog discovery targets integrity signals. An ordinary stockout alone is not an incident.
     *
     * @param array $row
     * @param bool $automatic
     * @param string $now
     */
    public function capture(array $row, bool $automatic, string $now): array
    {
        $sample = ['at' => $now];
        foreach (self::METRICS as $key) {
            $value = $row[$key] ?? null;
            $sample[$key] = is_float($value) ? round($value, 4) : $value;
        }
        $codes = [];
        foreach ($row['findings'] as $finding) {
            if ($finding['severity'] === 'info') {
                continue;
            }
            if (!$automatic || in_array($finding['code'], self::AUTOMATIC_SIGNALS, true)) {
                $codes[] = $finding['code'];
            }
        }
        if ($automatic && ($sample['enabled'] === false || $sample['assigned'] === false)) {
            $codes = [];
        }
        if (!$automatic && !$codes && $sample['status'] !== 'pass') {
            $codes[] = 'decision_unavailable';
        }
        sort($codes, SORT_STRING);
        $sample['codes'] = array_values(array_unique($codes));
        $sourceSample = $this->sourceHistory->capture($row, $now);
        if ($sourceSample !== null) {
            $sample['source_sample'] = $sourceSample;
        }
        return $sample;
    }

    /**
     * Represent an unavailable diagnosis without logging a raw exception or manufacturing quantities.
     *
     * @param string $now
     */
    public function failure(string $now): array
    {
        return $this->capture([
            'status' => 'unknown',
            'findings' => [['code' => 'probe_failed', 'severity' => 'warning']],
        ], false, $now);
    }

    /**
     * Retain the most recent transitions, including finding changes during a long-running incident.
     *
     * @param array $history
     * @param string $state
     * @param string $at
     * @param array $sample
     */
    public function timeline(array $history, string $state, string $at, array $sample): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') - 30 * 86400);
        $events = array_values(array_filter(
            $history['timeline'] ?? [],
            static fn (array $event): bool => $event['at'] >= $cutoff
        ));
        $latest = $events ? $events[count($events) - 1] : null;
        if (!$latest || $latest['state'] !== $state || $latest['codes'] !== $sample['codes']) {
            $events[] = [
                'at' => $at,
                'state' => $state,
                'codes' => $sample['codes'],
                'stock_id' => $sample['stock_id'],
                'salable_qty' => $sample['salable_qty'],
            ];
        }
        return array_slice($events, -12);
    }

    /**
     * Compare stored scalar evidence. JSON may represent whole-number quantities as integers.
     *
     * @param array|null $before
     * @param array $last
     */
    public function changes(?array $before, array $last): array
    {
        $changes = [];
        if ($before === null) {
            return $changes;
        }
        foreach (array_merge(self::METRICS, ['codes']) as $key) {
            $old = $before[$key] ?? null;
            $new = $last[$key] ?? null;
            if ($old === $new || (is_numeric($old) && is_numeric($new) && (float)$old === (float)$new)) {
                continue;
            }
            $changes[] = [
                'field' => $key,
                'from' => is_array($old) ? implode(', ', $old) : $old,
                'to' => is_array($new) ? implode(', ', $new) : $new,
            ];
        }
        return $changes;
    }

    /**
     * Provide recent warehouse changes for a focused watch.
     *
     * @param array $history
     * @param string $at
     */
    public function sourceHistory(array $history, string $at): array
    {
        return $this->sourceHistory->view($history['source_history'] ?? [], $at);
    }

    /**
     * Confirm a repeat signature and require two clear readings for recovery.
     *
     * Preserve the last distinct observation to keep a useful before/after pair.
     *
     * @param array $watch
     * @param array $history
     * @param array $sample
     */
    public function advance(array $watch, array $history, array $sample): array
    {
        $sourceHistory = $this->sourceHistory->advance(
            $history['source_history'] ?? [],
            $sample['source_sample'] ?? null,
            $sample['at']
        );
        unset($sample['source_sample']);
        $previous = $history['last'] ?? null;
        $before = $this->changes($previous, $sample) ? $previous : ($history['before'] ?? null);
        if ($before && $before['at'] < gmdate('Y-m-d H:i:s', strtotime($sample['at'] . ' UTC') - 2592000)) {
            $before = null;
        }
        $opened = $watch['opened_at'] ?? null;
        $confirmed = $history['confirmed'] ?? [];
        $origin = array_intersect_key($history, ['confirmed_stock_id' => true]);
        $ack = ($watch['state'] === 'acknowledged') || ($history['ack'] ?? false);
        $codes = $sample['codes'];
        if (!$codes) {
            if ($opened && $watch['state'] !== 'recovering') {
                $state = 'recovering';
            } else {
                $state = $opened || $watch['state'] === 'resolved' ? 'resolved' : 'clear';
                $opened = null;
                $confirmed = [];
                $origin = [];
                $ack = false;
            }
        } elseif ($opened && $codes === $confirmed) {
            $state = $ack ? 'acknowledged' : 'open';
        } elseif ($codes === ($previous['codes'] ?? [])) {
            $state = 'open';
            $opened = $sample['at'];
            $confirmed = $codes;
            $origin = ['confirmed_stock_id' => $sample['stock_id'] ?? null];
            $ack = false;
        } else {
            $state = $opened ? ($ack ? 'acknowledged' : 'open') : 'verifying';
        }
        if ($sourceHistory !== null) {
            $origin['source_history'] = $sourceHistory;
        }
        return [
            'state' => $state,
            'opened_at' => $opened,
            'settled_at' => !empty($watch['automatic']) && in_array($state, ['clear', 'resolved'], true)
                ? ($watch['settled_at'] ?? $sample['at']) : null,
            'checked_at' => $sample['at'],
            'observations' => json_encode($origin + [
                'last' => $sample, 'before' => $before, 'confirmed' => $confirmed, 'ack' => $ack,
                'timeline' => $this->timeline($history, $state, $sample['at'], $sample),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ];
    }
}
