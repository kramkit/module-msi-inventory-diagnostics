<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Product;

use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Report\Index;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\Locator\LocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class EditShortcut implements ButtonProviderInterface
{
    /**
     * @param LocatorInterface $locator
     * @param AuthorizationInterface $authorization
     * @param UrlInterface $url
     */
    public function __construct(
        private readonly LocatorInterface $locator,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * Open the report form for a saved product when the role can view diagnostics.
     */
    public function getButtonData(): array
    {
        if (!$this->authorization->isAllowed(Index::ADMIN_RESOURCE)) {
            return [];
        }

        try {
            $productId = (int)$this->locator->getProduct()->getId();
        } catch (NotFoundException) {
            return [];
        }
        if ($productId < 1) {
            return [];
        }

        return [
            'label' => __('MSI Inventory Diagnostics'),
            'url' => $this->url->getUrl('msidiagnostics/report/index', [
                '_current' => false,
                '_query' => ['product_id' => $productId],
            ]),
            'sort_order' => 15,
        ];
    }
}
