<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySales\Model\ResourceModel\StockIdResolver;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class Investigate
{
    private const SKU_LIMIT = 300;
    private const DIRECT_TYPES = ['simple', 'virtual', 'downloadable'];

    /**
     * @param Access $access
     * @param OrderReader $orders
     * @param ReservationSample $reservations
     * @param TraceAssessment $assessment
     * @param StoreManagerInterface $stores
     * @param StockByWebsiteIdResolverInterface $stockResolver
     * @param GetStockItemConfigurationInterface $configuration
     * @param StockIdResolver $storedMapping
     */
    public function __construct(
        private readonly Access $access,
        private readonly OrderReader $orders,
        private readonly ReservationSample $reservations,
        private readonly TraceAssessment $assessment,
        private readonly StoreManagerInterface $stores,
        private readonly StockByWebsiteIdResolverInterface $stockResolver,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly StockIdResolver $storedMapping
    ) {
    }

    /**
     * Run a read-only order investigation with independently bounded sales and inventory reads.
     *
     * @param string $incrementId
     * @param string $storeFilter
     */
    public function execute(string $incrementId, string $storeFilter): array
    {
        $this->access->assertAllowed();
        if (trim($incrementId) === '' || !mb_check_encoding($incrementId, 'UTF-8')
            || mb_strlen($incrementId, 'UTF-8') > 50 || preg_match('/\p{Cc}/u', $incrementId)
        ) {
            throw new InputException(__(
                'Enter an exact order number of up to 50 characters without control characters.'
            ));
        }
        if ($storeFilter !== '' && (!preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', $storeFilter)
            || (int) $storeFilter > 65535)
        ) {
            throw new InputException(__('Select a valid store view.'));
        }

        $storeId = $storeFilter === '' ? null : (int) $storeFilter;
        $snapshot = $this->orders->find($incrementId, $storeId);
        $order = $snapshot['order'];
        $orderId = (int) $order['entity_id'];
        $items = $this->orders->getItems($orderId);
        $productIds = array_values(array_unique(array_filter(
            array_map('intval', array_column($items['rows'], 'product_id'))
        )));
        $catalogSkus = $this->orders->getCatalogSkus($productIds);
        [$skus, $candidateCoverage, $identities] = $this->collectSkus($items['rows'], $catalogSkus);
        [$websiteCode, $stock] = $this->getWebsiteStock($order['store_id'] === null ? null : (int) $order['store_id']);
        $stockId = $stock['id'] ?? null;
        $expected = $stockId !== null && $this->assessment->lifecycle((string) $order['state']) === 'open'
            ? $this->getExpected($items['rows'], $catalogSkus, $stockId)
            : [];

        $sample = $this->reservations->read($skus, $stockId);
        $coverage = $candidateCoverage;
        if ($items['truncated']) {
            $coverage[] = 'items';
        }
        if ($sample['stocks_truncated']) {
            $coverage[] = 'stocks';
        }
        if ($sample['rows_truncated']) {
            $coverage[] = 'reservations';
        }
        if (array_diff(array_column($sample['rows'], 'sku'), $skus) !== []) {
            $coverage[] = 'sku_collation';
        }
        // Recheck complete samples before comparing balances. Truncated reads already block comparison.
        if (!$coverage && $sample !== $this->reservations->read($skus, $stockId)) {
            $coverage[] = 'reservations_changed';
        }
        if ($this->orders->getCatalogSkus($productIds) !== $catalogSkus) {
            $coverage[] = 'catalog_changed';
        }
        // Magento caches the public resolver result. Check the persisted mapping independently.
        if ($websiteCode !== null
            && $this->storedMapping->resolve(SalesChannelInterface::TYPE_WEBSITE, $websiteCode) !== $stockId
        ) {
            $coverage[] = 'mapping_differs';
        }
        // An active fulfillment request can finish between the independent sales and inventory reads.
        if ($this->orders->find($incrementId, $storeId) !== $snapshot
            || $this->orders->getItems($orderId) !== $items
        ) {
            $coverage[] = 'order_changed';
        }

        return [
            'order' => [
                'entity_id' => $orderId,
                'increment_id' => $order['increment_id'],
                'store_id' => $order['store_id'],
                'state' => $order['state'],
                'status' => $order['status'],
            ],
            'website_code' => $websiteCode,
            'current_stock' => $stock,
            'searched_skus' => $skus,
            'sku_differences' => $identities,
            'candidate_count' => count($sample['rows']),
        ] + $this->assessment->summarize($snapshot, $sample['rows'], $stockId, $expected, $coverage);
    }

    /**
     * Collect persisted and currently known inventory SKUs.
     *
     * @param array $items
     * @param array<int,string[]> $catalogSkus
     * @return array{string[], string[], array}
     */
    private function collectSkus(array $items, array $catalogSkus): array
    {
        $skus = [];
        $identities = [];
        $unknownSkus = $items === [];
        foreach ($items as $item) {
            $stored = (string) $item['sku'];
            $current = $catalogSkus[(int) $item['product_id']] ?? [];
            if ($current !== [$stored]) {
                $identities[] = ['ordered' => $stored, 'current' => $current];
            }
            $candidates = $this->getItemSkus($stored, $current);
            $unknownSkus = $unknownSkus || $candidates === [];
            foreach ($candidates as $sku) {
                $skus[$sku] = $sku;
            }
        }

        $coverage = $unknownSkus ? ['sku_unavailable'] : [];
        if (count($skus) > self::SKU_LIMIT) {
            $coverage[] = 'sku_limit';
        }
        $skus = array_slice(array_values($skus), 0, self::SKU_LIMIT);
        sort($skus, SORT_STRING);
        return [$skus, $coverage, $identities];
    }

    /**
     * Keep only identifiers that can fit in Magento's reservation SKU column.
     *
     * @param string $storedSku
     * @param string[] $aliases
     * @return string[]
     */
    private function getItemSkus(string $storedSku, array $aliases): array
    {
        return array_filter(
            [$storedSku, ...$aliases],
            static fn (string $sku): bool => $sku !== '' && mb_strlen($sku, 'UTF-8') <= 64
        );
    }

    /**
     * Resolve the current mapping from the order's store view.
     *
     * @param int|null $storeId
     * @return array{?string, ?array{id: int, name: string}}
     */
    private function getWebsiteStock(?int $storeId): array
    {
        if ($storeId === null || $storeId === 0) {
            return [null, null];
        }
        $websiteCode = null;
        try {
            $websiteId = (int) $this->stores->getStore($storeId)->getWebsiteId();
            if ($websiteId < 1) {
                return [null, null];
            }
            $websiteCode = $this->stores->getWebsite($websiteId)->getCode();
            $stock = $this->stockResolver->execute($websiteId);
            $stockId = $stock->getStockId();
            return [$websiteCode, $stockId === null ? null : ['id' => $stockId, 'name' => (string) $stock->getName()]];
        } catch (LocalizedException) {
            return [$websiteCode, null];
        }
    }

    /**
     * Estimate the remaining hold of open items eligible for a current-stock comparison.
     *
     * @param array $items
     * @param array<int,string[]> $catalogSkus
     * @param int $stockId
     * @return array<string, ?int>
     */
    private function getExpected(array $items, array $catalogSkus, int $stockId): array
    {
        $quantities = [];
        foreach ($items as $item) {
            $sku = (string) $item['sku'];
            $aliases = $catalogSkus[(int) $item['product_id']] ?? [];
            $catalogMatches = $aliases === [$sku];
            if (!$catalogMatches || $sku === '') {
                foreach ($this->getItemSkus($sku, $aliases) as $alias) {
                    $quantities[$alias] = null;
                }
                continue;
            }
            // Composite and refunded items can require parent or financial/source history to
            // distinguish fulfillment from an actual reservation release.
            if ($item['parent_item_id'] !== null || $item['qty_ordered'] === null
                || !in_array($item['product_type'], self::DIRECT_TYPES, true)
                || $this->assessment->units($item['qty_refunded']) !== 0
            ) {
                $quantities[$sku] = null;
                continue;
            }
            if (array_key_exists($sku, $quantities) && $quantities[$sku] === null) {
                continue;
            }

            $isVirtual = (bool) ($item['is_virtual']
                ?? in_array($item['product_type'], ['virtual', 'downloadable'], true));
            $fulfilled = $isVirtual ? $item['qty_invoiced'] : $item['qty_shipped'];
            $remaining = $this->assessment->units($item['qty_ordered'])
                - $this->assessment->units($item['qty_canceled'])
                - $this->assessment->units($fulfilled);
            $quantities[$sku] = $remaining < 0 ? null : ($quantities[$sku] ?? 0) - $remaining;
        }

        foreach ($quantities as $sku => $quantity) {
            if ($quantity === null) {
                continue;
            }
            try {
                if (!$this->configuration->execute((string) $sku, $stockId)->isManageStock()) {
                    $quantities[$sku] = null;
                }
            } catch (LocalizedException) {
                $quantities[$sku] = null;
            }
        }
        return $quantities;
    }
}
