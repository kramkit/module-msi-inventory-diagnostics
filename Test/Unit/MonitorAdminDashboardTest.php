<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Monitor\Dashboard;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

class MonitorAdminDashboardTest extends TestCase
{
    public function testDashboardEscapesDataAndLinksAnOpenEntryToAuthorizedDiagnosis(): void
    {
        $output = $this->renderDashboard(true, 'open');

        self::assertStringContainsString('&lt;SKU&gt;', $output);
        self::assertStringContainsString('No eligible linked source item', $output);
        self::assertStringContainsString('&lt;signal&gt;', $output);
        self::assertStringContainsString('Customer group 0', $output);
        self::assertMatchesRegularExpression('/name="group"\s+value="0"/', $output);
        self::assertMatchesRegularExpression('/name="store"\s+value="fr"/', $output);
        self::assertStringContainsString('name="catalog_limit"', $output);
        self::assertStringContainsString('value="125"', $output);
        self::assertStringNotContainsString('<SKU>', $output);
        self::assertStringContainsString('&lt;finding&gt;', $output);
        self::assertStringContainsString('Previous (2026-12-26 10:00:00 UTC)', $output);
        self::assertStringContainsString('Stock data quantity', $output);
        self::assertStringContainsString('Page 2 of 3 (61 entries)', $output);
        self::assertStringContainsString('value="ack"', $output);
        self::assertStringContainsString('method="post" action="/admin/report"', $output);
        self::assertStringContainsString('name="form_key" value="unitformkey"', $output);
        self::assertStringContainsString('Some watches need a fresh check.', $output);
        self::assertStringContainsString('If the coverage gap persists, check Magento cron.', $output);
        self::assertStringContainsString('69 of 70', $output);
        self::assertStringContainsString('Stale check', $output);
    }

    public function testResolvedEntryOmitsAcknowledgeAndUnauthorizedDiagnosis(): void
    {
        $output = $this->renderDashboard(false, 'resolved', false);

        self::assertStringNotContainsString('value="ack"', $output);
        self::assertStringNotContainsString('/admin/report', $output);
        self::assertStringContainsString('value="recheck"', $output);
        self::assertStringContainsString('value="remove"', $output);
        self::assertStringContainsString('Paused', $output);
        self::assertStringContainsString('Run a batch now or enable scheduled checks', $output);
    }

    public function testProfilesDescribeCapsAndSavingWithoutRunning(): void
    {
        $output = $this->renderDashboard(false, 'resolved');
        self::assertStringContainsString('name="monitor_action" value="workload"', $output);
        self::assertStringContainsString('for="inventory-workload-profile"', $output);
        self::assertStringContainsString('aria-describedby="inventory-workload-help"', $output);
        self::assertMatchesRegularExpression('/value="quiet"\s+selected/', $output);
        self::assertStringContainsString('Quiet — 1 s budget, up to 20 watches and 5 catalog products', $output);
        self::assertStringContainsString(
            'Balanced — 2 s budget, up to 100 watches and 25 catalog products',
            $output
        );
        self::assertStringContainsString(
            'Extended — 12 s budget, up to 100 watches and 500 catalog products',
            $output
        );
        self::assertStringContainsString('Saving a profile does not run checks.', $output);
        self::assertStringContainsString('One slow item can exceed the budget', $output);
        self::assertStringContainsString('Three consecutive failed probes', $output);
        self::assertStringContainsString(
            'No scheduled batch recorded. Manual runs do not update this activity.',
            $output
        );
    }

    /**
     * @param string $reason
     * @param string $label
     * @param string $action
     */
    #[DataProvider('scheduledStops')]
    public function testScheduledActivityShowsCountsAndMeaningfulStop(
        string $reason,
        string $label,
        string $action
    ): void {
        $output = $this->renderDashboard(false, 'resolved', true, [
            'at' => '2026-12-26 10:05:00', 'profile' => '<extended>', 'elapsed_ms' => 12034,
            'checked' => 19, 'discovered' => 2, 'failed' => 3, 'stop' => $reason,
        ]);
        self::assertStringContainsString('2026-12-26 10:05:00 UTC', $output);
        self::assertStringContainsString('Profile &lt;extended&gt;', $output);
        self::assertStringContainsString('12034 ms elapsed · 19 checked · 2 visited · 3 failed', $output);
        self::assertStringContainsString($label, $output);
        self::assertStringContainsString($action, $output);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function scheduledStops(): iterable
    {
        yield 'completed' => ['completed', 'Completed', 'completed within its workload caps'];
        yield 'time' => ['time_limit', 'Time budget reached', 'Remaining work is deferred'];
        yield 'items' => ['item_limit', 'Item limit reached', 'Remaining work is deferred'];
        yield 'paused' => ['paused', 'Scheduled checks paused', 'Enable scheduled checks'];
        yield 'busy' => ['host_busy', 'Deferred by the host load limit', 'next scheduled pass will retry'];
        yield 'unknown' => ['load_unavailable', 'Host load check unavailable', 'Inventory configuration'];
        yield 'slow' => ['slow_checks', 'Deferred after three slow checks', 'Check database load and watch age'];
        yield 'failures' => ['probe_failures', 'Stopped after repeated probe failures', 'Check Magento logs'];
    }

    private function renderDashboard(
        bool $canDiagnose,
        string $state,
        bool $enabled = true,
        ?array $scheduled = null
    ): string {
        $block = $this->createPartialMock(
            Dashboard::class,
            [
                'getWorkspaceLinks', 'canDiagnose', 'getFormKey', 'getDashboardUrl', 'getUrl',
                'getWebsiteOptions', 'getScopeOptions',
            ]
        );
        (new ReflectionProperty(Dashboard::class, 'signals'))->setValue(
            $block,
            new \KramKit\MsiInventoryDiagnostics\Model\Incident\Signals()
        );
        $options = $this->createStub(\KramKit\MsiInventoryDiagnostics\Block\Adminhtml\ScopeOptions::class);
        $options->method('storeOptions')->willReturn(['fr' => 'French']);
        $options->method('groupOptions')->willReturn([0 => 'Guests']);
        $block->method('getScopeOptions')->willReturn($options);
        $block->expects(self::once())->method('canDiagnose')->willReturn($canDiagnose);
        $block->method('getWorkspaceLinks')->willReturn([['url' => '/admin/incident', 'label' => 'Review incidents']]);
        $block->method('getFormKey')->willReturn('unitformkey');
        $block->method('getDashboardUrl')->willReturn('/admin/monitor');
        $block->method('getWebsiteOptions')->willReturn(['europe' => 'Europe']);
        $block->expects($canDiagnose ? self::once() : self::never())->method('getUrl')
            ->with('msidiagnostics/report/index', ['_current' => false])
            ->willReturn('/admin/report');
        $block->setData('filter', $state);
        $block->setData('dashboard', [
            'profile' => 'quiet',
            'last_scheduled' => $scheduled,
            'enabled' => $enabled,
            'catalog' => '',
            'catalog_limit' => 125,
            'cursor' => 0,
            'cycles' => 0,
            'last_run' => null,
            'tracked' => 70,
            'open' => 1,
            'page' => 2,
            'pages' => 3,
            'total' => 61,
            'freshness' => [
                'max_age_minutes' => 60, 'fresh' => 69, 'stale' => 1, 'never_checked' => 0,
                'oldest_checked_at' => '2026-12-26 11:00:00', 'oldest_age_seconds' => 3660,
            ],
            'items' => [[
                'id' => 9,
                'sku' => '<SKU>',
                'website' => 'europe',
                'qty' => '1.0000',
                'customer_group_id' => 0,
                'store' => 'fr',
                'timeline' => [[
                    'state' => 'verifying', 'at' => '2026-12-26 10:00:00',
                    'salable_qty' => 0, 'stock_id' => 1, 'codes' => ['<signal>', 'sources_excluded'],
                ]],
                'auto' => false,
                'state' => $state,
                'last' => ['at' => '2026-12-26 11:00:00', 'stock_qty' => 1.0, 'codes' => ['<finding>']],
                'before' => ['at' => '2026-12-26 10:00:00', 'stock_qty' => 0.0, 'codes' => []],
                'checked_at' => '2026-12-26 11:00:00',
                'freshness' => 'stale',
                'opened_at' => null,
                'changes' => [['field' => 'stock_qty', 'from' => 0.0, 'to' => 1.0]],
            ]],
        ]);
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );

        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/monitor/index.phtml';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
