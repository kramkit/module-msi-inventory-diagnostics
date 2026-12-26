<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

/**
 * Build an illustrative allocation from a complete, sales-accepted inventory snapshot.
 */
class SourceAllocation
{
    private const MAX_EXACT_SOURCES = 10;
    private const MAX_GREEDY_SELECTIONS = 64;

    /**
     * @param Quantity $quantity
     */
    public function __construct(private readonly Quantity $quantity)
    {
    }

    /**
     * Prefer a common source, then minimize the number of sources within a bounded search.
     *
     * @param array $physical
     * @param string $salesStatus
     * @param array $lines
     */
    public function suggest(array $physical, string $salesStatus, array $lines): ?array
    {
        if ($salesStatus !== 'accepted' || !in_array($physical['status'], ['single_source', 'split_required'], true)) {
            return null;
        }

        $skus = [];
        $needs = [];
        $pool = [];
        foreach ($lines as $line) {
            if ($line['type'] !== 'simple') {
                continue;
            }
            if (!$line['physical']['eligible_qty_complete'] || $line['sales']['requested_salable'] !== true
                || !empty($line['sales']['messages'])
                || $line['sales']['salable_qty'] === null || $line['sales']['reservation_qty'] === null
            ) {
                return null;
            }
            $index = count($skus);
            $skus[$index] = $line['sku'];
            $needs[$index] = $this->quantity->parse($line['requested_qty']);
            $decimal = ($line['sales']['decimal_qty'] ?? null) === true;
            if (!$decimal && $needs[$index] % Quantity::SCALE !== 0) {
                return null;
            }
            foreach ($line['physical']['sources'] as $source) {
                if ($source['state'] !== 'eligible') {
                    continue;
                }
                $units = $this->quantity->parse($source['eligible_qty']);
                if (!$decimal) {
                    $units -= $units % Quantity::SCALE;
                }
                if ($units > 0) {
                    $code = $source['code'];
                    $pool[$code]['code'] = $code;
                    $pool[$code]['capacity'][$index] = min($needs[$index], $units);
                }
            }
        }
        ksort($pool, SORT_STRING);
        $pool = array_values($pool);

        $common = $physical['common_sources'];
        sort($common, SORT_STRING);
        if ($common !== []) {
            $index = array_search($common[0], array_column($pool, 'code'), true);
            if ($index === false) {
                return null;
            }
            $selected = [$index];
            $method = 'single_source';
        } elseif (count($pool) <= self::MAX_EXACT_SOURCES) {
            $selected = $this->smallestSubset($pool, $needs);
            $method = 'minimum_sources';
        } else {
            $selected = $this->greedy($pool, $needs);
            $method = 'greedy';
        }

        return $selected === null ? null : $this->format($pool, $selected, $skus, $needs, $method);
    }

    /**
     * Search by subset size and then source-code order for a deterministic minimum.
     *
     * @param array $pool
     * @param array $needs
     */
    private function smallestSubset(array $pool, array $needs): ?array
    {
        $units = array_sum($needs);
        for ($size = 2, $count = count($pool); $size <= $count; ++$size) {
            $subset = $this->findSubset($pool, $needs, $units, $size, 0);
            if ($subset !== null) {
                return $subset;
            }
        }
        return null;
    }

    /**
     * Try source combinations while carrying the unfilled quantity for each SKU.
     *
     * @param array $pool
     * @param array $needs
     * @param int $units
     * @param int $slots
     * @param int $offset
     */
    private function findSubset(array $pool, array $needs, int $units, int $slots, int $offset): ?array
    {
        if ($units === 0) {
            return [];
        }
        if ($slots === 0) {
            return null;
        }

        for ($index = $offset, $last = count($pool) - $slots; $index <= $last; ++$index) {
            [$remaining, $used] = $this->consume($needs, $pool[$index]['capacity']);
            if ($used === 0) {
                continue;
            }
            $tail = $this->findSubset($pool, $remaining, $units - $used, $slots - 1, $index + 1);
            if ($tail !== null) {
                return [$index, ...$tail];
            }
        }

        return null;
    }

    /**
     * Prefer sources that complete more remaining lines, then sources that cover more remaining units.
     *
     * @param array $pool
     * @param array $needs
     */
    private function greedy(array $pool, array $needs): ?array
    {
        $selected = [];
        $units = array_sum($needs);
        while ($units > 0 && count($selected) < self::MAX_GREEDY_SELECTIONS) {
            $best = null;
            $bestScore = [0, 0];
            $bestRemaining = [];
            foreach ($pool as $index => $source) {
                if (isset($selected[$index])) {
                    continue;
                }
                [$remaining, $used, $completed] = $this->consume($needs, $source['capacity']);
                if ([$completed, $used] > $bestScore) {
                    $best = $index;
                    $bestScore = [$completed, $used];
                    $bestRemaining = $remaining;
                }
            }
            if ($best === null) {
                return null;
            }
            $selected[$best] = true;
            $needs = $bestRemaining;
            $units -= $bestScore[1];
        }

        return $units === 0 ? array_keys($selected) : null;
    }

    /**
     * Subtract only the units each SKU can use from this source.
     *
     * @param array $needs
     * @param array $capacity
     */
    private function consume(array $needs, array $capacity): array
    {
        $used = 0;
        $completed = 0;
        foreach ($capacity as $index => $units) {
            $take = min($units, $needs[$index]);
            $needs[$index] -= $take;
            $used += $take;
            $completed += (int)($take > 0 && $needs[$index] === 0);
        }

        return [$needs, $used, $completed];
    }

    /**
     * Use the largest available quantities first to avoid splitting a SKU unnecessarily.
     *
     * @param array $pool
     * @param array $selected
     * @param array $skus
     * @param array $needs
     * @param string $method
     */
    private function format(array $pool, array $selected, array $skus, array $needs, string $method): ?array
    {
        $used = [];
        $lines = [];
        foreach ($skus as $index => $sku) {
            $lines[$index] = ['sku' => $sku, 'assignments' => []];
            $capacities = [];
            foreach ($selected as $source) {
                $capacities[$source] = $pool[$source]['capacity'][$index] ?? 0;
            }
            arsort($capacities, SORT_NUMERIC);
            foreach ($capacities as $source => $available) {
                $take = min($available, $needs[$index]);
                if ($take === 0) {
                    break;
                }
                $code = $pool[$source]['code'];
                $lines[$index]['assignments'][] = ['source' => $code, 'qty' => $this->quantity->format($take)];
                $needs[$index] -= $take;
                $used[$source] = true;
            }
            if ($needs[$index] !== 0) {
                return null;
            }
        }
        $codes = [];
        foreach ($selected as $source) {
            if (isset($used[$source])) {
                $codes[] = $pool[$source]['code'];
            }
        }

        return ['method' => $method, 'source_count' => count($codes), 'sources' => $codes, 'lines' => $lines];
    }
}
