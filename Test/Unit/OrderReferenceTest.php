<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Order\ReservationReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderReferenceTest extends TestCase
{
    #[DataProvider('references')]
    public function testNativeReferencesRequireExactUnambiguousMatches(
        array|string|null $metadata,
        bool $unique,
        string $expected
    ): void {
        $reference = new ReservationReference();
        $raw = is_array($metadata) ? json_encode($metadata + [
            'object_type' => 'order',
            'event_type' => 'order_placed',
        ], JSON_THROW_ON_ERROR) : $metadata;

        self::assertSame($expected, $reference->classify($raw, 42, '000042', $unique)['reference']);
    }

    public static function references(): array
    {
        return [
            'legacy entity as string' => [['object_id' => '42'], true, 'entity'],
            'legacy entity as integer' => [['object_id' => 42], true, 'entity'],
            'both native identifiers' => [['object_id' => '42', 'object_increment_id' => '000042'], false, 'both'],
            'increment before entity assignment' => [['object_id' => '', 'object_increment_id' => '000042'],
                true, 'increment'],
            'duplicate increment across stores' => [['object_increment_id' => '000042'], false, 'unresolved'],
            'matching increment with other known store order' => [['object_id' => '43', 'object_increment_id' => '000042'],
                false, 'unrelated'],
            'matching unique increment and conflicting entity' => [['object_id' => '43', 'object_increment_id' => '000042'],
                true, 'unresolved'],
            'matching entity and different increment' => [['object_id' => '42', 'object_increment_id' => '00043'],
                true, 'unresolved'],
            'leading zeros are significant' => [['object_increment_id' => '42'], true, 'unrelated'],
            'metadata integer increment is invalid' => [['object_increment_id' => 42], true, 'unresolved'],
            'leading zeros in entity are invalid' => [['object_id' => '000042'], true, 'unresolved'],
            'non-order object' => [['object_type' => 'shipment', 'object_id' => 42], true, 'unrelated'],
            'malformed metadata' => ['{bad', true, 'unresolved'],
            'missing metadata' => [null, true, 'unresolved'],
        ];
    }

    public function testCustomMetadataIsNeverExposedAsAClassification(): void
    {
        $reference = new ReservationReference();
        $raw = '{"object_type":"order","object_id":42,"event_type":"merchant payload","extra":"private value"}';

        self::assertSame(['reference' => 'entity', 'event' => 'other'], $reference->classify($raw, 42, '000042', true));
    }
}
