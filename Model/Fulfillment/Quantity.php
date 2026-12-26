<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

use Magento\Framework\Exception\InputException;

/**
 * Compare quantities in whole ten-thousandths, the precision of MSI source items.
 */
class Quantity
{
    public const MAX_UNITS = 999999999999;
    public const SCALE = 10000;

    /**
     * Read an exact positive decimal quantity.
     *
     * @param string $value
     */
    public function parse(string $value): int
    {
        if (!preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,4}))?\z/', $value, $parts)) {
            throw new InputException(__('Use 0.0001 to 99999999.9999 with up to four decimal places.'));
        }
        $units = (int)$parts[1] * self::SCALE + (int)str_pad($parts[2] ?? '', 4, '0');
        if ($units <= 0) {
            throw new InputException(__('Use 0.0001 to 99999999.9999 with up to four decimal places.'));
        }
        return $units;
    }

    /**
     * Convert Magento's numeric representation of a DECIMAL(12,4) value.
     *
     * @param float $value
     */
    public function fromSource(float $value): ?int
    {
        if (!is_finite($value) || abs($value) > self::MAX_UNITS / self::SCALE) {
            return null;
        }

        $units = (int)round($value * self::SCALE);
        return $units / (float)self::SCALE === $value ? $units : null;
    }

    /**
     * Format a decimal without floating-point arithmetic or scientific notation.
     *
     * @param int $units
     */
    public function format(int $units): string
    {
        $magnitude = abs($units);
        $whole = (string)intdiv($magnitude, self::SCALE);
        $fraction = rtrim(str_pad((string)($magnitude % self::SCALE), 4, '0', STR_PAD_LEFT), '0');
        return ($units < 0 ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }
}
