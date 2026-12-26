<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Incident;

use Magento\Framework\Phrase;

class Signals
{
    private const STOCK_SIGNALS = [
        'not_salable', 'stock_flag_off', 'salable_balance_differs', 'no_linked_item', 'sources_excluded',
        'source_stock_difference', 'stock_data_missing', 'positive_reservation_balance', 'reservation_sample',
        'reservation_snapshot_changed', 'final_order_balance', 'unresolved_events',
    ];

    /**
     * Use a stored stock ID for stock findings and retain the relevant scope for storefront signals.
     *
     * @param string $signal
     * @param array $request
     * @return array
     */
    public function scope(string $signal, array $request): array
    {
        if (in_array($signal, self::STOCK_SIGNALS, true) && $request['confirmed_stock_id'] !== null) {
            return ['type' => 'stock', 'stock_id' => $request['confirmed_stock_id']];
        }

        $scope = ['type' => 'website', 'website' => $request['website']];
        if (in_array($signal, ['product_disabled', 'store_status_unknown', 'quantity_rejected'], true)) {
            $scope['store'] = $request['store'];
        }
        if ($signal === 'quantity_rejected') {
            $scope['customer_group_id'] = $request['customer_group_id'];
        }

        return $scope;
    }

    /**
     * Label a stored finding code.
     *
     * @param string $signal
     * @return Phrase
     */
    public function label(string $signal): Phrase
    {
        return match ($signal) {
            'source_stock_difference' => __('Source and stock quantities differ'),
            'stock_data_missing' => __('Stock data missing'),
            'salable_balance_differs' => __('Salable quantity differs from the stock calculation'),
            'stock_flag_off' => __('Stock flag is off'),
            'no_linked_item' => __('Source item missing from this stock'),
            'sources_excluded' => __('No eligible linked source item'),
            'not_salable' => __('SKU is not salable'),
            'quantity_rejected' => __('Requested quantity rejected'),
            'positive_reservation_balance' => __('Positive reservation balance'),
            'reservation_sample' => __('Partial reservation sample'),
            'reservation_snapshot_changed' => __('Reservation totals differ'),
            'final_order_balance' => __('Finished order with a reservation balance'),
            'unresolved_events' => __('Reservation event with unresolved order state'),
            'website_stock_missing' => __('Website stock link missing'),
            'website_not_assigned' => __('Product missing from website catalog'),
            'product_disabled' => __('Product disabled'),
            'store_status_unknown' => __('Store view product status unavailable'),
            'incomplete_evidence' => __('Incomplete inventory evidence'),
            'decision_unavailable' => __('Inventory decision unavailable'),
            'probe_failed' => __('Monitor check failed'),
            default => __('Inventory signal (%1)', $signal),
        };
    }

    /**
     * Suggest a read-only check for the shared observation.
     *
     * @param string $signal
     * @return Phrase
     */
    public function nextCheck(string $signal): Phrase
    {
        return match ($signal) {
            'source_stock_difference', 'stock_data_missing', 'stock_flag_off', 'not_salable' =>
                __('Compare source item status and quantity with stock data. Check the inventory indexer.'),
            'no_linked_item', 'sources_excluded' =>
                __('Check the stock’s linked sources and each affected SKU’s source assignments and item status.'),
            'salable_balance_differs', 'reservation_snapshot_changed' =>
                __('Compare again after current order updates finish. Check reservation and stock data per SKU.'),
            'positive_reservation_balance', 'reservation_sample', 'unresolved_events' =>
                __('Review recent stock assignments and compare with inventory:reservation:list-inconsistencies.'),
            'final_order_balance' =>
                __('Verify the order balance with inventory:reservation:list-inconsistencies --complete-orders.'),
            'website_stock_missing' => __('Check the website sales channel under Stores > Inventory > Stocks.'),
            'website_not_assigned' => __('Check Product in Websites for the listed SKUs.'),
            'product_disabled', 'store_status_unknown' => __('Check product status in the affected store view.'),
            'quantity_rejected' =>
                __('Run Diagnose with the saved quantity and scope. Review the Magento decision and cart limits.'),
            'probe_failed', 'decision_unavailable', 'incomplete_evidence' =>
                __('Run Diagnose for a sample request and check any unavailable inventory services or scope settings.'),
            default => __('Check the saved evidence in Monitor and compare with a current scoped diagnosis.'),
        };
    }
}
