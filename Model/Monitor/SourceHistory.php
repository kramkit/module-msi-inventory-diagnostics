<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

/**
 * Track observed warehouse changes independently of the salability decision and incident lifecycle.
 */
class SourceHistory
{
    private const VERSION = 1;
    private const MAX_SOURCES = 24;
    private const MAX_CHANGES = 24;
    private const SECTION_BYTES = 24576;
    private const FIELDS = ['linked', 'enabled', 'in_stock', 'qty'];

    /**
     * Capture only source identity and comparable signals from the product report.
     *
     * @param array $row
     * @param string $at
     */
    public function capture(array $row, string $at): ?array
    {
        $stockId = $row['stock_id'] ?? null;
        $sources = $row['sources'] ?? null;
        if (!is_int($stockId) || $stockId < 1 || !is_array($sources)
            || (!$sources && !isset($row['source_qty']))
        ) {
            return null;
        }

        $rows = [];
        $seen = [];
        $bytes = 0;
        $limited = count($sources) > self::MAX_SOURCES;
        foreach (array_slice($sources, 0, self::MAX_SOURCES) as $source) {
            $code = $source['code'] ?? null;
            $linked = $source['linked'] ?? null;
            if (!is_string($code) || !is_bool($linked)
                || !preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{1,255}\z/u', $code)
            ) {
                $limited = true;
                continue;
            }
            // The prefix preserves numeric source codes as exact string identities in PHP and JSON.
            $key = ':' . $code;
            if (isset($seen[$key])) {
                unset($rows[$key]);
                $limited = true;
                continue;
            }
            $seen[$key] = true;
            $qty = $source['qty'] ?? null;
            $state = [
                'linked' => $linked,
                'enabled' => is_bool($source['enabled'] ?? null) ? $source['enabled'] : null,
                'in_stock' => is_bool($source['in_stock'] ?? null) ? $source['in_stock'] : null,
                'qty' => (is_int($qty) || is_float($qty)) && is_finite((float)$qty) ? round((float)$qty, 4) : null,
            ];
            $limited = $limited || in_array(null, $state, true);
            $bytes += $this->encodedSize([$key => $state]);
            if ($bytes > self::SECTION_BYTES) {
                $limited = true;
                break;
            }
            $rows[$key] = $state;
        }
        ksort($rows, SORT_STRING);
        return ['sampled_at' => $at, 'stock_id' => $stockId, 'rows' => $rows, 'limited' => $limited];
    }

    /**
     * Compare adjacent source samples for the same stock and retain recent recorded changes.
     *
     * @param array $history
     * @param array|null $sample
     * @param string $at
     */
    public function advance(array $history, ?array $sample, string $at): ?array
    {
        $previous = $this->view($history, $at);
        $changes = $previous['changes'];
        if ($sample === null) {
            return $changes ? ['version' => self::VERSION, 'changes' => $changes] : null;
        }

        $status = $sample['limited'] ? 'limited' : 'baseline';
        if ($previous['sampled_at'] !== null && $history['stock_id'] === $sample['stock_id']) {
            $common = array_intersect_key($sample['rows'], $history['rows']);
            foreach ($common as $key => $after) {
                $before = $history['rows'][$key];
                $fields = [];
                foreach (self::FIELDS as $field) {
                    if ($before[$field] !== null && $after[$field] !== null && $before[$field] !== $after[$field]) {
                        $fields[] = $field;
                    }
                }
                if ($fields) {
                    $changes[] = [
                        'at' => $at, 'stock_id' => $sample['stock_id'], 'source_code' => substr($key, 1),
                        'before' => $before, 'after' => $after, 'fields' => $fields,
                    ];
                }
            }
            $limited = $sample['limited'] || $history['limited']
                || count($common) !== count($sample['rows']) || count($common) !== count($history['rows']);
            $status = $limited ? 'limited' : 'tracking';
        }

        // Each section has its own encoded byte budget, leaving space for incident observations in TEXT.
        $retained = [];
        $bytes = 0;
        foreach (array_reverse(array_slice($changes, -self::MAX_CHANGES)) as $change) {
            $bytes += $this->encodedSize($change) + 1;
            if ($bytes > self::SECTION_BYTES) {
                break;
            }
            $retained[] = $change;
        }
        return $sample + ['version' => self::VERSION, 'status' => $status, 'changes' => array_reverse($retained)];
    }

    /**
     * Return a recent, read-only history without exposing the source baseline.
     *
     * @param array $history
     * @param string $at
     */
    public function view(array $history, string $at): array
    {
        $result = ['status' => 'unavailable', 'sampled_at' => null, 'changes' => []];
        if (($history['version'] ?? null) !== self::VERSION) {
            return $result;
        }
        $cutoff = gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') - 30 * 86400);
        $sampledAt = $history['sampled_at'] ?? null;
        if ($sampledAt !== null && $sampledAt >= $cutoff && $sampledAt <= $at) {
            $result['status'] = $history['status'];
            $result['sampled_at'] = $sampledAt;
        }
        $result['changes'] = array_values(array_filter(
            $history['changes'],
            static fn (array $change): bool => $change['at'] >= $cutoff && $change['at'] <= $at
        ));
        return $result;
    }

    /**
     * Use the watch row's encoding so escaped Unicode counts towards the actual storage budget.
     *
     * @param array $value
     */
    private function encodedSize(array $value): int
    {
        return strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
