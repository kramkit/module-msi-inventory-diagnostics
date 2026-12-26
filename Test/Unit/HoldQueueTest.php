<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Candidates;
use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Evidence;
use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Queue;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Order\OrderReader;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class HoldQueueTest extends TestCase
{
    private const NOW = 1798286400;
    private const CUTOFF = '2026-12-23 12:00:00';
    private const CREATED = '2026-12-19 08:20:14';
    private const SKU = 'BRÜ-20';

    /** @var Candidates&MockObject */
    private Candidates $candidates;

    /** @var OrderReader&MockObject */
    private OrderReader $orders;

    /** @var Investigate&MockObject */
    private Investigate $trace;

    public function testOnePageUsesExactStoreAndPrioritizesFinalBalance(): void
    {
        $queue = $this->queue();
        $candidates = [
            $this->candidate(71, 'processing', true),
            $this->candidate(70, 'closed', true),
            $this->candidate(69, 'closed', false),
            $this->candidate(68, 'processing', true),
            $this->candidate(67, 'processing', true),
            $this->candidate(66, 'processing', true),
        ];
        $this->candidates->expects(self::once())->method('read')
            ->with([2], 'both', self::CUTOFF, null, self::SKU)->willReturn($candidates);
        $this->orders->expects(self::exactly(4))->method('getItems')->willReturn([
            'rows' => [['sku' => self::SKU]],
            'truncated' => false,
        ]);
        $this->trace->expects(self::exactly(4))->method('execute')->willReturnCallback(
            function (string $incrementId, string $store): array {
                self::assertSame('2', $store);
                $orderId = (int) substr($incrementId, 2);
                self::assertContains($orderId, [71, 70, 68, 67]);
                return $this->traceResult($orderId);
            }
        );

        $report = $queue->execute([
            'website' => 'europe', 'age_hours' => '72', 'lifecycle' => 'both', 'sku' => self::SKU,
        ]);

        self::assertSame(['KK70', 'KK71', 'KK68', 'KK67'], array_column($report['rows'], 'increment_id'));
        self::assertSame(
            ['final_nonzero', 'open_hold', 'open_hold', 'open_hold'],
            array_column($report['rows'], 'status')
        );
        self::assertSame(5, $report['candidate_count']);
        self::assertSame(1, $report['outside_sku']);
        self::assertSame(['as_of' => self::NOW, 'before_date' => self::CREATED, 'before_id' => 67], $report['next']);
    }

    public function testAllSkippedSkuPageStillMovesItsCursor(): void
    {
        $queue = $this->queue();
        $candidates = [];
        for ($id = Candidates::SKU_WINDOW + 1; $id > 0; --$id) {
            $candidates[] = $this->candidate($id, 'closed', false);
        }
        $this->candidates->expects(self::once())->method('read')
            ->with([2], 'final', self::CUTOFF, ['created_at' => self::CREATED, 'entity_id' => 2000], self::SKU)
            ->willReturn($candidates);
        $this->orders->expects(self::never())->method('getItems');
        $this->trace->expects(self::never())->method('execute');

        $report = $queue->execute([
            'website' => 'europe',
            'age_hours' => '72',
            'lifecycle' => 'final',
            'sku' => self::SKU,
            'as_of' => (string) self::NOW,
            'before_date' => self::CREATED,
            'before_id' => '2000',
        ]);

        self::assertSame([], $report['rows']);
        self::assertSame(Candidates::SKU_WINDOW, $report['outside_sku']);
        self::assertSame(['as_of' => self::NOW, 'before_date' => self::CREATED, 'before_id' => 2], $report['next']);
    }

    public function testLargeOrderIsExplicitlySkippedAndOtherOrdersAreRead(): void
    {
        $queue = $this->queue();
        $this->candidates->expects(self::once())->method('read')->willReturn([
            $this->candidate(71, 'processing', false),
            $this->candidate(70, 'closed', false),
        ]);
        $this->orders->expects(self::exactly(2))->method('getItems')->willReturnOnConsecutiveCalls(
            ['rows' => array_fill(0, 21, ['sku' => self::SKU]), 'truncated' => false],
            ['rows' => [['sku' => self::SKU]], 'truncated' => false]
        );
        $this->trace->expects(self::once())->method('execute')->with('KK70', '2')->willReturn($this->traceResult(70));

        $report = $queue->execute(['website' => 'europe']);

        self::assertSame(['final_nonzero', 'partial'], array_column($report['rows'], 'status'));
        self::assertSame('item_budget', $report['rows'][1]['reason']);
        self::assertNull($report['next']);
    }

    public function testMalformedCursorIsRejectedBeforeCandidateLookup(): void
    {
        $queue = $this->queue();
        $this->candidates->expects(self::never())->method('read');
        $this->orders->expects(self::never())->method('getItems');
        $this->trace->expects(self::never())->method('execute');

        $this->expectException(InputException::class);
        $queue->execute([
            'website' => 'europe', 'as_of' => (string) self::NOW,
            'before_date' => '2026-11-31 08:20:14', 'before_id' => '53',
        ]);
    }

    public function testQueueRefusesUnauthorizedDirectCalls(): void
    {
        $queue = $this->queue(false);
        $this->candidates->expects(self::never())->method('read');
        $this->orders->expects(self::never())->method('getItems');
        $this->trace->expects(self::never())->method('execute');

        $this->expectException(AuthorizationException::class);
        $queue->execute(['website' => 'europe']);
    }

    private function queue(bool $allowed = true): Queue
    {
        $access = $this->createMock(Access::class);
        $permission = $access->expects(self::once())->method('assertAllowed');
        if (!$allowed) {
            $permission->willThrowException(new AuthorizationException(__('Permission required.')));
        }
        $site = $this->createStub(Website::class);
        $site->method('getStoreIds')->willReturn([2]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['europe' => $site]);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);
        $this->candidates = $this->createMock(Candidates::class);
        $this->orders = $this->createMock(OrderReader::class);
        $this->trace = $this->createMock(Investigate::class);

        return new Queue(
            $access,
            new DiagnosticInput(),
            $stores,
            $clock,
            $this->candidates,
            $this->orders,
            $this->trace,
            new Evidence()
        );
    }

    private function candidate(int $id, string $state, bool $hasSku): array
    {
        return [
            'entity_id' => $id,
            'increment_id' => 'KK' . $id,
            'store_id' => '2',
            'created_at' => self::CREATED,
            'state' => $state,
            'has_sku' => (int) $hasSku,
        ];
    }

    private function traceResult(int $id): array
    {
        $final = $id === 70;
        return [
            'order' => ['entity_id' => $id, 'state' => $final ? 'closed' : 'processing'],
            'website_code' => 'europe',
            'coverage' => [],
            'balance_count' => 1,
            'searched_skus' => [self::SKU],
            'lifecycle' => $final ? 'final' : 'open',
            'current_stock' => ['id' => 1],
            'balances' => [
                [
                    'sku' => self::SKU,
                    'stock_id' => 1,
                    'net' => -10000,
                    'events' => 1,
                    'expected' => $final ? 0 : -10000,
                ],
            ],
        ];
    }
}
