<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Health;

use DateTimeImmutable;
use DateTimeZone;

class HealthReport
{
    /**
     * @param IndexerHealth $indexers
     * @param CronHealth $cron
     * @param ReservationConsumerHealth $consumer
     */
    public function __construct(
        private readonly IndexerHealth $indexers,
        private readonly CronHealth $cron,
        private readonly ReservationConsumerHealth $consumer
    ) {
    }

    /**
     * Collect installation-wide evidence using a shared UTC observation time.
     *
     * @return array{status: string, checks: list<array{code: string, label: string,
     *     status: string, evidence: string, action: string}>}
     */
    public function execute(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $checks = [
            ...$this->indexers->execute('inventory', (string) __('MSI inventory')),
            ...$this->indexers->execute('cataloginventory_stock', (string) __('Legacy stock')),
            $this->cron->execute('indexer_update_all_views', (string) __('Scheduled index updates'), $now),
            $this->cron->execute('indexer_reindex_all_invalid', (string) __('Invalid index recovery'), $now),
            $this->consumer->execute($now),
        ];
        $statuses = array_column($checks, 'status');

        return [
            'status' => match (true) {
                in_array('review', $statuses, true) => 'review',
                in_array('unknown', $statuses, true) => 'unknown',
                default => 'ok',
            },
            'checks' => $checks,
        ];
    }
}
