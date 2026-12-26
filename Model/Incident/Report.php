<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Incident;

use JsonException;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Report
{
    private const CONFIRMED = ['open', 'acknowledged', 'recovering'];
    private const STATES = [...self::CONFIRMED, 'verifying', 'pending', 'clear', 'resolved'];

    /**
     * @param ReadWatches $watches
     * @param Signals $signals
     * @param DateTime $clock
     */
    public function __construct(
        private readonly ReadWatches $watches,
        private readonly Signals $signals,
        private readonly DateTime $clock
    ) {
    }

    /**
     * Group confirmed signals across the snapshot and count each request once in the summary.
     *
     * @param string $website
     * @param string $signal
     * @return array
     * @throws InputException
     * @throws LocalizedException
     */
    public function view(string $website = '', string $signal = ''): array
    {
        return $this->build($website, $signal, false);
    }

    /**
     * Bind a recheck to the exact saved evidence without exposing revisions in the standard report.
     *
     * @param string $website
     * @param string $signal
     */
    public function forRecheck(string $website, string $signal): array
    {
        return $this->build($website, $signal, true);
    }

    /**
     * Derive membership and optional revisions from the same snapshot.
     *
     * @param string $website
     * @param string $signal
     * @param bool $includeRevisions
     */
    private function build(string $website, string $signal, bool $includeRevisions): array
    {
        if ($website !== '' && !preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $website)) {
            throw new InputException(__('Enter a valid exact website code.'));
        }
        if ($signal !== '' && !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $signal)) {
            throw new InputException(__('Enter a valid exact inventory signal code.'));
        }

        $now = (int)$this->clock->gmtTimestamp();
        $maxAge = Monitor::DEFAULT_MAX_AGE_MINUTES;
        $cutoff = gmdate('Y-m-d H:i:s', $now - 60 * $maxAge);
        $freshness = $this->emptyFreshness() + ['max_age_minutes' => $maxAge];
        $states = array_fill_keys([...self::CONFIRMED, 'verifying'], 0);
        $requests = $groups = $verifying = $websites = $signals = [];
        foreach ($this->watches->iterate() as $row) {
            $request = $this->request($row, $cutoff);
            $websites[$request['website']] = $request['website'];
            $codes = $request['state'] === 'verifying' ? $request['latest_signals'] : $request['confirmed_signals'];
            foreach ($codes as $code) {
                $signals[$code] = $code;
            }
            if ($website !== '' && $request['website'] !== $website) {
                continue;
            }
            $this->addFreshness($freshness, $request);
            if (!isset($states[$request['state']]) || ($signal !== '' && !in_array($signal, $codes, true))) {
                continue;
            }
            ++$states[$request['state']];
            $id = $request['watch_id'];
            if ($includeRevisions) {
                $request['revision'] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            }
            $requests[$id] = $request;
            if ($request['state'] === 'verifying') {
                $verifying[] = $id;
                continue;
            }
            foreach ($signal === '' ? $codes : [$signal] as $code) {
                $this->addToGroup($groups, $request, $code);
            }
        }

        $groups = array_values($groups);
        foreach ($groups as &$group) {
            $group['affected_requests'] = count($group['watch_ids']);
            $group['skus'] = $this->sortedValues($group['skus']);
            $group['websites'] = $this->sortedValues($group['websites']);
        }
        unset($group);
        usort($groups, fn (array $left, array $right): int =>
            $this->priority($left['states']) <=> $this->priority($right['states'])
            ?: strcmp($left['oldest_active_at'], $right['oldest_active_at'])
            ?: $right['affected_requests'] <=> $left['affected_requests']
            ?: strcmp($left['id'], $right['id']));

        return [
            'schema_version' => 1,
            'generated_at' => gmdate('Y-m-d H:i:s', $now),
            'filters' => ['website' => $website, 'signal' => $signal],
            'options' => ['websites' => $this->sortedValues($websites), 'signals' => $this->sortedValues($signals)],
            'summary' => ['groups' => count($groups), 'states' => $states],
            'freshness' => $freshness,
            'groups' => $groups,
            'verification_watch_ids' => $verifying,
            'requests' => array_values($requests),
        ];
    }

    /**
     * Decode only the watch fields needed for triage, retaining the original requested quantity.
     *
     * @param array $row
     * @param string $cutoff
     * @return array
     * @throws LocalizedException
     */
    private function request(array $row, string $cutoff): array
    {
        $state = $row['state'];
        $checked = $row['checked_at'];
        $opened = $row['opened_at'];
        try {
            $history = json_decode($row['observations'] ?? '{}', true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->unreadable();
        }
        if (!is_array($history) || !in_array($state, self::STATES, true)) {
            throw $this->unreadable();
        }
        $latest = $history['last'] ?? [];
        if (!is_array($latest) || ($state !== 'pending' && (!isset($latest['codes']) || $checked === null))) {
            throw $this->unreadable();
        }
        $current = $this->codes($latest['codes'] ?? []);
        $confirmed = in_array($state, self::CONFIRMED, true) ? $this->codes($history['confirmed'] ?? []) : [];
        if ((in_array($state, self::CONFIRMED, true) && ($confirmed === [] || $opened === null))
            || ($state === 'verifying' && $current === [])
        ) {
            throw $this->unreadable();
        }
        $observedStock = $this->stockId($latest['stock_id'] ?? null);
        $confirmedStock = $confirmed ? $this->confirmedStock($history, $confirmed, $opened) : null;
        $stockChanged = $confirmedStock !== null && $observedStock !== null && $confirmedStock !== $observedStock;

        return [
            'watch_id' => (int)$row['id'],
            'sku' => $row['sku'],
            'website' => $row['website'],
            'store' => $row['store_code'],
            'customer_group_id' => $row['group_id'] === '' ? null : (int)$row['group_id'],
            'requested_qty' => (string)$row['qty'],
            'automatic' => (bool)$row['automatic'],
            'state' => $state,
            'checked_at' => $checked,
            'opened_at' => $opened,
            'freshness' => $checked === null ? 'never_checked' : ($checked < $cutoff ? 'stale' : 'fresh'),
            'check_failed' => in_array('probe_failed', $current, true),
            'confirmed_signals' => $confirmed,
            'confirmed_stock_id' => $confirmedStock,
            'latest_signals' => $current,
            'latest_stock_id' => $observedStock,
            'latest_evidence_changed' => $confirmed !== []
                && ($stockChanged || ($state !== 'recovering' && $confirmed !== $current)),
        ];
    }

    /**
     * Use evidence at confirmation time so a recovery or replacement finding cannot move the group.
     *
     * @param array $history
     * @param array $confirmed
     * @param string $opened
     * @return int|null
     * @throws LocalizedException
     */
    private function confirmedStock(array $history, array $confirmed, string $opened): ?int
    {
        if (array_key_exists('confirmed_stock_id', $history)) {
            return $this->stockId($history['confirmed_stock_id']);
        }
        // Older observations only retain the stock in their timeline and comparison samples.
        $timeline = $history['timeline'] ?? [];
        if (!is_array($timeline)) {
            throw $this->unreadable();
        }
        $anchorTime = null;
        $stock = null;
        $observations = [...$timeline, $history['before'] ?? [], $history['last'] ?? []];
        foreach ($observations as $sample) {
            $at = $sample['at'] ?? null;
            if (!is_string($at) || $at > $opened || ($anchorTime !== null && $at < $anchorTime)) {
                continue;
            }
            if ($anchorTime === null || $at > $anchorTime) {
                $anchorTime = $at;
                $stock = null;
            }
            if ($this->codes($sample['codes'] ?? []) === $confirmed) {
                $stock = $this->stockId($sample['stock_id'] ?? null) ?? $stock;
            }
        }

        return $stock;
    }

    /**
     * Check stored finding shapes before using them as grouping keys.
     *
     * @param mixed $values
     * @return list<string>
     * @throws LocalizedException
     */
    private function codes(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw $this->unreadable();
        }
        foreach ($values as $value) {
            if (!is_string($value) || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $value)) {
                throw $this->unreadable();
            }
        }

        return $this->sortedValues(array_unique($values));
    }

    /**
     * Only a usable stock ID can anchor shared stock evidence.
     *
     * @param mixed $value
     * @return int|null
     */
    private function stockId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /**
     * Record request membership and count distinct SKUs and websites for one signal and scope.
     *
     * @param array $groups
     * @param array $request
     * @param string $signal
     */
    private function addToGroup(array &$groups, array $request, string $signal): void
    {
        $scope = $this->signals->scope($signal, $request);
        $id = implode(':', [
            $scope['type'],
            $scope['stock_id'] ?? $scope['website'],
            $scope['store'] ?? '',
            $scope['customer_group_id'] ?? '',
            $signal,
        ]);
        $groups[$id] ??= [
            'id' => $id,
            'signal' => $signal,
            'scope' => $scope,
            'states' => array_fill_keys(self::CONFIRMED, 0),
            'oldest_active_at' => $request['opened_at'],
            'freshness' => $this->emptyFreshness(),
            'changed_evidence' => 0,
            'skus' => [],
            'websites' => [],
            'watch_ids' => [],
        ];
        $group = &$groups[$id];
        ++$group['states'][$request['state']];
        $group['oldest_active_at'] = min($group['oldest_active_at'], $request['opened_at']);
        $this->addFreshness($group['freshness'], $request);
        $group['changed_evidence'] += (int)$request['latest_evidence_changed'];
        $group['skus'][$request['sku']] = $request['sku'];
        $group['websites'][$request['website']] = $request['website'];
        $group['watch_ids'][] = $request['watch_id'];
    }

    /**
     * Sort groups with currently unacknowledged evidence first and recovering-only groups last.
     *
     * @param array $states
     * @return int
     */
    private function priority(array $states): int
    {
        return match (true) {
            $states['open'] > 0 => 0,
            $states['acknowledged'] > 0 => 1,
            default => 2,
        };
    }

    /**
     * Build counters for a complete selection of stored watches.
     *
     * @return array
     */
    private function emptyFreshness(): array
    {
        return ['fresh' => 0, 'stale' => 0, 'never_checked' => 0, 'failed' => 0, 'oldest_checked_at' => null];
    }

    /**
     * Evaluate recency separately from probe success.
     *
     * @param array $freshness
     * @param array $request
     */
    private function addFreshness(array &$freshness, array $request): void
    {
        ++$freshness[$request['freshness']];
        $freshness['failed'] += (int)$request['check_failed'];
        if ($request['checked_at'] !== null) {
            $oldest = $freshness['oldest_checked_at'] ?? $request['checked_at'];
            $freshness['oldest_checked_at'] = min($oldest, $request['checked_at']);
        }
    }

    /**
     * Sort literal codes and avoid numeric key conversion in output.
     *
     * @param array $values
     * @return list<string>
     */
    private function sortedValues(array $values): array
    {
        sort($values, SORT_STRING);
        return $values;
    }

    /**
     * Report a stored data problem without passing through the payload.
     *
     * @return LocalizedException
     */
    private function unreadable(): LocalizedException
    {
        return new LocalizedException(__('Inventory incidents could not be compiled from the saved monitor data.'));
    }
}
