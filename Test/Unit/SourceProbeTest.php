<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\SourceProbe;
use KramKit\MsiInventoryDiagnostics\Model\SourceStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceProbeTest extends TestCase
{
    public function testOnlyEnabledInStockLinkedItemsContributeToSourceQuantity(): void
    {
        $status = $this->createMock(SourceStatus::class);
        $status->expects(self::once())->method('items')->with('SKU-1')->willReturn([
            $this->item('outside', '50.0000', '1', '1'),
            $this->item('active', '2.5000', '1', '1'),
            $this->item('disabled', '20.0000', '1', '0'),
            $this->item('out', '12.0000', '0', '1'),
            $this->item('empty', '0.0000', '1', '1'),
            $this->item('negative', '-0.2500', '1', '1'),
        ]);
        $status->expects(self::once())->method('linked')->with(7)->willReturn([
            'active' => true, 'missing' => true, 'disabled' => false, 'out' => true,
            'empty' => true, 'negative' => true,
        ]);

        $result = (new SourceProbe($status))->execute('SKU-1', 7);

        self::assertSame(2.25, $result['source_qty']);
        self::assertSame([], $result['unavailable']);
        self::assertSame(
            ['active', 'missing', 'disabled', 'out', 'empty', 'negative', 'outside'],
            array_column($result['sources'], 'code')
        );
        self::assertSame(
            ['code' => 'missing', 'linked' => true, 'enabled' => true, 'in_stock' => null, 'qty' => null],
            $result['sources'][1]
        );
        self::assertSame(false, $result['sources'][2]['enabled']);
        self::assertSame(false, $result['sources'][3]['in_stock']);
        self::assertSame(0.0, $result['sources'][4]['qty']);
        self::assertSame(-0.25, $result['sources'][5]['qty']);
        self::assertSame(
            ['code' => 'outside', 'linked' => false, 'enabled' => true, 'in_stock' => true, 'qty' => 50.0],
            $result['sources'][6]
        );
    }

    public function testUnlinkedSourcesKeepTheirExactCodesAndMissingSourceFlags(): void
    {
        $status = $this->createStub(SourceStatus::class);
        $status->method('linked')->willReturn([42 => true]);
        $status->method('items')->willReturn([
            $this->item('unresolved', '5.0000', '0', null),
            $this->item('42', '6.0000', '1', '1'),
            $this->item('other', '7.0000', '1', '1'),
            $this->item('042', '9.0000', '1', '0'),
        ]);

        $result = (new SourceProbe($status))->execute('SKU-1', 7);

        self::assertSame(6.0, $result['source_qty']);
        self::assertSame(['sources'], $result['unavailable']);
        self::assertSame([
            ['code' => '42', 'linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 6.0],
            ['code' => '042', 'linked' => false, 'enabled' => false, 'in_stock' => true, 'qty' => 9.0],
            ['code' => 'other', 'linked' => false, 'enabled' => true, 'in_stock' => true, 'qty' => 7.0],
            ['code' => 'unresolved', 'linked' => false, 'enabled' => null, 'in_stock' => false, 'qty' => 5.0],
        ], $result['sources']);
    }

    #[DataProvider('incompleteLinkedItems')]
    public function testIncompleteLinkedItemCannotProduceANumericTotal(
        ?bool $sourceEnabled,
        ?string $itemQty,
        ?string $itemStatus,
        array $unavailable
    ): void {
        $status = $this->createStub(SourceStatus::class);
        $status->method('linked')->willReturn([42 => $sourceEnabled, 'known' => true]);
        $status->method('items')->willReturn([
            $this->item('42', $itemQty, $itemStatus, $sourceEnabled === null ? null : '1'),
            $this->item('known', '10.0000', '1', '1'),
        ]);

        $result = (new SourceProbe($status))->execute('SKU-1', 7);

        self::assertNull($result['source_qty']);
        self::assertSame('42', $result['sources'][0]['code']);
        self::assertSame($sourceEnabled, $result['sources'][0]['enabled']);
        self::assertSame($itemQty === null ? null : (float)$itemQty, $result['sources'][0]['qty']);
        self::assertSame($itemStatus === null ? null : true, $result['sources'][0]['in_stock']);
        self::assertSame($unavailable, $result['unavailable']);
    }

    public static function incompleteLinkedItems(): iterable
    {
        yield 'missing source' => [null, '5.0000', '1', ['sources', 'source_qty']];
        yield 'missing quantity' => [true, null, '1', ['source_qty']];
        yield 'missing item status' => [true, '5.0000', null, ['source_qty']];
    }

    public function testOverflowingStockLinksProduceNoPartialEvidenceAndSkipTheItemRead(): void
    {
        $status = $this->createMock(SourceStatus::class);
        $status->expects(self::once())->method('linked')->with(7)->willThrowException(new \OverflowException());
        $status->expects(self::never())->method('items');

        $result = (new SourceProbe($status))->execute('SKU-1', 7);

        self::assertSame(
            ['sources' => [], 'source_qty' => null, 'unavailable' => ['sources', 'source_qty']],
            $result
        );
    }

    public function testOverflowingSkuItemsProduceNoPartialEvidenceEvenWithKnownLinks(): void
    {
        $status = $this->createStub(SourceStatus::class);
        $status->method('linked')->willReturn(['known' => true]);
        $status->method('items')->willThrowException(new \OverflowException());

        $result = (new SourceProbe($status))->execute('SKU-1', 7);

        self::assertSame(
            ['sources' => [], 'source_qty' => null, 'unavailable' => ['sources', 'source_qty']],
            $result
        );
    }

    private function item(string $code, ?string $qty, ?string $status, ?string $enabled): array
    {
        return ['source_code' => $code, 'quantity' => $qty, 'status' => $status, 'enabled' => $enabled];
    }
}
