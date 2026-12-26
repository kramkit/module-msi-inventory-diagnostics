<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Sourcechanges\Dashboard;
use KramKit\MsiInventoryDiagnostics\Console\SourceChangesCommand;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Sourcechanges\Index;
use KramKit\MsiInventoryDiagnostics\Model\Incident\ReadWatches;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\SourceChanges\Report;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SourceChangesTest extends TestCase
{
    private const NOW = '2026-12-26 12:00:00';

    public function testExactFiltersAndTotalsKeepRepeatedReadingsSeparateWithoutSummingStock(): void
    {
        $a = $this->row(1);
        $b = $this->row(2);
        $c = $this->row(3, sku: 'Café-72');
        $d = $this->row(4, website: 'regional_store');
        $old = $this->row(5, at: '2026-12-25 11:59:59');
        $legacy = $this->row(6);
        $legacy['observations'] = '{"confirmed":["quantity_rejected"]}';
        $unreadable = ['observations' => 'Unreadable payload for a nonmatching watch'] + $c;
        $data = $this->reader([$a, $b, $unreadable, $d, $old, $legacy])
            ->view(['website' => 'regional', 'source' => '002', 'sku' => 'Café-7', 'days' => '1']);
        self::assertSame(['observations' => 2, 'watches' => 2, 'skus' => 1, 'sources' => 1], $data['summary']);
        self::assertSame([2, 1], array_column($data['changes'], 'watch_id'));
        self::assertSame(1, $data['coverage']['unavailable']);
        self::assertSame(1, $data['coverage']['stale']);
        self::assertSame(3, $data['coverage']['tracking']);
        $reader = $this->reader([$a, $b, $c, $d, $old, $legacy]);
        self::assertSame(0, $reader->view(['source' => '2'])['summary']['observations']);
        self::assertSame(0, $reader->view(['sku' => 'CAFÉ-7'])['summary']['observations']);
        self::assertSame(10, $reader->view()['summary']['observations']);
        self::assertStringNotContainsString('private', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testUtcCutoffIsInclusiveAndResultsAreStableAcrossPages(): void
    {
        $boundary = '2026-12-25 12:00:00';
        $rows = [$this->row(1, at: $boundary), $this->row(2, at: '2026-12-27 12:00:00')];
        foreach (range(3, 15) as $id) {
            $rows[] = $this->row($id);
        }
        $reader = $this->reader($rows);
        $one = $reader->view(['days' => '1']);
        $two = $reader->view(['days' => '1', 'page' => '999']);
        self::assertSame(28, $one['summary']['observations']);
        self::assertSame(2, $two['pages']);
        self::assertSame(2, $two['page']);
        self::assertSame(25, count($one['changes']));
        self::assertSame([3, 1, 1], array_column($two['changes'], 'watch_id'));
        self::assertSame($boundary, $two['changes'][2]['at']);
        self::assertSame($one['summary'], $two['summary']);
        self::assertSame(1, $one['coverage']['unavailable']);
    }

    public function testBadInputIsRejectedBeforeStorageAccess(): void
    {
        $storage = $this->createMock(ReadWatches::class);
        $storage->expects(self::never())->method('forSourceChanges');
        $reader = new Report($storage, new Observation(), $this->createStub(DateTime::class));
        foreach ([
            ['sku' => []], ['website' => 'a/b'], ['source' => "test\n"], ['source' => str_repeat('0', 256)],
            ['sku' => str_repeat('A', 65)], ['days' => '31'], ['page' => '0'], ['days' => null],
        ] as $bad) {
            try {
                $reader->view($bad);
                self::fail('Invalid filter accepted');
            } catch (InputException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testUnreadableMatchingWatchesCountAsUnavailableAlongsideValidEvidence(): void
    {
        $valid = $this->row(1);
        $bad = ['observations' => 'private unreadable evidence'] + $this->row(2);
        $scalar = ['observations' => 'true'] + $this->row(3);
        $unselected = ['observations' => 'private unreadable evidence'] + $this->row(4, sku: 'Other');
        $tester = new CommandTester(new SourceChangesCommand($this->reader([$valid, $bad, $scalar, $unselected])));

        self::assertSame(3, $tester->execute(['--sku' => 'Café-7', '--strict' => true, '--json' => true]));
        $data = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $data['coverage']['unavailable']);
        self::assertSame(1, $data['coverage']['tracking']);
        self::assertSame(2, $data['summary']['observations']);
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public function testFullSnapshotCountsEveryChangeAndExpandsEachVisibleWatchOnlyOnce(): void
    {
        $changes = [];
        foreach (range(0, 23) as $sequence) {
            $changes[] = [
                'at' => self::NOW, 'stock_id' => 2, 'source_code' => 'source-' . $sequence,
                'before' => ['linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 7.0],
                'after' => ['linked' => true, 'enabled' => true, 'in_stock' => true, 'qty' => 0.0],
                'fields' => ['qty'],
            ];
        }
        $storage = $this->createMock(ReadWatches::class);
        $storage->expects(self::never())->method('all');
        $storage->expects(self::exactly(2))->method('forSourceChanges')->with('', '')
            ->willReturnCallback(static function (): \Generator {
                foreach (range(1, 1000) as $id) {
                    yield [
                        'id' => $id, 'sku' => 'SKU-' . $id, 'website' => 'regional', 'store_code' => 'view',
                        'state' => 'resolved', 'qty' => '3.0000',
                        'observations' => json_encode(['unused' => str_repeat('x', 50000)], JSON_THROW_ON_ERROR),
                    ];
                }
            });
        $observations = new class ($changes) extends Observation {
            /** @var int */
            public int $reads = 0;

            public function __construct(private readonly array $changes)
            {
                parent::__construct();
            }

            public function sourceHistory(array $history, string $at): array
            {
                ++$this->reads;
                return ['status' => 'tracking', 'sampled_at' => $at, 'changes' => $this->changes];
            }
        };
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));

        $reader = new Report($storage, $observations, $clock);
        $first = $reader->view();
        $data = $reader->view(['page' => '999999']);

        self::assertSame(
            ['observations' => 24000, 'watches' => 1000, 'skus' => 1000, 'sources' => 24],
            $data['summary']
        );
        self::assertSame($first['summary'], $data['summary']);
        self::assertSame($first['coverage'], $data['coverage']);
        self::assertSame(1000, $first['coverage']['tracking']);
        self::assertSame(2004, $observations->reads);
        self::assertSame(960, $data['page']);
        self::assertSame(960, $data['pages']);
        self::assertSame([2, ...array_fill(0, 24, 1)], array_column($data['changes'], 'watch_id'));
        self::assertSame('source-0', $data['changes'][0]['source_code']);
        self::assertSame('source-23', $data['changes'][1]['source_code']);
        self::assertSame([...array_fill(0, 24, 1000), 999], array_column($first['changes'], 'watch_id'));
        self::assertSame(7.0, $data['changes'][0]['before']['qty']);
        self::assertSame(0.0, $data['changes'][0]['after']['qty']);
        self::assertSame('3.0000', $data['changes'][0]['requested_qty']);
    }

    public function testCommandStrictUsesAllMatchesAndDoesNotLeakPrivateErrors(): void
    {
        $tester = new CommandTester(new SourceChangesCommand($this->reader([$this->row(1)])));
        self::assertSame(3, $tester->execute(['--source' => '002', '--strict' => true, '--json' => true]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['schema_version']);
        self::assertSame(1, $report['summary']['observations']);
        self::assertSame(0, $tester->execute(['--source' => 'missing', '--strict' => true]));
        self::assertStringContainsString('Observations 0', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['--days' => '60']));
        $storage = $this->createStub(ReadWatches::class);
        $storage->method('forSourceChanges')->willThrowException(new \RuntimeException('private storage failure'));
        $reader = new Report($storage, new Observation(), $this->createStub(DateTime::class));
        $tester = new CommandTester(new SourceChangesCommand($reader));
        self::assertSame(1, $tester->execute(['--json' => true]));
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public function testTextAndRoleBoundariesKeepMerchantValuesSafe(): void
    {
        self::assertSame('KramKit_MsiInventoryDiagnostics::monitor', Index::ADMIN_RESOURCE);
        $reader = $this->reader([$this->row(1, sku: "SKU\x1b[32m\n<info>")]);
        $tester = new CommandTester(new SourceChangesCommand($reader));
        self::assertSame(0, $tester->execute([]));
        self::assertStringNotContainsString("\x1b", $tester->getDisplay());
        self::assertStringContainsString('SKU [32m <info>', $tester->getDisplay());
        $block = (new \ReflectionClass(Dashboard::class))->newInstanceWithoutConstructor();
        $change = $reader->view(['source' => '002'])['changes'][0];
        self::assertSame('Quantity changed from 7 to 0', (string)$block->differences($change)[0]);
        self::assertStringContainsString('baseline', (string)$block->coverageMessage('baseline'));
    }

    private function reader(array $rows): Report
    {
        $storage = $this->createStub(ReadWatches::class);
        $storage->method('forSourceChanges')->willReturn($rows);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));

        return new Report($storage, new Observation(), $clock);
    }

    private function row(int $id, string $sku = 'Café-7', string $website = 'regional', string $at = self::NOW): array
    {
        $observation = new Observation();
        $source = ['linked' => true, 'enabled' => true, 'in_stock' => true];
        $row = [
            'id' => $id, 'sku' => $sku, 'website' => $website, 'store_code' => 'regionalview',
            'qty' => '3.0000', 'state' => 'pending',
        ];
        foreach ([7, 0] as $qty) {
            $sample = $observation->capture([
                'status' => 'pass', 'stock_id' => 2, 'source_qty' => 7, 'findings' => [],
                'sources' => [
                    ['code' => '002', 'qty' => $qty] + $source,
                    ['code' => '東京', 'qty' => 7 - $qty] + $source,
                ],
            ], false, $at);
            $saved = json_decode($row['observations'] ?? '{}', true, 12, JSON_THROW_ON_ERROR);
            $row = $observation->advance($row, $saved + ['private' => 'private'], $sample) + $row;
        }
        return $row;
    }
}
