<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use PHPUnit\Framework\TestCase;

class SourceHistoryTest extends TestCase
{
    /** @var Observation */
    private Observation $observation;

    /** @var array */
    private array $watch;

    protected function setUp(): void
    {
        $this->observation = new Observation();
        $this->watch = ['state' => 'pending'];
    }

    public function testTransfersWithIdenticalTotalsAndNoNewIncident(): void
    {
        $first = $this->at(0);
        $this->sample($first, [$this->source('002', 10), $this->source('東京', 20)]);
        self::assertSame(['status' => 'baseline', 'sampled_at' => $first, 'changes' => []], $this->view($first));

        $second = $this->at(1);
        $history = $this->sample($second, [$this->source('東京', 22), $this->source('002', 8)], automatic: true);
        $changes = $this->view($second)['changes'];
        self::assertSame('tracking', $this->view($second)['status']);
        self::assertSame(['002', '東京'], array_column($changes, 'source_code'));
        self::assertSame([10.0, 20.0], array_column(array_column($changes, 'before'), 'qty'));
        self::assertSame([8.0, 22.0], array_column(array_column($changes, 'after'), 'qty'));
        self::assertSame([['qty'], ['qty']], array_column($changes, 'fields'));
        self::assertSame([$second, $second], array_column($changes, 'at'));
        self::assertSame([2, 2], array_column($changes, 'stock_id'));
        self::assertSame('clear', $this->watch['state']);
        self::assertCount(1, $history['timeline']);
        self::assertNull($history['before']);
        self::assertArrayNotHasKey('source_sample', $history['last']);
        self::assertStringNotContainsString('private payload', $this->watch['observations']);

        $this->sample($this->at(2), [$this->source('002', 8.00001), $this->source('東京', 22)]);
        self::assertSame($changes, $this->view($this->at(2))['changes']);
    }

    public function testUsesMeasuredFlagsAndPreservesUnknownQuantities(): void
    {
        $this->sample($this->at(0), [
            $this->source('west', 0, inStock: false),
            $this->source('unset', null, inStock: null),
            $this->source('missing', 4),
        ]);
        $this->sample($this->at(1), [
            $this->source('west', 0, linked: false, enabled: false, inStock: true),
            $this->source('unset', 0, enabled: null, inStock: false),
            $this->source('additional', 0),
        ]);

        $changes = $this->view($this->at(1))['changes'];
        self::assertSame('limited', $this->view($this->at(1))['status']);
        self::assertCount(1, $changes);
        self::assertSame('west', $changes[0]['source_code']);
        self::assertSame(['linked', 'enabled', 'in_stock'], $changes[0]['fields']);
        self::assertSame(
            ['linked' => true, 'enabled' => true, 'in_stock' => false, 'qty' => 0.0],
            $changes[0]['before']
        );
        self::assertSame(
            ['linked' => false, 'enabled' => false, 'in_stock' => true, 'qty' => 0.0],
            $changes[0]['after']
        );

        $this->sample($this->at(2), [$this->source('west', null, linked: false, enabled: null, inStock: false)]);
        $changes = $this->view($this->at(2))['changes'];
        self::assertCount(2, $changes);
        self::assertSame(['in_stock'], $changes[1]['fields']);
        self::assertSame(0.0, $changes[1]['before']['qty']);
        self::assertNull($changes[1]['after']['qty']);
    }

    public function testPreservesRecordedChangesAcrossGapsAndUsesNewBaselines(): void
    {
        $this->sample($this->at(0), [$this->source('west', 8)]);
        $this->sample($this->at(1), [$this->source('west', 6)]);
        $changes = $this->view($this->at(1))['changes'];

        $this->save($this->observation->failure($this->at(2)));
        self::assertSame(
            ['status' => 'unavailable', 'sampled_at' => null, 'changes' => $changes],
            $this->view($this->at(2))
        );
        $this->sample($this->at(3), [$this->source('west', 12)]);
        self::assertSame(
            ['status' => 'baseline', 'sampled_at' => $this->at(3), 'changes' => $changes],
            $this->view($this->at(3))
        );

        $this->sample($this->at(4), [$this->source('west', 3)], 4);
        self::assertSame(
            ['status' => 'baseline', 'sampled_at' => $this->at(4), 'changes' => $changes],
            $this->view($this->at(4))
        );
        $this->sample($this->at(5), [$this->source('west', 0)], 4);
        $new = $this->view($this->at(5));
        self::assertSame([2, 4], array_column($new['changes'], 'stock_id'));
        self::assertSame(0.0, $new['changes'][1]['after']['qty']);

        $this->sample($this->at(6), null, 4);
        self::assertSame('unavailable', $this->view($this->at(6))['status']);
        self::assertSame($new['changes'], $this->view($this->at(6))['changes']);
    }

    public function testChangedSourceSetAndUnknownFlagsReportLimitedCoverage(): void
    {
        $this->sample($this->at(0), [$this->source('west', 8), $this->source('east', 3)]);
        $this->sample($this->at(1), [$this->source('west', 8)]);
        self::assertSame('limited', $this->view($this->at(1))['status']);
        self::assertSame([], $this->view($this->at(1))['changes']);

        $this->sample($this->at(2), [$this->source('west', 8)]);
        self::assertSame('tracking', $this->view($this->at(2))['status']);

        $this->sample($this->at(3), [$this->source('west', 7, enabled: null)]);
        $view = $this->view($this->at(3));
        self::assertSame('limited', $view['status']);
        self::assertSame([['qty']], array_column($view['changes'], 'fields'));
    }

    public function testOlderVersionsAndThirtyDayCutoff(): void
    {
        $this->watch['observations'] = '{"source_history":{"version":0,"rows":{"west":{"qty":3}}}}';
        self::assertSame(['status' => 'unavailable', 'sampled_at' => null, 'changes' => []], $this->view($this->at(0)));
        $this->sample($this->at(0), [$this->source('west', 8)]);
        self::assertSame('baseline', $this->view($this->at(0))['status']);
        $this->sample($this->at(1), [$this->source('west', 6)]);
        self::assertCount(1, $this->view('2026-01-31 12:00:01')['changes']);
        self::assertSame(
            ['status' => 'unavailable', 'sampled_at' => null, 'changes' => []],
            $this->view('2026-01-31 12:00:02')
        );
        $history = $this->sample('2026-01-31 12:00:02', [$this->source('west', 4)]);
        self::assertSame('baseline', $history['source_history']['status']);
        self::assertSame([], $history['source_history']['changes']);
    }

    public function testCountCapIgnoresUntrackedSourcesAndKeepsNewestChanges(): void
    {
        for ($index = 0; $index <= 27; ++$index) {
            $sources = [];
            for ($id = 1; $id <= 25; ++$id) {
                $sources[] = $this->source('depot-' . $id, in_array($id, [1, 25], true) ? $index : 0);
            }
            $history = $this->sample($this->at($index), $sources);
        }
        self::assertCount(24, $history['source_history']['rows']);
        $view = $this->view($this->at(27));
        self::assertSame('limited', $view['status']);
        self::assertCount(24, $view['changes']);
        self::assertSame(['depot-1'], array_values(array_unique(array_column($view['changes'], 'source_code'))));
        self::assertSame($this->at(4), $view['changes'][0]['at']);
        self::assertSame($this->at(27), $view['changes'][23]['at']);

        $this->sample($this->at(28), array_reverse($sources));
        self::assertSame($view['changes'], $this->view($this->at(28))['changes']);
    }

    public function testEncodedByteBudgetWithLongInternationalSourceCodesAndIncidentTimeline(): void
    {
        for ($index = 0; $index < 20; ++$index) {
            $sources = [];
            for ($id = 0; $id < 24; ++$id) {
                $code = sprintf('%02d', $id) . str_repeat('🌍', 253);
                $sources[] = $this->source($code, $index % 2 === 0 ? -99999999.9999 : 99999999.9999);
            }
            $codes = [];
            for ($finding = 0; $finding < 20; ++$finding) {
                $codes[] = sprintf('diagnostic_finding_example_%02d_%02d', $index, $finding);
            }
            $history = $this->sample($this->at($index), $sources, codes: $codes);
            self::assertLessThanOrEqual(65535, strlen($this->watch['observations']));
        }
        $view = $this->view($this->at(19));
        self::assertSame('limited', $view['status']);
        self::assertGreaterThan(0, count($view['changes']));
        self::assertLessThan(24, count($view['changes']));
        self::assertCount(12, $history['timeline']);
        self::assertSame($this->at(19), end($view['changes'])['at']);

        $history['ack'] = true;
        $history['timeline'] = $this->observation->timeline($history, 'acknowledged', $this->at(20), $history['last']);
        $encoded = json_encode($history, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        self::assertLessThanOrEqual(65535, strlen($encoded));
        self::assertSame($history, json_decode($encoded, true, 12, JSON_THROW_ON_ERROR));
    }

    public function testInvalidSourceIdentityDoesNotCreateAnEvent(): void
    {
        $this->sample($this->at(0), [$this->source('depot', 8)]);
        $history = $this->sample($this->at(1), [
            $this->source('depot', 12), $this->source('depot', 2), $this->source("unsafe\x1b", 4),
            $this->source("malformed\xFF", 6),
        ]);
        self::assertSame([], $history['source_history']['rows']);
        self::assertSame(
            ['status' => 'limited', 'sampled_at' => $this->at(1), 'changes' => []],
            $this->view($this->at(1))
        );
    }

    private function source(
        string $code,
        ?float $qty,
        bool $linked = true,
        ?bool $enabled = true,
        ?bool $inStock = true
    ): array {
        return [
            'code' => $code, 'linked' => $linked, 'enabled' => $enabled, 'in_stock' => $inStock, 'qty' => $qty,
            'label' => 'private payload',
        ];
    }

    private function at(int $seconds): string
    {
        return sprintf('2026-01-01 12:00:%02d', $seconds);
    }

    private function sample(
        string $at,
        ?array $sources,
        int $stockId = 2,
        bool $automatic = false,
        array $codes = []
    ): array {
        return $this->save($this->observation->capture([
            'status' => $codes ? 'review' : 'pass', 'stock_id' => $stockId, 'sources' => $sources ?? [],
            'source_qty' => $sources === null ? null : array_sum(array_column($sources, 'qty')),
            'findings' => array_map(static fn ($code): array => ['code' => $code, 'severity' => 'warning'], $codes),
        ], $automatic, $at));
    }

    private function save(array $sample): array
    {
        $this->watch = $this->observation->advance($this->watch, $this->history(), $sample);
        return $this->history();
    }

    private function history(): array
    {
        return json_decode($this->watch['observations'] ?? '{}', true, 12, JSON_THROW_ON_ERROR);
    }

    private function view(string $at): array
    {
        return $this->observation->sourceHistory($this->history(), $at);
    }
}
