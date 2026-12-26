<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\RawReport;
use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\Review;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReservationReviewTest extends TestCase
{
    public function testMatchesOnlyExactOrderSkuStockAndReversesTraceSign(): void
    {
        $investigate = $this->createMock(Investigate::class);
        $investigate->expects(self::once())->method('execute')->with('00042', '')->willReturn($this->report([
            ['sku' => 'A', 'stock_id' => 1, 'difference' => -12500],
            ['sku' => 'A', 'stock_id' => 2, 'difference' => 20000],
            ['sku' => 'B', 'stock_id' => 1, 'difference' => 0],
            ['sku' => 'C', 'stock_id' => 1, 'difference' => null],
        ]));
        $rows = $this->review($investigate)->execute(
            "00042:A:1.250000:1\n00042:A:-2.000000:2\n00042:B:1.000000:1\n"
            . "00042:C:1.000000:1\n00042:a:1.250000:1\n00042:A:1.250000:9"
        );

        self::assertSame(
            ['consistent', 'consistent', 'changed', 'unsupported', 'unmatched', 'unmatched'],
            array_column($rows, 'status')
        );
        self::assertSame([1250000, -2000000, 0], array_column($rows, 'current_units'));
        self::assertSame(['3', '3', '3', '3', '3', '3'], array_column($rows, 'store_id'));
    }

    #[DataProvider('evidenceLimits')]
    public function testIncompleteEvidenceDoesNotProduceAComparison(array $coverage): void
    {
        $investigate = $this->createStub(Investigate::class);
        $investigate->method('execute')->willReturn(array_replace($this->report([
            ['sku' => 'A', 'stock_id' => 1, 'difference' => -12500],
        ]), ['coverage' => $coverage]));

        $row = $this->review($investigate)->execute('00042:A:1.250000:1')[0];

        self::assertSame('incomplete', $row['status']);
        self::assertArrayNotHasKey('current_units', $row);
    }

    public static function evidenceLimits(): array
    {
        return [
            [['sku_collation']],
            [['reservations']],
            [['reservations_changed']],
            [['references']],
            [['stocks']],
            [['order_changed']],
            [['mapping_differs']],
        ];
    }

    public function testMissingHistoryCannotConfirmThatOppositeDiscrepanciesWereResolved(): void
    {
        $investigate = $this->createStub(Investigate::class);
        $investigate->method('execute')->willReturn(array_replace($this->report([]), [
            'status' => 'no_retained',
            'searched_skus' => ['A'],
        ]));
        $rows = $this->review($investigate)->execute("00042:A:2.000000:2\n00042:A:-2.000000:1\n00042:B:2.000000:1");

        self::assertSame(['no_retained', 'no_retained', 'unmatched'], array_column($rows, 'status'));
        self::assertSame([[1], [2]], array_column($rows, 'opposite_stocks'));
        self::assertSame([], array_column($rows, 'current_units'));
    }

    public function testOmittedBalancesPreventInferringAnAbsentTuple(): void
    {
        $investigate = $this->createStub(Investigate::class);
        $investigate->method('execute')->willReturn(array_replace($this->report([]), ['balance_count' => 201]));

        self::assertSame('incomplete', $this->review($investigate)->execute('00042:A:1.250000:1')[0]['status']);
    }

    public function testAmbiguousPasteLinesDoNotStartReadsAndUnresolvedOrderCannotLink(): void
    {
        $investigate = $this->createMock(Investigate::class);
        $investigate->expects(self::once())->method('execute')->with('00042', '')
            ->willThrowException(new InputException(__('Order could not be resolved.')));
        $rows = $this->review($investigate)->execute(
            "00042:A:1.250000:1\n00043:B:1.250000:1\n00043:B:1.250000:1\n00044:B:C:1.250000:1"
        );

        self::assertSame(
            ['order_unresolved', 'duplicate', 'duplicate', 'ambiguous_line'],
            array_column($rows, 'status')
        );
        self::assertSame([], array_column($rows, 'store_id'));
    }

    public function testAnEquivalentlyCollatedOrderNumberCannotBeUsed(): void
    {
        $investigate = $this->createStub(Investigate::class);
        $investigate->method('execute')->willReturn(array_replace($this->report([]), [
            'order' => ['increment_id' => 'É-42', 'store_id' => 3],
        ]));

        $row = $this->review($investigate)->execute('E-42:A:1.250000:1')[0];

        self::assertSame('order_unresolved', $row['status']);
        self::assertArrayNotHasKey('store_id', $row);
    }

    public function testElapsedBudgetRejectsLateEvidenceAndPreventsStartingAnotherOrder(): void
    {
        $investigate = $this->createMock(Investigate::class);
        $investigate->expects(self::once())->method('execute')->with('00042', '')->willReturn($this->report([]));
        $review = $this->getMockBuilder(Review::class)->setConstructorArgs([
            $this->createStub(Access::class), new RawReport(), $investigate,
        ])->onlyMethods(['now'])->getMock();
        $review->expects(self::exactly(4))->method('now')->willReturn(0, 1000000000, 5100000000, 5100000000);

        $rows = $review->execute("00042:A:1.250000:1\n00042:B:1.250000:1\n42:C:1.250000:1");

        self::assertSame(['time_limit', 'time_limit', 'time_limit'], array_column($rows, 'status'));
    }

    public function testPermissionIsRequiredBeforeParsingOrReading(): void
    {
        $access = $this->createMock(Access::class);
        $access->expects(self::once())->method('assertAllowed')
            ->willThrowException(new AuthorizationException(__('Access denied.')));
        $parser = $this->createMock(RawReport::class);
        $parser->expects(self::never())->method('parse');
        $investigate = $this->createMock(Investigate::class);
        $investigate->expects(self::never())->method('execute');

        $this->expectException(AuthorizationException::class);
        (new Review($access, $parser, $investigate))->execute('00042:A:1.250000:1');
    }

    private function review(Investigate $investigate): Review
    {
        return new Review($this->createStub(Access::class), new RawReport(), $investigate);
    }

    private function report(array $balances): array
    {
        return [
            'order' => ['increment_id' => '00042', 'store_id' => 3],
            'coverage' => [],
            'status' => 'review_balance',
            'balances' => $balances,
            'balance_count' => count($balances),
        ];
    }
}
