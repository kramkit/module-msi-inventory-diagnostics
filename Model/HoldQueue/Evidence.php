<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\HoldQueue;

class Evidence
{
    public const PRIORITY = [
        'final_nonzero' => 0,
        'open_positive' => 1,
        'missing_hold' => 2,
        'open_review' => 3,
        'open_hold' => 4,
        'partial' => 5,
        'no_retained' => 6,
    ];
    private const GROUP_LIMIT = 8;

    /**
     * Classify exact retained balances from the bounded order trace.
     *
     * @param array $trace
     * @param string $sku Exact, case-sensitive SKU when selected.
     */
    public function summarize(array $trace, string $sku): array
    {
        $complete = $trace['coverage'] === [] && $trace['balance_count'] === count($trace['balances']);
        if ($sku !== '' && !in_array($sku, $trace['searched_skus'], true)) {
            return $this->partial('sku_unverified');
        }
        if (!$complete) {
            return $this->partial('trace_coverage');
        }
        if ($trace['lifecycle'] === 'open' && $trace['current_stock'] === null) {
            return $this->partial('stock_unavailable');
        }
        if (!in_array($trace['lifecycle'], ['open', 'final'], true)) {
            return $this->partial('lifecycle_unavailable');
        }

        $open = $trace['lifecycle'] === 'open';
        $balances = array_values(array_filter(
            $trace['balances'],
            static fn (array $balance): bool => ($sku === '' || $balance['sku'] === $sku)
                && (
                    ($balance['events'] > 0 && $balance['net'] !== null && $balance['net'] !== 0)
                    || ($open && $balance['net'] === 0 && $balance['expected'] !== null && $balance['expected'] < 0
                        && ($balance['difference'] ?? 0) > 0)
                )
        ));
        $status = 'no_retained';
        if ($balances !== []) {
            $status = $open ? $this->openStatus($balances) : 'final_nonzero';
        }
        usort($balances, static fn (array $left, array $right): int =>
            [$left['net'] <= 0, $left['net'] < 0, $left['net'] === $left['expected'], $left['sku'], $left['stock_id']]
            <=> [
                $right['net'] <= 0,
                $right['net'] < 0,
                $right['net'] === $right['expected'],
                $right['sku'],
                $right['stock_id'],
            ]);

        return [
            'status' => $status,
            'reason' => '',
            'balances' => array_slice($balances, 0, self::GROUP_LIMIT),
            'balance_count' => count($balances),
        ];
    }

    /**
     * Preserve a coverage gap without presenting sample balances.
     *
     * @param string $reason
     */
    public function partial(string $reason): array
    {
        return ['status' => 'partial', 'reason' => $reason, 'balances' => [], 'balance_count' => 0];
    }

    /**
     * Prioritize unexplained positives, missing expected holds and unmatched negatives.
     *
     * @param array $balances
     */
    private function openStatus(array $balances): string
    {
        foreach ($balances as $balance) {
            if ($balance['net'] > 0) {
                return 'open_positive';
            }
        }
        foreach ($balances as $balance) {
            if ($balance['net'] === 0) {
                return 'missing_hold';
            }
        }
        foreach ($balances as $balance) {
            if ($balance['net'] !== $balance['expected']) {
                return 'open_review';
            }
        }
        return 'open_hold';
    }
}
