<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\SourceChanges;

use JsonException;
use KramKit\MsiInventoryDiagnostics\Model\Incident\ReadWatches;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Compare saved warehouse evidence across requests without treating repeated readings as movements.
 */
class Report
{
    private const PAGE_SIZE = 25;

    /**
     * @param ReadWatches $watches
     * @param Observation $observation
     * @param DateTime $clock
     */
    public function __construct(
        private readonly ReadWatches $watches,
        private readonly Observation $observation,
        private readonly DateTime $clock
    ) {
    }

    /**
     * Count distinct requests and SKUs across all matching pages, including closed incidents.
     *
     * @param array $input
     */
    public function view(array $input = []): array
    {
        $filters = $this->filters($input);
        $now = (int)$this->clock->gmtTimestamp();
        $at = gmdate('Y-m-d H:i:s', $now);
        $start = gmdate('Y-m-d H:i:s', $now - (int)$filters['days'] * 86400);
        $fresh = gmdate('Y-m-d H:i:s', $now - Monitor::DEFAULT_MAX_AGE_MINUTES * 60);
        $coverage = ['tracking' => 0, 'limited' => 0, 'unavailable' => 0, 'baseline' => 0, 'stale' => 0];
        $requestedPage = (int)$filters['page'];
        $window = $requestedPage * self::PAGE_SIZE;
        $total = 0;
        $events = $requests = $skus = $sources = [];
        $snapshots = [];
        foreach ($this->watches->forSourceChanges($filters['sku'], $filters['website']) as $index => $row) {
            if (($filters['website'] !== '' && $row['website'] !== $filters['website'])
                || ($filters['sku'] !== '' && $row['sku'] !== $filters['sku'])
            ) {
                continue;
            }
            try {
                $saved = json_decode($row['observations'] ?? '{}', true, 12, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $saved = null;
            }
            if (!is_array($saved)) {
                ++$coverage['unavailable'];
                continue;
            }
            $history = $this->observation->sourceHistory($saved, $at);
            ++$coverage[$history['status']];
            if ($history['sampled_at'] !== null && $history['sampled_at'] < $fresh) {
                ++$coverage['stale'];
            }
            $matching = false;
            foreach ($history['changes'] as $sequence => $event) {
                if ($event['at'] < $start || $event['at'] > $at
                    || ($filters['source'] !== '' && $event['source_code'] !== $filters['source'])
                ) {
                    continue;
                }
                $id = (int)$row['id'];
                $requests[$id] = $skus[$row['sku']] = $sources[$event['source_code']] = true;
                // A later observation can share the timestamp of an earlier one on the same watch.
                $key = sprintf('%s-%010d-%04d', $event['at'], $id, $sequence);
                $events[$key] = $index;
                ++$total;
                $matching = true;
            }
            if ($matching) {
                // Keep original evidence only for matching watches and avoid a second database read.
                $snapshots[$index] = [
                    'watch_id' => (int)$row['id'], 'sku' => $row['sku'], 'website' => $row['website'],
                    'store' => $row['store_code'], 'state' => $row['state'], 'requested_qty' => $row['qty'],
                    'observations' => $row['observations'],
                ];
            }
            // Discard evidence older than the requested page in batches. Once this limit is
            // reached, the requested page exists even if all later watches have no changes.
            if (count($events) >= 2 * $window) {
                krsort($events, SORT_STRING);
                $events = array_slice($events, 0, $window, true);
                $snapshots = array_intersect_key($snapshots, array_flip($events));
            }
        }
        krsort($events, SORT_STRING);
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = min($pages, $requestedPage);
        unset($filters['page']);

        // Expand each visible watch once from the same snapshot, with at most 25 visible changes.
        $changes = [];
        $visible = [];
        foreach (array_slice($events, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE, true) as $key => $index) {
            $snapshot = $snapshots[$index];
            if (!isset($visible[$index])) {
                $saved = json_decode($snapshot['observations'], true, 12, JSON_THROW_ON_ERROR);
                $visible[$index] = $this->observation->sourceHistory($saved, $at)['changes'];
            }
            unset($snapshot['observations']);
            $sequence = (int)substr($key, strrpos($key, '-') + 1);
            $changes[] = $snapshot + $visible[$index][$sequence];
        }

        return [
            'schema_version' => 1,
            'generated_at' => $at,
            'from' => $start,
            'filters' => $filters,
            'coverage' => $coverage + ['max_age_minutes' => Monitor::DEFAULT_MAX_AGE_MINUTES],
            'summary' => [
                'observations' => $total, 'watches' => count($requests),
                'skus' => count($skus), 'sources' => count($sources),
            ],
            'page' => $page,
            'pages' => $pages,
            'changes' => $changes,
        ];
    }

    /**
     * Preserve exact Unicode identifiers and reject malformed input before reading the snapshot.
     *
     * @param array $input
     */
    private function filters(array $input): array
    {
        $filters = ['sku' => '', 'source' => '', 'website' => '', 'days' => '7', 'page' => '1'];
        foreach ($filters as $key => $default) {
            if (array_key_exists($key, $input)) {
                if (!is_string($input[$key])) {
                    throw new InputException(__('Enter a valid source history filter.'));
                }
                $filters[$key] = $input[$key];
            }
        }
        if (!preg_match('/\A[A-Za-z0-9_.-]{0,64}\z/', $filters['website'])
            || !preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{0,255}\z/u', $filters['source'])
            || !preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}]{0,64}\z/u', $filters['sku'])
            || !in_array($filters['days'], ['1', '7', '30'], true)
            || !preg_match('/\A[1-9][0-9]{0,5}\z/', $filters['page'])
        ) {
            throw new InputException(__('Check the SKU, source, website, time range and page number.'));
        }

        return $filters;
    }
}
