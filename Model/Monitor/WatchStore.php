<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\InputException;

/**
 * Own only diagnostic settings and redacted watch records. Never write catalog or order tables.
 */
class WatchStore
{
    private const WATCH = 'kramkit_msi_watch';
    private const SCHEDULE = 'kramkit_msi_schedule';
    private const PAGE_SIZE = 25;
    private const MAX_DUE_PAGE_SIZE = 101;
    private const MAX_DUE_ROWS = 1000;
    private const STATES = ['pending', 'clear', 'verifying', 'open', 'acknowledged', 'recovering', 'resolved'];

    /** @var HistoryReader */
    private readonly HistoryReader $historyReader;

    /** @var int */
    private int $skippedHistoryCount = 0;

    /** @var int|null */
    private ?int $firstSkippedHistoryId = null;

    /**
     * @param ResourceConnection $resource
     * @param Observation $observation
     * @param Workload $workload
     * @param HistoryReader|null $historyReader
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Observation $observation,
        private readonly Workload $workload,
        ?HistoryReader $historyReader = null
    ) {
        $this->historyReader = $historyReader ?? new HistoryReader();
    }

    /**
     * Read the singleton without creating state on the first page view.
     */
    public function settings(): array
    {
        $row = $this->connection()->fetchRow(
            $this->connection()->select()->from($this->resource->getTableName(self::SCHEDULE))->where('id = 1')
        ) ?: [];
        return [
            'enabled' => (bool)($row['enabled'] ?? false),
            'profile' => isset(Workload::PROFILES[$row['profile'] ?? '']) ? $row['profile'] : Workload::DEFAULT_PROFILE,
            'last_scheduled' => $this->workload->lastScheduled($row['last_scheduled'] ?? null),
            'catalog' => (string)($row['catalog'] ?? ''),
            'catalog_limit' => min(500, max(1, (int)($row['catalog_limit'] ?? 10))),
            'cursor' => (int)($row['cursor_id'] ?? 0),
            'cycles' => (int)($row['cycles'] ?? 0),
            'last_run' => $row['last_run'] ?? null,
        ];
    }

    /**
     * Poll only the live stop flag between scheduled probes.
     */
    public function isEnabled(): bool
    {
        $db = $this->connection();
        $query = $db->select()->from($this->resource->getTableName(self::SCHEDULE), ['enabled'])->where('id = 1');
        return (bool)$db->fetchOne($query);
    }

    /**
     * Update only the supplied settings so a stop request survives concurrent progress saves.
     *
     * @param array $changes
     */
    public function configure(array $changes): void
    {
        $this->connection()->insertOnDuplicate(
            $this->resource->getTableName(self::SCHEDULE),
            ['id' => 1] + $changes + ['profile' => Workload::DEFAULT_PROFILE],
            array_keys($changes)
        );
    }

    /**
     * Counts are independent of pagination and the dashboard state filter.
     *
     * @param string $state
     * @param bool|null $auto
     */
    public function count(string $state = '', ?bool $auto = null): int
    {
        $select = $this->connection()->select()->from($this->table(), ['COUNT(*)']);
        if ($state !== '') {
            $select->where('state = ?', $state);
        }
        if ($auto !== null) {
            $select->where('automatic = ?', (int)$auto);
        }
        return (int)$this->connection()->fetchOne($select);
    }

    /**
     * The state index can stop at the first unacknowledged incident.
     */
    public function hasOpenAlert(): bool
    {
        $db = $this->connection();
        $query = $db->select()->from($this->table(), ['id'])->where('state = ?', 'open')->limit(1);
        return (bool)$db->fetchOne($query);
    }

    /**
     * Prioritize unacknowledged incidents, then fresh observations.
     *
     * @param string $filter
     * @param int $page
     * @param int $maxAge
     * @param int|null $watchId
     */
    public function dashboard(
        string $filter,
        int $page,
        int $maxAge = Monitor::DEFAULT_MAX_AGE_MINUTES,
        ?int $watchId = null
    ): array {
        if ($watchId !== null && ($watchId < 1 || $watchId > 4294967295 || $filter !== '')) {
            throw new InputException(__('Choose one watch ID or a state filter.'));
        }
        if ($filter !== '' && !in_array($filter, self::STATES, true)) {
            throw new InputException(__('Choose a valid monitor state.'));
        }
        $now = time();
        $cutoff = gmdate('Y-m-d H:i:s', $now - $maxAge * 60);
        $freshness = $this->freshness($maxAge, $now, $cutoff);
        $tracked = $freshness['fresh'] + $freshness['stale'] + $freshness['never_checked'];
        $total = $filter === '' ? $tracked : $this->count($filter);
        $pages = $watchId === null ? max(1, (int)ceil($total / self::PAGE_SIZE)) : 1;
        $page = min($pages, max(1, $page));
        $select = $this->connection()->select()->from($this->table());
        if ($watchId !== null) {
            $select->where('id = ?', $watchId);
        } elseif ($filter !== '') {
            $select->where('state = ?', $filter);
        }
        $select->order(new \Zend_Db_Expr("CASE state WHEN 'open' THEN 0 WHEN 'verifying' THEN 1 ELSE 2 END"))
            ->order('checked_at DESC')->order('id DESC')->limitPage($page, self::PAGE_SIZE);
        $items = [];
        foreach ($this->connection()->fetchAll($select) as $row) {
            $unavailable = [];
            try {
                $history = $this->historyReader->read($row);
            } catch (UnreadableHistory) {
                $history = [];
                $unavailable['history_unavailable'] = true;
            }
            $last = isset($history['last']) ? $history['last'] + ['status' => null] : null;
            $timeline = array_map(
                static fn (array $event): array => $event + ['salable_qty' => null],
                $history['timeline'] ?? []
            );
            $items[] = [
                'id' => (int)$row['id'],
                'sku' => $row['sku'],
                'website' => $row['website'],
                'qty' => $row['qty'],
                'store' => $row['store_code'],
                'customer_group_id' => $row['group_id'] === '' ? null : (int)$row['group_id'],
                'timeline' => $timeline,
                'auto' => (bool)$row['automatic'],
                'state' => $row['state'],
                'checked_at' => $row['checked_at'],
                'freshness' => match (true) {
                    $row['checked_at'] === null => 'never_checked',
                    $row['checked_at'] < $cutoff => 'stale',
                    default => 'fresh',
                },
                'opened_at' => $row['opened_at'],
                'last' => $last,
                'before' => $history['before'] ?? null,
                'changes' => $this->observation->changes($history['before'] ?? null, $history['last'] ?? []),
            ] + $unavailable + ($watchId === null ? [] : [
                'source_history' => $this->observation->sourceHistory($history, gmdate('Y-m-d H:i:s', $now)),
            ]);
        }
        return $this->settings() + [
            'total' => $watchId === null ? $total : count($items),
            'tracked' => $tracked,
            'open' => $this->count('open'),
            'page' => $page, 'pages' => $pages, 'items' => $items, 'freshness' => $freshness,
        ];
    }

    /**
     * Measure freshness across all tracked watches with the same cutoff as the visible page.
     *
     * @param int $maxAge
     * @param int $now
     * @param string $cutoff
     */
    private function freshness(int $maxAge, int $now, string $cutoff): array
    {
        $db = $this->connection();
        $row = $db->fetchRow($db->select()->from($this->table(), [
            'tracked' => new \Zend_Db_Expr('COUNT(*)'),
            'checked' => new \Zend_Db_Expr('COUNT(checked_at)'),
            'stale' => new \Zend_Db_Expr($db->quoteInto('SUM(checked_at < ?)', $cutoff)),
            'oldest' => new \Zend_Db_Expr('MIN(checked_at)'),
        ]));
        $oldest = $row['oldest'];
        $checked = (int)$row['checked'];
        $stale = (int)$row['stale'];
        return [
            'max_age_minutes' => $maxAge,
            'fresh' => $checked - $stale,
            'stale' => $stale,
            'never_checked' => (int)$row['tracked'] - $checked,
            'oldest_checked_at' => $oldest,
            'oldest_age_seconds' => $oldest === null ? null : max(0, $now - strtotime($oldest . ' UTC')),
        ];
    }

    /**
     * Locate a canonical SKU and scope using the unique watch key.
     *
     * @param string $sku
     * @param string $website
     * @param string $quantity
     * @param string $store
     * @param string $group
     */
    public function find(
        string $sku,
        string $website,
        string $quantity,
        string $store = '',
        string $group = ''
    ): ?array {
        $select = $this->connection()->select()->from($this->table())
            ->where('sku = ?', $sku)->where('website = ?', $website)->where('qty = ?', $quantity)
            ->where('store_code = ?', $store)->where('group_id = ?', $group);
        return $this->connection()->fetchRow($select) ?: null;
    }

    /**
     * Choose least recently inspected rows for fair scheduling across manual and automatic watches.
     *
     * @param int $limit
     * @param string $before
     */
    public function due(int $limit, string $before): array
    {
        $this->skippedHistoryCount = 0;
        $this->firstSkippedHistoryId = null;
        $watches = [];
        $cursor = null;
        $scanned = 0;
        $size = min($limit, self::MAX_DUE_PAGE_SIZE);
        while ($size > 0) {
            $page = $this->duePage($size, $before, $cursor);
            foreach ($page as $watch) {
                try {
                    $this->assertReadableHistory($watch);
                } catch (UnreadableHistory) {
                    ++$this->skippedHistoryCount;
                    $this->firstSkippedHistoryId ??= isset($watch['id']) ? (int)$watch['id'] : null;
                    continue;
                }
                $watches[] = $watch;
                if (count($watches) === $limit) {
                    return $watches;
                }
            }
            if (count($page) < $size) {
                break;
            }
            $cursor = $page[$size - 1];
            $scanned += $size;
            $size = min(max(self::PAGE_SIZE, $size), self::MAX_DUE_ROWS - $scanned);
        }
        return $watches;
    }

    /**
     * Report damaged rows visited during the most recent due selection.
     */
    public function skippedHistoryCount(): int
    {
        return $this->skippedHistoryCount;
    }

    /**
     * Locate the first damaged watch seen during the most recent due selection.
     */
    public function firstSkippedHistoryId(): ?int
    {
        return $this->firstSkippedHistoryId;
    }

    /**
     * Continue the chronological scan past rows whose history could not be read.
     *
     * @param int $size
     * @param string $before
     * @param array|null $cursor
     */
    private function duePage(int $size, string $before, ?array $cursor): array
    {
        $db = $this->connection();
        $select = $db->select()->from($this->table())->where('checked_at IS NULL OR checked_at < ?', $before);
        if ($cursor !== null && $cursor['checked_at'] === null) {
            $select->where('(checked_at IS NULL AND id > ?) OR checked_at IS NOT NULL', (int)$cursor['id']);
        } elseif ($cursor !== null) {
            $id = $db->quoteInto('id > ?', (int)$cursor['id']);
            $select->where('checked_at > ? OR (checked_at = ? AND ' . $id . ')', $cursor['checked_at']);
        }
        $select->order('checked_at ASC')->order('id ASC')->limit($size);
        return $db->fetchAll($select);
    }

    /**
     * Read a bounded keyset page of assigned, source-managed product types.
     *
     * @param int $websiteId
     * @param int $cursor
     * @param int $limit
     */
    public function catalog(int $websiteId, int $cursor, int $limit): array
    {
        $select = $this->connection()->select()
            ->from(['p' => $this->resource->getTableName('catalog_product_entity')], ['entity_id', 'sku'])
            ->joinInner(
                ['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = p.entity_id',
                []
            )->where('w.website_id = ?', $websiteId)
            ->where('p.entity_id > ?', $cursor)
            ->where('p.type_id IN (?)', ['simple', 'virtual', 'downloadable'])
            ->order('p.entity_id ASC')->limit($limit);
        return $this->connection()->fetchAll($select);
    }

    /**
     * Resolve an existing watch for a single-record action.
     *
     * @param int $id
     */
    public function get(int $id): array
    {
        $select = $this->connection()->select()->from($this->table())->where('id = ?', $id);
        $row = $this->connection()->fetchRow($select);
        if (!$row) {
            throw new InputException(__('The selected watch no longer exists.'));
        }
        return $row;
    }

    /**
     * Verify a persisted snapshot before paying for a new probe or converting a watch.
     *
     * @param array $watch
     * @throws UnreadableHistory
     */
    public function assertReadableHistory(array $watch): void
    {
        $this->historyReader->read($watch);
    }

    /**
     * Save the sample, baseline and lifecycle in one atomic row mutation.
     *
     * @param array $watch
     * @param array $sample
     */
    public function record(array $watch, array $sample): int
    {
        $data = $this->observation->advance($watch, $this->historyReader->read($watch), $sample);
        if (isset($watch['id'])) {
            $this->update((int)$watch['id'], $data);
            return (int)$watch['id'];
        }
        $this->connection()->insert($this->table(), $data + $watch);
        return (int)$this->connection()->lastInsertId($this->table());
    }

    /**
     * Record acknowledgment together with its transition so a subsequent recheck preserves both.
     *
     * @param array $watch
     */
    public function acknowledge(array $watch): void
    {
        $history = $this->historyReader->read($watch);
        if (!isset($history['last'])) {
            throw new UnreadableHistory();
        }
        $history['ack'] = true;
        $history['timeline'] = $this->observation->timeline(
            $history,
            'acknowledged',
            gmdate('Y-m-d H:i:s'),
            $history['last'] + ['stock_id' => null, 'salable_qty' => null]
        );
        $this->update((int)$watch['id'], [
            'state' => 'acknowledged',
            'observations' => json_encode($history, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);
    }

    /**
     * Update an acknowledged alert or an existing subscription.
     *
     * @param int $id
     * @param array $data
     */
    public function update(int $id, array $data): void
    {
        $this->connection()->update($this->table(), $data, ['id = ?' => $id]);
    }

    /**
     * Remove only the selected diagnostic subscription and its two observations.
     *
     * @param int $id
     */
    public function remove(int $id): void
    {
        $this->connection()->delete($this->table(), ['id = ?' => $id]);
    }

    /**
     * Scheduled housekeeping also applies while checks are paused.
     */
    public function expire(): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $db = $this->connection();
        $settled = gmdate('Y-m-d H:i:s', time() - 86400);
        // Do not issue three write statements and take row locks on every idle cron tick.
        $expired = $db->select()->from($this->table(), ['id'])
            ->where('checked_at < ?', $cutoff)
            ->orWhere('automatic = 1 AND settled_at < ?', $settled)
            ->limit(1);
        if (!$db->fetchOne($expired)) {
            return;
        }
        $db->delete($this->table(), ['automatic = ?' => 1, 'checked_at < ?' => $cutoff]);
        $db->delete($this->table(), [
            'automatic = ?' => 1,
            'settled_at < ?' => $settled,
        ]);
        $db->update($this->table(), [
            'state' => 'pending', 'checked_at' => null, 'opened_at' => null, 'observations' => null,
        ], ['automatic = ?' => 0, 'checked_at < ?' => $cutoff]);
    }

    /**
     * Resolve the installation prefix once per statement.
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::WATCH);
    }

    /**
     * Use the default application connection.
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
