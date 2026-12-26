<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Product;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Website\Link;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;

class CatalogEvidence
{
    /**
     * @param CollectionFactory $collections
     * @param Link $websites
     */
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly Link $websites
    ) {
    }

    /**
     * Read the current product and website assignments without loading type-specific extension attributes.
     *
     * @param string $sku
     * @return array{id: int, sku: string, type: string, website_ids: list<int>}
     * @throws NoSuchEntityException
     */
    public function identify(string $sku): array
    {
        $product = $this->singleProduct(Store::DEFAULT_STORE_ID)
            ->addAttributeToFilter('sku', ['eq' => $sku])
            ->getFirstItem();
        $id = (int)$product->getId();
        if ($id < 1) {
            throw NoSuchEntityException::singleField('sku', $sku);
        }

        return [
            'id' => $id,
            'sku' => (string)$product->getData('sku'),
            'type' => (string)$product->getTypeId(),
            'website_ids' => array_map('intval', $this->websites->getWebsiteIdsByProductId($id)),
        ];
    }

    /**
     * Read the effective product status using Magento's store-scoped attribute join and fallback.
     *
     * @param int $productId
     * @param int $storeId
     * @return bool|null
     */
    public function enabled(int $productId, int $storeId): ?bool
    {
        $product = $this->singleProduct($storeId)
            ->addIdFilter($productId)
            ->addAttributeToSelect('status', 'left')
            ->getFirstItem();

        return match ($product->getData('status')) {
            Status::STATUS_ENABLED, (string)Status::STATUS_ENABLED => true,
            Status::STATUS_DISABLED, (string)Status::STATUS_DISABLED => false,
            default => null,
        };
    }

    /**
     * Resolve an existing product ID to its catalog SKU for the Admin report form.
     *
     * @param int $id
     * @return string
     * @throws NoSuchEntityException
     */
    public function skuById(int $id): string
    {
        $product = $this->singleProduct(Store::DEFAULT_STORE_ID)->addIdFilter($id)->getFirstItem();
        if (!$product->getId()) {
            throw NoSuchEntityException::singleField('id', $id);
        }

        return (string)$product->getData('sku');
    }

    /**
     * Limit each catalog lookup to one product in the requested scope.
     *
     * @param int $storeId
     * @return Collection
     */
    private function singleProduct(int $storeId): Collection
    {
        return $this->collections->create()->setStoreId($storeId)->setPageSize(1);
    }
}
