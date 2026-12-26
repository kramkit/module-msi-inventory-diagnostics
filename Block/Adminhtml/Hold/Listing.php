<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Hold;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Listing extends Template
{
    /** @var array|null */
    private ?array $storeViews = null;

    /**
     * @param Context $context
     * @param StoreManagerInterface $stores
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Resolve the order's store view name without changing the current store.
     *
     * @param int|null $storeId
     */
    public function getStoreLabel(?int $storeId): Phrase
    {
        if ($storeId === null) {
            return __('Unavailable');
        }
        $this->storeViews ??= $this->stores->getStores(true);
        $store = $this->storeViews[$storeId] ?? null;
        return $store ? __('%1 (ID %2)', $store->getName(), $storeId) : __('Store View ID %1', $storeId);
    }

    /**
     * A direct trace requires a usable order number and an explicit store identifier.
     *
     * @param string|null $incrementId
     * @param int|null $storeId
     */
    public function canTrace(?string $incrementId, ?int $storeId): bool
    {
        return $storeId !== null && $storeId >= 0 && $storeId <= 65535
            && $incrementId !== null && trim($incrementId) !== '' && mb_check_encoding($incrementId, 'UTF-8')
            && mb_strlen($incrementId, 'UTF-8') <= 50 && !preg_match('/\p{Cc}/u', $incrementId);
    }

    /**
     * Show the signed net in reservation units, including positive balances.
     *
     * @param float $quantity
     */
    public function formatQuantity(float $quantity): string
    {
        return ($quantity > 0 ? '+' : '') . number_format($quantity, 4, '.', '');
    }
}
