<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Watchlist\Form;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Watchlist\Index;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Confirmation;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\WatchRequest;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

class WatchlistControllerTest extends TestCase
{
    private const CSV = "sku,website,qty,store,group\nNEW,base,1,,0";
    private const WATCH_KEY = 'approved-watch-key';
    private const WATCH = [
        'line' => 2, 'status' => 'new', 'sku' => 'NEW', 'website' => 'base', 'qty' => '1.0000',
        'store' => '', 'group' => '0',
    ];

    /**
     * Supply malformed or incomplete POST bodies for the Admin apply route.
     *
     * @return iterable
     */
    public static function rejectedRequests(): iterable
    {
        yield 'missing body key' => [['operation' => 'preview', 'requests' => self::CSV]];
        yield 'bad form key' => [['form_key' => 'wrong', 'operation' => 'preview', 'requests' => self::CSV]];
        yield 'missing confirmation' => [['form_key' => 'valid', 'operation' => 'apply', 'requests' => self::CSV]];
        yield 'forged confirmation' => [[
            'form_key' => 'valid', 'operation' => 'apply', 'requests' => self::CSV, 'confirmation' => 'forged',
        ]];
        yield 'missing operation' => [['form_key' => 'valid', 'requests' => self::CSV]];
        yield 'array requests' => [['form_key' => 'valid', 'operation' => 'preview', 'requests' => [self::CSV]]];
    }

    /**
     * Invalid input cannot reach the import service.
     *
     * @param array $post
     */
    #[DataProvider('rejectedRequests')]
    public function testRejectedPostDoesNotReachImport(array $post): void
    {
        $import = $this->createMock(Import::class);
        $import->expects(self::never())->method('fromText');
        [$controller, $block, $page] = $this->controller($post, $import);

        self::assertSame($page, $controller->execute());
        self::assertNotEmpty($block->getData('error'));
        self::assertEmpty($block->getData('confirmation'));
    }

    /**
     * A handoff from another Admin page can only preview and populate the form.
     */
    public function testHandoffCanPreviewAndIssueConfirmation(): void
    {
        $post = ['form_key' => 'valid', 'operation' => 'preview', 'requests' => self::CSV];
        $existing = array_replace(self::WATCH, ['line' => 3, 'sku' => 'EXISTING', 'status' => 'existing']);
        $report = ['status' => 'ready', 'rows' => [self::WATCH, $existing]];
        $import = $this->createMock(Import::class);
        $import->expects(self::once())->method('fromText')->with(self::CSV, false, null)->willReturn($report);
        [$controller, $block] = $this->controller($post, $import);
        $controller->execute();

        self::assertSame($report, $block->getData('report'));
        self::assertSame(self::CSV, $block->getData('requests'));
        self::assertSame(
            [2 => self::WATCH_KEY],
            $this->confirmation()->additions($block->getData('confirmation'), self::CSV, 'valid')
        );
    }

    /**
     * Confirming the reviewed CSV passes the approved additions to the import.
     */
    public function testConfirmationSurvivesFormLineEndings(): void
    {
        $post = [
            'form_key' => 'valid', 'operation' => 'apply',
            'requests' => str_replace("\n", "\r\n", self::CSV),
            'confirmation' => $this->confirmation()->issue(self::CSV, 'valid', [self::WATCH]),
        ];
        $report = ['status' => 'applied'];
        $import = $this->createMock(Import::class);
        $import->expects(self::once())->method('fromText')
            ->with(self::CSV, true, [2 => self::WATCH_KEY])->willReturn($report);
        [$controller, $block] = $this->controller($post, $import);
        $controller->execute();

        self::assertSame($report, $block->getData('report'));
        self::assertEmpty($block->getData('confirmation'));
    }

    /**
     * A token cannot confirm edited requests or requests in a different Admin session.
     */
    public function testConfirmationBindsTheCsvAndFormKey(): void
    {
        $confirmation = $this->confirmation();
        $token = $confirmation->issue(self::CSV, 'valid', [self::WATCH]);
        self::assertNull($confirmation->additions($token, self::CSV . "\nMORE,base,,,", 'valid'));
        self::assertNull($confirmation->additions($token, self::CSV, 'another-session'));
        self::assertNull($confirmation->additions('x' . $token, self::CSV, 'valid'));
    }

    /**
     * Create an Admin page without rendering the Magento layout.
     *
     * @param array $post
     * @param Import $import
     * @return array
     */
    private function controller(array $post, Import $import): array
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getPostValue')->willReturnCallback(static fn ($field) => $post[$field] ?? null);
        $block = (new ReflectionClass(Form::class))->newInstanceWithoutConstructor();
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.watchlist', $block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getLayout')->willReturn($layout);
        $page->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $page->expects(self::once())->method('setActiveMenu')->with('KramKit_MsiInventoryDiagnostics::watchlist');
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn('valid');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        return [
            new Index($context, $factory, $key, $import, $this->confirmation(), new NullLogger()),
            $block,
            $page,
        ];
    }

    /**
     * Provide an isolated deployment key for confirmation.
     *
     * @return Confirmation
     */
    private function confirmation(): Confirmation
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturnMap([[Encryptor::PARAM_CRYPT_KEY, null, 'test-installation-key']]);
        $requests = $this->createStub(WatchRequest::class);
        $requests->method('key')->willReturn(self::WATCH_KEY);
        return new Confirmation($config, $requests);
    }
}
