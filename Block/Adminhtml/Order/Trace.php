<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Order;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Magento\Store\Model\StoreManagerInterface;

class Trace extends Template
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
     * Get store-view choices for disambiguating order numbers.
     *
     * @return array<int, Phrase>
     */
    public function getStoreOptions(): array
    {
        $this->access->assertAllowed();
        $options = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int) $store->getId();
            $options[$id] = __('%1 (%2, ID %3)', $store->getName(), $store->getCode(), $id);
        }
        return $options;
    }

    /**
     * Build the native order URL only for an authorized administrator.
     *
     * @param int $orderId
     */
    public function getOrderUrl(int $orderId): ?string
    {
        return $this->access->isAllowed()
            ? $this->getUrl('sales/order/view', ['order_id' => $orderId, '_current' => false])
            : null;
    }

    /**
     * Translate the report result and its recommended next check.
     *
     * @param string $status
     * @return array{Phrase, Phrase}
     */
    public function getStatusText(string $status): array
    {
        return match ($status) {
            'incomplete' => [
                __('Incomplete evidence'),
                __('Review the sample limits and reference warnings. Retry after active fulfillment settles.'),
            ],
            'review_balance' => [
                __('Review reservation balance'),
                __('Compare the affected SKU and stock with fulfillment records and Magento reservation diagnostics.'),
            ],
            'review_stock' => [
                __('Review stock mapping'),
                __('Check the order website’s stock assignment history and where fulfillments were recorded.'),
            ],
            'no_retained' => [
                __('No attributed reservations retained'),
                __('Magento can remove balanced reservations during cleanup. Verify fulfillment in the order view.'),
            ],
            'outstanding' => [
                __('Observed balance matches pending fulfillment'),
                __('Check the order’s remaining fulfillment if the hold is unexpected.'),
            ],
            'balanced' => [
                __('Observed reservations balance to zero'),
                __('Review the movements and open the order for fulfillment details.'),
            ],
            default => [
                __('Review the order lifecycle'),
                __('Inspect order items, shipment, invoices and credit memos to interpret the retained movements.'),
            ],
        };
    }

    /**
     * Explain a missing part of the reservation evidence.
     *
     * @param string $reason
     */
    public function getCoverageText(string $reason): Phrase
    {
        return match ($reason) {
            'items' => __('The order item limit was reached.'),
            'stocks' => __('The retained stock ID limit was reached.'),
            'reservations' => __('At least one stock exceeded the reservation candidate limit.'),
            'references' => __('Potentially relevant rows had missing, ambiguous or conflicting order references.'),
            'order_changed' => __('Order data changed while reservations were being read.'),
            'reservations_changed' => __('Retained reservations changed during the check. Run the trace again.'),
            'catalog_changed' => __('Inventory SKU data changed during the check. Run the trace again.'),
            'mapping_differs' => __('The resolved stock differs from the saved website mapping. Check the assignment.'),
            'sku_limit' => __('The order SKU search limit was reached.'),
            'sku_collation' => __('The database returned equivalent SKU spellings. Review the exact SKUs.'),
            default => __('At least one order item lacked a searchable SKU.'),
        };
    }

    /**
     * Translate known MSI events.
     *
     * @param string $event
     */
    public function getEventLabel(string $event): Phrase
    {
        return match ($event) {
            'order_placed' => __('Order placed'),
            'order_canceled' => __('Order canceled'),
            'order_place_failed' => __('Order placement failed'),
            'shipment_created' => __('Shipment created'),
            'creditmemo_created' => __('Credit memo created'),
            'invoice_created' => __('Invoice created'),
            'manual_compensation' => __('Manual compensation'),
            default => __('Other event'),
        };
    }

    /**
     * Describe how the reservation was attributed to the order.
     *
     * @param string $reference
     */
    public function getReferenceLabel(string $reference): Phrase
    {
        return match ($reference) {
            'both' => __('Entity ID and order number'),
            'entity' => __('Entity ID'),
            default => __('Unique order number'),
        };
    }

    /**
     * Translate the lifecycle category.
     *
     * @param string $lifecycle
     */
    public function getLifecycleLabel(string $lifecycle): Phrase
    {
        return match ($lifecycle) {
            'open' => __('Open'),
            'final' => __('Final'),
            default => __('Unknown'),
        };
    }

    /**
     * Render a signed four-decimal quantity without scientific notation.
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
        $decimal = rtrim(sprintf('%d.%04d', intdiv($quantity, 10000), $quantity % 10000), '0');
        return ($units > 0 ? '+' : '-') . rtrim($decimal, '.');
    }
}
