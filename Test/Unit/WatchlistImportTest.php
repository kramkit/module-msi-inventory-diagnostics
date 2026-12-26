<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Observation;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\WatchStore;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Scope;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\WatchRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\InventoryConfigurationApi\Model\IsSourceItemManagementAllowedForProductTypeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class WatchlistImportTest extends TestCase
{
    private const HEADER = "sku,website,qty,store,group\n";

    /** @var WatchStore&MockObject */
    private WatchStore $store;

    /** @var Diagnose&MockObject */
    private Diagnose $diagnose;

    /** @var AdapterInterface&MockObject */
    private AdapterInterface $db;

    /** @var LockManagerInterface&MockObject */
    private LockManagerInterface $locks;

    /** @var Import */
    private Import $import;

    /**
     * Use the real CSV and SKU/quantity validators with scoped catalog fixtures.
     */
    protected function setUp(): void
    {
        $this->store = $this->createMock(WatchStore::class);
        $this->diagnose = $this->createMock(Diagnose::class);
        $this->db = $this->createMock(AdapterInterface::class);
        $this->locks = $this->createMock(LockManagerInterface::class);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->db);
        $scope = $this->createStub(Scope::class);
        $scope->method('resolve')->willReturnCallback(static fn ($website) => [$website, null]);
        $scope->method('group')->willReturnCallback(static fn ($group) => $group === '' ? null : (int)$group);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn(['base' => true]);
        $catalog = $this->createStub(CatalogEvidence::class);
        $catalog->method('identify')->willReturnCallback(static fn ($sku) => [
            'sku' => $sku === 'café, "l"' ? 'Café, "L"' : $sku,
            'type' => $sku === 'PARENT' ? 'configurable' : 'simple',
        ]);
        $types = $this->createStub(IsSourceItemManagementAllowedForProductTypeInterface::class);
        $types->method('execute')->willReturnCallback(static fn ($type) => $type === 'simple');

        $this->import = new Import(
            new CsvRows(),
            new WatchRequest(new DiagnosticInput(), $scope, $stores, $catalog, $types),
            $this->store,
            $this->diagnose,
            new Observation(),
            $resource,
            $this->locks,
            new NullLogger()
        );
    }

    /**
     * Preview recognizes the canonical watch key and reports malformed requests by line.
     */
    public function testPreviewUsesCanonicalKeysWithoutObservationsOrWrites(): void
    {
        $this->locks->expects(self::never())->method('lock');
        $this->db->expects(self::never())->method('beginTransaction');
        $this->diagnose->expects(self::never())->method('execute');
        $this->store->expects(self::never())->method('record');
        $this->store->expects(self::exactly(3))->method('find')->willReturnMap([
            ['Café, "L"', 'base', '1.0000', '', '0', null],
            ['EXISTING', 'base', '1.0000', '', '', ['automatic' => '0']],
            ['AUTO', 'base', '1.0000', '', '', ['automatic' => '1']],
        ]);

        $report = $this->import->fromText("\xEF\xBB\xBF" . self::HEADER . implode("\r\n", [
            '"Café, ""L""",base,01,,0',
            '"café, ""l""",base,1.0,,0',
            'EXISTING,base,,,',
            'AUTO,base,1,,',
            'PARENT,base,1,,',
            'BAD,base,1e2,,',
            '"INVALID,base,1,,',
            'OTHER,missing,1,,',
        ]));

        self::assertSame('blocked', $report['status']);
        self::assertSame([
            'new' => 1, 'existing' => 1, 'duplicate' => 1, 'invalid' => 4, 'automatic_conflict' => 1,
            'error' => 0, 'created' => 0,
        ], $report['counts']);
        self::assertSame('0', $report['rows'][0]['group']);
        self::assertSame('1.0000', $report['rows'][0]['qty']);
        self::assertSame(2, $report['rows'][1]['duplicate_of']);
        self::assertSame(8, $report['rows'][6]['line']);
        self::assertSame('invalid_csv', $report['rows'][6]['error']);
    }

    /**
     * An applied watch gets one initial observation, including across duplicate lines and a replay.
     */
    public function testApplyIsAtomicAndIdempotent(): void
    {
        $stored = [];
        $this->expectLock(2);
        $this->store->method('find')->willReturnCallback(static function ($sku) use (&$stored) {
            return $stored[$sku] ?? null;
        });
        $this->store->expects(self::once())->method('count')->with('', false)->willReturn(499);
        $this->diagnose->expects(self::once())->method('execute')->with('NEW', 'base', '1.0000', '', '0', false)
            ->willReturn($this->diagnostic('NEW', 0));
        $this->expectTransaction();
        $this->store->expects(self::once())->method('record')->willReturnCallback(
            static function ($watch, $sample) use (&$stored): int {
                self::assertSame([
                    'sku' => 'NEW', 'website' => 'base', 'qty' => '1.0000', 'store_code' => '',
                    'group_id' => '0', 'automatic' => 0, 'state' => 'pending',
                ], $watch);
                self::assertSame('pass', $sample['status']);
                self::assertSame([], $sample['codes']);
                $stored['NEW'] = $watch;
                return 10;
            }
        );

        $csv = self::HEADER . "NEW,base,1,,0\nNEW,base,1.0,,0\n";
        $applied = $this->import->fromText($csv, true);
        $replayed = $this->import->fromText($csv, true);

        self::assertSame('applied', $applied['status']);
        self::assertSame(['created', 'duplicate'], array_column($applied['rows'], 'status'));
        self::assertSame('unchanged', $replayed['status']);
        self::assertSame(['existing', 'duplicate'], array_column($replayed['rows'], 'status'));
    }

    /**
     * An insert failure rolls back the entire list and releases the monitor lock.
     */
    public function testSecondInsertFailureRollsBackFirstInsert(): void
    {
        $this->expectLock();
        $this->expectTransaction(false);
        $this->diagnose->expects(self::exactly(2))->method('execute')
            ->willReturnCallback(fn ($sku) => $this->diagnostic($sku));
        $this->store->expects(self::exactly(2))->method('record')->willReturnCallback(
            static function ($watch): int {
                if ($watch['sku'] === 'SECOND') {
                    throw new RuntimeException('Insert failed.');
                }
                return 10;
            }
        );

        $report = $this->import->fromText(self::HEADER . "FIRST,base,,,\nSECOND,base,,,\n", true);

        self::assertSame('error', $report['status']);
        self::assertSame('import_failed', $report['error']);
        self::assertSame(0, $report['counts']['created']);
    }

    /**
     * Reject a stale or invalid confirmation before calling the storage adapter.
     */
    public function testApplyRevalidatesAgainstAnAutomaticWatch(): void
    {
        $csv = self::HEADER . "NEW,base,,,\n";
        $this->expectLock();
        $this->store->method('find')->willReturnOnConsecutiveCalls(null, ['automatic' => '1']);
        $this->store->expects(self::never())->method('record');
        $this->diagnose->expects(self::never())->method('execute');
        $this->db->expects(self::never())->method('beginTransaction');

        self::assertSame('ready', $this->import->fromText($csv)['status']);
        $report = $this->import->fromText($csv, true);

        self::assertSame('blocked', $report['status']);
        self::assertSame('automatic_conflict', $report['rows'][0]['status']);
    }

    /**
     * Confirmation cannot add a row reviewed as already monitored or with a different canonical key.
     */
    public function testApplyRejectsAdditionsOutsideTheReviewedPlan(): void
    {
        $this->expectLock();
        $this->diagnose->expects(self::never())->method('execute');
        $this->store->expects(self::never())->method('record');
        $this->db->expects(self::never())->method('beginTransaction');

        $csv = self::HEADER . "NEW,base,,,\nEXISTING,base,,,\n";
        $approved = [2 => hash('sha256', implode("\0", ['OLD-CANONICAL', 'base', '1.0000', '', '']))];
        $report = $this->import->fromText($csv, true, $approved);

        self::assertSame('blocked', $report['status']);
        self::assertSame(['confirmation_changed', 'confirmation_changed'], array_column($report['rows'], 'error'));
    }

    /**
     * A live diagnosis failure blocks every insert and identifies the failed row.
     */
    public function testChangedScopeDuringObservationBlocksTheImport(): void
    {
        $this->expectLock();
        $this->db->expects(self::never())->method('beginTransaction');
        $this->store->expects(self::never())->method('record');
        $this->diagnose->expects(self::exactly(2))->method('execute')->willReturnCallback(function ($sku) {
            if ($sku === 'SECOND') {
                throw new InputException(__('The selected customer group no longer exists.'));
            }
            return $this->diagnostic($sku);
        });

        $report = $this->import->fromText(self::HEADER . "FIRST,base,,,\nSECOND,base,,,\n", true);
        self::assertSame('blocked', $report['status']);
        self::assertSame(3, $report['rows'][1]['line']);
        self::assertSame('invalid_diagnostic_input', $report['rows'][1]['error']);
    }

    /**
     * Locks held by another monitor operation stay with that operation.
     */
    public function testBusyMonitorDoesNotReleaseForeignLockOrReadData(): void
    {
        $this->locks->expects(self::once())->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(false);
        $this->locks->expects(self::never())->method('unlock');
        $this->store->expects(self::never())->method('find');
        $this->store->expects(self::never())->method('record');
        $this->diagnose->expects(self::never())->method('execute');
        $this->db->expects(self::never())->method('beginTransaction');
        $report = $this->import->fromText(self::HEADER . 'NEW,base,,,', true);
        self::assertSame('monitor_busy', $report['error']);
    }

    /**
     * A full watch list blocks an import before any observations.
     */
    public function testCapacityIncludesExistingManualWatches(): void
    {
        $this->expectLock();
        $this->store->method('count')->willReturn(499);
        $this->store->expects(self::never())->method('record');
        $this->db->expects(self::never())->method('beginTransaction');
        $this->diagnose->expects(self::never())->method('execute');

        $report = $this->import->fromText(self::HEADER . "FIRST,base,,,\nSECOND,base,,,\n", true);

        self::assertSame('blocked', $report['status']);
        self::assertSame('watch_limit', $report['error']);
    }

    /**
     * A batch past either surface's row limit reports the overflowing physical line.
     */
    public function testRowLimitsCountPhysicalRecordsIncludingDuplicates(): void
    {
        $this->locks->expects(self::never())->method('lock');
        $this->db->expects(self::never())->method('beginTransaction');
        $this->diagnose->expects(self::never())->method('execute');
        $this->store->expects(self::exactly(2))->method('find');
        $admin = self::HEADER . str_repeat("NEW,base,,,\n", Import::ADMIN_ROWS + 1);
        $report = $this->import->fromText($admin);
        self::assertSame(['line' => 52, 'status' => 'invalid', 'error' => 'row_limit'], end($report['rows']));
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, self::HEADER . str_repeat("NEW,base,,,\n", Import::CLI_ROWS + 1));
        rewind($stream);
        try {
            $report = $this->import->execute($stream);
        } finally {
            fclose($stream);
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction
        self::assertSame(['line' => 502, 'status' => 'invalid', 'error' => 'row_limit'], end($report['rows']));
    }

    /**
     * Expect one lock around each apply and no lock for preview.
     *
     * @param int $times
     */
    private function expectLock(int $times = 1): void
    {
        $this->locks->expects(self::exactly($times))->method('lock')->with('kramkit_msi_monitor', 0)->willReturn(true);
        $this->locks->expects(self::exactly($times))->method('unlock')->with('kramkit_msi_monitor')->willReturn(true);
    }

    /**
     * Track the real transaction boundary expected by the import.
     *
     * @param bool $commit
     */
    private function expectTransaction(bool $commit = true): void
    {
        $level = 0;
        $this->db->expects(self::once())->method('beginTransaction')->willReturnCallback(
            static function () use (&$level) {
                ++$level;
            }
        );
        $this->db->method('getTransactionLevel')->willReturnCallback(static function () use (&$level): int {
            return $level;
        });
        $this->db->expects($commit ? self::once() : self::never())->method('commit');
        $this->db->expects($commit ? self::never() : self::once())->method('rollBack');
    }

    /**
     * Return a scoped snapshot that the real Observation class can capture.
     *
     * @param string $sku
     * @param int|null $group
     * @return array
     */
    private function diagnostic(string $sku, ?int $group = null): array
    {
        return [
            'sku' => $sku, 'store' => '', 'customer_group_id' => $group,
            'websites' => [['website' => 'base', 'findings' => [], 'status' => 'pass']],
        ];
    }
}
