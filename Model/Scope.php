<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryConfiguration\Model\GetLegacyStockItem;
use Magento\InventoryConfiguration\Model\LegacyStockItem\CacheStorage;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolve storefront and group selections without impersonating a shopper.
 */
class Scope
{
    /**
     * @param StoreManagerInterface $stores
     * @param GroupRepositoryInterface $groups
     * @param GetLegacyStockItem $legacy
     * @param CacheStorage $cache
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly GroupRepositoryInterface $groups,
        private readonly GetLegacyStockItem $legacy,
        private readonly CacheStorage $cache
    ) {
    }

    /**
     * Require an exact active store code and consistent website, or select website defaults.
     *
     * @param string $website
     * @param string $store
     * @return array{string, int|null}
     */
    public function resolve(string $website, string $store): array
    {
        if ($store === '') {
            return [$website, null];
        }
        $view = $this->stores->getStores(false, true)[$store] ?? null;
        if (!$view || !$view->getIsActive()) {
            throw new InputException(__('Select an active storefront store view.'));
        }
        $code = (string)$this->stores->getWebsite((int)$view->getWebsiteId())->getCode();
        if ($website !== '' && $website !== $code) {
            throw new InputException(__('The selected store view belongs to a different website.'));
        }
        return [$code, (int)$view->getId()];
    }

    /**
     * Group zero is the guest group. An empty selection leaves Magento's context in place.
     *
     * @param string $value
     */
    public function group(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $value)) {
            try {
                $group = $this->groups->getById((int)$value);
                if ((string)$group->getId() === $value) {
                    return (int)$value;
                }
            } catch (NoSuchEntityException) {
                throw new InputException(__('The selected customer group no longer exists.'));
            }
        }
        throw new InputException(__('Select a valid customer group ID.'));
    }

    /**
     * Bind group-specific minimum quantities only to the isolated request-local stock item.
     *
     * @param string $sku
     * @param int $groupId
     */
    public function applyGroup(string $sku, int $groupId): void
    {
        $item = $this->legacy->execute($sku);
        if ($this->cache->get($sku) !== $item || !method_exists($item, 'setCustomerGroupId')) {
            throw new InputException(__('The stock item does not support a customer group simulation.'));
        }
        $item->setCustomerGroupId($groupId);
    }
}
