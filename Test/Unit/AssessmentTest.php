<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Assessment;
use PHPUnit\Framework\TestCase;

final class AssessmentTest extends TestCase
{
    private const VALID = [
        'assigned' => true, 'enabled' => true, 'stock_id' => 4,
        'salable' => true, 'requested_salable' => true, 'salable_qty' => 7.0,
        'stock_qty' => 10.0, 'stock_salable' => true, 'threshold' => 1.0,
        'calculated_qty' => 7.0, 'source_qty' => 10.0, 'reservation_qty' => -2.0,
        'manage_stock' => true, 'backorders' => 0,
        'sources' => [['code' => 'east', 'linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 10.0]],
        'reservations' => [
            'events' => 1, 'truncated' => false, 'orders' => 1, 'open_qty' => -2.0,
            'final_count' => 0, 'final_qty' => 0.0, 'unknown_events' => 0, 'unknown_qty' => 0.0,
        ],
    ];

    public function testActiveOrderHoldIsOrdinaryAndZeroIsObserved(): void
    {
        $this->check([], 'pass', ['open_order_holds']);
        $this->check(['source_qty' => 0.0, 'stock_qty' => 0.0, 'sources' => [
            ['code' => 'zero', 'linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 0.0],
        ], 'backorders' => 1], 'pass', ['backorders_allowed', 'open_order_holds']);
    }

    public function testCatalogBlockersTakePrecedenceOverPassingStockAndWarnings(): void
    {
        $this->check(['enabled' => false, 'assigned' => false, 'source_qty' => 8.0], 'blocked', [
            'website_not_assigned', 'product_disabled', 'source_stock_difference', 'open_order_holds',
        ]);
    }

    public function testUnavailableDecisionsAndUnsupportedParentsAreNotZero(): void
    {
        $this->check(['requested_salable' => null, 'unavailable' => ['requested_salable']], 'unknown',
            ['incomplete_evidence', 'open_order_holds']);
        $result = (new Assessment())->evaluate(['assigned' => true, 'enabled' => true, 'stock_id' => 1], false, 2);
        self::assertNull($result['salable_qty']);
        self::assertNull($result['reservation_qty']);
        self::assertSame('unknown', $result['status']);
        self::assertSame('quantity_unsupported', $result['findings'][0]['code']);
    }

    public function testMissingLinkDiffersFromServiceFailure(): void
    {
        foreach (['stock_link' => 'blocked', 'stock_resolver' => 'unknown'] as $reason => $expected) {
            $row = (new Assessment())->evaluate(
                ['assigned' => true, 'enabled' => true, 'unavailable' => [$reason]], true, 1
            );
            self::assertSame($expected, $row['status']);
            self::assertNull($row['stock_qty']);
            self::assertNull($row['requested_salable']);
        }
    }

    public function testQuantityRejectionRetainsMagentoReasonsAndAction(): void
    {
        $errors = [['code' => 'is_correct_qty-qty_increment', 'message' => 'Use a multiple of two.']];
        $row = $this->check(['requested_salable' => false, 'errors' => $errors], 'blocked',
            ['quantity_rejected', 'open_order_holds']);
        self::assertSame($errors, $row['errors']);
        self::assertStringContainsString('multiple', $row['findings'][0]['action']);
    }

    public function testMissingAndDisabledSourcesAreDistinct(): void
    {
        $this->check(['sources' => [], 'source_qty' => 0.0, 'stock_qty' => null], 'review',
            ['no_linked_item', 'stock_data_missing', 'open_order_holds']);
        $this->check(['source_qty' => 0.0, 'sources' => [
            ['code' => 'off', 'linked' => true, 'enabled' => false, 'in_stock' => true, 'qty' => 10.0],
        ]], 'review', ['sources_excluded', 'open_order_holds']);
    }

    public function testFinalBalanceIsPerOrderEvenWhenTotalsOffset(): void
    {
        $ledger = ['final_count' => 2, 'orders' => 3, 'events' => 3] + self::VALID['reservations'];
        $this->check(['reservations' => $ledger], 'review', ['final_order_balance', 'open_order_holds']);
        $this->check(['reservations' => ['truncated' => true, 'sample_skipped' => true]], 'review', ['reservation_sample']);
        $this->check(['reservations' => ['truncated' => true] + $ledger], 'review', ['reservation_sample']);
        $this->check(['reservations' => ['open_qty' => -3.0] + $ledger], 'review', ['reservation_snapshot_changed']);
    }

    public function testFlagAndArithmeticDifferencesHaveDifferentActions(): void
    {
        $this->check(['stock_salable' => false, 'salable_qty' => 0.0, 'salable' => false], 'blocked',
            ['not_salable', 'stock_flag_off', 'open_order_holds']);
        $this->check(['salable_qty' => 6.0], 'review', ['salable_balance_differs', 'open_order_holds']);
    }

    private function check(array $override, string $expected, array $codes): array
    {
        $row = (new Assessment())->evaluate($override + self::VALID, true, 1.0);
        self::assertSame($expected, $row['status']);
        self::assertSame($codes, array_column($row['findings'], 'code'));
        self::assertArrayNotHasKey('unavailable', $row);
        return $row;
    }
}
