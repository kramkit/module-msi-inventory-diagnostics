<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\ReservationReview;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use Magento\Framework\Exception\InputException;

class Review
{
    private const QUERY_BUDGET_NS = 5000000000;
    private const MICRO_UNITS_PER_TRACE_UNIT = 100;

    /**
     * @param Access $access
     * @param RawReport $parser
     * @param Investigate $investigate
     */
    public function __construct(
        private readonly Access $access,
        private readonly RawReport $parser,
        private readonly Investigate $investigate
    ) {
    }

    /**
     * Compare the paste with current order traces, sharing one investigation per exact order number.
     *
     * @param string $input
     * @return array<int, array>
     */
    public function execute(string $input): array
    {
        $this->access->assertAllowed();
        $rows = $this->parser->parse($input);
        $orders = [];
        foreach ($rows as $index => $row) {
            if ($row['status'] === 'pending') {
                $orders[$row['increment_id']][] = $index;
            }
        }

        $deadline = $this->now() + self::QUERY_BUDGET_NS;
        foreach ($orders as $incrementId => $indices) {
            $report = null;
            $unavailable = 'time_limit';
            if ($this->now() < $deadline) {
                try {
                    $report = $this->investigate->execute((string)$incrementId, '');
                } catch (InputException) {
                    $unavailable = 'order_unresolved';
                }
                if ($this->now() >= $deadline) {
                    $report = null;
                    $unavailable = 'time_limit';
                }
            }
            foreach ($indices as $index) {
                $rows[$index] = $report === null
                    ? array_replace($rows[$index], ['status' => $unavailable])
                    : $this->compare($rows[$index], $report);
            }
        }
        return $rows;
    }

    /**
     * Read elapsed time independently of changes to the system clock.
     */
    protected function now(): int
    {
        return hrtime(true);
    }

    /**
     * Compare only an exact order, SKU and stock with complete independent evidence.
     *
     * @param array $row
     * @param array $report
     */
    private function compare(array $row, array $report): array
    {
        if ($report['order']['increment_id'] !== $row['increment_id']) {
            return array_replace($row, ['status' => 'order_unresolved']);
        }
        $row['store_id'] = (string)$report['order']['store_id'];
        if ($report['coverage'] !== [] || $report['status'] === 'incomplete') {
            return array_replace($row, ['status' => 'incomplete']);
        }
        if ($report['status'] === 'no_retained' && in_array($row['sku'], $report['searched_skus'], true)) {
            return array_replace($row, ['status' => 'no_retained']);
        }
        foreach ($report['balances'] as $balance) {
            if ($balance['sku'] !== $row['sku'] || $balance['stock_id'] !== $row['stock_id']) {
                continue;
            }
            if ($balance['difference'] === null) {
                return array_replace($row, ['status' => 'unsupported']);
            }
            // Raw output uses expected minus observed. Order trace uses observed minus expected.
            $row['current_units'] = -$balance['difference'] * self::MICRO_UNITS_PER_TRACE_UNIT;
            $row['status'] = $row['reported_units'] === $row['current_units'] ? 'consistent' : 'changed';
            return $row;
        }
        $row['status'] = $report['balance_count'] > count($report['balances']) ? 'incomplete' : 'unmatched';
        return $row;
    }
}
