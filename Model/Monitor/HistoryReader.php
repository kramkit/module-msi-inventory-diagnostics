<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use JsonException;

class HistoryReader
{
    private const STATES = ['pending', 'clear', 'verifying', 'open', 'acknowledged', 'recovering', 'resolved'];
    private const SOURCE_FIELDS = ['linked', 'enabled', 'in_stock', 'qty'];

    /**
     * Decode persisted evidence and check the structures used for rendering and updating a watch.
     *
     * @param array $watch
     * @throws UnreadableHistory
     */
    public function read(array $watch): array
    {
        $encoded = $watch['observations'] ?? null;
        if ($encoded === null) {
            return [];
        }
        if (!is_string($encoded)) {
            throw new UnreadableHistory();
        }
        try {
            $history = json_decode($encoded, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UnreadableHistory();
        }
        if (!is_array($history) || ($history && array_is_list($history))) {
            throw new UnreadableHistory();
        }

        foreach (['last', 'before'] as $key) {
            if (isset($history[$key])) {
                $this->validateSample($history[$key]);
            }
        }
        if (!$this->isStringList($history['confirmed'] ?? [])
            || (isset($history['ack']) && !is_bool($history['ack']))
            || !$this->isScalarOrNull($history['confirmed_stock_id'] ?? null)
        ) {
            throw new UnreadableHistory();
        }
        $this->validateTimeline($history['timeline'] ?? []);
        $this->validateSources($history['source_history'] ?? []);

        return $history;
    }

    /**
     * Recognize samples created before some metrics were recorded.
     *
     * @param mixed $sample
     */
    private function validateSample(mixed $sample): void
    {
        if (!is_array($sample) || !is_string($sample['at'] ?? null)
            || !$this->isStringList($sample['codes'] ?? null)
        ) {
            throw new UnreadableHistory();
        }
        unset($sample['codes']);
        foreach ($sample as $value) {
            if (!$this->isScalarOrNull($value)) {
                throw new UnreadableHistory();
            }
        }
    }

    /**
     * Validate the fields used to compare and render past transitions.
     *
     * @param mixed $timeline
     */
    private function validateTimeline(mixed $timeline): void
    {
        if (!is_array($timeline) || !array_is_list($timeline)) {
            throw new UnreadableHistory();
        }
        foreach ($timeline as $event) {
            if (!is_array($event) || !is_string($event['at'] ?? null)
                || !in_array($event['state'] ?? null, self::STATES, true)
                || !$this->isStringList($event['codes'] ?? null)
                || !$this->isScalarOrNull($event['stock_id'] ?? null)
                || !$this->isScalarOrNull($event['salable_qty'] ?? null)
            ) {
                throw new UnreadableHistory();
            }
        }
    }

    /**
     * Validate the supported source history format. Older versions are opaque to source tracking.
     *
     * @param mixed $history
     */
    private function validateSources(mixed $history): void
    {
        if (!is_array($history) || ($history && array_is_list($history))) {
            throw new UnreadableHistory();
        }
        if (($history['version'] ?? null) !== 1) {
            return;
        }
        if (isset($history['sampled_at'])) {
            if (!is_string($history['sampled_at']) || !is_int($history['stock_id'] ?? null)
                || !is_bool($history['limited'] ?? null) || !is_array($history['rows'] ?? null)
                || !in_array($history['status'] ?? null, ['baseline', 'tracking', 'limited'], true)
            ) {
                throw new UnreadableHistory();
            }
            foreach ($history['rows'] as $key => $row) {
                if (!is_string($key) || !str_starts_with($key, ':')) {
                    throw new UnreadableHistory();
                }
                $this->validateSourceState($row);
            }
        }
        $changes = $history['changes'] ?? null;
        if (!is_array($changes) || !array_is_list($changes)) {
            throw new UnreadableHistory();
        }
        foreach ($changes as $change) {
            if (!is_array($change) || !is_string($change['at'] ?? null) || !is_int($change['stock_id'] ?? null)
                || !is_string($change['source_code'] ?? null) || !$this->isStringList($change['fields'] ?? null)
                || array_diff($change['fields'], self::SOURCE_FIELDS)
            ) {
                throw new UnreadableHistory();
            }
            $this->validateSourceState($change['before'] ?? null);
            $this->validateSourceState($change['after'] ?? null);
        }
    }

    /**
     * Source comparison and its views use the same fixed fields.
     *
     * @param mixed $state
     */
    private function validateSourceState(mixed $state): void
    {
        if (!is_array($state)) {
            throw new UnreadableHistory();
        }
        foreach (self::SOURCE_FIELDS as $field) {
            if (!array_key_exists($field, $state) || !$this->isScalarOrNull($state[$field])) {
                throw new UnreadableHistory();
            }
        }
    }

    /**
     * Accept only finding codes and field names representable as text.
     *
     * @param mixed $values
     */
    private function isStringList(mixed $values): bool
    {
        if (!is_array($values) || !array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The views format scalar metrics and null without exposing nested payloads.
     *
     * @param mixed $value
     */
    private function isScalarOrNull(mixed $value): bool
    {
        return ($value === null || is_scalar($value)) && (!is_float($value) || is_finite($value));
    }
}
