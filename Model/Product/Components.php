<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Product;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\GroupedProduct\Model\ResourceModel\Product\Link;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Zend_Db_Expr;

class Components
{
    public const MAX_ITEMS = 100;

    /**
     * @param CollectionFactory $collections
     * @param ResourceConnection $resource
     * @param MetadataPool $metadata
     * @param StoreManagerInterface $stores
     * @param ConfigurableOptions $configurableOptions
     */
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly StoreManagerInterface $stores,
        private readonly ConfigurableOptions $configurableOptions
    ) {
    }

    /**
     * Return a bounded set of linked component selections in a deterministic order.
     *
     * @param string $sku
     * @param string $storeCode
     * @return array{type: string, items: list<array{sku: string, name: string, options: string, group: string}>,
     *     truncated: bool}
     */
    public function execute(string $sku, string $storeCode = ''): array
    {
        // A collection reads the active parent without the repository's composite extension loaders.
        $parent = $this->collections->create()
            ->setStoreId(Store::DEFAULT_STORE_ID)
            ->addAttributeToFilter('sku', ['eq' => $sku])
            ->setPageSize(1)
            ->getFirstItem();
        $result = ['type' => (string)$parent->getTypeId(), 'items' => [], 'truncated' => false];
        if (!in_array($result['type'], ['configurable', 'bundle', 'grouped'], true)) {
            return $result;
        }

        $storeId = $storeCode === '' ? Store::DEFAULT_STORE_ID : (int)$this->stores->getStore($storeCode)->getId();
        $linkField = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $parentId = (int)$parent->getData($linkField);
        $connection = $this->resource->getConnection();
        $select = match ($result['type']) {
            'configurable' => $connection->select()
                ->from($this->resource->getTableName('catalog_product_super_link'), ['product_id'])
                ->where('parent_id = ?', $parentId)
                ->order('link_id ASC'),
            'bundle' => $this->bundleSelections($parentId, $storeId),
            'grouped' => $connection->select()
                ->from($this->resource->getTableName('catalog_product_link'), ['product_id' => 'linked_product_id'])
                ->where('product_id = ?', $parentId)
                ->where('link_type_id = ?', Link::LINK_TYPE_GROUPED)
                ->order('link_id ASC'),
        };
        $links = $connection->fetchAll($select->limit(self::MAX_ITEMS + 1));
        if ($links === []) {
            return $result;
        }

        $result['truncated'] = count($links) > self::MAX_ITEMS;
        $links = array_slice($links, 0, self::MAX_ITEMS);
        $children = $this->collections->create()
            ->setStoreId($storeId)
            ->addIdFilter(array_unique(array_column($links, 'product_id')))
            ->addAttributeToSelect('name');
        $options = $result['type'] === 'configurable'
            ? $this->configurableOptions->read($parentId, $children, $storeId)
            : [];
        $products = $children->getItems();
        foreach ($links as $link) {
            $id = (int)$link['product_id'];
            if (isset($products[$id])) {
                $result['items'][] = [
                    'sku' => (string)$products[$id]->getData('sku'),
                    'name' => (string)$products[$id]->getName(),
                    'options' => $options[$id] ?? '',
                    'group' => (string)($link['option_title'] ?? ''),
                ];
            }
        }

        return $result;
    }

    /**
     * Preserve each selection, including a SKU used in more than one bundle option.
     *
     * @param int $parentId
     * @param int $storeId
     * @return Select
     */
    private function bundleSelections(int $parentId, int $storeId): Select
    {
        $connection = $this->resource->getConnection();
        $titles = $this->resource->getTableName('catalog_product_bundle_option_value');
        return $connection->select()
            ->from(['selection' => $this->resource->getTableName('catalog_product_bundle_selection')], ['product_id'])
            ->join(
                ['bundle_option' => $this->resource->getTableName('catalog_product_bundle_option')],
                'bundle_option.option_id = selection.option_id '
                . 'AND bundle_option.parent_id = selection.parent_product_id',
                []
            )
            ->joinLeft(
                ['default_title' => $titles],
                'default_title.option_id = bundle_option.option_id '
                . 'AND default_title.parent_product_id = bundle_option.parent_id AND default_title.store_id = 0',
                []
            )
            ->joinLeft(
                ['store_title' => $titles],
                'store_title.option_id = bundle_option.option_id '
                . 'AND store_title.parent_product_id = bundle_option.parent_id '
                . 'AND store_title.store_id = ' . $storeId,
                ['option_title' => new Zend_Db_Expr('COALESCE(store_title.title, default_title.title)')]
            )
            ->where('bundle_option.parent_id = ?', $parentId)
            ->order([
                'bundle_option.position ASC',
                'bundle_option.option_id ASC',
                'selection.position ASC',
                'selection.selection_id ASC',
            ]);
    }
}
