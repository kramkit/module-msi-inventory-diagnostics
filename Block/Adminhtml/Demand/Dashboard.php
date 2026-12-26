<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Demand;

use KramKit\MsiInventoryDiagnostics\Model\Demand\Report;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Dashboard extends Template
{
    /**
     * @param Context $context
     * @param StoreManagerInterface $storeManager
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * List storefront websites keyed by code.
     *
     * @return array<string, string>
     */
    public function getWebsiteOptions(): array
    {
        $options = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $options[$website->getCode()] = $website->getName();
        }
        return $options;
    }

    /**
     * Preserve the SKU, including Unicode, commas, quotes and whitespace, in an exact CSV record.
     *
     * @param string $sku
     * @param string $website
     */
    public function getPreviewRow(string $sku, string $website): string
    {
        return '"' . str_replace('"', '""', $sku) . '","' . str_replace('"', '""', $website)
            . '",' . Report::WATCH_QUANTITY . ',,' . Report::WATCH_GROUP;
    }

    /**
     * Label the watch at quantity one, website default store, and group zero.
     *
     * @param string|null $origin
     */
    public function getGuestWatchLabel(?string $origin): Phrase
    {
        return match ($origin) {
            'automatic' => __('Automatic watch'),
            'manual' => __('Manual watch'),
            default => __('Missing'),
        };
    }
}
