<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Incident\ReadWatches;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

class IncidentReportTest extends TestCase
{
    private const SIGNAL = 'source_stock_difference';
    private const OPENED = '2026-12-26 09:00:00';
    private const CHECKED = '2026-12-26 11:59:00';

    public function testGroupsConfirmedSignalsAcrossWebsitesAndCountsScopesWithoutAddingQuantities(): void
    {
        $rows = [
            $this->watch(1, 'Café-42', 'us', 'open', '11.0000', [self::SIGNAL, 'not_salable']),
            $this->watch(2, 'Café-42', 'us', 'acknowledged', '2.0000'),
            $this->watch(3, 'Trail-2', 'ca', 'recovering', '4.0000', latest: [], latestStock: 9),
            $this->watch(4, 'Trail-3', 'ca', 'open', '1.0000', latest: ['probe_failed'], latestStock: null),
            $this->watch(5, 'Trail-4', 'us', 'verifying', '1.0000'),
            $this->watch(6, 'Trail-5', 'us', 'pending', '1.0000'),
            $this->watch(7, 'Trail-6', 'us', 'resolved', '1.0000', latest: []),
        ];
        $rows[1]['checked_at'] = '2026-12-26 11:00:00';
        $rows[3]['checked_at'] = '2026-12-26 10:59:59';
        $report = $this->reader($rows)->view();
        $groups = array_column($report['groups'], null, 'signal');

        self::assertSame(['groups' => 2, 'states' => [
            'open' => 2, 'acknowledged' => 1, 'recovering' => 1, 'verifying' => 1,
        ]], $report['summary']);
        self::assertSame([5], $report['verification_watch_ids']);
        self::assertSame([1, 2, 3, 4, 5], array_column($report['requests'], 'watch_id'));
        self::assertSame([1, 2, 3, 4], $groups[self::SIGNAL]['watch_ids']);
        self::assertSame([1], $groups['not_salable']['watch_ids']);
        self::assertSame(['type' => 'stock', 'stock_id' => 4], $groups[self::SIGNAL]['scope']);
        self::assertSame(['Café-42', 'Trail-2', 'Trail-3'], $groups[self::SIGNAL]['skus']);
        self::assertSame(['ca', 'us'], $groups[self::SIGNAL]['websites']);
        self::assertSame(4, $groups[self::SIGNAL]['affected_requests']);
        self::assertSame(self::OPENED, $groups[self::SIGNAL]['oldest_active_at']);
        self::assertSame(2, $groups[self::SIGNAL]['changed_evidence']);
        self::assertSame(['fresh' => 5, 'stale' => 1, 'never_checked' => 1, 'failed' => 1], array_intersect_key(
            $report['freshness'],
            array_fill_keys(['fresh', 'stale', 'never_checked', 'failed'], true)
        ));
        self::assertSame('11.0000', $report['requests'][0]['requested_qty']);
        self::assertSame(0, $report['requests'][0]['customer_group_id']);
        self::assertSame(9, $report['requests'][2]['latest_stock_id']);
        self::assertSame(['probe_failed'], $report['requests'][3]['latest_signals']);
    }

    public function testExactFiltersKeepCoverageAndUseConfirmedInsteadOfReplacementSignal(): void
    {
        $rows = [
            $this->watch(1, 'A', 'europe', 'open', '1.0000', latest: ['probe_failed'], latestStock: null),
            $this->watch(2, 'B', 'europe', 'verifying', '1.0000', latest: ['probe_failed'], latestStock: null),
            $this->watch(3, 'A', 'europe_outlet', 'open', '1.0000'),
        ];
        $report = $this->reader($rows)->view('europe', 'probe_failed');

        self::assertSame(['europe', 'europe_outlet'], $report['options']['websites']);
        self::assertSame(['probe_failed', self::SIGNAL], $report['options']['signals']);
        self::assertSame([2], $report['verification_watch_ids']);
        self::assertSame([], $report['groups']);
        self::assertSame([2], array_column($report['requests'], 'watch_id'));
        self::assertSame(2, $report['freshness']['fresh']);
        self::assertSame(2, $report['freshness']['failed']);
    }

    public function testUnretainedConfirmationDoesNotBorrowTheLatestStockId(): void
    {
        $row = $this->watch(1, 'A', 'europe', 'open', '1.0000', latestStock: 9);
        $history = json_decode($row['observations'], true, flags: JSON_THROW_ON_ERROR);
        unset($history['timeline']);
        $row['observations'] = json_encode($history, JSON_THROW_ON_ERROR);
        $report = $this->reader([$row])->view();

        self::assertNull($report['requests'][0]['confirmed_stock_id']);
        self::assertSame(['type' => 'website', 'website' => 'europe'], $report['groups'][0]['scope']);
    }

    public function testStoredOpeningStockTakesPrecedenceOverRotatingSamples(): void
    {
        $row = $this->watch(11, 'TRAIL', 'us', 'open', '1.0000');
        $history = json_decode($row['observations'], true, 12, JSON_THROW_ON_ERROR);
        foreach ([7, null] as $stock) {
            $history['confirmed_stock_id'] = $stock;
            $row['observations'] = json_encode($history, JSON_THROW_ON_ERROR);
            $report = $this->reader([$row])->view();
            self::assertSame($stock, $report['requests'][0]['confirmed_stock_id']);
            self::assertSame($stock === null ? 'website' : 'stock', $report['groups'][0]['scope']['type']);
        }
    }

    public function testUnknownStoredObservationFailsTheWholeReport(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('could not be compiled from the saved monitor data');
        $row = $this->watch(1, 'A', 'europe', 'open', '1.0000');
        $row['observations'] = '{malformed}';
        $this->reader([$row])->view('another_website');
    }

    public function testRecheckRevisionIncludesTheUnmodifiedRawObservationPayload(): void
    {
        $row = $this->watch(7, 'A', 'europe', 'open', '1.0000');
        $history = json_decode($row['observations'], true, 12, JSON_THROW_ON_ERROR);
        $history['source_history'] = ['version' => 1, 'unrelated_evidence' => 'retained for revision'];
        $row['observations'] = json_encode($history, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

        $recheck = $this->reader([$row])->forRecheck('', '');

        self::assertSame(
            hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
            $recheck['requests'][0]['revision']
        );
        self::assertArrayNotHasKey('revision', $this->reader([$row])->view()['requests'][0]);
    }

    public function testInvalidFilterIsRejectedBeforeReading(): void
    {
        $watches = $this->createMock(ReadWatches::class);
        $watches->expects(self::never())->method('iterate');
        $this->expectException(InputException::class);
        (new Report($watches, new Signals(), $this->clock()))->view('us', 'source_stock_*');
    }

    private function reader(array $rows): Report
    {
        $watches = $this->createMock(ReadWatches::class);
        $watches->expects(self::once())->method('iterate')->willReturn($rows);

        return new Report($watches, new Signals(), $this->clock());
    }

    private function clock(): DateTime
    {
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2026-12-26 12:00:00 UTC'));

        return $clock;
    }

    private function watch(
        int $id,
        string $sku,
        string $website,
        string $state,
        string $qty,
        array $confirmed = [self::SIGNAL],
        ?array $latest = null,
        ?int $latestStock = 4
    ): array {
        $hasConfirmation = in_array($state, ['open', 'acknowledged', 'recovering'], true);
        return [
            'id' => $id, 'sku' => $sku, 'website' => $website, 'state' => $state,
            'qty' => $qty, 'store_code' => '', 'group_id' => $id === 1 ? '0' : '', 'automatic' => '0',
            'checked_at' => $state === 'pending' ? null : self::CHECKED,
            'opened_at' => $hasConfirmation ? self::OPENED : null,
            'observations' => $state === 'pending' ? null : json_encode([
                'last' => ['at' => self::CHECKED, 'stock_id' => $latestStock, 'codes' => $latest ?? $confirmed],
                'confirmed' => $hasConfirmation ? $confirmed : [],
                'timeline' => $hasConfirmation ? [
                    ['at' => self::OPENED, 'stock_id' => 4, 'codes' => $confirmed, 'state' => 'open'],
                ] : [],
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
