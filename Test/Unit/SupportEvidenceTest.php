<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use PHPUnit\Framework\TestCase;

class SupportEvidenceTest extends TestCase
{
    public function testExportProjectsOnlySafeFieldsAndKeepsQuantities(): void
    {
        $private = 'PRIVATE-Café';
        $report = [
            'schema_version' => 2,
            'sku' => $private,
            'product_name' => $private,
            'product_type' => $private,
            'store' => $private,
            'customer_group_id' => 801,
            'generated_at' => $private,
            'requested_qty' => 2.5,
            'components' => ['items' => [['sku' => $private, 'name' => $private]]],
            'websites' => [
                $private => [
                    'website' => $private,
                    'website_name' => $private,
                    'store' => $private,
                    'stock_id' => 901,
                    'stock_name' => $private,
                    'status' => 'blocked',
                    'assigned' => true,
                    'enabled' => false,
                    'default_stock' => false,
                    'stock_qty' => 0,
                    'source_qty' => 14.25,
                    'salable_qty' => INF,
                    'calculated_qty' => -INF,
                    'min_sale_qty' => '801',
                    'max_sale_qty' => NAN,
                    'backorders' => 1,
                    'reservation_qty' => -2.75,
                    'sources' => [
                        $private => [
                            'code' => $private,
                            'name' => $private,
                            'linked' => true,
                            'enabled' => 'true',
                            'in_stock' => false,
                            'qty' => 0.0,
                        ],
                    ],
                    'reservations' => [
                        'events' => 9,
                        'orders' => 4,
                        'final_count' => 1,
                        'unknown_events' => 0,
                        'truncated' => false,
                        'open_qty' => -2.75,
                        'final_qty' => 0.0,
                        'unknown_qty' => 0,
                        'order_ids' => [801],
                        'metadata' => $private,
                    ],
                    'findings' => [
                        ['code' => 'quantity_rejected', 'severity' => $private, 'message' => $private],
                        ['code' => $private, 'severity' => 'blocker'],
                    ],
                    'errors' => [['code' => $private, 'message' => $private]],
                    'unavailable' => [$private],
                ],
            ],
            'health' => [
                'status' => $private,
                'checks' => [
                    [
                        'code' => 'indexer.inventory',
                        'status' => 'review',
                        'label' => $private,
                        'evidence' => $private,
                        'action' => $private,
                    ],
                    ['code' => 'cron.indexer_update_all_views', 'status' => $private],
                    ['code' => $private, 'status' => 'review'],
                ],
            ],
        ];

        $export = (new Evidence())->export($report);
        self::assertSame([
            'schema_version' => 1,
            'requested_qty' => 2.5,
            'websites' => [[
                'stock' => 'stock-1',
                'status' => 'blocked',
                'assigned' => true,
                'enabled' => false,
                'default_stock' => false,
                'salable' => null,
                'requested_salable' => null,
                'stock_salable' => null,
                'manage_stock' => null,
                'decimal_qty' => null,
                'alternative_qty' => null,
                'salable_qty' => null,
                'stock_qty' => 0,
                'source_qty' => 14.25,
                'reservation_qty' => -2.75,
                'threshold' => null,
                'calculated_qty' => null,
                'min_sale_qty' => null,
                'max_sale_qty' => null,
                'qty_increment' => null,
                'backorders' => 1,
                'sources' => [[
                    'source' => 'source-1',
                    'linked' => true,
                    'enabled' => null,
                    'in_stock' => false,
                    'qty' => 0.0,
                ]],
                'reservations' => [
                    'truncated' => false,
                    'events' => 9,
                    'orders' => 4,
                    'final_count' => 1,
                    'unknown_events' => 0,
                    'open_qty' => -2.75,
                    'final_qty' => 0.0,
                    'unknown_qty' => 0,
                ],
                'findings' => [['code' => 'quantity_rejected', 'severity' => 'blocker']],
            ]],
            'health' => [
                'status' => 'unknown',
                'checks' => [
                    ['code' => 'indexer.inventory', 'status' => 'review'],
                    ['code' => 'cron.indexer_update_all_views', 'status' => 'unknown'],
                ],
            ],
        ], $export);
        $json = json_encode($export, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString($private, $json);
    }

    public function testAliasesAreConsistentAcrossWebsiteRowsAndResetPerExport(): void
    {
        $evidence = new Evidence();
        $first = ['stock_id' => 42, 'sources' => [['code' => '123'], ['code' => '0123']]];
        $second = ['stock_id' => 7, 'sources' => [['code' => '0123'], ['code' => 'other']]];
        $missing = [
            'stock_id' => '42',
            'status' => new \stdClass(),
            'sources' => [['code' => 123], null],
            'reservations' => new \stdClass(),
            'findings' => ['quantity_rejected', ['code' => []]],
        ];
        $export = $evidence->export(['websites' => [$first, $second, $first, $missing], 'health' => new \stdClass()]);

        self::assertSame(['stock-1', 'stock-2', 'stock-1', null], array_column($export['websites'], 'stock'));
        self::assertSame([
            ['source-1', 'source-2'],
            ['source-2', 'source-3'],
            ['source-1', 'source-2'],
            [null],
        ], array_map(static fn (array $row): array => array_column($row['sources'], 'source'), $export['websites']));
        self::assertSame('unknown', $export['websites'][3]['status']);
        self::assertNull($export['websites'][3]['reservations']);
        self::assertSame([], $export['websites'][3]['findings']);
        self::assertSame(['status' => 'unknown', 'checks' => []], $export['health']);

        $next = $evidence->export(['websites' => [$second]]);
        self::assertSame('stock-1', $next['websites'][0]['stock']);
        self::assertSame(['source-1', 'source-2'], array_column($next['websites'][0]['sources'], 'source'));
    }
}
