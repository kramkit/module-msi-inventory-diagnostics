<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Model\Support\OrderEvidence;
use PHPUnit\Framework\TestCase;

class OrderEvidenceTest extends TestCase
{
    public function testOnlyTypedFactsAndConsistentAliasesLeaveTheStore(): void
    {
        $exporter = new OrderEvidence();
        $report = $this->report();
        $input = $this->history();
        $result = $exporter->export($report, $input);
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        self::assertDoesNotMatchRegularExpression(
            '/private|customer|address|stock_id|order_item_id|2026-|reservation_id|45678|99887|44991|55992|00045/',
            $json
        );
        self::assertSame('stock-1', $result['current_stock']);
        self::assertSame('sku-1', $result['balances'][0]['sku']);
        self::assertSame('stock-2', $result['balances'][0]['stock']);
        self::assertSame('-2.0001', $result['balances'][0]['observed']);
        self::assertSame('0.0000', $result['balances'][0]['expected']);
        self::assertSame('-2.0001', $result['balances'][0]['difference']);
        self::assertSame('other', $result['movements'][0]['event']);
        self::assertSame('other', $result['movements'][0]['reference']);
        self::assertSame('stock-2', $result['movements'][0]['stock']);
        self::assertSame('sku-1', $result['movements'][0]['sku']);
        $shipments = $result['fulfillment']['shipment']['documents'];
        self::assertSame(['source-1', 'source-1', 'source-2'], array_column($shipments, 'source'));
        self::assertSame('sku-1', $shipments[0]['lines'][0]['sku']);
        self::assertSame('sku-2', $shipments[0]['lines'][0]['order_sku']);
        self::assertSame('1.0000', $shipments[0]['lines'][0]['quantity']);
        self::assertTrue($shipments[0]['lines'][0]['child']);
        self::assertTrue($result['fulfillment']['shipment']['lines_truncated']);
        self::assertSame('other', $result['fulfillment']['invoice']['documents'][0]['state']);
        self::assertNull($result['fulfillment']['invoice']['documents'][0]['source']);
        self::assertNull($result['fulfillment']['creditmemo']['documents'][0]['lines'][0]['quantity']);
        $report['balances'][0]['sku'] = 'different';
        self::assertSame('sku-1', $exporter->export($report, $input)['balances'][0]['sku']);
    }

    public function testPartialEvidenceNeverSuggestsAnActionableQuantity(): void
    {
        $report = $this->report();
        $report['status'] = $report['lifecycle'] = 'private-custom';
        $report['current_stock'] = null;
        $report['coverage'] = ['references', 'private-custom'];
        $report['balances'][0]['expected'] = null;
        $data = (new OrderEvidence())->export($report, ['status' => 'unavailable', 'error' => 'private']);
        self::assertSame(['references', 'other'], $data['coverage']);
        self::assertSame('other', $data['lifecycle']);
        self::assertSame('other', $data['status']);
        self::assertNull($data['current_stock']);
        self::assertNull($data['balances'][0]['expected']);
        self::assertNull($data['balances'][0]['difference']);
        self::assertSame(['status' => 'unavailable'], $data['fulfillment']);
        self::assertStringNotContainsString('private', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function report(): array
    {
        return [
            'order' => ['entity_id' => 45678, 'increment_id' => 'private', 'address' => 'private'],
            'website_code' => 'private', 'current_stock' => ['id' => 44991, 'name' => 'private'],
            'status' => 'review_balance', 'lifecycle' => 'final', 'coverage' => [],
            'unresolved_count' => 0, 'movement_count' => 1, 'balance_count' => 1,
            'balances' => [[
                'sku' => '00045', 'stock_id' => 55992, 'events' => 1,
                'net' => -20001, 'expected' => 0, 'difference' => -20001,
            ]],
            'movements' => [[
                'sku' => '00045', 'stock_id' => 55992, 'event' => 'private', 'reference' => 'private',
                'reservation_id' => 99887, 'metadata' => 'private', 'quantity' => -20001,
            ]],
        ];
    }

    private function history(): array
    {
        $document = [
            'number' => 'private', 'created_at' => '2026-12-26 10:00:00', 'state' => 'private',
            'source' => 'private-warehouse',
            'lines' => [[
                'order_item_id' => 99887, 'order_item_matched' => true, 'order_sku' => '45',
                'sku' => '00045', 'order_parent_id' => 45678, 'quantity' => '1.0000',
            ]],
        ];
        $sample = ['documents_truncated' => false, 'lines_truncated' => true, 'documents' => [99887 => $document]];
        $types = array_fill_keys(['invoice', 'shipment', 'creditmemo'], $sample);
        $types['shipment']['documents'][] = $document;
        $types['shipment']['documents'][] = ['source' => 'private-east'] + $document;
        $types['creditmemo']['documents'][99887]['lines'][0]['quantity'] = 'private';
        return ['status' => 'ready', 'sources_available' => true, 'types' => $types];
    }
}
