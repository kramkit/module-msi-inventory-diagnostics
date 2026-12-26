<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Product\Components;
use KramKit\MsiInventoryDiagnostics\Model\Product\ConfigurableOptions;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\EntityMetadata;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProductComponentsTest extends TestCase
{
    private ResourceConnection $resource;
    private AdapterInterface&MockObject $connection;
    private MetadataPool $metadata;
    private StoreManagerInterface&MockObject $stores;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->resource = $this->createStub(ResourceConnection::class);
        $this->resource->method('getConnection')->willReturn($this->connection);
        $this->resource->method('getTableName')->willReturnArgument(0);
        $entityMetadata = $this->createStub(EntityMetadata::class);
        $entityMetadata->method('getLinkField')->willReturn('row_id');
        $this->metadata = $this->createStub(MetadataPool::class);
        $this->metadata->method('getMetadata')->willReturnMap([[ProductInterface::class, $entityMetadata]]);
        $this->stores = $this->createMock(StoreManagerInterface::class);
    }

    public function testConfigurableReadsUsedOptionsAndPreservesExactLabels(): void
    {
        $links = $this->select();
        $links->expects(self::once())->method('where')->with('parent_id = ?', 201)->willReturnSelf();
        $links->expects(self::once())->method('limit')->with(101)->willReturnSelf();
        $attributes = $this->select();
        $attributes->expects(self::once())->method('where')->with('super.product_id = ?', 201)->willReturnSelf();
        $optionLabels = $this->select();
        $optionLabels->expects(self::exactly(2))->method('where')->willReturnCallback(
            static function (string $clause, ?array $ids = null) use ($optionLabels): Select {
                if ($clause === 'default_value.option_id IN (?)') {
                    self::assertSame([12 => 12, 24 => 24], $ids);
                }
                return $optionLabels;
            }
        );
        $this->connection->expects(self::exactly(3))->method('select')->willReturn($links, $attributes, $optionLabels);
        $this->connection->expects(self::once())->method('fetchAll')->with($links)->willReturn([['product_id' => 8]]);
        $this->connection->expects(self::once())->method('fetchAssoc')->with($attributes)->willReturn([
            'color' => ['attribute_code' => 'color', 'source_model' => null, 'attribute_label' => 'Couleur'],
            'size' => ['attribute_code' => 'size', 'source_model' => null, 'attribute_label' => 'Taille'],
        ]);
        $this->connection->expects(self::once())->method('fetchPairs')->with($optionLabels)->willReturn([
            12 => 'Bleu ciel', 24 => 'Étroite',
        ]);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(4);
        $this->stores->expects(self::once())->method('getStore')->with('french')->willReturn($store);
        $child = $this->product(['sku' => 'Café-商品', 'name' => 'Veste', 'color' => '12', 'size' => '24']);
        $children = $this->childCollection(4, [8 => $child], [8]);
        $children->method('addAttributeToSelect')->willReturnSelf();

        self::assertSame([
            'type' => 'configurable',
            'items' => [['sku' => 'Café-商品', 'name' => 'Veste', 'options' => 'Couleur: Bleu ciel, Taille: Étroite',
                'group' => '']],
            'truncated' => false,
        ], $this->service('configurable', $children)->execute('PARENT', 'french'));
    }

    public function testBundleKeepsSelectionTitlesForRepeatedSku(): void
    {
        $select = $this->select();
        $select->expects(self::once())->method('where')->with('bundle_option.parent_id = ?', 201)->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(101)->willReturnSelf();
        $this->connection->expects(self::once())->method('select')->willReturn($select);
        $this->connection->expects(self::once())->method('fetchAll')->willReturn([
            ['product_id' => '8', 'option_title' => 'Primary'],
            ['product_id' => '8', 'option_title' => 'Spare'],
        ]);
        $this->stores->expects(self::never())->method('getStore');
        $children = $this->childCollection(0, [8 => $this->product(['sku' => 'SKU-8', 'name' => 'Battery'])], ['8']);
        $children->method('addAttributeToSelect')->with('name')->willReturnSelf();

        self::assertSame([
            'type' => 'bundle',
            'items' => [
                ['sku' => 'SKU-8', 'name' => 'Battery', 'options' => '', 'group' => 'Primary'],
                ['sku' => 'SKU-8', 'name' => 'Battery', 'options' => '', 'group' => 'Spare'],
            ],
            'truncated' => false,
        ], $this->service('bundle', $children)->execute('PARENT'));
    }

    public function testGroupedLoadsOnlyFirstHundredSelections(): void
    {
        $select = $this->select();
        $select->expects(self::once())->method('limit')->with(101)->willReturnSelf();
        $select->expects(self::exactly(2))->method('where')->willReturnCallback(
            static function (string $clause, int $value) use ($select): Select {
                self::assertSame(['product_id = ?' => 201, 'link_type_id = ?' => 3][$clause], $value);
                return $select;
            }
        );
        $this->connection->expects(self::once())->method('select')->willReturn($select);
        $this->connection->expects(self::once())->method('fetchAll')->willReturn(array_map(
            static fn (int $id): array => ['product_id' => $id],
            range(1, 101)
        ));
        $this->stores->expects(self::never())->method('getStore');
        $products = [];
        for ($id = 1; $id <= 100; $id++) {
            $products[$id] = $this->product(['sku' => 'SKU-' . $id, 'name' => 'Child ' . $id]);
        }
        $children = $this->childCollection(0, $products, range(1, 100));
        $children->method('addAttributeToSelect')->with('name')->willReturnSelf();

        $result = $this->service('grouped', $children)->execute('PARENT');

        self::assertSame('grouped', $result['type']);
        self::assertTrue($result['truncated']);
        self::assertCount(100, $result['items']);
        self::assertSame('SKU-1', $result['items'][0]['sku']);
        self::assertSame('SKU-100', $result['items'][99]['sku']);
    }

    public function testNonCompositeSkipsRelationsAndStoreLookup(): void
    {
        $this->connection->expects(self::never())->method('select');
        $this->stores->expects(self::never())->method('getStore');

        self::assertSame(
            ['type' => 'simple', 'items' => [], 'truncated' => false],
            $this->service('simple')->execute('PARENT', 'french')
        );
    }

    private function service(string $type, ?Collection $children = null): Components
    {
        $parent = $this->createMock(Collection::class);
        $parent->expects(self::once())->method('setStoreId')->with(0)->willReturnSelf();
        $parent->expects(self::once())->method('addAttributeToFilter')->with('sku', ['eq' => 'PARENT'])
            ->willReturnSelf();
        $parent->expects(self::once())->method('setPageSize')->with(1)->willReturnSelf();
        $parent->expects(self::once())->method('getFirstItem')->willReturn($this->product([
            'type_id' => $type, 'entity_id' => 101, 'row_id' => 201,
        ]));
        $factory = $this->createMock(CollectionFactory::class);
        if ($children === null) {
            $factory->expects(self::once())->method('create')->willReturn($parent);
        } else {
            $factory->expects(self::exactly(2))->method('create')->willReturn($parent, $children);
        }

        return new Components(
            $factory,
            $this->resource,
            $this->metadata,
            $this->stores,
            new ConfigurableOptions($this->resource)
        );
    }

    private function childCollection(int $storeId, array $products, array $ids): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with($storeId)->willReturnSelf();
        $collection->expects(self::once())->method('addIdFilter')->with($ids)->willReturnSelf();
        $collection->method('getItems')->willReturn($products);
        return $collection;
    }

    private function select(): Select&MockObject
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'join', 'joinLeft', 'columns', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        return $select;
    }

    private function product(array $data): Product
    {
        return (new ReflectionClass(Product::class))->newInstanceWithoutConstructor()->setData($data);
    }
}
