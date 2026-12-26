<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Health;

use DateTimeImmutable;
use Magento\Cron\Model\Schedule;
use Magento\Framework\App\ResourceConnection;
use Throwable;

class CronHealth
{
    private const FRESH_MINUTES = 15;
    private const DB_DATETIME = 'Y-m-d H:i:s';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Inspect the latest finished or missed run of a Magento cron job.
     *
     * @param string $jobCode
     * @param string $label
     * @param DateTimeImmutable $now
     * @param string $group
     * @return array{code: string, label: string, status: string, evidence: string, action: string}
     */
    public function execute(
        string $jobCode,
        string $label,
        DateTimeImmutable $now,
        string $group = 'index'
    ): array {
        $check = ['code' => 'cron.' . $jobCode, 'label' => $label];
        try {
            $row = $this->getLatestRun($jobCode, $now);
        } catch (Throwable) {
            return $check + [
                'status' => 'unknown',
                'evidence' => (string) __('The Magento cron history is unavailable.'),
                'action' => (string) __('Check the %1 cron group and its retained history.', $group),
            ];
        }
        if (!$row) {
            return $check + [
                'status' => 'unknown',
                'evidence' => (string) __('No finished or missed run appears in the retained cron history.'),
                'action' => (string) __('Check that Magento cron is scheduled for the %1 group.', $group),
            ];
        }

        $status = $row['status'];
        if ($status === Schedule::STATUS_ERROR || $status === Schedule::STATUS_MISSED) {
            return $check + [
                'status' => 'review',
                'evidence' => $status === Schedule::STATUS_ERROR
                    ? (string) __('The latest recorded run scheduled for %1 UTC failed.', $row['scheduled_at'])
                    : (string) __('The latest recorded run scheduled for %1 UTC was missed.', $row['scheduled_at']),
                'action' => (string) __('Check Magento cron logs for this job.'),
            ];
        }

        $finishedAt = $row['finished_at'];
        if (!$finishedAt || $finishedAt > $now->format(self::DB_DATETIME)) {
            return $check + [
                'status' => 'unknown',
                'evidence' => (string) __('The latest successful cron run has no usable completion time.'),
                'action' => (string) __('Check the recorded completion time and the server clock.'),
            ];
        }
        $cutoff = $now->modify('-' . self::FRESH_MINUTES . ' minutes')->format(self::DB_DATETIME);

        return $finishedAt >= $cutoff
            ? $check + [
                'status' => 'ok',
                'evidence' => (string) __('The latest recorded run completed successfully at %1 UTC.', $finishedAt),
                'action' => '',
            ]
            : $check + [
                'status' => 'review',
                'evidence' => (string) __(
                    'The latest recorded success at %1 UTC is older than %2 minutes.',
                    $finishedAt,
                    self::FRESH_MINUTES
                ),
                'action' => (string) __('Check the frequency and logs of the %1 cron group.', $group),
            ];
    }

    /**
     * Select one completed or missed schedule entry without reading the job message.
     *
     * @param string $jobCode
     * @param DateTimeImmutable $now
     * @return array|false
     */
    private function getLatestRun(string $jobCode, DateTimeImmutable $now): array|false
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('cron_schedule'), ['scheduled_at', 'finished_at', 'status'])
            ->where('job_code = ?', $jobCode)
            ->where('status IN (?)', [Schedule::STATUS_SUCCESS, Schedule::STATUS_ERROR, Schedule::STATUS_MISSED])
            ->where('scheduled_at <= ?', $now->format(self::DB_DATETIME))
            ->order(['scheduled_at DESC', 'schedule_id DESC'])
            ->limit(1);

        return $connection->fetchRow($select);
    }
}
