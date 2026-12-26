<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Health\CronHealth;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

class Monitor
{
    private const LOCK = 'kramkit_msi_monitor';
    private const WATCH_LIMIT = 500;
    private const WATCHES_BETWEEN_CATALOG_PRODUCTS = 4;
    private const BUDGET_SECONDS = 12;
    public const DEFAULT_MAX_AGE_MINUTES = 60;
    public const MAX_AGE_MINUTES = 43200;
    public const RECHECK_LIMIT = 25;

    /** @var Workload */
    private readonly Workload $limits;

    /**
     * @param WatchStore $store
     * @param LockManagerInterface $locks
     * @param Diagnose $diagnose
     * @param Observation $observation
     * @param StoreManagerInterface $stores
     * @param CronHealth $cron
     * @param AlertSignal|null $alerts
     * @param LoadGuard|null $loadGuard
     * @param Workload|null $limits
     */
    public function __construct(
        private readonly WatchStore $store,
        private readonly LockManagerInterface $locks,
        private readonly Diagnose $diagnose,
        private readonly Observation $observation,
        private readonly StoreManagerInterface $stores,
        private readonly CronHealth $cron,
        private readonly ?AlertSignal $alerts = null,
        private readonly ?LoadGuard $loadGuard = null,
        ?Workload $limits = null
    ) {
        $this->limits = $limits ?? new Workload();
    }

    /**
     * Share one filtered read model between Admin and CLI.
     *
     * @param string $filter
     * @param int $page
     * @param int $maxAge
     */
    public function view(string $filter = '', int $page = 1, int $maxAge = self::DEFAULT_MAX_AGE_MINUTES): array
    {
        return $this->withSchedule($this->store->dashboard($filter, $page, $maxAge));
    }

    /**
     * Focus on a stable ID through changes to ordering, state and pagination.
     *
     * @param int $watchId
     * @param int $maxAge
     */
    public function focus(int $watchId, int $maxAge = self::DEFAULT_MAX_AGE_MINUTES): array
    {
        return ['watch_id' => $watchId] + $this->withSchedule($this->store->dashboard('', 1, $maxAge, $watchId));
    }

    /**
     * Cron can report success while checks are paused or another worker owns the lock.
     *
     * Report its evidence separately from the time of the last completed batch.
     *
     * @param array $view
     */
    private function withSchedule(array $view): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $job = $this->cron->execute('kramkit_msi_monitor', (string)__('Inventory Monitor'), $now, 'default');
        $last = $view['last_scheduled']['at'] ?? null;
        $recent = $last !== null && $last >= $now->modify('-15 minutes')->format('Y-m-d H:i:s')
            && $last <= $now->format('Y-m-d H:i:s');
        [$status, $next] = match (true) {
            !$view['enabled'] => ['paused', __('Enable scheduled checks when automatic monitoring is needed.')],
            !$view['tracked'] && $view['catalog'] === '' => [
                'idle', __('Add a watch or choose a catalog website to start checking inventory.'),
            ],
            $job['status'] !== 'ok' => ['cron_' . $job['status'], $job['action']],
            !$recent => ['batch_overdue', __('Check for a busy worker, a failed batch or a clock mismatch.')],
            ($view['last_scheduled']['stop'] ?? '') === 'probe_failures' => [
                'probe_failures', __('The last scheduled batch stopped after consecutive failed checks.'),
            ],
            ($view['last_scheduled']['stop'] ?? '') === 'host_busy' => [
                'host_busy', __('The cron host reached the configured load limit. The next scheduled pass will retry.'),
            ],
            ($view['last_scheduled']['stop'] ?? '') === 'load_unavailable' => [
                'load_unavailable', __('Check the inventory load limit and PHP load average support on the cron host.'),
            ],
            ($view['last_scheduled']['stop'] ?? '') === 'slow_checks' => [
                'slow_checks', __('Scheduled checks slowed down. Check database load and the oldest watch age.'),
            ],
            !empty($view['last_scheduled']['history_skipped']) => [
                'history_unavailable', __('Review the watches skipped because their saved history could not be read.'),
            ],
            default => ['ok', __('Review individual watch ages to verify coverage.')],
        };
        $view['capacity'] = $this->limits->capacity(
            $view['profile'] ?? Workload::DEFAULT_PROFILE,
            (int)$view['tracked'],
            $view['freshness']['max_age_minutes'] ?? self::DEFAULT_MAX_AGE_MINUTES
        );
        $view['schedule'] = [
            'status' => $status,
            'action' => (string)$next,
            'batch_recent' => $recent,
            'cron' => $job,
        ];
        return $view;
    }

    /**
     * Serialize writes. The stop flag must remain writable even while an active batch owns the lock.
     *
     * @param string $action
     * @param array $input
     */
    public function change(string $action, array $input): array
    {
        if ($action === 'pause') {
            $this->store->configure(['enabled' => 0]);
            return ['message' => (string)__('Scheduled checks are paused. The current item can finish.')];
        }
        $this->acquire();
        $refresh = true;
        try {
            if ($action === 'run') {
                $settings = $this->store->settings();
                $wait = $this->limits->retryAfter($settings['last_run'] ?? null, time());
                if ($wait > 0) {
                    $refresh = false;
                    throw new InputException(__('A batch just finished. Try again in %1 seconds.', $wait));
                }
                return $this->batch(false, $settings);
            }
            return match ($action) {
                'watch' => $this->watch($input),
                'catalog' => $this->catalog($input),
                'workload' => $this->workload($input),
                'resume' => $this->resume(),
                'remove', 'ack', 'recheck' => $this->item($action, $input),
                default => throw new InputException(__('Choose a valid inventory monitor action.')),
            };
        } finally {
            if ($refresh) {
                $this->alerts?->refresh($this->store);
            }
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Resolve the reviewed selection under the same lock used by scheduled and operator checks.
     *
     * @param callable $select
     * @return array
     */
    public function recheckSelection(callable $select): array
    {
        $this->acquire();
        try {
            $plan = $select();
            $ids = $plan['watch_ids'];
            if (!$ids || count($ids) > self::RECHECK_LIMIT || count($ids) !== count(array_unique($ids))) {
                throw new InputException(__('Select between one and %1 distinct watches.', self::RECHECK_LIMIT));
            }
            $watches = array_map($this->store->get(...), $ids);
            $plan['results'] = $this->recheckWatches($watches);
            return $plan;
        } finally {
            $this->alerts?->refresh($this->store);
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Use the standard check budget and report saved, failed and deferred observations separately.
     *
     * @param array $watches
     * @return array
     */
    private function recheckWatches(array $watches): array
    {
        $results = [];
        $deadline = hrtime(true) + self::BUDGET_SECONDS * 1000000000;
        foreach ($watches as $watch) {
            $id = (int)$watch['id'];
            $status = 'not_checked';
            $after = $watch['state'];
            if ($this->canContinue(false, $deadline)) {
                $status = 'record_failed';
                try {
                    $this->store->assertReadableHistory($watch);
                    $status = $this->check($watch) ? 'recorded' : 'probe_failed';
                    $after = $this->store->get($id)['state'];
                } catch (Throwable) {
                    // Retain the observation outcome if only the subsequent state read failed.
                    $after = null;
                }
            }
            $results[] = [
                'watch_id' => $id,
                'status' => $status,
                'before_state' => $watch['state'],
                'after_state' => $after,
            ];
        }
        return $results;
    }

    /**
     * Fail immediately when another monitor worker owns the lock.
     */
    private function acquire(): void
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            throw new InputException(__('An inventory check is running. Try again when the current batch finishes.'));
        }
    }

    /**
     * Skip overlapping workers and never start scheduled observations without explicit opt-in.
     */
    public function scheduled(): void
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $settings = $this->store->settings();
            // Duplicate or delayed cron entries can acquire the same lock in quick succession.
            $last = $settings['last_scheduled']['at'] ?? null;
            $now = time();
            if ($settings['enabled'] && $last !== null && $last <= gmdate('Y-m-d H:i:s', $now)
                && $last > gmdate('Y-m-d H:i:s', $now - Workload::SCHEDULE_GAP_SECONDS)
            ) {
                return;
            }
            $this->store->expire();
            if (!$settings['enabled']) {
                return;
            }
            $start = $this->nowNs();
            $stop = $this->loadGuard?->stopReason();
            if ($stop !== null) {
                // Leave the last actual run, queue, cursor and enabled flag intact.
                $this->store->configure(['last_scheduled' => json_encode([
                    'at' => gmdate('Y-m-d H:i:s'),
                    'profile' => $settings['profile'],
                    'checked' => 0,
                    'discovered' => 0,
                    'failed' => 0,
                    'stop' => $stop,
                    'elapsed_ms' => intdiv($this->nowNs() - $start, 1000000),
                ], JSON_THROW_ON_ERROR)]);
                return;
            }
            $this->batch(true, $settings);
        } finally {
            $this->alerts?->refresh($this->store);
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Subscribe once. Repeating a submission must not count as a second independent observation.
     *
     * @param array $input
     */
    private function watch(array $input): array
    {
        $sku = $this->field($input, 'sku');
        $website = $this->field($input, 'website');
        $qty = $this->field($input + ['qty' => '1'], 'qty');
        $store = $this->field($input + ['store' => ''], 'store');
        $group = $this->field($input + ['group' => ''], 'group');
        $this->websiteId($website);
        $report = $this->diagnose->execute($sku, $website, $qty, $store, $group, false);
        $sku = $report['sku'];
        $qty = number_format($report['requested_qty'], 4, '.', '');
        $row = $report['websites'][0];
        if (in_array('quantity_unsupported', array_column($row['findings'], 'code'), true)) {
            throw new InputException(__('Watch an individual source-managed component SKU.'));
        }
        $existing = $this->store->find($sku, $website, $qty, $store, $group);
        if ($existing && !$existing['automatic']) {
            return ['message' => (string)__('This SKU, scope and quantity are already monitored.')];
        }
        if ($this->store->count('', false) >= self::WATCH_LIMIT) {
            throw new InputException(__('The watch list is full. Remove an existing watch first.'));
        }
        $sample = $this->observation->capture($row, false, gmdate('Y-m-d H:i:s'));
        if ($existing) {
            $this->store->assertReadableHistory($existing);
            // Switching from integrity-only discovery to a quantity watch starts a new confirmation window.
            $this->store->update((int)$existing['id'], [
                'automatic' => 0, 'state' => 'pending', 'observations' => null,
                'opened_at' => null, 'checked_at' => null, 'settled_at' => null,
            ]);
            $watch = $this->store->get((int)$existing['id']);
        } else {
            $watch = compact('sku', 'website', 'qty') + [
                'store_code' => $store, 'group_id' => $group, 'automatic' => 0, 'state' => 'pending',
            ];
        }
        $this->store->record($watch, $sample);
        return ['message' => (string)__('Watch saved. The first check is complete.')];
    }

    /**
     * A new website starts its own keyset scan. Existing incident subscriptions stay visible.
     *
     * @param array $input
     */
    private function catalog(array $input): array
    {
        $website = $this->field($input, 'website');
        if ($website !== '') {
            $this->websiteId($website);
        }
        $changes = [];
        if (array_key_exists('catalog_limit', $input)) {
            $limit = $this->field($input, 'catalog_limit');
            if (!preg_match('/\A[1-9][0-9]{0,2}\z/', $limit) || (int)$limit > 500) {
                throw new InputException(__('Enter a catalog batch size between 1 and 500.'));
            }
            $changes['catalog_limit'] = (int)$limit;
        }
        if ($this->store->settings()['catalog'] !== $website) {
            $changes += ['catalog' => $website, 'cursor_id' => 0, 'cycles' => 0];
        }
        if ($changes) {
            $this->store->configure($changes);
        }
        return ['message' => (string)($website === ''
            ? __('Catalog discovery disabled. Existing watches are unchanged.')
            : __('Catalog discovery saved. Run a batch or enable scheduled checks.'))];
    }

    /**
     * Change future limits without enabling cron or performing a check.
     *
     * @param array $input
     */
    private function workload(array $input): array
    {
        $profile = $this->field($input, 'profile');
        if (!isset(Workload::PROFILES[$profile])) {
            throw new InputException(__('Select a valid monitoring workload.'));
        }
        $this->store->configure(['profile' => $profile]);
        return ['message' => (string)__('Batch workload saved. Monitoring status and progress are unchanged.')];
    }

    /**
     * Enable future scheduled batches without running a synchronous scan.
     */
    private function resume(): array
    {
        $this->store->configure(['enabled' => 1]);
        return ['message' => (string)__('Scheduled inventory checks are enabled. Verify that Magento cron runs.')];
    }

    /**
     * Apply an explicit action to a single subscription.
     *
     * @param string $action
     * @param array $input
     */
    private function item(string $action, array $input): array
    {
        $value = $input['id'] ?? null;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)) {
            throw new InputException(__('Choose a valid watch.'));
        }
        $id = (int)$value;
        $watch = $this->store->get($id);
        if ($action === 'remove') {
            $this->store->remove($id);
            return ['message' => (string)__('Watch and saved observations removed.')];
        }
        if ($action === 'ack') {
            if ($watch['state'] !== 'open') {
                throw new InputException(__('Only an open alert can be acknowledged.'));
            }
            $this->store->acknowledge($watch);
            return ['message' => (string)__('Alert acknowledged. Checks will continue.')];
        }
        $this->store->assertReadableHistory($watch);
        $this->check($watch);
        return ['message' => (string)__('Recheck complete. Review the latest observation and changes.')];
    }

    /**
     * Limit wall time between SKUs, keep the cursor on the last completed product and avoid double sampling.
     *
     * @param bool $scheduled
     * @param array $settings
     */
    private function batch(bool $scheduled, array $settings): array
    {
        $start = $this->nowNs();
        $profile = $settings['profile'] ?? Workload::DEFAULT_PROFILE;
        $caps = Workload::PROFILES[$profile];
        $deadline = $start + $caps['seconds'] * 1000000000;
        $watches = $this->store->due($caps['watches'] + 1, gmdate('Y-m-d H:i:s'));
        $skipped = $this->store->skippedHistoryCount();
        $warning = $skipped > 0 ? [
            'history_skipped' => $skipped,
            'history_watch_id' => $this->store->firstSkippedHistoryId(),
        ] : [];
        $watchLimit = min(count($watches), $caps['watches']);
        $productLimit = min($settings['catalog_limit'], $caps['products']);
        $products = [];
        $catalogError = null;
        $catalogRead = false;
        if ($settings['catalog'] !== '' && $this->canContinue($scheduled, $deadline)) {
            try {
                $websiteId = $this->websiteId($settings['catalog']);
                $products = $this->store->catalog($websiteId, $settings['cursor'], $productLimit + 1);
                $catalogRead = true;
            } catch (InputException $exception) {
                $catalogError = $exception;
            }
        }

        $checked = $discovered = $failed = $consecutive = $slow = 0;
        // A cold catalog lookup can use the whole budget. Give a waiting watch first turn next time.
        $last = $settings['last_scheduled'] ?? [];
        $untilCatalog = $scheduled && ($last['stop'] ?? '') === 'time_limit'
            && $last['checked'] === 0 && $last['discovered'] > 0 ? 1 : 0;
        $catalogLimit = min(count($products), $productLimit);
        $stop = $watchLimit < count($watches) || $catalogLimit < count($products) ? 'item_limit' : 'completed';
        try {
            while ($checked < $watchLimit || $discovered < $catalogLimit) {
                $itemStart = $this->nowNs();
                if (!$this->canContinue($scheduled, $deadline)) {
                    $stop = $this->nowNs() >= $deadline ? 'time_limit' : 'paused';
                    break;
                }
                // Let the next cron tick retry if the store is slow. Pause and the deadline take precedence.
                if ($slow >= Workload::SLOW_ITEM_LIMIT) {
                    $stop = 'slow_checks';
                    break;
                }
                if ($discovered < $catalogLimit && ($untilCatalog <= 0 || $checked === $watchLimit)) {
                    try {
                        $ok = $this->visitProduct($products[$discovered], $settings['catalog']);
                        ++$discovered;
                        $untilCatalog = self::WATCHES_BETWEEN_CATALOG_PRODUCTS;
                    } catch (InputException $exception) {
                        $catalogError = $exception;
                        $catalogLimit = $discovered;
                        continue;
                    }
                } else {
                    $ok = $this->check($watches[$checked]);
                    ++$checked;
                    --$untilCatalog;
                }
                if ($scheduled) {
                    $duration = $this->nowNs() - $itemStart;
                    $slow = $duration >= Workload::SLOW_ITEM_MS * 1000000 ? $slow + 1 : 0;
                }
                if ($ok === null) {
                    continue;
                }
                $consecutive = $ok ? 0 : $consecutive + 1;
                $failed += (int)!$ok;
                if ($consecutive >= Workload::FAILURE_LIMIT) {
                    $stop = 'probe_failures';
                    break;
                }
            }
            if ($catalogError !== null) {
                throw $catalogError;
            }
        } catch (Throwable $exception) {
            // Keep prior progress even when a later product fails. The failing item remains eligible.
            if ($discovered > 0) {
                $this->store->configure(['cursor_id' => (int)$products[$discovered - 1]['entity_id']]);
            }
            throw $exception;
        }

        $at = gmdate('Y-m-d H:i:s');
        $changes = ['last_run' => $at];
        if ($catalogRead && $discovered === count($products)) {
            $changes += ['cursor_id' => 0, 'cycles' => $settings['cycles'] + 1];
        } elseif ($discovered > 0) {
            $changes['cursor_id'] = (int)$products[$discovered - 1]['entity_id'];
        }
        if ($scheduled) {
            $entry = compact('at', 'profile', 'checked', 'discovered', 'failed', 'stop');
            $entry['elapsed_ms'] = intdiv($this->nowNs() - $start, 1000000);
            $changes['last_scheduled'] = json_encode($entry + $warning, JSON_THROW_ON_ERROR);
        }
        // One progress write per batch. Never overwrite the independently writable pause flag.
        $this->store->configure($changes);
        $message = (string)__('Watches checked (%1). Catalog products visited (%2).', $checked, $discovered);
        $message .= match ($stop) {
            'probe_failures' => ' ' . __('Stopped after three consecutive failed checks. Review the observations.'),
            'time_limit' => ' ' . __('The time budget was reached. Remaining work is deferred.'),
            'item_limit' => ' ' . __('The item limit was reached. Remaining work is deferred.'),
            default => '',
        };
        if ($warning) {
            $message .= ' ' . __(
                'Skipped %1 watches with unreadable history. Review watch #%2.',
                $skipped,
                $warning['history_watch_id']
            );
        }
        return compact('checked', 'discovered', 'message') + $warning;
    }

    /**
     * Clock for the elapsed work budget, independent of UTC updates.
     */
    protected function nowNs(): int
    {
        return hrtime(true);
    }

    /**
     * Visit one product. A skipped subscription is neither a failed nor a successful probe.
     *
     * @param array $product
     * @param string $website
     */
    private function visitProduct(array $product, string $website): ?bool
    {
        $sku = (string)$product['sku'];
        $qty = '1.0000';
        if ($this->store->find($sku, $website, $qty)) {
            return null;
        }
        $watch = compact('sku', 'website', 'qty') + ['automatic' => 1, 'state' => 'pending'];
        $sample = $this->sample($watch);
        if ($sample['codes']) {
            if ($this->store->count('', true) >= self::WATCH_LIMIT) {
                throw new InputException(__('Catalog limit reached. Review automatic watches to continue.'));
            }
            $this->store->record($watch, $sample);
        }
        return !in_array('probe_failed', $sample['codes'], true);
    }

    /**
     * Recheck one watch outside the catalog cursor.
     *
     * @param array $watch
     * @return bool Whether the recorded probe succeeded
     */
    private function check(array $watch): bool
    {
        $sample = $this->sample($watch);
        $this->store->record($watch, $sample);
        return !in_array('probe_failed', $sample['codes'], true);
    }

    /**
     * A failed probe must remain visible and must not resolve an existing incident.
     *
     * @param array $watch
     */
    private function sample(array $watch): array
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $report = $this->diagnose->execute(
                $watch['sku'],
                $watch['website'],
                $watch['qty'],
                $watch['store_code'] ?? '',
                $watch['group_id'] ?? '',
                false
            );
            return $this->observation->capture($report['websites'][0], (bool)$watch['automatic'], $now);
        } catch (\Exception) {
            return $this->observation->failure($now);
        }
    }

    /**
     * Read the stop flag between scheduled items without blocking manual runs while paused.
     *
     * @param bool $scheduled
     * @param int $deadline
     */
    private function canContinue(bool $scheduled, int $deadline): bool
    {
        return $this->nowNs() < $deadline
            && (!$scheduled || ($this->store->isEnabled() && $this->nowNs() < $deadline));
    }

    /**
     * Accept only exact storefront codes, including inactive catalog configuration detection.
     *
     * @param string $website
     */
    private function websiteId(string $website): int
    {
        $site = $this->stores->getWebsites(false, true)[$website] ?? null;
        if (!$site) {
            throw new InputException(__('Select a storefront website to monitor.'));
        }
        return (int)$site->getId();
    }

    /**
     * Reject nested payloads before lookup or persistence.
     *
     * @param array $input
     * @param string $name
     */
    private function field(array $input, string $name): string
    {
        if (!is_string($input[$name] ?? null)) {
            throw new InputException(__('A required monitor field is missing or invalid.'));
        }
        return $input[$name];
    }
}
