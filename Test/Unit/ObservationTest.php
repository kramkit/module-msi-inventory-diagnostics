<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use PHPUnit\Framework\TestCase;

final class ObservationTest extends TestCase
{
    private Observation $observation;

    protected function setUp(): void
    {
        $this->observation = new Observation();
    }

    public function testConfirmAcknowledgeRecoverAndReopen(): void
    {
        $row = ['state' => 'pending'];
        $history = [];
        foreach ([
            ['a', 'verifying'], ['b', 'verifying'], ['b', 'open'], ['b', 'acknowledged'],
            ['', 'recovering'], ['b', 'acknowledged'], ['c', 'acknowledged'], ['c', 'open'],
            ['', 'recovering'], ['', 'resolved'], ['', 'resolved'], ['c', 'verifying'], ['c', 'open'],
        ] as $index => [$code, $expected]) {
            if ($index === 3) {
                $row['state'] = 'acknowledged';
            }
            $sample = $this->sample($code, $index);
            $row = $this->observation->advance($row, $history, $sample);
            $history = json_decode($row['observations'], true, 10, JSON_THROW_ON_ERROR);
            self::assertSame($expected, $row['state']);
            self::assertSame($sample, $history['last']);
            if ($index === 9) {
                self::assertNull($row['opened_at']);
                self::assertSame(['c'], $history['before']['codes']);
            }
            if ($index === 10) {
                self::assertSame(['c'], $history['before']['codes']);
            }
        }
    }

    public function testOnlyContinuouslyClearAutomaticWatchesExpireEarly(): void
    {
        $clear = $this->sample('', 2);
        $row = ['automatic' => 1, 'state' => 'recovering', 'opened_at' => '2026-01-01 10:00:00'];
        $settled = $this->observation->advance($row, [], $clear);
        self::assertSame('resolved', $settled['state']);
        self::assertSame($clear['at'], $settled['settled_at']);
        $row = ['automatic' => 1] + $settled;
        self::assertSame($clear['at'], $this->observation->advance($row, [], $this->sample('', 4))['settled_at']);
        self::assertNull($this->observation->advance($row, [], $this->sample('a', 5))['settled_at']);
        self::assertNull($this->observation->advance(['state' => 'pending'], [], $clear)['settled_at']);
    }

    public function testAutomaticDiscoverySeparatesExpectedStockoutsFromIntegrityIssues(): void
    {
        $row = ['status' => 'blocked', 'enabled' => true, 'assigned' => true, 'findings' => [
            ['code' => 'not_salable', 'severity' => 'blocker'],
            ['code' => 'open_order_holds', 'severity' => 'info'],
        ]];
        self::assertSame([], $this->observation->capture($row, true, 'today')['codes']);
        self::assertSame(['not_salable'], $this->observation->capture($row, false, 'today')['codes']);
        $row['findings'][] = ['code' => 'source_stock_difference', 'severity' => 'warning'];
        self::assertSame(['source_stock_difference'], $this->observation->capture($row, true, 'today')['codes']);
        $row['enabled'] = false;
        self::assertSame([], $this->observation->capture($row, true, 'today')['codes']);
    }

    public function testAllowlistOmitsOrderAndExtensionDataAndPreservesZero(): void
    {
        $row = [
            'status' => 'pass', 'stock_qty' => 0, 'metadata' => 'private',
            'findings' => [['severity' => 'info', 'code' => 'open_order_holds', 'message' => 'private']],
            'errors' => [['message' => 'private']], 'reservations' => ['order' => 'private'],
        ];
        $sample = $this->observation->capture($row, false, '2026-01-01 11:00:00');
        self::assertStringNotContainsString('private', json_encode($sample, JSON_THROW_ON_ERROR));
        self::assertSame(0, $sample['stock_qty']);
        self::assertNull($sample['reservation_qty']);
        self::assertSame([], $this->observation->changes($sample, ['stock_qty' => 0.0] + $sample));
        self::assertSame([['field' => 'stock_qty', 'from' => 0, 'to' => null]],
            $this->observation->changes($sample, ['stock_qty' => null] + $sample));
    }

    public function testPreviousDistinctEvidenceExpiresAndFailureIsExplicit(): void
    {
        $previous = $this->sample('a', 1);
        $current = $this->observation->failure('2026-03-12 00:00:00');
        $row = $this->observation->advance(['state' => 'verifying'], ['last' => $previous], $current);
        $history = json_decode($row['observations'], true, 10, JSON_THROW_ON_ERROR);
        self::assertNull($history['before']);
        self::assertSame(['probe_failed'], $history['last']['codes']);
        self::assertSame('verifying', $row['state']);
    }

    public function testTimelineKeepsDistinctTransitionsForThirtyDaysWithTwelveEventCap(): void
    {
        $history = [];
        for ($i = 0; $i < 15; ++$i) {
            $sample = $this->sample('code_' . $i, $i);
            $sample['message'] = 'untrusted extension text';
            $history['timeline'] = $this->observation->timeline($history, 'open', $sample['at'], $sample);
        }
        self::assertCount(12, $history['timeline']);
        self::assertSame(['code_3'], $history['timeline'][0]['codes']);
        self::assertArrayNotHasKey('message', $history['timeline'][0]);
        self::assertSame($history['timeline'],
            $this->observation->timeline($history, 'open', '2026-01-02 12:00:00', $sample));
        $next = $this->observation->timeline($history, 'acknowledged', '2026-02-10 12:00:00', $sample);
        self::assertCount(1, $next);
        self::assertSame('acknowledged', $next[0]['state']);
    }

    public function testOpeningStockSurvivesNewEvidenceAndClearsOnResolution(): void
    {
        $watch = ['state' => 'pending'];
        $history = [];
        foreach (['blocked', 'blocked', 'blocked', 'blocked', 'other', 'other', '', ''] as $i => $code) {
            $sample = ['stock_id' => $i + 1] + $this->sample($code, $i);
            $watch = $this->observation->advance($watch, $history, $sample);
            $history = json_decode($watch['observations'], true, 10, JSON_THROW_ON_ERROR);
            $expected = [null, 2, 2, 2, 2, 6, 6, null][$i];
            self::assertSame($expected, $history['confirmed_stock_id'] ?? null);
        }
        self::assertArrayNotHasKey('confirmed_stock_id', $history);
    }

    private function sample(string $code, int $index): array
    {
        return $this->observation->capture([
            'status' => $code === '' ? 'pass' : 'blocked',
            'findings' => $code === '' ? [] : [['code' => $code, 'severity' => 'blocker']],
        ], false, sprintf('2026-01-01 12:00:%02d', $index));
    }
}
