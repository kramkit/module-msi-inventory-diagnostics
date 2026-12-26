<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\InventorySalesApi\Api\Data\SalesEventInterface;

class ReservationReference
{
    private const NATIVE_EVENTS = [
        SalesEventInterface::EVENT_ORDER_PLACED,
        SalesEventInterface::EVENT_ORDER_CANCELED,
        SalesEventInterface::EVENT_ORDER_PLACE_FAILED,
        SalesEventInterface::EVENT_SHIPMENT_CREATED,
        SalesEventInterface::EVENT_CREDITMEMO_CREATED,
        SalesEventInterface::EVENT_INVOICE_CREATED,
        'manual_compensation',
    ];

    /**
     * Resolve the native order entity and increment fields without guessing across stores.
     *
     * @param string|null $raw
     * @param int $orderId
     * @param string $incrementId
     * @param bool $uniqueIncrement
     * @return array{reference: string, event: string}
     */
    public function classify(?string $raw, int $orderId, string $incrementId, bool $uniqueIncrement): array
    {
        $metadata = json_decode($raw ?? '', true, 8);
        if (!is_array($metadata) || !is_string($metadata['object_type'] ?? null)) {
            return ['reference' => 'unresolved', 'event' => 'other'];
        }
        if ($metadata['object_type'] !== SalesEventInterface::OBJECT_TYPE_ORDER) {
            return ['reference' => 'unrelated', 'event' => 'other'];
        }

        $entity = $metadata['object_id'] ?? '';
        $increment = $metadata['object_increment_id'] ?? '';
        $entityValid = (is_int($entity) || is_string($entity))
            && preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $entity)
            && (int) $entity <= 4294967295;
        if ((!$entityValid && $entity !== '') || !is_string($increment) || ($entity === '' && $increment === '')) {
            return ['reference' => 'unresolved', 'event' => 'other'];
        }

        $event = $metadata['event_type'] ?? null;
        $event = in_array($event, self::NATIVE_EVENTS, true) ? $event : 'other';
        if ($entityValid && (int) $entity === $orderId) {
            if ($increment === '') {
                return ['reference' => 'entity', 'event' => $event];
            }
            return ['reference' => $increment === $incrementId ? 'both' : 'unresolved', 'event' => $event];
        }
        if ($increment === $incrementId) {
            if ($entityValid) {
                return ['reference' => $uniqueIncrement ? 'unresolved' : 'unrelated', 'event' => $event];
            }
            return ['reference' => $uniqueIncrement ? 'increment' : 'unresolved', 'event' => $event];
        }
        return ['reference' => 'unrelated', 'event' => 'other'];
    }
}
