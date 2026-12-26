<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Recheck\Review;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Recheck\Apply;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Recheck\Index;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Confirmation;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Session;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionProperty;

class RecheckAdminTest extends TestCase
{
    private const GROUP = 'website:example.us:::probe_failed';
    private const FILTERS = ['website' => 'example.us', 'signal' => 'probe_failed'];
    private const PLAN = [
        'report' => ['group_id' => self::GROUP, 'filters' => self::FILTERS, 'watch_ids' => [2, 5]],
        'revision' => 'same-observations',
    ];

    public function testConfirmationRejectsTamperingAndCanOnlyBeConsumedOnce(): void
    {
        $confirmation = $this->confirmation();
        $token = $confirmation->issue(self::PLAN, 'admin-key');
        foreach ([str_replace('[2,5]', '[2,8]', $token), 'malformed'] as $invalid) {
            try {
                $confirmation->consume($invalid, 'admin-key');
                self::fail('A changed selection was accepted.');
            } catch (InputException $exception) {
                self::assertStringContainsString('new incident recheck preview', $exception->getMessage());
            }
        }

        try {
            $confirmation->consume($token, 'wrong-key');
            self::fail('A different form key was accepted.');
        } catch (InputException $exception) {
            self::assertStringContainsString('new incident recheck preview', $exception->getMessage());
        }

        $reviewed = $confirmation->consume($token, 'admin-key');
        self::assertSame(self::GROUP, $reviewed['group']);
        self::assertSame([2, 5], $reviewed['ids']);
        self::assertSame(self::FILTERS, $reviewed['filters']);
        self::assertSame('same-observations', $reviewed['revision']);

        $this->expectException(InputException::class);
        $confirmation->consume($token, 'admin-key');
    }

    public function testOversizedGroupPreviewCannotIssueAConfirmationWithoutAnExplicitSubset(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getQueryValue')->willReturnMap([
            ['group', '', self::GROUP],
            ['website', '', self::FILTERS['website']],
            ['signal', '', self::FILTERS['signal']],
            ['watch_ids', '', ''],
        ]);
        $request->expects(self::never())->method('getPostValue');
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::once())->method('preview')
            ->with(self::GROUP, self::FILTERS['website'], self::FILTERS['signal'], [])
            ->willReturn(['report' => ['status' => 'selection_required']]);
        $selection->expects(self::never())->method('apply');
        $confirmation = $this->createMock(Confirmation::class);
        $confirmation->expects(self::never())->method('issue');
        $formKey = $this->createStub(FormKey::class);
        [$context, $pages, $block, $page] = $this->page($request);

        $controller = new Index($context, $pages, $formKey, $selection, $confirmation, new NullLogger());
        self::assertInstanceOf(HttpGetActionInterface::class, $controller);
        self::assertSame('KramKit_MsiInventoryDiagnostics::monitor', Index::ADMIN_RESOURCE);
        self::assertSame($page, $controller->execute());
        self::assertSame(['status' => 'selection_required'], $block->getData('report'));
    }

    public function testApplyUsesOnlyValuesRecoveredFromTheConfirmation(): void
    {
        $confirmation = $this->confirmation();
        $token = $confirmation->issue(self::PLAN, 'admin-key');
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getPostValue')->willReturnCallback(static fn (string $field): mixed => match ($field) {
            'confirmation' => $token,
            'form_key' => 'admin-key',
            default => throw new \RuntimeException('The controller read an unsigned input value.'),
        });
        $request->expects(self::never())->method('getQueryValue');
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::once())->method('apply')
            ->with(self::GROUP, self::FILTERS['website'], self::FILTERS['signal'], [2, 5], 'same-observations')
            ->willReturn(['status' => 'applied']);
        [$context, $pages, $block, $page] = $this->page($request);
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('admin-key');

        $controller = new Apply($context, $pages, $formKey, $selection, $confirmation, new NullLogger());
        self::assertInstanceOf(HttpPostActionInterface::class, $controller);
        self::assertSame('KramKit_MsiInventoryDiagnostics::monitor', Apply::ADMIN_RESOURCE);
        self::assertSame($page, $controller->execute());
        self::assertSame(['status' => 'applied'], $block->getData('report'));
        self::assertEmpty($block->getData('confirmation'));
    }

    public static function invalidSubmissions(): iterable
    {
        yield 'GET' => [false, 'admin-key'];
        yield 'invalid form key' => [true, 'wrong-key'];
        yield 'array form key' => [true, ['admin-key']];
        yield 'missing form key' => [true, null];
    }

    public function testResultTemplateShowsStateTransitionWithResponsiveLabels(): void
    {
        $block = $this->createPartialMock(Review::class, ['getIncidentUrl']);
        $block->expects(self::once())->method('getIncidentUrl')->willReturn('/admin/incidents');
        $block->setData('report', [
            'status' => 'applied',
            'group_id' => self::GROUP,
            'filters' => self::FILTERS,
            'member_watch_ids' => [2],
            'watch_ids' => [2],
            'limit' => 25,
            'requests' => [[
                'watch_id' => 2, 'sku' => '<sample>', 'website' => 'example.us',
                'store' => '', 'customer_group_id' => 0, 'requested_qty' => '2.5000', 'state' => 'recovering',
            ]],
            'results' => [
                [
                    'watch_id' => 2, 'status' => 'recorded',
                    'before_state' => 'recovering', 'after_state' => 'resolved',
                ],
            ],
        ]);
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );

        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/recheck/review.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('kramkit-msi-responsive', $html);
        self::assertStringContainsString('data-label="Result"', $html);
        self::assertStringContainsString('Recovering → Resolved', $html);
        self::assertStringContainsString('&lt;sample&gt;', $html);
        self::assertStringNotContainsString('name="confirmation"', $html);
    }

    /**
     * @param bool $post
     * @param mixed $submittedKey
     */
    #[DataProvider('invalidSubmissions')]
    public function testApplyRequiresPostWithValidFormKey(bool $post, mixed $submittedKey): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn($post);
        $request->method('getPostValue')->willReturnMap([['form_key', null, $submittedKey]]);
        $selection = $this->createMock(Selection::class);
        $selection->expects(self::never())->method('apply');
        $confirmation = $this->createMock(Confirmation::class);
        $confirmation->expects(self::never())->method('consume');
        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('admin-key');
        [$context, $pages, $block, $page] = $this->page($request);
        $page->expects(self::once())->method('setHttpResponseCode')->with(400);

        (new Apply($context, $pages, $formKey, $selection, $confirmation, new NullLogger()))->execute();
        self::assertStringContainsString('Invalid Form Key', $block->getData('error'));
    }

    /**
     * @return Confirmation
     */
    private function confirmation(): Confirmation
    {
        $data = [];
        $session = $this->createStub(Session::class);
        $session->method('getData')->willReturnCallback(static function (string $key) use (&$data): mixed {
            return $data[$key] ?? null;
        });
        $session->method('__call')->willReturnCallback(
            static function (string $method, array $args) use (&$data): void {
                self::assertSame('setData', $method);
                $data[$args[0]] = $args[1];
            }
        );
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturnMap([[Encryptor::PARAM_CRYPT_KEY, null, 'deployment-key']]);
        return new Confirmation($config, $session);
    }

    /**
     * @param Http $request
     * @return array
     */
    private function page(Http $request): array
    {
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $block = (new ReflectionClass(Review::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.recheck', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($page);
        return [$context, $pages, $block, $page];
    }
}
