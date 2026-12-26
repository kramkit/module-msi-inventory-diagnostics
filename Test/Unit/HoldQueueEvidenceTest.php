<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Evidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HoldQueueEvidenceTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testClassifiesOnlyAttributableNonzeroBalances(
        string $lifecycle,
        ?int $net,
        ?int $expected,
        int $events,
        string $status
    ): void {
        $balance = ['sku' => 'ÄLP-40', 'stock_id' => 1, 'net' => $net, 'events' => $events, 'expected' => $expected];
        $result = (new Evidence())->summarize($this->trace($lifecycle, [$balance]), '');

        self::assertSame($status, $result['status']);
        self::assertSame($status === 'no_retained' ? [] : [$balance], $result['balances']);
    }

    public static function outcomes(): array
    {
        return [
            ['open', -10000, -10000, 1, 'open_hold'],
            ['open', -10000, -20000, 1, 'open_review'],
            ['open', -10000, null, 1, 'open_review'],
            ['open', 10000, 0, 1, 'open_positive'],
            ['final', -10000, 0, 1, 'final_nonzero'],
            ['final', 10000, 0, 1, 'final_nonzero'],
            ['final', 0, 0, 2, 'no_retained'],
            ['open', 0, -10000, 2, 'no_retained'],
            ['open', 0, -10000, 0, 'no_retained'],
        ];
    }

    public function testDoesNotNetAcrossStocksOrSkus(): void
    {
        $balances = [
            ['sku' => 'ÄLP-40', 'stock_id' => 7, 'net' => 10000, 'events' => 1, 'expected' => 0],
            ['sku' => 'ÄLP-40', 'stock_id' => 9, 'net' => -10000, 'events' => 1, 'expected' => 0],
            ['sku' => 'NEUTRAL', 'stock_id' => 7, 'net' => -10000, 'events' => 1, 'expected' => 0],
        ];
        $evidence = new Evidence();
        $trace = $this->trace('final', $balances);

        $result = $evidence->summarize($trace, 'ÄLP-40');
        self::assertSame('final_nonzero', $result['status']);
        self::assertSame(array_slice($balances, 0, 2), $result['balances']);
        self::assertSame('partial', $evidence->summarize($trace, 'älp-40')['status']);
    }

    public function testDoesNotPromoteSampledOrDisplayTruncatedBalances(): void
    {
        $evidence = new Evidence();
        $trace = $this->trace('final', [
            ['sku' => 'ÄLP-40', 'stock_id' => 7, 'net' => 10000, 'events' => 1, 'expected' => 0],
        ]);
        $trace['coverage'] = ['reservations'];
        self::assertSame($evidence->partial('trace_coverage'), $evidence->summarize($trace, ''));

        $trace['coverage'] = [];
        $trace['balance_count'] = 3;
        self::assertSame($evidence->partial('trace_coverage'), $evidence->summarize($trace, ''));
    }

    public function testKeepsExpectedButUnobservedHoldAlongsideOtherBalances(): void
    {
        $evidence = new Evidence();
        $missing = [
            'sku' => 'ÄLP-40', 'stock_id' => 7, 'net' => 0, 'events' => 0, 'expected' => -10000, 'difference' => 10000,
        ];
        $normal = [
            'sku' => 'BRÜ-20', 'stock_id' => 7, 'net' => -5000, 'events' => 1, 'expected' => -5000, 'difference' => 0,
        ];
        $positive = [
            'sku' => 'NEUTRAL', 'stock_id' => 7, 'net' => 5000, 'events' => 1, 'expected' => 0, 'difference' => 5000,
        ];
        $result = $evidence->summarize($this->trace('open', [$normal, $missing]), '');
        self::assertSame('missing_hold', $result['status']);
        self::assertSame([$missing, $normal], $result['balances']);

        $result = $evidence->summarize($this->trace('open', [$normal, $missing, $positive]), '');
        self::assertSame('open_positive', $result['status']);
        self::assertSame([$positive, $missing, $normal], $result['balances']);

        $trace = $this->trace('open', [$missing]);
        $trace['coverage'] = ['references'];
        self::assertSame($evidence->partial('trace_coverage'), $evidence->summarize($trace, ''));
    }

    private function trace(string $lifecycle, array $balances): array
    {
        return [
            'coverage' => [],
            'balance_count' => count($balances),
            'searched_skus' => array_column($balances, 'sku'),
            'lifecycle' => $lifecycle,
            'current_stock' => ['id' => 1],
            'balances' => $balances,
        ];
    }
}
