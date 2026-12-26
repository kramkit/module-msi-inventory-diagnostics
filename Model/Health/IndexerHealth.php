<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Health;

use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Indexer\StateInterface as IndexerState;
use Magento\Framework\Mview\View\StateInterface as ViewState;
use Throwable;

class IndexerHealth
{
    /**
     * @param IndexerRegistry $indexerRegistry
     */
    public function __construct(private readonly IndexerRegistry $indexerRegistry)
    {
    }

    /**
     * Inspect Magento's indexer status and the related materialized view independently.
     *
     * @param string $indexerId
     * @param string $label
     * @return list<array{code: string, label: string, status: string, evidence: string, action: string}>
     */
    public function execute(string $indexerId, string $label): array
    {
        return [
            ['code' => 'indexer.' . $indexerId, 'label' => (string) __('%1 indexer', $label)]
                + $this->indexerStatus($indexerId),
            ['code' => 'changelog.' . $indexerId, 'label' => (string) __('%1 changelog', $label)]
                + $this->changelogStatus($indexerId),
        ];
    }

    /**
     * Read the current indexer state through Magento's indexer API.
     *
     * @param string $indexerId
     * @return array{status: string, evidence: string, action: string}
     */
    private function indexerStatus(string $indexerId): array
    {
        try {
            $status = $this->indexerRegistry->get($indexerId)->getStatus();
        } catch (Throwable) {
            $status = null;
        }

        return match ($status) {
            IndexerState::STATUS_VALID => [
                'status' => 'ok',
                'evidence' => (string) __('Magento reports that the index is valid.'),
                'action' => '',
            ],
            IndexerState::STATUS_INVALID => [
                'status' => 'review',
                'evidence' => (string) __('Magento reports that the index is invalid.'),
                'action' => (string) __('Check index cron and review the indexer history before reindexing.'),
            ],
            IndexerState::STATUS_WORKING => [
                'status' => 'review',
                'evidence' => (string) __('Magento reports that indexing is in progress.'),
                'action' => (string) __('Recheck after indexing finishes.'),
            ],
            IndexerState::STATUS_SUSPENDED => [
                'status' => 'review',
                'evidence' => (string) __('Magento reports that the indexer is suspended.'),
                'action' => (string) __('Check the maintenance schedule and indexer configuration.'),
            ],
            default => [
                'status' => 'unknown',
                'evidence' => (string) __('The current indexer state is unavailable.'),
                'action' => (string) __('Verify that the indexer is enabled and its state can be read.'),
            ],
        };
    }

    /**
     * Compare the consumed and latest changelog versions in scheduled mode.
     *
     * @param string $indexerId
     * @return array{status: string, evidence: string, action: string}
     */
    private function changelogStatus(string $indexerId): array
    {
        $unavailable = [
            'status' => 'unknown',
            'evidence' => (string) __('The indexer mode or scheduled changelog is unavailable.'),
            'action' => (string) __('Verify the indexer mode and its changelog in Magento.'),
        ];
        try {
            $view = $this->indexerRegistry->get($indexerId)->getView();
            $state = $view->getState();
            if ($state->getMode() === ViewState::MODE_DISABLED) {
                return [
                    'status' => 'ok',
                    'evidence' => (string) __('The indexer runs on save. The scheduled changelog does not apply.'),
                    'action' => '',
                ];
            }
            if ($state->getMode() === ViewState::MODE_ENABLED) {
                return $this->scheduledStatus(
                    $state->getStatus(),
                    (int) $state->getVersionId(),
                    (int) $view->getChangelog()->getVersion()
                );
            }
        } catch (Throwable) {
            return $unavailable;
        }

        return $unavailable;
    }

    /**
     * Interpret the materialized view checkpoint without counting changelog rows.
     *
     * @param string|null $status
     * @param int $consumedVersion
     * @param int $latestVersion
     * @return array{status: string, evidence: string, action: string}
     */
    private function scheduledStatus(?string $status, int $consumedVersion, int $latestVersion): array
    {
        $versions = (string) __(
            'Scheduled mode. Last applied changelog version %1, latest available version %2.',
            $consumedVersion,
            $latestVersion
        );
        if ($status === ViewState::STATUS_SUSPENDED) {
            return [
                'status' => 'review',
                'evidence' => $versions . ' ' . __('Magento reports that the materialized view is suspended.'),
                'action' => (string) __('Check the maintenance schedule and scheduled indexing configuration.'),
            ];
        }
        if ($latestVersion > $consumedVersion || $status === ViewState::STATUS_WORKING) {
            return [
                'status' => 'review',
                'evidence' => $versions . ' ' . ($latestVersion > $consumedVersion
                    ? __('Newer changelog entries await processing.')
                    : __('Magento reports that the materialized view is updating.')),
                'action' => (string) __('Recheck after the next index cron run and investigate persistent delays.'),
            ];
        }
        if ($status !== ViewState::STATUS_IDLE) {
            return [
                'status' => 'unknown',
                'evidence' => $versions . ' ' . __('The materialized view status is unavailable.'),
                'action' => (string) __('Inspect the scheduled indexer status in Magento.'),
            ];
        }

        return [
            'status' => 'ok',
            'evidence' => $versions . ' ' . __('No newer changelog version was observed.'),
            'action' => '',
        ];
    }
}
