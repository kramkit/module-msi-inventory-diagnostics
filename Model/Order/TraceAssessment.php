<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\Sales\Model\Order;

class TraceAssessment
{
    private const DISPLAY_LIMIT = 200;
    private const SCALE = 10000;
    private const FINAL_STATES = [Order::STATE_COMPLETE, Order::STATE_CLOSED, Order::STATE_CANCELED];
    private const OPEN_STATES = [
        Order::STATE_NEW,
        Order::STATE_PENDING_PAYMENT,
        Order::STATE_PROCESSING,
        Order::STATE_HOLDED,
        Order::STATE_PAYMENT_REVIEW,
    ];

    /**
     * @param ReservationReference $references
     */
    public function __construct(private readonly ReservationReference $references)
    {
    }

    /**
     * Determine lifecycle from native order state independently of display status.
     *
     * @param string $state
     */
    public function lifecycle(string $state): string
    {
        return match (true) {
            in_array($state, self::FINAL_STATES, true) => 'final',
            in_array($state, self::OPEN_STATES, true) => 'open',
            default => 'unknown',
        };
    }

    /**
     * Convert Magento's fixed four decimal places to integer units for exact signed totals.
     *
     * @param int|float|string|null $quantity
     */
    public function units(int|float|string|null $quantity): int
    {
        return (int) round((float) $quantity * self::SCALE);
    }

    /**
     * Combine exact persisted quantities and separately computed outstanding expectations.
     *
     * @param array $snapshot
     * @param array $rows
     * @param int|null $currentStockId
     * @param array<string,?int> $expected Signed integer units from the current order and stock.
     * @param string[] $coverage Evidence limits detected by the reader.
     */
    public function summarize(
        array $snapshot,
        array $rows,
        ?int $currentStockId,
        array $expected,
        array $coverage
    ): array {
        $order = $snapshot['order'];
        $life = $this->lifecycle((string) $order['state']);
        $groups = $movements = $observedStocks = [];
        $unresolved = 0;
        foreach ($rows as $row) {
            $classification = $this->references->classify(
                $row['metadata'],
                (int) $order['entity_id'],
                $order['increment_id'],
                $snapshot['unique_increment']
            );
            if ($classification['reference'] === 'unresolved') {
                ++$unresolved;
                continue;
            }
            if ($classification['reference'] === 'unrelated') {
                continue;
            }

            $sku = $row['sku'];
            $stockId = (int) $row['stock_id'];
            $quantity = $this->units($row['quantity']);
            $groups[$sku][$stockId] ??= ['net' => 0, 'count' => 0];
            $groups[$sku][$stockId]['net'] += $quantity;
            ++$groups[$sku][$stockId]['count'];
            $observedStocks[$stockId] = $stockId;
            $movements[] = $classification + [
                'reservation_id' => (int) $row['reservation_id'],
                'sku' => $sku,
                'stock_id' => $stockId,
                'quantity' => $quantity,
            ];
        }

        if ($unresolved > 0) {
            $coverage[] = 'references';
        }
        if ($life === 'open' && $currentStockId !== null) {
            foreach ($expected as $sku => $quantity) {
                $groups[$sku][$currentStockId] ??= ['net' => null, 'count' => 0];
            }
        }

        $differentStocks = $currentStockId === null ? [] : array_values(array_diff($observedStocks, [$currentStockId]));
        sort($differentStocks, SORT_NUMERIC);
        $balances = [];
        $mismatches = 0;
        $outstanding = false;
        $unknownBalances = false;
        foreach ($groups as $sku => $stocks) {
            $skuSpansStocks = $currentStockId !== null && array_diff(array_keys($stocks), [$currentStockId]) !== [];
            foreach ($stocks as $stockId => $observed) {
                $target = match (true) {
                    $life === 'final' => 0,
                    $life === 'open' && $stockId === $currentStockId && !$skuSpansStocks => $expected[$sku] ?? null,
                    default => null,
                };
                $net = $observed['net'] ?? ($coverage === [] ? 0 : null);
                $difference = $coverage === [] && $net !== null && $target !== null ? $net - $target : null;
                $mismatches += (int) ($difference !== null && $difference !== 0);
                $outstanding = $outstanding || ($target !== null && $target < 0);
                $unknownBalances = $unknownBalances || $target === null;
                $balances[] = [
                    'sku' => (string) $sku,
                    'stock_id' => $stockId,
                    'net' => $net,
                    'events' => $observed['count'],
                    'expected' => $target,
                    'difference' => $difference,
                ];
            }
        }

        usort($movements, static fn (array $left, array $right): int =>
            $right['reservation_id'] <=> $left['reservation_id']);
        usort($balances, static fn (array $left, array $right): int =>
            [($left['difference'] ?? 0) === 0, $left['sku'], $left['stock_id']]
            <=> [($right['difference'] ?? 0) === 0, $right['sku'], $right['stock_id']]);
        $status = match (true) {
            $coverage !== [] => 'incomplete',
            $mismatches > 0 => 'review_balance',
            $differentStocks !== [] || count($observedStocks) > 1 => 'review_stock',
            $movements === [] => 'no_retained',
            $life === 'unknown' || $unknownBalances => 'review_lifecycle',
            $outstanding => 'outstanding',
            default => 'balanced',
        };

        return [
            'status' => $status,
            'lifecycle' => $life,
            'coverage' => $coverage,
            'different_stocks' => $differentStocks,
            'stock_count' => count($observedStocks),
            'mismatch_count' => $mismatches,
            'unresolved_count' => $unresolved,
            'movement_count' => count($movements),
            'movements' => array_slice($movements, 0, self::DISPLAY_LIMIT),
            'balance_count' => count($balances),
            'balances' => array_slice($balances, 0, self::DISPLAY_LIMIT),
        ];
    }
}
