<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Access as HoldAccess;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Report extends Template
{
    /**
     * @param Context $context
     * @param StoreManagerInterface $storeManager
     * @param ScopeOptions $options
     * @param HoldAccess $holds
     * @param CatalogEvidence $products
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeOptions $options,
        private readonly HoldAccess $holds,
        private readonly CatalogEvidence $products,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return each storefront website's code and administrator-facing name.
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
     * Use a product ID for the catalog shortcut to keep SKU values out of URLs.
     */
    public function initialSku(): string
    {
        $id = $this->getRequest()->getParam('product_id');
        if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id <= 0) {
            return '';
        }
        try {
            return $this->products->skuById((int)$id);
        } catch (NoSuchEntityException) {
            return '';
        }
    }

    /**
     * Return active store views shared with the monitor form.
     */
    public function storeOptions(): array
    {
        return $this->options->storeOptions();
    }

    /**
     * Return the selectable customer groups, including guests.
     */
    public function groupOptions(): array
    {
        return $this->options->groupOptions();
    }

    /**
     * Show order drill-down only to operators with every required permission.
     */
    public function canViewHolds(): bool
    {
        return $this->holds->isAllowed();
    }

    /**
     * Allow manual monitoring of supported individual SKUs.
     *
     * @param array $report
     */
    public function canWatch(array $report): bool
    {
        return in_array($report['product_type'], ['simple', 'virtual', 'downloadable'], true)
            && $this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::monitor');
    }

    /**
     * Translate the website decision.
     *
     * @param string $status
     */
    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'pass' => __('Pass'),
            'blocked' => __('Blocked'),
            'review' => __('Review'),
            default => __('Unknown'),
        };
    }

    /**
     * Translate the priority of an individual finding.
     *
     * @param string $severity
     */
    public function getSeverityLabel(string $severity): Phrase
    {
        return match ($severity) {
            'blocker' => __('Blocker'),
            'warning' => __('Warning'),
            default => __('Information'),
        };
    }

    /**
     * Display the stock name with its identifier when available.
     *
     * @param int|null $stockId
     * @param string|null $stockName
     */
    public function getStockLabel(?int $stockId, ?string $stockName): Phrase
    {
        if ($stockId === null) {
            return __('Unavailable');
        }

        return $stockName === null ? __('Stock ID %1', $stockId) : __('%1 (ID %2)', $stockName, $stockId);
    }

    /**
     * Keep unknown flags distinct from a negative result.
     *
     * @param bool|null $value
     */
    public function formatFlag(?bool $value): Phrase
    {
        return match ($value) {
            true => __('Yes'),
            false => __('No'),
            null => __('Unavailable'),
        };
    }

    /**
     * Keep zero visible when other observations are unavailable.
     *
     * @param int|float|null $value
     */
    public function formatQuantity(int|float|null $value): Phrase|string
    {
        return match (true) {
            $value === null => __('Unavailable'),
            $value === 0 || $value === 0.0 => '0',
            default => (string) $value,
        };
    }

    /**
     * Pair stock quantities with their calculation labels.
     *
     * @param array $website
     */
    public function getStockFacts(array $website): array
    {
        return [
            [__('Stock data quantity'), $this->formatQuantity($website['stock_qty'])],
            [__('Net reservations'), $this->formatQuantity($website['reservation_qty'])],
            [__('Out-of-stock threshold'), $this->formatQuantity($website['threshold'])],
            [__('Calculated quantity'), $this->formatQuantity($website['calculated_qty'])],
            [__('Stock data salability flag'), $this->formatFlag($website['stock_salable'])],
            [__('Magento salable quantity'), $this->formatQuantity($website['salable_qty'])],
            [__('Linked, enabled, in-stock source quantity'), $this->formatQuantity($website['source_qty'])],
        ];
    }

    /**
     * Describe the bounded event sample separately from the full reservation total.
     *
     * @param array $sample
     */
    public function getReservationFacts(array $sample): array
    {
        return [
            [__('Events sampled'), $sample['events']],
            [__('Resolved orders in sample'), $sample['orders']],
            [__('Finalized orders with a nonzero balance in sample'), $sample['final_count']],
            [__('Events with unknown classification'), $sample['unknown_events']],
            [__('Open-order quantity'), $this->formatQuantity($sample['open_qty'])],
            [__('Finalized-order quantity'), $this->formatQuantity($sample['final_qty'])],
            [__('Unknown-event quantity'), $this->formatQuantity($sample['unknown_qty'])],
        ];
    }

    /**
     * Group catalog assignment and inventory policy for the selected website.
     *
     * @param array $website
     */
    public function getConfigurationFacts(array $website): array
    {
        return [
            [__('Product assigned to website'), $this->formatFlag($website['assigned'])],
            [__('Store view'), $website['store'] ?? __('Unavailable')],
            [__('Product enabled in store view'), $this->formatFlag($website['enabled'])],
            [__('Uses default stock'), $this->formatFlag($website['default_stock'])],
            [__('Manage stock'), $this->formatFlag($website['manage_stock'])],
            [
                __('Backorders'),
                match ($website['backorders']) {
                    0 => __('Disabled'),
                    1 => __('Allowed'),
                    2 => __('Allowed with notification'),
                    default => __('Unavailable'),
                },
            ],
            [__('Minimum sale quantity'), $this->formatQuantity($website['min_sale_qty'])],
            [__('Maximum sale quantity'), $this->formatQuantity($website['max_sale_qty'])],
            [__('Quantity increment'), $this->formatQuantity($website['qty_increment'])],
            [__('Decimal quantities allowed'), $this->formatFlag($website['decimal_qty'])],
        ];
    }
}
