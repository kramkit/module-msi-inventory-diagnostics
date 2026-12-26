<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Health;

use DateTimeImmutable;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use Magento\MysqlMq\Model\QueueManagement;
use Throwable;

class ReservationConsumerHealth
{
    private const NAME = 'inventory.reservations.updateSalabilityStatus';
    private const FRESH_MINUTES = 15;
    private const DB_DATETIME = 'Y-m-d H:i:s';

    /**
     * @param ConfigInterface $consumerConfig
     * @param ConnectionTypeResolver $connectionType
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly ConfigInterface $consumerConfig,
        private readonly ConnectionTypeResolver $connectionType,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Evaluate observed activity for the MSI reservation salability consumer.
     *
     * @param DateTimeImmutable $now
     * @return array{code: string, label: string, status: string, evidence: string, action: string}
     */
    public function execute(DateTimeImmutable $now): array
    {
        $check = [
            'code' => 'consumer.reservations_salability',
            'label' => (string) __('Reservation salability consumer'),
        ];
        try {
            $consumer = $this->consumerConfig->getConsumer(self::NAME);
            $connectionType = $this->connectionType->getConnectionType($consumer->getConnection());
            if ($connectionType === 'db') {
                return $check + $this->databaseEvidence($consumer->getQueue(), $now);
            }
        } catch (Throwable) {
            return $check + [
                'status' => 'unknown',
                'evidence' => (string) __('The consumer configuration or database queue evidence is unavailable.'),
                'action' => (string) __('Check the reservation salability consumer in your worker monitoring.'),
            ];
        }

        return $check + [
            'status' => 'unknown',
            'evidence' => (string) __('This queue transport requires external consumer monitoring.'),
            'action' => (string) __('Check the reservation salability consumer and queue in your messaging platform.'),
        ];
    }

    /**
     * Look for overdue work, recent errors, or a recent acknowledgment for the configured DB queue.
     *
     * @param string $queueName
     * @param DateTimeImmutable $now
     * @return array{status: string, evidence: string, action: string}
     */
    private function databaseEvidence(string $queueName, DateTimeImmutable $now): array
    {
        $connection = $this->resource->getConnection();
        $queue = $connection->select()
            ->from($this->resource->getTableName('queue'), 'id')
            ->where('name = ?', $queueName)
            ->limit(1);
        $queueId = (int) $connection->fetchOne($queue);
        $verifyWorker = (string) __('Check the reservation salability consumer in your worker monitoring.');
        if ($queueId <= 0) {
            return [
                'status' => 'unknown',
                'evidence' => (string) __('The configured reservation salability queue was absent from the database.'),
                'action' => $verifyWorker,
            ];
        }

        $cutoff = $now->modify('-' . self::FRESH_MINUTES . ' minutes')->format(self::DB_DATETIME);
        $events = $connection->select()
            ->from(['queue_status' => $this->resource->getTableName('queue_message_status')], 'updated_at')
            ->joinInner(
                ['message' => $this->resource->getTableName('queue_message')],
                'message.id = queue_status.message_id',
                []
            )
            ->where('queue_status.queue_id = ?', $queueId)
            ->where('message.topic_name = ?', self::NAME)
            ->where('queue_status.updated_at <= ?', $now->format(self::DB_DATETIME))
            ->order('queue_status.updated_at DESC')
            ->limit(1);

        $overdue = clone $events;
        $overdue->where('queue_status.status IN (?)', [
            QueueManagement::MESSAGE_STATUS_NEW,
            QueueManagement::MESSAGE_STATUS_IN_PROGRESS,
            QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED,
        ])->where('queue_status.updated_at < ?', $cutoff);
        if ($updatedAt = $connection->fetchOne($overdue)) {
            return [
                'status' => 'review',
                'evidence' => (string) __(
                    'At least one message awaits processing, completion or retry since %1 UTC.',
                    $updatedAt
                ),
                'action' => $verifyWorker,
            ];
        }

        $events->where('queue_status.updated_at >= ?', $cutoff);
        $errors = clone $events;
        $errors->where('queue_status.status = ?', QueueManagement::MESSAGE_STATUS_ERROR);
        if ($updatedAt = $connection->fetchOne($errors)) {
            return [
                'status' => 'review',
                'evidence' => (string) __(
                    'A reservation salability message entered an error state at %1 UTC.',
                    $updatedAt
                ),
                'action' => (string) __('Inspect the consumer logs and worker monitoring for failed messages.'),
            ];
        }

        $events->where('queue_status.status = ?', QueueManagement::MESSAGE_STATUS_COMPLETE);
        if ($updatedAt = $connection->fetchOne($events)) {
            return [
                'status' => 'ok',
                'evidence' => (string) __(
                    'The database queue recorded a message acknowledgment at %1 UTC.',
                    $updatedAt
                ),
                'action' => '',
            ];
        }

        return [
            'status' => 'unknown',
            'evidence' => (string) __('No acknowledgment, overdue message or recent queue error was observed.'),
            'action' => $verifyWorker,
        ];
    }
}
