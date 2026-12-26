<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

class Workload
{
    public const DEFAULT_PROFILE = 'quiet';
    public const PROFILES = [
        'quiet' => ['seconds' => 1, 'watches' => 20, 'products' => 5],
        'balanced' => ['seconds' => 2, 'watches' => 100, 'products' => 25],
        'extended' => ['seconds' => 12, 'watches' => 100, 'products' => 500],
    ];
    public const FAILURE_LIMIT = 3;
    public const MANUAL_GAP_SECONDS = 10;
    public const SCHEDULE_GAP_SECONDS = 60;
    public const SLOW_ITEM_MS = 100;
    public const SLOW_ITEM_LIMIT = 3;
    private const INTERVAL_MINUTES = 5;
    private const STOPS = [
        'completed', 'time_limit', 'paused', 'probe_failures', 'item_limit', 'slow_checks',
        'host_busy', 'load_unavailable',
    ];

    /**
     * Use the shared completion time under the worker lock. Ignore timestamps ahead of the local clock.
     *
     * @param string|null $lastRun
     * @param int $now
     */
    public function retryAfter(?string $lastRun, int $now): int
    {
        if (!$lastRun) {
            return 0;
        }
        $last = strtotime($lastRun . ' UTC');
        return $last && $last <= $now ? max(0, self::MANUAL_GAP_SECONDS - ($now - $last)) : 0;
    }

    /**
     * Project the best possible steady rotation at the bundled cron cadence, without querying the queue.
     *
     * @param string $profile
     * @param int $tracked
     * @param int $maxAge
     */
    public function capacity(string $profile, int $tracked, int $maxAge): array
    {
        $cap = self::PROFILES[$profile]['watches'];
        $passes = (int)ceil($tracked / $cap);
        $minutes = $passes * self::INTERVAL_MINUTES;
        return [
            'interval_minutes' => self::INTERVAL_MINUTES,
            'minimum_passes' => $passes,
            'minimum_rotation_minutes' => $minutes,
            'within_age_limit' => $minutes <= $maxAge,
        ];
    }

    /**
     * Discard invalid snapshots without blocking the live dashboard or accepting arbitrary labels.
     *
     * @param string|null $json
     */
    public function lastScheduled(?string $json): ?array
    {
        if (!$json || strlen($json) > 512) {
            return null;
        }
        $entry = json_decode($json, true, 3);
        if (!is_array($entry) || !is_string($entry['at'] ?? null)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $entry['at'])
            || !is_string($entry['profile'] ?? null) || !isset(self::PROFILES[$entry['profile']])
            || !in_array($entry['stop'] ?? '', self::STOPS, true)
        ) {
            return null;
        }
        $out = ['at' => $entry['at'], 'profile' => $entry['profile'], 'stop' => $entry['stop']];
        foreach (['elapsed_ms', 'checked', 'discovered', 'failed'] as $field) {
            if (!is_int($entry[$field] ?? null) || $entry[$field] < 0) {
                return null;
            }
            $out[$field] = $entry[$field];
        }
        if (array_key_exists('history_skipped', $entry) || array_key_exists('history_watch_id', $entry)) {
            foreach (['history_skipped' => 1000, 'history_watch_id' => 4294967295] as $key => $max) {
                if (!is_int($entry[$key] ?? null) || $entry[$key] < 1 || $entry[$key] > $max) {
                    return null;
                }
                $out[$key] = $entry[$key];
            }
        }
        return $out;
    }
}
