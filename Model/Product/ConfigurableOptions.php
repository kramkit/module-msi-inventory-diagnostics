<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Product;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Zend_Db_Expr;

class ConfigurableOptions
{
    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read labels only for attribute values used by the bounded child collection.
     *
     * @param int $parentId
     * @param Collection $children
     * @param int $storeId
     * @return array<int, string>
     */
    public function read(int $parentId, Collection $children, int $storeId): array
    {
        $attributes = $this->attributes($parentId, $storeId);
        if ($attributes === []) {
            return [];
        }

        $children->addAttributeToSelect(array_column($attributes, 'attribute_code'));
        $products = $children->getItems();
        $optionIds = [];
        $customLabels = [];
        foreach ($attributes as $attribute) {
            $code = $attribute['attribute_code'];
            if ($attribute['source_model'] && ltrim($attribute['source_model'], '\\') !== Table::class) {
                $attributeModel = clone $children->getAttribute($code);
                $attributeModel->setStoreId($storeId);
                $source = clone $attributeModel->getSource();
                $customLabels[$code] = array_column(
                    $source->setAttribute($attributeModel)->getAllOptions(false),
                    'label',
                    'value'
                );
                continue;
            }

            foreach ($products as $product) {
                $value = (int)$product->getData($code);
                if ($value > 0) {
                    $optionIds[$value] = $value;
                }
            }
        }

        $labels = $this->optionLabels($optionIds, $storeId);
        $result = [];
        foreach ($products as $id => $product) {
            $parts = [];
            foreach ($attributes as $attribute) {
                $code = $attribute['attribute_code'];
                $value = $product->getData($code);
                if (!is_int($value) && !is_string($value)) {
                    continue;
                }
                $label = ($customLabels[$code] ?? $labels)[$value] ?? null;
                if ($label !== null && $label !== '') {
                    $parts[] = (string)__('%1: %2', $attribute['attribute_label'], (string)$label);
                }
            }
            $result[$id] = implode(', ', $parts);
        }

        return $result;
    }

    /**
     * Read configurable display labels, honoring the per-product override and store fallback.
     *
     * @param int $parentId
     * @param int $storeId
     * @return array
     */
    private function attributes(int $parentId, int $storeId): array
    {
        $connection = $this->resource->getConnection();
        $superLabels = $this->resource->getTableName('catalog_product_super_attribute_label');
        $select = $connection->select()
            ->from(['super' => $this->resource->getTableName('catalog_product_super_attribute')], [])
            ->join(
                ['attribute' => $this->resource->getTableName('eav_attribute')],
                'attribute.attribute_id = super.attribute_id',
                ['attribute_code', 'source_model']
            )
            ->joinLeft(
                ['attribute_label' => $this->resource->getTableName('eav_attribute_label')],
                'attribute_label.attribute_id = attribute.attribute_id AND attribute_label.store_id = ' . $storeId,
                []
            )
            ->joinLeft(
                ['parent_label' => $superLabels],
                'parent_label.product_super_attribute_id = super.product_super_attribute_id '
                . 'AND parent_label.store_id = 0',
                []
            )
            ->joinLeft(
                ['store_label' => $superLabels],
                'store_label.product_super_attribute_id = super.product_super_attribute_id '
                . 'AND store_label.store_id = ' . $storeId,
                []
            )
            ->columns(['attribute_label' => new Zend_Db_Expr(
                'CASE WHEN COALESCE(store_label.use_default, parent_label.use_default, 1) = 1 '
                . 'THEN COALESCE(attribute_label.value, attribute.frontend_label, attribute.attribute_code) '
                . 'ELSE COALESCE(store_label.value, parent_label.value, attribute_label.value, '
                . 'attribute.frontend_label, attribute.attribute_code) END'
            )])
            ->where('super.product_id = ?', $parentId)
            ->order(['super.position ASC', 'super.product_super_attribute_id ASC']);

        return $connection->fetchAssoc($select);
    }

    /**
     * Read store-scoped EAV option text without loading the full attribute option list.
     *
     * @param array $optionIds
     * @param int $storeId
     * @return array
     */
    private function optionLabels(array $optionIds, int $storeId): array
    {
        if ($optionIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('eav_attribute_option_value');
        $select = $connection->select()
            ->from(['default_value' => $table], ['option_id'])
            ->joinLeft(
                ['store_value' => $table],
                'store_value.option_id = default_value.option_id AND store_value.store_id = ' . $storeId,
                ['label' => new Zend_Db_Expr('COALESCE(store_value.value, default_value.value)')]
            )
            ->where('default_value.store_id = 0')
            ->where('default_value.option_id IN (?)', $optionIds);

        return $connection->fetchPairs($select);
    }
}
