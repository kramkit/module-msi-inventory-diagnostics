<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

use KramKit\MsiInventoryDiagnostics\Model\SourceStatus;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;

/**
 * Rehearse a source outage against the physical inventory observed by the live check.
 */
class Outage
{
    public const MAX_SOURCE_CODE_LENGTH = 255;

    /**
     * @param StockResolverInterface $stocks
     * @param SourceStatus $sources
     * @param PhysicalAvailability $physical
     * @param SourceAllocation $allocation
     */
    public function __construct(
        private readonly StockResolverInterface $stocks,
        private readonly SourceStatus $sources,
        private readonly PhysicalAvailability $physical,
        private readonly SourceAllocation $allocation
    ) {
    }

    /**
     * Validate the exact source code against the storefront stock even for a virtual-only basket.
     *
     * @param string $website
     * @param string $code
     */
    public function resolve(string $website, string $code): array
    {
        if (!mb_check_encoding($code, 'UTF-8') || mb_strlen($code, 'UTF-8') > self::MAX_SOURCE_CODE_LENGTH
            || trim($code) === '' || preg_match('/[\p{Cc}\p{Z}\s]/u', $code)
        ) {
            throw new InputException(__('Enter one source code of up to 255 characters without spaces.'));
        }

        try {
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $website);
        } catch (NoSuchEntityException) {
            throw new InputException(__('The website stock could not be resolved for the outage rehearsal.'));
        }
        $stockId = (int)$stock->getStockId();
        try {
            $links = $this->sources->linked($stockId);
        } catch (\OverflowException) {
            throw new InputException(__(
                'Outage rehearsal supports up to %1 source links per stock. No allocation was calculated.',
                SourceStatus::MAX_ROWS
            ));
        }
        if (!isset($links[$code])) {
            throw new InputException(__('The excluded source must exist and be linked to the selected website stock.'));
        }
        ksort($links, SORT_STRING);
        return ['code' => $code, 'stock_id' => $stockId, 'links' => $links];
    }

    /**
     * Reuse the live evidence and derive only hypothetical physical outcomes.
     *
     * @param array $scope
     * @param array $live
     */
    public function compare(array $scope, array $live): array
    {
        $excluded = $scope['code'];
        $lines = $live['lines'];
        $inconsistent = $live['physical']['status'] === 'inconsistent'
            || ($live['stock_id'] !== null && $live['stock_id'] !== $scope['stock_id']);
        $short = [];
        foreach ($lines as &$line) {
            if ($line['type'] !== 'simple' || !$line['physical']['source_snapshot']) {
                continue;
            }
            $linked = [];
            foreach ($line['physical']['sources'] as $source) {
                if ($source['linked']) {
                    $linked[$source['code']] = $source['enabled'];
                }
            }
            ksort($linked, SORT_STRING);
            $inconsistent = $inconsistent || $scope['links'] !== $linked;
            $line['physical'] = $this->physical->withoutSource($line['physical'], $excluded, $line['requested_qty']);
            if ($line['physical']['status'] === 'shortage') {
                $short[] = ['sku' => $line['sku'], 'shortage_qty' => $line['physical']['shortage_qty']];
            }
        }
        unset($line);
        $physical = $this->physical->basket($lines, $inconsistent);
        $short = $inconsistent ? [] : $short;

        return [
            'excluded_source' => $excluded,
            'physical' => $physical,
            'lost_common_sources' => $inconsistent ? [] : array_values(array_diff(
                $live['physical']['common_sources'],
                $physical['common_sources']
            )),
            'short_line_count' => count($short),
            'short_lines' => $short,
            'allocation' => $this->allocation->suggest($physical, $live['sales_status'], $lines),
        ];
    }
}
