<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Baseline;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonTest extends TestCase
{
    private const CSV = "sku,website,qty,store,group\n\"Café, medium\",base,2.5,retail,0\n";

    private function service(Diagnose $diagnose): Compare
    {
        return new Compare(new CsvRows(), $diagnose, new Baseline(new DiagnosticInput()));
    }

    private function report(string $status = 'pass', array $overrides = []): array
    {
        $item = ['enabled' => true, 'linked' => true, 'in_stock' => true, 'qty' => 4.0];
        return [
            'sku' => 'Café, medium', 'customer_group_id' => 0, 'requested_qty' => 2.5,
            'websites' => [$overrides + [
                'website' => 'base', 'store' => 'retail', 'stock_id' => 2, 'status' => $status, 'assigned' => true,
                'enabled' => true, 'stock_salable' => true, 'salable' => true, 'requested_salable' => $status !== 'blocked',
                'stock_qty' => 8.0, 'source_qty' => 8, 'salable_qty' => 7.5, 'reservation_qty' => -0.5,
                'min_sale_qty' => 1, 'max_sale_qty' => 20, 'threshold' => 0, 'manage_stock' => true,
                'decimal_qty' => true, 'qty_increment' => 0, 'backorders' => 0,
                'sources' => [
                    ['code' => '00', 'extension' => 'private'] + $item,
                    ['code' => '0'] + $item,
                    ['code' => 'private', 'linked' => false] + $item,
                ],
                'findings' => [['code' => 'open_order_holds', 'message' => 'private']],
                'reservations' => ['metadata' => 'private'], 'errors' => ['private'],
            ]],
        ];
    }

    public function testCaptureAndReplayHaveTheSameGuestScopeAndRetainNoMessages(): void
    {
        $probe = $this->createMock(Diagnose::class);
        $calls = [];
        $probe->expects(self::exactly(2))->method('execute')
            ->willReturnCallback(function (...$args) use (&$calls): array {
                $calls[] = $args;
                return $this->report();
            });
        $compare = $this->service($probe);
        $json = $compare->capture(self::CSV, 50);
        self::assertStringNotContainsString('private', $json);
        $record = json_decode($json, true)['requests'][0];
        self::assertSame('2.5000', $record['qty']);
        self::assertSame('0', $record['group']);
        self::assertSame(['0', '00'], array_column($record['facts']['sources'], 'code'));
        $comparison = $compare->execute($json, 50);
        self::assertSame([
            ['Café, medium', 'base', '2.5', 'retail', '0', false],
            ['Café, medium', 'base', '2.5000', 'retail', '0', false],
        ], $calls);
        self::assertSame(1, $comparison['totals']['unchanged']);
        self::assertSame([], $comparison['items'][0]['changes']);
    }

    public function testSourceRedistributionWithUnchangedTotalRemainsVisible(): void
    {
        $before = $this->report();
        $after = $before;
        $after['websites'][0]['sources'][0]['qty'] = 3.9999;
        $after['websites'][0]['sources'][1]['qty'] = 4.0001;
        $after['websites'][0]['sources'] = array_reverse($after['websites'][0]['sources']);
        $item = $this->compare($before, $after);
        self::assertSame('changed', $item['verdict']);
        self::assertSame(['0', '00'], array_column($item['changes'], 'source'));
        self::assertSame([4.0001, 3.9999], array_column($item['changes'], 'after'));
    }

    public function testNullIsDistinctFromZeroAndSourceLinksAreComparedByCode(): void
    {
        $before = $this->report('review', ['threshold' => null]);
        $after = $this->report('review');
        $after['websites'][0]['sources'][1]['code'] = 'other';
        $item = $this->compare($before, $after);
        self::assertSame('changed', $item['verdict']);
        $links = array_filter($item['changes'], static fn ($change) => $change['field'] === 'linked');
        self::assertSame([false, true], array_column($links, 'after'));
        self::assertSame('threshold', $item['changes'][0]['field']);
        self::assertNull($item['changes'][0]['before']);
        self::assertSame(0.0, $item['changes'][0]['after']);
    }

    public static function transitions(): iterable
    {
        yield ['blocked', 'blocked', 'unchanged'];
        yield ['pass', 'blocked', 'regressed'];
        yield ['pass', 'review', 'regressed'];
        yield ['review', 'blocked', 'regressed'];
        yield ['review', 'pass', 'improved'];
        yield ['blocked', 'review', 'improved'];
        yield ['blocked', 'pass', 'improved'];
        yield ['pass', 'unknown', 'incomplete'];
        yield ['unknown', 'pass', 'incomplete'];
    }

    #[DataProvider('transitions')]
    public function testDecisionComparison(string $before, string $after, string $expected): void
    {
        $row = $this->compare($this->report($before), $this->report($after));
        self::assertSame($expected, $row['verdict']);
    }

    private function compare(array $before, array $after): array
    {
        $probe = $this->createStub(Diagnose::class);
        $probe->method('execute')->willReturn($before, $after);
        $service = $this->service($probe);
        return $service->execute($service->capture(self::CSV, 50), 50)['items'][0];
    }

    public function testIdentityDriftAndPartialEvidenceWithholdACompleteVerdict(): void
    {
        $before = $this->report();
        $different = $this->compare($before, ['sku' => 'CAFÉ, MEDIUM'] + $before);
        self::assertSame('identity_changed', $different['error']);
        self::assertSame('incomplete', $different['verdict']);
        self::assertNull($different['after']);
        $partial = $this->report('review', ['findings' => [['code' => 'incomplete_evidence']]]);
        foreach ([[$partial, $before], [$before, $partial]] as [$start, $end]) {
            $row = $this->compare($start, $end);
            self::assertSame('incomplete', $row['verdict']);
            self::assertSame('incomplete_evidence', $row['error']);
            self::assertSame([], $row['changes']);
        }
    }

    public function testFailedLiveLookupsKeepOtherRowsWithoutPrintingFailures(): void
    {
        $probe = $this->createStub(Diagnose::class);
        $probe->method('execute')->willReturnCallback(function (string $sku): array {
            return match ($sku) {
                'gone' => throw new InputException(__('Private service error')),
                'down' => throw new \RuntimeException('Private SQL details'),
                default => $this->report(),
            };
        });
        $service = $this->service($probe);
        $snapshot = json_decode($service->capture(self::CSV, 50), true);
        $row = $snapshot['requests'][0];
        $snapshot['requests'][] = ['sku' => 'gone'] + $row;
        $snapshot['requests'][] = ['sku' => 'down'] + $row;
        $result = $service->execute(json_encode($snapshot), 50);
        self::assertSame(1, $result['totals']['unchanged']);
        self::assertSame(2, $result['totals']['incomplete']);
        self::assertSame([null, 'request_unavailable', 'probe_failed'], array_column($result['items'], 'error'));
        self::assertStringNotContainsString('Private', json_encode($result));
    }

    public function testInvalidLastRowRejectsWholeFileBeforeAnyLiveCheck(): void
    {
        $probe = $this->createMock(Diagnose::class);
        $probe->expects(self::once())->method('execute')->willReturn($this->report());
        $service = $this->service($probe);
        $snapshot = json_decode($service->capture(self::CSV, 50), true);
        $row = $snapshot['requests'][0];
        $bad = $row;
        $bad['facts']['sources'][0]['qty'] = ['bad'];
        $invalid = [
            $row, $bad, ['sku' => 'bad', 'facts' => ['metadata' => 'private'] + $row['facts']] + $row,
            ['qty' => '2e2'] + $row, ['sku' => []] + $row, ['group' => '00'] + $row,
            ['facts' => ['status' => 'ok'] + $row['facts']] + $row, ['website' => ''] + $row,
        ];
        foreach ($invalid as $bad) {
            $snapshot['requests'] = [$row, $bad];
            try {
                $service->execute(json_encode($snapshot), 50);
                self::fail('Invalid record was accepted.');
            } catch (InputException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public static function badInput(): iterable
    {
        yield ['{'];
        yield ['[]'];
        yield ['{"schema_version":2,"captured_at":"2026-01-01T00:00:00Z","requests":[]}'];
        yield [str_repeat(' ', Baseline::BYTES + 1)];
    }

    #[DataProvider('badInput')]
    public function testInvalidDocumentStopsBeforeDiagnosis(string $json): void
    {
        $probe = $this->createMock(Diagnose::class);
        $probe->expects(self::never())->method('execute');
        $this->expectException(InputException::class);
        $this->service($probe)->execute($json, 50);
    }

    public function testDuplicateCanonicalRequestsRejectCapture(): void
    {
        $probe = $this->createStub(Diagnose::class);
        $probe->method('execute')->willReturn($this->report());
        $this->expectException(InputException::class);
        $this->service($probe)->capture(self::CSV . '"CAFÉ, medium",base,2.5000,retail,0', 50);
    }

    public function testCaptureRejectsHeaderOnlyInput(): void
    {
        $probe = $this->createMock(Diagnose::class);
        $probe->expects(self::never())->method('execute');
        $this->expectException(InputException::class);
        $this->service($probe)->capture("sku,website,qty,store,group\n", 50);
    }
}
