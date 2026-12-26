<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Order\ReservationReference;
use KramKit\MsiInventoryDiagnostics\Model\Order\TraceAssessment;
use PHPUnit\Framework\TestCase;

final class OrderTraceAssessmentTest extends TestCase
{
    private TraceAssessment $assessment;

    protected function setUp(): void
    {
        $this->assessment = new TraceAssessment(new ReservationReference());
    }

    public function testPartialShipmentLeavesTheExpectedNegativeHold(): void
    {
        $rows = [
            $this->movement(1, 2, '-3.1250', 'order_placed'),
            $this->movement(2, 2, '1.1000', 'shipment_created'),
        ];
        $result = $this->assessment->summarize($this->order('processing'), $rows, 2, ['SKU' => -20250], []);

        self::assertSame('outstanding', $result['status']);
        self::assertSame(-20250, $result['balances'][0]['net']);
        self::assertSame(0, $result['balances'][0]['difference']);
        self::assertSame([2, 1], array_column($result['movements'], 'reservation_id'));
    }

    public function testFinalShipmentRefundAndCancellationCanReconcileExactly(): void
    {
        $rows = [
            $this->movement(1, 2, '-4.1250', 'order_placed'),
            $this->movement(2, 2, '2.0000', 'shipment_created'),
            $this->movement(3, 2, '0.1250', 'creditmemo_created'),
            $this->movement(4, 2, '2.0000', 'order_canceled'),
        ];
        $result = $this->assessment->summarize($this->order('closed'), $rows, 2, [], []);

        self::assertSame('balanced', $result['status']);
        self::assertSame(0, $result['balances'][0]['net']);
        self::assertSame(0, $result['balances'][0]['expected']);
        self::assertSame(['order_canceled', 'creditmemo_created', 'shipment_created', 'order_placed'],
            array_column($result['movements'], 'event'));
    }

    public function testFinalizedEmptyHistoryAndObservedMismatchRemainSeparate(): void
    {
        $order = $this->order('complete');
        $empty = $this->assessment->summarize($order, [], 2, [], []);
        $mismatch = $this->assessment->summarize($order, [$this->movement(1, 2, '-1.0000', 'order_placed')], 2, [], []);

        self::assertSame('no_retained', $empty['status']);
        self::assertSame([], $empty['balances']);
        self::assertSame('review_balance', $mismatch['status']);
        self::assertSame(-10000, $mismatch['balances'][0]['difference']);
    }

    public function testFinalBalancesDoNotCancelAcrossStocksOrSkus(): void
    {
        $rows = [
            $this->movement(1, 8, '-2.0000', 'order_placed'),
            $this->movement(2, 2, '1.0000', 'shipment_created'),
            $this->movement(3, 8, '1.0000', 'shipment_created'),
        ];
        $rows[2]['sku'] = 'OTHER-SKU';
        $result = $this->assessment->summarize($this->order('complete'), $rows, 2, [], []);

        self::assertSame('review_balance', $result['status']);
        self::assertSame([8], $result['different_stocks']);
        self::assertSame(3, $result['mismatch_count']);
    }

    public function testOpenStockMappingChangeDoesNotAssumeAllQuantityBelongsToCurrentStock(): void
    {
        $rows = [
            $this->movement(1, 8, '-4.0000', 'order_placed'),
            $this->movement(2, 2, '2.0000', 'shipment_created'),
        ];
        $result = $this->assessment->summarize($this->order('processing'), $rows, 2, ['SKU' => -20000], []);

        self::assertSame('review_stock', $result['status']);
        self::assertSame([8], $result['different_stocks']);
        self::assertSame([null, null], array_column($result['balances'], 'expected'));
    }

    public function testIncompleteSampleNeverCallsPartialTotalsAMismatchOrAbsence(): void
    {
        $order = $this->order('processing');
        $result = $this->assessment->summarize(
            $order,
            [$this->movement(1, 2, '-2.0000', 'order_placed')],
            2,
            ['SKU' => -10000, 'NEW' => -20000],
            ['reservations']
        );

        self::assertSame('incomplete', $result['status']);
        self::assertSame([null, -20000], array_column($result['balances'], 'net'));
        self::assertSame([null, null], array_column($result['balances'], 'difference'));
    }

    public function testAmbiguousIncrementOnlyCompensationCannotBalanceFinalOrder(): void
    {
        $rows = [
            $this->movement(1, 2, '-2.0000', 'order_placed'),
            $this->movement(2, 2, '2.0000', 'manual_compensation', ''),
        ];
        $order = $this->order('canceled');
        $order['unique_increment'] = false;
        $result = $this->assessment->summarize($order, $rows, 2, [], []);

        self::assertSame('incomplete', $result['status']);
        self::assertSame(1, $result['unresolved_count']);
        self::assertSame(1, $result['movement_count']);
        self::assertSame(-20000, $result['balances'][0]['net']);
        self::assertNull($result['balances'][0]['difference']);
    }

    public function testOpenOrderWithCredibleOutstandingExpectationAndNoRowsNeedsReview(): void
    {
        $result = $this->assessment->summarize($this->order('processing'), [], 2, ['SKU' => -20000], []);

        self::assertSame('review_balance', $result['status']);
        self::assertSame(0, $result['balances'][0]['net']);
        self::assertSame(20000, $result['balances'][0]['difference']);
    }

    public function testUnknownStateAndUnsupportedOpenItemCannotClaimBalanceMatch(): void
    {
        $rows = [$this->movement(1, 2, '-2.0000', 'order_placed')];
        foreach (['processing', 'custom_final'] as $state) {
            $result = $this->assessment->summarize($this->order($state), $rows, 2, ['SKU' => null], []);
            self::assertSame('review_lifecycle', $result['status']);
            self::assertNull($result['balances'][0]['expected']);
        }
    }

    private function order(string $state): array
    {
        return [
            'order' => ['entity_id' => 42, 'increment_id' => '001', 'state' => $state],
            'unique_increment' => true,
        ];
    }

    private function movement(int $id, int $stock, string $quantity, string $event, string $entity = '42'): array
    {
        return [
            'reservation_id' => $id,
            'stock_id' => $stock,
            'sku' => 'SKU',
            'quantity' => $quantity,
            'metadata' => json_encode([
                'object_type' => 'order',
                'object_id' => $entity,
                'object_increment_id' => '001',
                'event_type' => $event,
                'custom_value' => 'must stay private',
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
