<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Console\TextReport;
use KramKit\MsiInventoryDiagnostics\Model\Assessment;
use PHPUnit\Framework\TestCase;

final class TextReportTest extends TestCase
{
    public function testTerminalControlsAreRemovedAndMissingSignalsAreExplicit(): void
    {
        $row = (new Assessment())->evaluate([
            'website' => 'north', 'assigned' => true, 'enabled' => true, 'stock_id' => 3,
            'stock_name' => "North\e[31m\nDepot", 'stock_qty' => 0.0, 'salable' => true,
        ], false, 1.0);
        $output = (new TextReport())->render([
            'sku' => 'CAM-12', 'product_type' => 'configurable', 'requested_qty' => 1.0,
            'generated_at' => '2026-12-26T00:00:00+00:00', 'websites' => [$row],
        ]);
        self::assertStringNotContainsString("\e", $output);
        self::assertStringNotContainsString("\nDepot", $output);
        self::assertStringContainsString('[UNKNOWN] north', $output);
        self::assertStringContainsString('Stock 0 + reservations (-)', $output);
        self::assertStringContainsString('[quantity_unsupported]', $output);
    }
}
