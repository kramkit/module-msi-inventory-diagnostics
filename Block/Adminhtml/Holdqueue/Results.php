<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Holdqueue;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Results extends Template
{
    /**
     * @param Context $context
     * @param Access $access
     * @param StoreManagerInterface $stores
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Get storefront website choices.
     *
     * @return array<string,Phrase>
     */
    public function getWebsiteOptions(): array
    {
        $this->access->assertAllowed();
        $options = [];
        foreach ($this->stores->getWebsites(false, true) as $code => $website) {
            $options[$code] = __('%1 (%2)', $website->getName(), $code);
        }
        return $options;
    }

    /**
     * Display the order's store view alongside its number.
     *
     * @return array<int,Phrase>
     */
    public function getStoreOptions(): array
    {
        $this->access->assertAllowed();
        $options = [];
        foreach ($this->stores->getStores() as $id => $store) {
            $options[$id] = __('%1 (%2)', $store->getName(), $store->getCode());
        }
        return $options;
    }

    /**
     * Get lifecycle filter labels.
     *
     * @return array<string,Phrase>
     */
    public function getLifecycleOptions(): array
    {
        return ['both' => __('Open and final'), 'open' => __('Open'), 'final' => __('Final')];
    }

    /**
     * Translate the evidence classification.
     *
     * @param string $status
     */
    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'final_nonzero' => __('Final order with a nonzero balance'),
            'open_positive' => __('Open order with an unexplained positive balance'),
            'missing_hold' => __('Expected open hold was not observed'),
            'open_review' => __('Open order with a negative balance requiring review'),
            'open_hold' => __('Open hold corroborated by pending fulfillment'),
            'partial' => __('Partial or unavailable evidence'),
            default => __('No nonzero retained balance observed'),
        };
    }

    /**
     * Explain when a case could not be classified.
     *
     * @param string $reason
     */
    public function getReasonLabel(string $reason): Phrase
    {
        return match ($reason) {
            'item_budget' => __('Skipped the queue assessment because the order contains more than 20 item rows.'),
            'order_changed' => __('The order changed during this check.'),
            'website_unavailable' => __('The order website could not be confirmed during the trace.'),
            'sku_unverified' => __('The requested order item SKU could not be confirmed in the trace.'),
            'stock_unavailable' => __('The current stock for this open order could not be resolved.'),
            'lifecycle_unavailable' => __('The order lifecycle could not be confirmed in the trace.'),
            'trace_coverage' => __('The order trace reported incomplete coverage or exceeded its display limit.'),
            default => __('The order could not be traced during this check.'),
        };
    }

    /**
     * Display native order states independently of custom status labels.
     *
     * @param string $state
     */
    public function getStateLabel(string $state): Phrase
    {
        return match ($state) {
            'new' => __('New'),
            'pending_payment' => __('Pending Payment'),
            'processing' => __('Processing'),
            'holded' => __('On Hold'),
            'payment_review' => __('Payment Review'),
            'complete' => __('Complete'),
            'closed' => __('Closed'),
            'canceled' => __('Canceled'),
            default => __('Unknown'),
        };
    }

    /**
     * Format an exact signed quantity stored in units of 0.0001.
     *
     * @param int|null $units
     */
    public function formatUnits(?int $units): Phrase|string
    {
        if ($units === null) {
            return __('Unavailable');
        }
        if ($units === 0) {
            return '0';
        }
        $quantity = abs($units);
        $decimal = sprintf('%d.%04d', intdiv($quantity, 10000), $quantity % 10000);
        return ($units > 0 ? '+' : '-') . rtrim(rtrim($decimal, '0'), '.');
    }
}
