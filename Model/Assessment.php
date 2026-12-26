<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\Framework\Phrase;

/**
 * Interpret independent observations without replacing Magento's salability decision.
 */
class Assessment
{
    private const EMPTY_SIGNALS = [
        'stock_id' => null, 'stock_name' => null, 'default_stock' => null,
        'salable' => null, 'requested_salable' => null, 'salable_qty' => null,
        'stock_qty' => null, 'stock_salable' => null, 'source_qty' => null,
        'reservation_qty' => null, 'threshold' => null, 'calculated_qty' => null,
        'manage_stock' => null, 'backorders' => null, 'min_sale_qty' => null,
        'max_sale_qty' => null, 'qty_increment' => null, 'decimal_qty' => null,
        'sources' => [], 'reservations' => null, 'errors' => [], 'unavailable' => [],
    ];

    /**
     * Prioritize explicit blockers, missing decisions and advisory findings for one website.
     *
     * @param array $row
     * @param bool $sourceManaged
     * @param float $quantity
     */
    public function evaluate(array $row, bool $sourceManaged, float $quantity): array
    {
        $row += self::EMPTY_SIGNALS;
        $findings = [];
        if (!$row['assigned']) {
            $findings[] = $this->finding(
                'blocker',
                'website_not_assigned',
                __('The product is outside this website’s catalog.'),
                __('Check Product in Websites on the product edit page.')
            );
        }
        if ($row['enabled'] === false) {
            $findings[] = $this->finding(
                'blocker',
                'product_disabled',
                __('The product is disabled in the selected store view.'),
                __('Check the product status in this website’s selected store view.')
            );
        } elseif ($row['enabled'] === null) {
            $findings[] = $this->finding(
                'warning',
                'store_status_unknown',
                __('The product status could not be read for this website.'),
                __('Check the selected store view and its product status.')
            );
        }
        if (in_array('stock_link', $row['unavailable'], true)) {
            $findings[] = $this->finding(
                'blocker',
                'website_stock_missing',
                __('Magento found no stock for this website.'),
                __('Review sales channels under Stores > Inventory > Stocks.')
            );
        } elseif ($row['unavailable']) {
            $findings[] = $this->finding(
                'warning',
                'incomplete_evidence',
                __('Some checks could not be completed (%1).', implode(', ', $row['unavailable'])),
                __('Check the store view, stock links and inventory services, then run the report again.')
            );
        }

        if (!$sourceManaged) {
            $findings[] = $this->finding(
                'info',
                'quantity_unsupported',
                __('This product type has no source-level quantity check.'),
                __('Check the specific variant or component SKU that is sold.')
            );
        } elseif ($row['stock_id'] !== null) {
            $findings = array_merge(
                $findings,
                $this->decisionFindings($row, $quantity),
                $this->sourceFindings($row),
                $this->reservationFindings($row)
            );
        }

        $rank = ['blocker' => 0, 'warning' => 1, 'info' => 2];
        usort($findings, static fn ($a, $b) => $rank[$a['severity']] <=> $rank[$b['severity']]);
        $highest = $findings[0]['severity'] ?? null;
        $row['status'] = match (true) {
            $highest === 'blocker' => 'blocked',
            !$sourceManaged, $row['stock_id'] === null, $row['enabled'] === null,
            $row['requested_salable'] === null, $row['salable'] === null => 'unknown',
            $highest === 'warning' => 'review',
            default => 'pass',
        };
        $row['findings'] = $findings;
        unset($row['unavailable']);
        return $row;
    }

    /**
     * Explain the native decision and qualify arithmetic with actual stock policy.
     *
     * @param array $row
     * @param float $quantity
     */
    private function decisionFindings(array $row, float $quantity): array
    {
        $findings = [];
        if ($row['salable'] === false) {
            $findings[] = $this->finding(
                'blocker',
                'not_salable',
                __('Magento reports this SKU as not salable for the stock.'),
                __('Review stock status, linked sources and the inventory index for this SKU.')
            );
        }
        if ($row['requested_salable'] === false) {
            $codes = array_column($row['errors'], 'code');
            $action = match (true) {
                in_array('is_correct_qty-min_sale_qty', $codes, true) =>
                    __('Try at least the minimum cart quantity and check the applicable customer group.'),
                in_array('is_correct_qty-max_sale_qty', $codes, true) =>
                    __('Check the maximum cart quantity in Advanced Inventory.'),
                in_array('is_correct_qty-qty_increment', $codes, true) =>
                    __('Try a multiple of the configured quantity increment.'),
                in_array('is_correct_qty-is_qty_decimal', $codes, true) =>
                    __('Try a whole number or review the decimal quantity setting.'),
                in_array('requested-sku-is-not-assigned-to-given-stock', $codes, true) =>
                    __('Check that the product has an item on a source linked to this stock.'),
                default => __('Check the Magento messages, available sources, reservations and quantity limits.'),
            };
            $message = __('Magento rejected the requested quantity of %1.', $quantity);
            if (in_array('is_salable_with_reservations-not_enough_qty', $codes, true)
                && $row['source_qty'] !== null && $row['reservation_qty'] !== null && $row['threshold'] !== null
            ) {
                $net = round($row['source_qty'] + $row['reservation_qty'] - $row['threshold'], 4);
                if ($quantity > $net) {
                    $message = __(
                        'Magento rejected %1. Eligible source quantity after reservations and threshold is %2.',
                        $quantity,
                        $net
                    );
                    $action = $net > 0
                        ? __('Try a smaller quantity within the cart limits or check stock due for replenishment.')
                        : __('Review pending shipments, source availability and the out-of-stock threshold.');
                }
            }
            $findings[] = $this->finding('blocker', 'quantity_rejected', $message, $action);
        }
        if ($row['manage_stock'] === false) {
            $findings[] = $this->finding(
                'info',
                'stock_unmanaged',
                __('Manage Stock is disabled. Quantities alone do not limit this sale.'),
                __('Confirm the intended stock policy in Advanced Inventory.')
            );
        } elseif ($row['backorders'] > 0 && $row['requested_salable'] === true
            && $row['stock_qty'] !== null && $row['reservation_qty'] !== null
            && $quantity > round($row['stock_qty'] + $row['reservation_qty'], 4)
        ) {
            $findings[] = $this->finding(
                'info',
                'backorders_allowed',
                __('Backorders are enabled and Magento accepts more than the current net stock.'),
                __('Review the backorder policy and out-of-stock threshold before promising a shipping date.')
            );
        }
        if ($row['stock_salable'] === false && $row['calculated_qty'] > 0 && $row['manage_stock'] === true) {
            $findings[] = $this->finding(
                'warning',
                'stock_flag_off',
                __('The stock flag is off even though the quantity calculation is positive.'),
                __('Check stock status and the inventory index. A positive balance alone does not enable sales.')
            );
        } elseif ($row['stock_salable'] === true && $row['salable_qty'] !== null
            && $row['calculated_qty'] !== null && $this->different($row['salable_qty'], $row['calculated_qty'])
        ) {
            $findings[] = $this->finding(
                'warning',
                'salable_balance_differs',
                __('The reported salable quantity differs from the stock calculation.'),
                __('Repeat after current orders settle and check inventory customizations if the difference persists.')
            );
        }
        return $findings;
    }

    /**
     * Separate missing assignments and excluded items from observed quantity differences.
     *
     * @param array $row
     */
    private function sourceFindings(array $row): array
    {
        $findings = [];
        if ($row['manage_stock'] === false || $row['source_qty'] === null) {
            return $findings;
        }
        $linked = array_filter($row['sources'], static fn ($source) => $source['linked']);
        $items = array_filter($linked, static fn ($source) => $source['qty'] !== null);
        $eligible = array_filter($items, static fn ($source) => $source['enabled'] && $source['in_stock']);
        if (!$items) {
            $findings[] = $this->finding(
                'warning',
                'no_linked_item',
                __('This SKU has no source item linked to this stock.'),
                __('Compare the product’s assigned sources with the sources on this website’s stock.')
            );
        } elseif (!$eligible) {
            $findings[] = $this->finding(
                'warning',
                'sources_excluded',
                __('No linked item is both in stock and on an enabled source.'),
                __('Review each source status and the item status separately.')
            );
        } elseif ($row['stock_qty'] !== null && $this->different($row['source_qty'], $row['stock_qty'])) {
            $action = $row['default_stock']
                ? __('Compare legacy stock status with the default source. Check the cataloginventory_stock indexer.')
                : __('Check source imports and the inventory indexer, then compare again when updates finish.');
            $findings[] = $this->finding(
                'warning',
                'source_stock_difference',
                __('Eligible sources total %1 and Magento stock data shows %2.', $row['source_qty'], $row['stock_qty']),
                $action
            );
        }
        if ($row['stock_qty'] === null && !in_array('stock_qty', $row['unavailable'], true)) {
            $findings[] = $this->finding(
                'warning',
                'stock_data_missing',
                __('Magento returned no stock data for this SKU.'),
                __('Check source assignments and the stock index before relying on a zero salable quantity.')
            );
        }
        return $findings;
    }

    /**
     * Only infer order-level discrepancies from a complete and consistent observation.
     *
     * @param array $row
     */
    private function reservationFindings(array $row): array
    {
        $findings = [];
        $ledger = $row['reservations'];
        if ($row['reservation_qty'] > 0) {
            $findings[] = $this->finding(
                'warning',
                'positive_reservation_balance',
                __('The net reservation balance is positive and adds to the quantity calculation.'),
                __('Check recent stock reassignments and run %1.', 'inventory:reservation:list-inconsistencies')
            );
        }
        if ($ledger === null) {
            return $findings;
        }
        if ($ledger['truncated']) {
            $findings[] = $this->finding(
                'warning',
                'reservation_sample',
                !empty($ledger['sample_skipped'])
                    ? __('Reservation history is incomplete. Open a product diagnosis to inspect the available sample.')
                    : __('The recent sample contains %1 events. Order balances are partial.', $ledger['events']),
                __('Use %1 for a complete order check.', 'inventory:reservation:list-inconsistencies')
            );
            return $findings;
        }
        $total = $ledger['open_qty'] + $ledger['final_qty'] + $ledger['unknown_qty'];
        if ($row['reservation_qty'] !== null && $this->different($row['reservation_qty'], $total)) {
            $findings[] = $this->finding(
                'warning',
                'reservation_snapshot_changed',
                __('The grouped events and the reservation service returned different totals.'),
                __('Repeat the check after current order updates finish before drawing conclusions.')
            );
            return $findings;
        }
        if ($ledger['final_count'] > 0) {
            $findings[] = $this->finding(
                'warning',
                'final_order_balance',
                __('Finished orders with a nonzero balance on this stock (%1).', $ledger['final_count']),
                __(
                    'Verify with %1 before considering any correction.',
                    'inventory:reservation:list-inconsistencies --complete-orders'
                )
            );
        }
        if ($ledger['unknown_events'] > 0) {
            $findings[] = $this->finding(
                'warning',
                'unresolved_events',
                __('Reservation events with an unresolved order state (%1).', $ledger['unknown_events']),
                __('Review order retention, custom events and stock transfers. Unmatched events can be legitimate.')
            );
        }
        if ($ledger['open_qty'] < 0) {
            $findings[] = $this->finding(
                'info',
                'open_order_holds',
                __('The net quantity held by active orders is %1.', -$ledger['open_qty']),
                __('Review pending fulfillment. An outstanding hold can be expected until shipment or cancellation.')
            );
        }
        return $findings;
    }

    /**
     * Compare at the four-decimal precision used for inventory quantities.
     *
     * @param float $left
     * @param float $right
     */
    private function different(float $left, float $right): bool
    {
        return round($left - $right, 4) != 0.0;
    }

    /**
     * Render translated messages before passing the result to either presentation layer.
     *
     * @param string $severity
     * @param string $code
     * @param Phrase $message
     * @param Phrase $action
     */
    private function finding(string $severity, string $code, Phrase $message, Phrase $action): array
    {
        return ['severity' => $severity, 'code' => $code, 'message' => (string)$message, 'action' => (string)$action];
    }
}
