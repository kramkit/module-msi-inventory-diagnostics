<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

/**
 * Evaluate linked source-item quantities independently of Magento's sales decision.
 */
class PhysicalAvailability
{
    /**
     * @param Quantity $quantity
     */
    public function __construct(private readonly Quantity $quantity)
    {
    }

    /**
     * Evaluate one physical SKU and retain evidence for every observed source.
     *
     * @param array $row
     * @param int $requested
     */
    public function line(array $row, int $requested): array
    {
        $hasSourceSnapshot = $row['source_qty'] !== null || $row['sources'] !== [];
        $sources = [];
        foreach ($row['sources'] as $source) {
            $units = $source['qty'] === null ? null : $this->quantity->fromSource((float)$source['qty']);
            $state = match (true) {
                !$source['linked'] => 'unlinked',
                $source['enabled'] === false => 'disabled',
                $source['in_stock'] === false => 'out_of_stock',
                $source['qty'] === null && $source['in_stock'] === null => 'missing_item',
                $source['enabled'] === null, $source['in_stock'] === null, $units === null => 'unknown',
                $units <= 0 => 'non_positive',
                default => 'eligible',
            };
            $available = match ($state) {
                'eligible' => $units,
                'unknown' => null,
                default => 0,
            };
            $sources[] = [
                'code' => $source['code'],
                'linked' => $source['linked'],
                'enabled' => $source['enabled'],
                'source_qty' => $units === null ? null : $this->quantity->format($units),
                'eligible_qty' => $available === null ? null : $this->quantity->format($available),
                'covers_line' => $available === null ? null : $available >= $requested,
                'state' => $state,
            ];
        }

        return $this->summarize($sources, $hasSourceSnapshot, $requested);
    }

    /**
     * Recalculate a line from the original observations with one source removed.
     *
     * @param array $line
     * @param string $excludedSource
     * @param string $requested
     */
    public function withoutSource(array $line, string $excludedSource, string $requested): array
    {
        $remaining = array_values(array_filter(
            $line['sources'],
            static fn (array $source): bool => $source['code'] !== $excludedSource
        ));
        return $this->summarize($remaining, $line['source_snapshot'], $this->quantity->parse($requested));
    }

    /**
     * Sum exact eligible quantities and preserve incomplete observations.
     *
     * @param array $sources
     * @param bool $hasSourceSnapshot
     * @param int $requested
     */
    private function summarize(array $sources, bool $hasSourceSnapshot, int $requested): array
    {
        $known = $hasSourceSnapshot;
        $total = 0;
        foreach ($sources as $source) {
            $known = $known && $source['eligible_qty'] !== null;
            if ($source['state'] === 'eligible') {
                $total += $this->quantity->parse($source['eligible_qty']);
            }
        }
        return [
            'status' => match (true) {
                $total >= $requested => 'covered',
                $known => 'shortage',
                default => 'unknown',
            },
            'eligible_qty' => $hasSourceSnapshot ? $this->quantity->format($total) : null,
            'eligible_qty_complete' => $known,
            'shortage_qty' => $known ? $this->quantity->format(max(0, $requested - $total)) : null,
            'sources' => $sources,
            'source_snapshot' => $hasSourceSnapshot,
        ];
    }

    /**
     * Intersect source coverage and detect contradictory source snapshots.
     *
     * @param array $lines
     * @param bool $mixedStocks
     */
    public function basket(array $lines, bool $mixedStocks): array
    {
        $physicalLines = array_filter($lines, static fn (array $line): bool => $line['type'] === 'simple');
        $unresolved = count($physicalLines) !== count(array_filter(
            $lines,
            static fn (array $line): bool => $line['physical']['status'] !== 'non_physical'
        ));
        $consistent = !$mixedStocks;
        $snapshot = null;
        $statuses = array_column(array_column($physicalLines, 'physical'), 'status');
        $coverage = [];
        $unobserved = 0;
        foreach ($physicalLines as $line) {
            $physical = $line['physical'];
            if (!$physical['source_snapshot']) {
                ++$unobserved;
                continue;
            }
            $linked = [];
            foreach ($physical['sources'] as $source) {
                if (!$source['linked']) {
                    continue;
                }
                $code = $source['code'];
                $linked[$code] = $source['enabled'];
                $coverage[$code] ??= ['code' => $code, 'covered_lines' => 0, 'unknown_lines' => 0];
                $coverage[$code]['covered_lines'] += (int)($source['covers_line'] === true);
                $coverage[$code]['unknown_lines'] += (int)($source['covers_line'] === null);
            }
            ksort($linked, SORT_STRING);
            $snapshot ??= $linked;
            $consistent = $consistent && $snapshot === $linked;
        }
        $lineCount = count($physicalLines);
        foreach ($coverage as $code => $source) {
            $coverage[$code]['unknown_lines'] += $unobserved;
        }
        $common = [];
        $possible = false;
        if ($consistent && !$unresolved && $lineCount > 0) {
            foreach ($coverage as $source) {
                if ($source['covered_lines'] === $lineCount) {
                    $common[] = $source['code'];
                }
                $possible = $possible || $source['covered_lines'] + $source['unknown_lines'] === $lineCount;
            }
        }

        return [
            'status' => match (true) {
                !$consistent => 'inconsistent',
                $unresolved => 'unknown',
                $lineCount === 0 => 'no_physical_lines',
                $common !== [] => 'single_source',
                in_array('shortage', $statuses, true) => 'shortage',
                $possible, in_array('unknown', $statuses, true) => 'unknown',
                default => 'split_required',
            },
            'physical_line_count' => $lineCount,
            'common_sources' => $common,
            'source_coverage' => $consistent ? array_values($coverage) : [],
        ];
    }
}
