<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Incident\Dashboard;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Incident\Index;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

class IncidentAdminTest extends TestCase
{
    public function testPagePreviewPreservesOnlyTheDisplayedWatchIdsAndExplicitScope(): void
    {
        $dashboard = $this->createPartialMock(Dashboard::class, ['getUrl']);
        $dashboard->expects(self::once())->method('getUrl')->with('msidiagnostics/recheck/index', [
            '_current' => false,
            '_query' => ['group' => 'stock:3:::not_salable', 'watch_ids' => '25,26', 'website' => 'regional'],
        ])->willReturn('/preview');
        $group = ['id' => 'stock:3:::not_salable', 'watch_ids' => range(1, 26)];
        $requests = array_map(static fn (int $id): array => [
            'watch_id' => $id, 'state' => 'open', 'checked_at' => '2026-12-26 12:00:00',
        ], $group['watch_ids']);
        $page = $dashboard->getListPage(['groups' => [$group], 'requests' => $requests], $group['id'], 2);
        self::assertSame('/preview', $dashboard->getRecheckUrl(
            ['website' => 'regional', 'signal' => ''],
            $group['id'],
            array_column($page['items'], 'watch_id')
        ));
    }

    public function testControllerReadsOnceUsingExactQueryAndDisablesCaching(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getQueryValue')->willReturnMap([
            ['website', '', 'us'], ['signal', '', 'quantity_rejected'],
            ['group', '', Dashboard::VERIFICATION], ['page', '1', '2'],
        ]);
        $request->expects(self::never())->method('getPostValue');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $block = $this->createStub(Dashboard::class);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.incident', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('setActiveMenu')->with('KramKit_MsiInventoryDiagnostics::incident');
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);
        $reader = $this->createMock(Report::class);
        $reader->expects(self::once())->method('view')->with('us', 'quantity_rejected')->willReturn(['groups' => []]);
        $controller = new Index($context, $pages, $reader, $this->createStub(LoggerInterface::class));

        self::assertNotInstanceOf(HttpPostActionInterface::class, $controller);
        self::assertSame('KramKit_MsiInventoryDiagnostics::monitor', Index::ADMIN_RESOURCE);
        self::assertSame($page, $controller->execute());
    }

    public function testRequestScopeIsEscapedAndUsesPostOnlyForAnAuthorizedDiagnosis(): void
    {
        $authorized = $this->renderVerification(true);
        $restricted = $this->renderVerification(false);

        self::assertStringContainsString('&lt;SKU&gt;', $authorized);
        self::assertStringNotContainsString('<SKU>', $authorized);
        self::assertStringContainsString('/admin/monitor?watch_id=9', $authorized);
        self::assertStringContainsString('/admin/monitor?watch_id=9', $restricted);
        self::assertStringContainsString('method="post" action="/admin/report"', $authorized);
        self::assertStringNotContainsString('method="post"', $restricted);
        self::assertMatchesRegularExpression('/name="form_key"\s+value="incident-key"/', $authorized);
        self::assertMatchesRegularExpression('/name="qty"\s+value="1\.2500"/', $authorized);
        self::assertMatchesRegularExpression('/name="group"\s+value="0"/', $authorized);
    }

    private function renderVerification(bool $canDiagnose): string
    {
        $block = $this->createPartialMock(Dashboard::class, ['getUrl', 'getFormKey', 'getSignals']);
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::once())->method('isAllowed')
            ->with('KramKit_MsiInventoryDiagnostics::view')->willReturn($canDiagnose);
        (new ReflectionProperty(Dashboard::class, '_authorization'))->setValue($block, $authorization);
        $block->method('getUrl')->willReturnCallback(static function (string $route, array $params): string {
            return match ($route) {
                'msidiagnostics/report/index' => '/admin/report',
                'msidiagnostics/monitor/index' => '/admin/monitor'
                    . (isset($params['_query']['watch_id']) ? '?watch_id=' . $params['_query']['watch_id'] : ''),
                default => '/admin/incident',
            };
        });
        $block->expects($canDiagnose ? self::once() : self::never())->method('getFormKey')->willReturn('incident-key');
        $block->method('getSignals')->willReturn(new Signals());
        $block->setData('group', Dashboard::VERIFICATION);
        $block->setData('report', [
            'filters' => ['website' => '', 'signal' => ''],
            'options' => ['websites' => ['us'], 'signals' => ['quantity_rejected']],
            'summary' => ['states' => ['open' => 0, 'acknowledged' => 0, 'recovering' => 0, 'verifying' => 1]],
            'freshness' => ['fresh' => 1, 'max_age_minutes' => 60, 'stale' => 0, 'never_checked' => 0, 'failed' => 0,
                'oldest_checked_at' => '2026-12-26 11:00:00'],
            'groups' => [],
            'verification_watch_ids' => [9],
            'requests' => [[
                'watch_id' => 9, 'sku' => '<SKU>', 'website' => 'us', 'store' => 'en', 'customer_group_id' => 0,
                'requested_qty' => '1.2500', 'automatic' => false, 'state' => 'verifying',
                'checked_at' => '2026-12-26 11:00:00', 'opened_at' => null, 'freshness' => 'fresh',
                'check_failed' => false, 'latest_evidence_changed' => false,
                'latest_signals' => ['quantity_rejected'], 'latest_stock_id' => 4,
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
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/incident/index.phtml';
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
