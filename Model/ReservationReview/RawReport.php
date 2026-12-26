<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\ReservationReview;

use Magento\Framework\Exception\InputException;

class RawReport
{
    public const MAX_BYTES = 65536;
    public const MAX_LINES = 100;
    public const MAX_ORDERS = 10;
    public const QUANTITY_SCALE = 1000000;

    /**
     * Parse bounded native raw output without normalizing order or SKU identifiers.
     *
     * @param string $input
     * @return array<int, array>
     */
    public function parse(string $input): array
    {
        if (strlen($input) > self::MAX_BYTES) {
            throw new InputException(__('Paste at most %1 bytes of raw output.', self::MAX_BYTES));
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $input));
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (count($lines) > self::MAX_LINES) {
            throw new InputException(__('Paste at most %1 lines at a time.', self::MAX_LINES));
        }

        $rows = $orders = $groups = [];
        foreach ($lines as $index => $line) {
            if (trim($line, " \t") === '') {
                continue;
            }
            $row = $this->parseLine($line) + ['line' => $index + 1];
            $rows[$index] = $row;
            if (!isset($row['increment_id'])) {
                continue;
            }
            $orders[$row['increment_id']] = true;
            $groupKey = $row['increment_id'] . "\0" . $row['sku'] . "\0" . $row['stock_id'];
            $groups[$groupKey][] = $index;
        }
        if ($rows === []) {
            throw new InputException(__('Paste at least one raw discrepancy line.'));
        }
        if (count($orders) > self::MAX_ORDERS) {
            throw new InputException(__('Review at most %1 distinct order numbers at a time.', self::MAX_ORDERS));
        }

        foreach ($groups as $indices) {
            if (count($indices) < 2) {
                continue;
            }
            $quantities = array_map(static fn (int $index): int => $rows[$index]['reported_units'], $indices);
            $status = count(array_unique($quantities)) === 1 ? 'duplicate' : 'conflicting';
            foreach ($indices as $index) {
                $rows[$index]['status'] = $status;
            }
        }
        return $this->flagOppositeQuantities($rows);
    }

    /**
     * Relate exact opposites in the paste without merging stock balances or inferring a transfer.
     *
     * @param array $rows
     */
    private function flagOppositeQuantities(array $rows): array
    {
        $stocks = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'pending') {
                $key = $row['increment_id'] . "\0" . $row['sku'];
                $stocks[$key][$row['reported_units']][] = $row['stock_id'];
            }
        }
        foreach ($rows as $index => $row) {
            if ($row['status'] !== 'pending') {
                continue;
            }
            $key = $row['increment_id'] . "\0" . $row['sku'];
            $opposites = $stocks[$key][-$row['reported_units']] ?? [];
            if ($opposites !== []) {
                $rows[$index]['opposite_stocks'] = $opposites;
            }
        }
        return $rows;
    }

    /**
     * Parse the four fields without guessing where an unescaped colon belongs.
     *
     * @param string $line
     */
    private function parseLine(string $line): array
    {
        if (!mb_check_encoding($line, 'UTF-8') || preg_match('/\p{Cc}/u', $line)) {
            return ['status' => 'invalid'];
        }
        $delimiterCount = substr_count($line, ':');
        if ($delimiterCount !== 3) {
            return ['status' => $delimiterCount > 3 ? 'ambiguous_line' : 'invalid'];
        }

        [$incrementId, $sku, $quantity, $stockId] = explode(':', $line);
        // The native CLI formats the signed result with %f, which follows the CLI decimal locale.
        if (trim($incrementId) === '' || mb_strlen($incrementId, 'UTF-8') > 50
            || $sku === '' || mb_strlen($sku, 'UTF-8') > 64
            || !preg_match('/\A([+-]?)(0|[1-9][0-9]{0,11})[.,]([0-9]{6})\z/', $quantity, $parts)
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', $stockId) || (int) $stockId > 4294967295
        ) {
            return ['status' => 'invalid'];
        }
        $units = (int) $parts[2] * self::QUANTITY_SCALE + (int) $parts[3];
        return [
            'status' => $units === 0 ? 'zero_reported' : 'pending',
            'increment_id' => $incrementId,
            'sku' => $sku,
            'stock_id' => (int) $stockId,
            'reported_units' => $parts[1] === '-' ? -$units : $units,
        ];
    }
}
