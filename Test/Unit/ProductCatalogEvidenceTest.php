<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Website\Link;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProductCatalogEvidenceTest extends TestCase
{
    public function testIdentifyReturnsCanonicalSkuAndWebsiteIds(): void
    {
        $collection = $this->collection(0, ['entity_id' => '42', 'sku' => 'Café-商品', 'type_id' => 'bundle']);
        $collection->expects(self::once())->method('addAttributeToFilter')->with('sku', ['eq' => 'café-商品'])
            ->willReturnSelf();
        $collection->expects(self::never())->method('addAttributeToSelect');
        $websites = $this->createMock(Link::class);
        $websites->expects(self::once())->method('getWebsiteIdsByProductId')->with(42)->willReturn(['2', '4']);

        self::assertSame([
            'id' => 42, 'sku' => 'Café-商品', 'type' => 'bundle', 'website_ids' => [2, 4],
        ], $this->catalog($collection, $websites)->identify('café-商品'));
    }

    public function testMissingSkuDoesNotQueryWebsiteLinks(): void
    {
        $collection = $this->collection(0, []);
        $collection->expects(self::once())->method('addAttributeToFilter')->with('sku', ['eq' => 'MISSING'])
            ->willReturnSelf();
        $websites = $this->createMock(Link::class);
        $websites->expects(self::never())->method('getWebsiteIdsByProductId');

        $this->expectException(NoSuchEntityException::class);
        $this->catalog($collection, $websites)->identify('MISSING');
    }

    #[DataProvider('statusValues')]
    public function testEnabledReadsStatusInRequestedStore(mixed $stored, ?bool $expected): void
    {
        $collection = $this->collection(4, ['entity_id' => 42, 'status' => $stored]);
        $collection->expects(self::once())->method('addIdFilter')->with(42)->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSelect')->with('status', 'left')->willReturnSelf();
        $websites = $this->createMock(Link::class);
        $websites->expects(self::never())->method('getWebsiteIdsByProductId');

        self::assertSame($expected, $this->catalog($collection, $websites)->enabled(42, 4));
    }

    public static function statusValues(): iterable
    {
        yield 'enabled' => ['1', true];
        yield 'disabled' => [2, false];
        yield 'absent' => [null, null];
        yield 'invalid' => ['3', null];
    }

    public function testSkuByIdOnlyReadsStaticProduct(): void
    {
        $collection = $this->collection(0, ['entity_id' => 42, 'sku' => 'TRAIL-42']);
        $collection->expects(self::once())->method('addIdFilter')->with(42)->willReturnSelf();
        $collection->expects(self::never())->method('addAttributeToSelect');
        $websites = $this->createMock(Link::class);
        $websites->expects(self::never())->method('getWebsiteIdsByProductId');

        self::assertSame('TRAIL-42', $this->catalog($collection, $websites)->skuById(42));
    }

    public function testMissingProductIdThrowsNoSuchEntity(): void
    {
        $collection = $this->collection(0, []);
        $collection->expects(self::once())->method('addIdFilter')->with(42)->willReturnSelf();
        $websites = $this->createMock(Link::class);
        $websites->expects(self::never())->method('getWebsiteIdsByProductId');

        $this->expectException(NoSuchEntityException::class);
        $this->catalog($collection, $websites)->skuById(42);
    }

    private function collection(int $storeId, array $data): Collection&MockObject
    {
        $product = (new ReflectionClass(Product::class))->newInstanceWithoutConstructor()->setData($data);
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with($storeId)->willReturnSelf();
        $collection->expects(self::once())->method('setPageSize')->with(1)->willReturnSelf();
        $collection->expects(self::once())->method('getFirstItem')->willReturn($product);

        return $collection;
    }

    private function catalog(Collection $collection, Link $websites): CatalogEvidence
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($collection);

        return new CatalogEvidence($factory, $websites);
    }
}
