<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml;

use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Customer\Source\Group;
use Magento\Store\Model\StoreManagerInterface;

class ScopeOptions
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param Group $groups
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Group $groups
    ) {
    }

    /**
     * Show only active store views with their parent website code.
     */
    public function storeOptions(): array
    {
        $options = [];
        foreach ($this->storeManager->getStores() as $store) {
            if ($store->getIsActive()) {
                $website = $this->storeManager->getWebsite((int)$store->getWebsiteId());
                $options[$store->getCode()] = $website->getCode() . ' / ' . $store->getName();
            }
        }
        return $options;
    }

    /**
     * The all-groups configuration sentinel is not a shopper group.
     */
    public function groupOptions(): array
    {
        $options = [];
        foreach ($this->groups->toOptionArray() as $option) {
            if ((int)$option['value'] !== GroupInterface::CUST_GROUP_ALL) {
                $options[$option['value']] = $option['label'];
            }
        }
        return $options;
    }
}
