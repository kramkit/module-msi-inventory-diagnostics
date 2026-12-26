<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Watchlist;

use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Import
{
    public const ADMIN_ROWS = 50;
    public const CLI_ROWS = 500;
    public const ADMIN_BYTES = 1048576;
    public const ROW_STATUSES = ['new', 'existing', 'duplicate', 'invalid', 'automatic_conflict', 'error', 'created'];
    private const MANUAL_LIMIT = 500;
    private const LOCK = 'kramkit_msi_monitor';

    /**
     * @param CsvRows $reader
     * @param WatchRequest $requests
     * @param WatchStore $store
     * @param Diagnose $diagnose
     * @param Observation $observations
     * @param ResourceConnection $resource
     * @param LockManagerInterface $locks
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CsvRows $reader,
        private readonly WatchRequest $requests,
        private readonly WatchStore $store,
        private readonly Diagnose $diagnose,
        private readonly Observation $observations,
        private readonly ResourceConnection $resource,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Use the batch reader for submitted text through a bounded in-memory stream.
     *
     * @param string $csv
     * @param bool $apply
     * @param array|null $confirmedAdditions
     * @return array
     */
    public function fromText(string $csv, bool $apply = false, ?array $confirmedAdditions = null): array
    {
        if (strlen($csv) > self::ADMIN_BYTES) {
            return $this->result($apply, [], 'input_size_limit');
        }
        // The shared CSV reader accepts a stream. Keep Admin input in memory.
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            return $this->result($apply, [], 'input_read_failed');
        }
        try {
            if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
                return $this->result($apply, [], 'input_read_failed');
            }
            return $this->execute($stream, $apply, self::ADMIN_ROWS, $confirmedAdditions);
        } finally {
            fclose($stream);
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction
    }

    /**
     * Read bounded input before taking the shared monitor lock. Apply plans against current data while locked.
     *
     * @param resource $stream
     * @param bool $apply
     * @param int $limit
     * @param array|null $confirmedAdditions
     * @return array
     */
    public function execute(
        $stream,
        bool $apply = false,
        int $limit = self::CLI_ROWS,
        ?array $confirmedAdditions = null
    ): array {
        $limit = min(self::CLI_ROWS, $limit);
        $records = [];
        foreach ($this->reader->read($stream) as $line => $fields) {
            $records[$line] = $line > $limit + 1 ? 'row_limit' : $fields;
            if ($line > $limit + 1) {
                break;
            }
        }
        if (!$records) {
            return $this->result($apply, [], 'empty_input');
        }
        if (!$apply) {
            return $this->process($records, false, null);
        }
        if (!$this->locks->lock(self::LOCK, 0)) {
            return $this->result(true, [], 'monitor_busy');
        }
        try {
            return $this->process($records, true, $confirmedAdditions);
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Classify requests, enforce capacity, and save only when every row passes.
     *
     * @param array $records
     * @param bool $apply
     * @param array|null $confirmedAdditions
     * @return array
     */
    private function process(array $records, bool $apply, ?array $confirmedAdditions): array
    {
        $rows = $this->classify($records, $confirmedAdditions);
        $report = $this->result($apply, $rows);
        if ($report['status'] === 'blocked' || $report['status'] === 'error' || !$report['counts']['new']) {
            return $report;
        }
        if ($this->store->count('', false) + $report['counts']['new'] > self::MANUAL_LIMIT) {
            return $this->result($apply, $rows, 'watch_limit');
        }
        if (!$apply) {
            return $report;
        }

        $samples = $this->sample($rows);
        if ($report['counts']['new'] !== count($samples)) {
            return $this->result(true, $rows);
        }
        return $this->persist($rows, $samples);
    }

    /**
     * Classify each physical line using the canonical watch key and current monitor state.
     *
     * @param array $records
     * @param array|null $confirmedAdditions
     * @return array
     */
    private function classify(array $records, ?array $confirmedAdditions): array
    {
        $seen = [];
        $rows = [];
        foreach ($records as $line => $fields) {
            $row = ['line' => $line];
            if (is_string($fields)) {
                $status = $fields === 'input_read_failed' ? 'error' : 'invalid';
                $rows[] = $row + ['status' => $status, 'error' => $fields];
                continue;
            }
            try {
                $watch = $this->requests->resolve(...$fields);
                $row += $watch;
                $key = $this->requests->key($watch);
                if (isset($seen[$key])) {
                    $rows[] = $row + ['status' => 'duplicate', 'duplicate_of' => $seen[$key]];
                    continue;
                }
                $seen[$key] = $line;
                $existing = $this->store->find(...array_values($watch));
                $status = match (true) {
                    $existing === null => 'new',
                    (bool)$existing['automatic'] => 'automatic_conflict',
                    default => 'existing',
                };
                if ($status === 'new' && $confirmedAdditions !== null
                    && ($confirmedAdditions[$line] ?? null) !== $key
                ) {
                    $rows[] = $row + ['status' => 'invalid', 'error' => 'confirmation_changed'];
                    continue;
                }
                $rows[] = $row + ['status' => $status];
            } catch (InputException $exception) {
                $rows[] = $row + [
                    'status' => 'invalid',
                    'error' => 'invalid_diagnostic_input',
                    'message' => $exception->getMessage(),
                ];
            } catch (Throwable $exception) {
                $this->logger->error('Could not validate a watch list request.', ['exception' => $exception]);
                $rows[] = $row + ['status' => 'error', 'error' => 'validation_failed'];
            }
        }
        return $rows;
    }

    /**
     * Collect one first observation for each new watch before starting the insert transaction.
     *
     * @param array $rows
     * @return array
     */
    private function sample(array &$rows): array
    {
        $samples = [];
        foreach ($rows as $index => $row) {
            if ($row['status'] !== 'new') {
                continue;
            }

            try {
                $report = $this->diagnose->execute(
                    $row['sku'],
                    $row['website'],
                    $row['qty'],
                    $row['store'],
                    $row['group'],
                    false
                );
                $website = $report['websites'][0];
                if ($report['sku'] !== $row['sku'] || $website['website'] !== $row['website']
                    || $report['store'] !== $row['store'] || (string)$report['customer_group_id'] !== $row['group']
                    || in_array('quantity_unsupported', array_column($website['findings'], 'code'), true)
                ) {
                    throw new InputException(__('This SKU or scope changed. Review the current request.'));
                }
                $samples[$index] = $this->observations->capture($website, false, gmdate('Y-m-d H:i:s'));
            } catch (InputException $exception) {
                $rows[$index]['status'] = 'invalid';
                $rows[$index]['error'] = 'invalid_diagnostic_input';
                $rows[$index]['message'] = $exception->getMessage();
            } catch (Throwable $exception) {
                $this->logger->error('Could not check a new watch list request.', ['exception' => $exception]);
                $rows[$index]['status'] = 'error';
                $rows[$index]['error'] = 'diagnostic_failed';
            }
        }
        return $samples;
    }

    /**
     * Record only absent keys with no client-supplied IDs. Roll back every insert if any one fails.
     *
     * @param array $rows
     * @param array $samples
     * @return array
     */
    private function persist(array $rows, array $samples): array
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() !== 0) {
            return $this->result(true, $rows, 'transaction_active');
        }
        $db->beginTransaction();
        try {
            foreach ($samples as $index => $sample) {
                $row = $rows[$index];
                $this->store->record([
                    'sku' => $row['sku'],
                    'website' => $row['website'],
                    'qty' => $row['qty'],
                    'store_code' => $row['store'],
                    'group_id' => $row['group'],
                    'automatic' => 0,
                    'state' => 'pending',
                ], $sample);
            }
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            $this->logger->error('Could not save the watch list import.', ['exception' => $exception]);
            return $this->result(true, $rows, 'import_failed');
        }
        foreach (array_keys($samples) as $index) {
            $rows[$index]['status'] = 'created';
        }
        return $this->result(true, $rows);
    }

    /**
     * Build the same versioned report for both surfaces.
     *
     * @param bool $apply
     * @param array $rows
     * @param string|null $error
     * @return array
     */
    private function result(bool $apply, array $rows, ?string $error = null): array
    {
        $counts = array_fill_keys(self::ROW_STATUSES, 0);
        foreach ($rows as $row) {
            ++$counts[$row['status']];
        }
        $status = match (true) {
            $counts['error'] > 0, in_array($error, [
                'input_read_failed', 'monitor_busy', 'transaction_active', 'import_failed',
            ], true) => 'error',
            $counts['invalid'] > 0, $counts['automatic_conflict'] > 0, $error !== null => 'blocked',
            $counts['created'] > 0 => 'applied',
            $counts['new'] > 0 => 'ready',
            default => 'unchanged',
        };

        return [
            'schema_version' => 1,
            'mode' => $apply ? 'apply' : 'preview',
            'status' => $status,
            'error' => $error,
            'counts' => $counts,
            'rows' => $rows,
        ];
    }
}
