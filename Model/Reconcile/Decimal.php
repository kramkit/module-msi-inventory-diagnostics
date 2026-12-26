<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Reconcile;

/**
 * Compare MSI DECIMAL(12,4) values as integers in units of 0.0001.
 */
class Decimal
{
    private const SCALE = 10000;

    /**
     * Accept plain signed decimals within Magento's source item precision.
     *
     * @param string $value
     */
    public function units(string $value): ?int
    {
        if (!preg_match('/\A(-?)([0-9]{1,8})(?:\.([0-9]{1,4}))?\z/', $value, $parts)) {
            return null;
        }

        $units = (int)$parts[2] * self::SCALE + (int)str_pad($parts[3] ?? '', 4, '0');
        return $parts[1] === '-' ? -$units : $units;
    }

    /**
     * Render every decimal to four places without rounding or locale conversion.
     *
     * @param int $units
     * @param bool $signed
     */
    public function format(int $units, bool $signed = false): string
    {
        $absolute = abs($units);
        $sign = $units < 0 ? '-' : ($signed && $units > 0 ? '+' : '');
        return $sign . sprintf('%d.%04d', intdiv($absolute, self::SCALE), $absolute % self::SCALE);
    }
}
