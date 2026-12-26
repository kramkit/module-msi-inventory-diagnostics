<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\InventoryApi\Api\Data\SourceItemInterface;

class SourceProbe
{
    /**
     * @param SourceStatus $status
     */
    public function __construct(private readonly SourceStatus $status)
    {
    }

    /**
     * Join stock links and SKU items while preserving source priority and missing assignments.
     *
     * @param string $sku
     * @param int $stockId
     */
    public function execute(string $sku, int $stockId): array
    {
        try {
            $links = $this->status->linked($stockId);
            $sourceItems = $this->status->items($sku);
        } catch (\OverflowException) {
            return ['sources' => [], 'source_qty' => null, 'unavailable' => ['sources', 'source_qty']];
        }

        $items = [];
        foreach ($sourceItems as $item) {
            $items[$this->requireCode($item['source_code'])] = $item;
        }

        $rows = [];
        $sourceQty = 0.0;
        $quantityKnown = true;
        $detailsKnown = true;
        foreach ($links as $key => $enabled) {
            $detailsKnown = $detailsKnown && $enabled !== null;
            $code = $this->requireCode((string)$key);
            $item = $items[$code] ?? null;
            $row = $this->row($code, true, $enabled, $item);
            $rows[] = $row;
            unset($items[$code]);

            if ($item === null || $row['enabled'] === false || $row['in_stock'] === false) {
                continue;
            }
            if ($row['enabled'] === null || $row['in_stock'] === null || $row['qty'] === null) {
                $quantityKnown = false;
                continue;
            }
            $sourceQty += $row['qty'];
        }

        ksort($items, SORT_STRING);
        foreach ($items as $key => $item) {
            $enabled = $item['enabled'] === null ? null : (bool)$item['enabled'];
            $detailsKnown = $detailsKnown && $enabled !== null;
            $rows[] = $this->row((string)$key, false, $enabled, $item);
        }

        $unavailable = $detailsKnown ? [] : ['sources'];
        if (!$quantityKnown) {
            $unavailable[] = 'source_qty';
        }

        return [
            'sources' => $rows,
            'source_qty' => $quantityKnown ? $sourceQty : null,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * Describe source status and item status independently.
     *
     * @param string $code
     * @param bool $linked
     * @param bool|null $enabled
     * @param array|null $item
     */
    private function row(string $code, bool $linked, ?bool $enabled, ?array $item): array
    {
        $status = $item['status'] ?? null;
        $qty = $item['quantity'] ?? null;
        return [
            'code' => $code,
            'linked' => $linked,
            'enabled' => $enabled,
            'in_stock' => $status === null ? null : (int)$status === SourceItemInterface::STATUS_IN_STOCK,
            'qty' => $qty === null ? null : (float)$qty,
        ];
    }

    /**
     * Reject incomplete source identities instead of merging unrelated items.
     *
     * @param string|null $code
     */
    private function requireCode(?string $code): string
    {
        if ($code === null || $code === '') {
            throw new \UnexpectedValueException();
        }

        return $code;
    }
}
