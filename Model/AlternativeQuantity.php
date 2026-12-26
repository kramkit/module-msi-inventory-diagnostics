<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;

class AlternativeQuantity
{
    private const SCALE = 10000;
    private const MAX_QUANTITY = 99999999.9999;

    /**
     * @param IsProductSalableForRequestedQtyInterface $requestedSalability
     */
    public function __construct(private readonly IsProductSalableForRequestedQtyInterface $requestedSalability)
    {
    }

    /**
     * Confirm one alternative in the caller's active store and customer-group context.
     *
     * @param string $sku
     * @param array $row
     * @param float $requested
     */
    public function find(string $sku, array $row, float $requested): ?float
    {
        $stockId = $row['stock_id'] ?? null;
        if (($row['assigned'] ?? null) !== true || ($row['enabled'] ?? null) !== true
            || ($row['salable'] ?? null) !== true || ($row['requested_salable'] ?? null) !== false
            || !is_int($stockId) || $stockId <= 0 || !is_finite($requested)
            || $requested <= 0 || $requested > self::MAX_QUANTITY || round($requested, 4) !== $requested
        ) {
            return null;
        }

        foreach ($this->candidates($row, $requested) as $candidate) {
            try {
                if ($this->requestedSalability->execute($sku, $stockId, $candidate)->isSalable()) {
                    return $candidate;
                }
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    /**
     * Try the closest lattice points and the smallest eligible amount, with at most three native checks.
     *
     * @param array $row
     * @param float $requested
     * @return float[]
     */
    private function candidates(array $row, float $requested): array
    {
        $step = $this->step($row);
        $min = max(0.0, $this->number($row['min_sale_qty'] ?? null) ?? 0.0);
        $max = $this->number($row['max_sale_qty'] ?? null) ?: self::MAX_QUANTITY;
        $balance = $this->balanceLimit($row);
        $max = min($max, $balance ?? self::MAX_QUANTITY, self::MAX_QUANTITY);
        if ($step === null || $max <= 0 || $min > $max) {
            return [];
        }

        $minUnits = $this->units($min);
        $maxUnits = $this->units($max);
        $minUnits += ($minUnits / self::SCALE < $min) ? 1 : 0;
        $maxUnits -= ($maxUnits / self::SCALE > $max) ? 1 : 0;
        $first = max(1, intdiv(max(0, $minUnits) + $step - 1, $step));
        $last = intdiv($maxUnits, $step);
        if ($first > $last) {
            return [];
        }

        $requestUnits = $this->units($requested);
        $below = min($last, intdiv($requestUnits - 1, $step));
        $above = max($first, intdiv($requestUnits, $step) + 1);
        $candidates = [];
        foreach (array_unique([$below, $above, $first]) as $multiple) {
            $units = $multiple * $step;
            if ($multiple >= $first && $multiple <= $last && $units !== $requestUnits) {
                $candidates[] = $units;
            }
        }
        usort($candidates, static fn (int $left, int $right): int =>
            (abs($left - $requestUnits) <=> abs($right - $requestUnits)) ?: ($left <=> $right));

        return array_map(static fn (int $units): float => $units / self::SCALE, $candidates);
    }

    /**
     * Find the common step for quantity increments and the allowed decimal precision.
     *
     * @param array $row
     */
    private function step(array $row): ?int
    {
        $precisionStep = ($row['decimal_qty'] ?? null) === true ? 1 : self::SCALE;
        $increment = $this->number($row['qty_increment'] ?? null) ?? 0.0;
        if ($increment === 0.0) {
            return $precisionStep;
        }
        if ($increment < 0 || $increment > self::MAX_QUANTITY || round($increment, 4) !== $increment) {
            return null;
        }

        $incrementUnits = $this->units($increment);
        $divisor = $incrementUnits;
        $remainder = $precisionStep;
        while ($remainder !== 0) {
            [$divisor, $remainder] = [$remainder, $divisor % $remainder];
        }

        return intdiv($incrementUnits, $divisor) * $precisionStep;
    }

    /**
     * Use observed balances when stock policy limits availability.
     *
     * @param array $row
     */
    private function balanceLimit(array $row): ?float
    {
        $backorders = $row['backorders'] ?? null;
        $threshold = $this->number($row['threshold'] ?? null);
        if (($row['manage_stock'] ?? null) === false
            || (in_array($backorders, [
                StockItemConfigurationInterface::BACKORDERS_YES_NONOTIFY,
                StockItemConfigurationInterface::BACKORDERS_YES_NOTIFY,
            ], true) && ($threshold === null || $threshold >= 0))
        ) {
            return null;
        }

        $stockBalance = $this->number($row['salable_qty'] ?? null)
            ?? $this->number($row['calculated_qty'] ?? null);
        $sourceQuantity = $this->number($row['source_qty'] ?? null);
        $reservations = $this->number($row['reservation_qty'] ?? null);
        if ($sourceQuantity === null || $reservations === null || $threshold === null) {
            return $stockBalance;
        }

        $sourceBalance = round($sourceQuantity + $reservations - $threshold, 4);
        return $stockBalance === null ? $sourceBalance : min($stockBalance, $sourceBalance);
    }

    /**
     * Convert a quantity to four-decimal units for increment arithmetic.
     *
     * @param float $quantity
     */
    private function units(float $quantity): int
    {
        return (int) round($quantity * self::SCALE);
    }

    /**
     * Preserve missing and unreadable observations separately from a measured zero.
     *
     * @param mixed $value
     */
    private function number(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite($value) ? (float) $value : null;
    }
}
