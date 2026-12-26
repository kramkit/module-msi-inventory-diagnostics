<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Review;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\RawReport;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;

class Preview extends Template
{
    /**
     * @param Context $context
     * @param Access $access
     * @param array $data
     */
    public function __construct(Context $context, private readonly Access $access, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * Require permission to both the diagnostics and sales order view before rendering.
     */
    public function canView(): bool
    {
        return $this->access->isAllowed();
    }

    /**
     * Explain the paste limits using the server-side bounds.
     */
    public function getLimitsText(): Phrase
    {
        return __(
            'Paste up to %1 lines, %2 distinct order numbers and %3 KiB per review.',
            RawReport::MAX_LINES,
            RawReport::MAX_ORDERS,
            intdiv(RawReport::MAX_BYTES, 1024)
        );
    }

    /**
     * Return the review label and explanation for a result.
     *
     * @param string $status
     * @return array{Phrase, Phrase}
     */
    public function getStatusText(string $status): array
    {
        return match ($status) {
            'consistent' => [
                __('Consistent with current evidence'),
                __('The signed quantities match for the exact order, SKU and stock.'),
            ],
            'changed' => [
                __('Different from current evidence'),
                __('The pasted report may be stale. The trace now shows a different signed quantity.'),
            ],
            'order_unresolved' => [
                __('Order unresolved'),
                __('The order number did not identify one exact order. Check the number and store view in the trace.'),
            ],
            'unsupported' => [
                __('Comparison unsupported'),
                __('The order trace could not establish the expected balance for this SKU and stock.'),
            ],
            'no_retained' => [
                __('No retained movements for this order'),
                __('Cleanup may have removed evidence. Check fulfillment and earlier reports before closing the case.'),
            ],
            'unmatched' => [
                __('SKU or stock unresolved'),
                __('The trace has no balance for this exact SKU and stock ID.'),
            ],
            'incomplete' => [
                __('Incomplete evidence'),
                __('The trace could not verify a complete, stable result for this line.'),
            ],
            'time_limit' => [
                __('Review time limit reached'),
                __('Submit a smaller group of orders to review this line.'),
            ],
            'ambiguous_line' => [
                __('Ambiguous line'),
                __('Extra colons prevent identifying the order number and SKU.'),
            ],
            'duplicate' => [
                __('Duplicate line'),
                __('Keep one line per exact order, SKU and stock.'),
            ],
            'conflicting' => [
                __('Conflicting lines'),
                __('The paste contains different quantities for the same exact order, SKU and stock.'),
            ],
            'zero_reported' => [
                __('Zero quantity reported'),
                __('This line has no discrepancy at the raw report’s displayed precision.'),
            ],
            default => [
                __('Invalid line'),
                __('Paste one line in Magento’s raw output format.'),
            ],
        };
    }

    /**
     * Render both sides of the comparison at native raw precision with their signs.
     *
     * @param int $units
     */
    public function formatUnits(int $units): string
    {
        $magnitude = abs($units);
        return ($units > 0 ? '+' : ($units < 0 ? '-' : '')) . sprintf(
            '%d.%06d',
            intdiv($magnitude, RawReport::QUANTITY_SCALE),
            $magnitude % RawReport::QUANTITY_SCALE
        );
    }
}
