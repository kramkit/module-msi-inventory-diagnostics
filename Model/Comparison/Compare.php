<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Comparison;

use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use Magento\Framework\Exception\InputException;

/**
 * Replay exactly the selected scope of each saved request, including default store selection and guest group zero.
 */
class Compare
{
    private const RANK = ['pass' => 0, 'review' => 1, 'blocked' => 2];

    /**
     * @param CsvRows $rows
     * @param Diagnose $diagnose
     * @param Baseline $baseline
     */
    public function __construct(
        private readonly CsvRows $rows,
        private readonly Diagnose $diagnose,
        private readonly Baseline $baseline
    ) {
    }

    /**
     * Reject partial captures. A failed capture must never look like a usable baseline.
     *
     * @param string $csv
     * @param int $limit
     */
    public function capture(string $csv, int $limit): string
    {
        $snapshot = [
            'schema_version' => Baseline::VERSION, 'captured_at' => gmdate('Y-m-d\TH:i:s\Z'), 'requests' => [],
        ];
        if (strlen($csv) > 1048576) {
            throw new InputException(__('Use at most 1 MiB of CSV input.'));
        }
        // The existing streaming CSV reader accepts a resource. Keep submitted data in memory.
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $stream = fopen('php://memory', 'w+');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $seen = [];
            $bytes = 0;
            foreach ($this->rows->read($stream) as $line => $fields) {
                if (!is_array($fields)) {
                    throw new InputException(__('Check the CSV header and values on line %1.', $line));
                }
                if (count($snapshot['requests']) >= $limit) {
                    throw new InputException(__('Use no more than %1 requests per snapshot.', $limit));
                }
                try {
                    $entry = $this->read(...$fields);
                } catch (InputException) {
                    throw new InputException(__('Check the SKU, scope, quantity and source limits on line %1.', $line));
                }
                $this->baseline->unique($seen, $entry);
                $bytes += strlen($this->encode($entry));
                if ($bytes > Baseline::BYTES) {
                    throw new InputException(__('Split the request list into smaller snapshots.'));
                }
                $snapshot['requests'][] = $entry;
            }
        } finally {
            fclose($stream);
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction
        if (!$snapshot['requests']) {
            throw new InputException(__('Enter at least one inventory request below the header.'));
        }
        $json = $this->encode($snapshot);
        if (strlen($json) >= Baseline::BYTES) {
            throw new InputException(__('Split the request list into smaller snapshots.'));
        }
        return $json;
    }

    /**
     * Retain failed rechecks next to successful ones and give incomplete evidence precedence over all verdicts.
     *
     * @param string $json
     * @param int $limit
     */
    public function execute(string $json, int $limit): array
    {
        $snapshot = $this->baseline->decode($json, $limit);
        $items = [];
        $remainingChanges = 12000;
        $totals = array_fill_keys(['regressed', 'improved', 'changed', 'unchanged', 'incomplete'], 0);
        foreach ($snapshot['requests'] as $row) {
            $before = $row['facts'];
            unset($row['facts']);
            $after = null;
            $error = null;
            try {
                $live = $this->read($row['sku'], $row['website'], $row['qty'], $row['store'], $row['group']);
                if ($live['sku'] !== $row['sku']) {
                    $error = 'identity_changed';
                } else {
                    $after = $live['facts'];
                }
            } catch (InputException) {
                $error = 'request_unavailable';
            } catch (\Throwable) {
                $error = 'probe_failed';
            }

            $old = self::RANK[$before['status']] ?? null;
            $new = self::RANK[$after['status'] ?? ''] ?? null;
            if ($error === null && ($old === null || $new === null
                || in_array('incomplete_evidence', $before['findings'], true)
                || in_array('incomplete_evidence', $after['findings'], true)
            )) {
                $error = 'incomplete_evidence';
            }
            $changes = $error === null ? $this->changes($before, $after) : [];
            if (count($changes) > $remainingChanges) {
                throw new InputException(__('Too many changes to display. Compare smaller snapshots.'));
            }
            $remainingChanges -= count($changes);
            $verdict = match (true) {
                $error !== null => 'incomplete',
                $new > $old => 'regressed',
                $new < $old => 'improved',
                $changes !== [] => 'changed',
                default => 'unchanged',
            };
            ++$totals[$verdict];
            $items[] = $row + [
                'verdict' => $verdict,
                'before' => $before['status'],
                'after' => $after['status'] ?? null,
                'changes' => $changes,
                'error' => $error,
            ];
        }
        return [
            'schema_version' => Baseline::VERSION,
            'captured_at' => $snapshot['captured_at'],
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'totals' => $totals,
            'items' => $items,
        ];
    }

    /**
     * Run a scoped inventory probe without infrastructure or alternative checks.
     *
     * @param string $sku
     * @param string $website
     * @param string $qty
     * @param string $store
     * @param string $group
     */
    private function read(string $sku, string $website, string $qty, string $store, string $group): array
    {
        $report = $this->diagnose->execute($sku, $website, $qty, $store, $group, false);
        return $this->baseline->record($report, $store);
    }

    /**
     * Match source evidence by exact code. Null and zero have different meanings.
     *
     * @param array $before
     * @param array $after
     */
    private function changes(array $before, array $after): array
    {
        $result = [];
        $a = array_column($before['sources'], null, 'code');
        $b = array_column($after['sources'], null, 'code');
        unset($after['sources']);
        foreach ($after as $field => $value) {
            $this->append($result, $field, $before[$field], $value);
        }
        foreach ($a + $b as $code => $source) {
            $this->append($result, 'linked', isset($a[$code]), isset($b[$code]), $source['code']);
            foreach (['enabled', 'in_stock', 'qty'] as $field) {
                $this->append($result, $field, $a[$code][$field] ?? null, $b[$code][$field] ?? null, $source['code']);
            }
        }
        return $result;
    }

    /**
     * Normalize JSON whole numbers without coercing null, booleans or numeric source codes.
     *
     * @param array $changes
     * @param string $field
     * @param mixed $before
     * @param mixed $after
     * @param string|null $source
     */
    private function append(array &$changes, string $field, mixed $before, mixed $after, ?string $source = null): void
    {
        if ($before === $after || ((is_float($before) || is_int($before)) && (is_float($after) || is_int($after))
            && (float)$before === (float)$after)
        ) {
            return;
        }
        $changes[] = compact('field', 'before', 'after', 'source');
    }

    /**
     * Serialize only the fields in the portable snapshot.
     *
     * @param array $data
     */
    private function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
