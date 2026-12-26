<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Test\Unit;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Review\Preview;
use KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Review\Index;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\Review;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\PageFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;

class ReservationReviewControllerTest extends TestCase
{
    private const KEY = 'test-form-key';

    /** @var Http&MockObject */
    private Http $request;

    /** @var Review&MockObject */
    private Review $review;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    /** @var Preview */
    private Preview $block;

    /** @var Index */
    private Index $controller;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Http::class);
        $this->review = $this->createMock(Review::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->block = (new ReflectionClass(Preview::class))->newInstanceWithoutConstructor();

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $access = $this->createMock(Access::class);
        $access->expects(self::once())->method('assertAllowed');
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnMap([['kramkit.msi.diagnostics.review', $this->block]]);
        $config = $this->createStub(Config::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createMock(Page::class);
        $page->method('getConfig')->willReturn($config);
        $page->method('getLayout')->willReturn($layout);
        $page->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true);
        $factory = $this->createStub(PageFactory::class);
        $factory->method('create')->willReturn($page);
        $key = $this->createStub(FormKey::class);
        $key->method('getFormKey')->willReturn(self::KEY);
        $this->controller = new Index($context, $factory, $access, $key, $this->review, $this->logger);
    }

    public function testGetNeverReadsDiscrepancyData(): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(false);
        $this->request->expects(self::never())->method('getParam');
        $this->request->expects(self::never())->method('getPostValue');
        $this->review->expects(self::never())->method('execute');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();
    }

    public function testMissingBodyFormKeyStopsBeforeReadingThePaste(): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::never())->method('getParam');
        $this->request->expects(self::once())->method('getPostValue')->with('form_key')->willReturn(null);
        $this->review->expects(self::never())->method('execute');
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertSame('Invalid Form Key. Please refresh the page.', (string)$this->block->getData('error'));
    }

    public function testValidPostPassesTheExactPasteAndDisplaysReview(): void
    {
        $input = '00042:茶:+1.250000:1';
        $this->preparePost($input);
        $report = [['line' => 1, 'status' => 'consistent']];
        $this->review->expects(self::once())->method('execute')->with($input)->willReturn($report);
        $this->logger->expects(self::never())->method('error');

        $this->controller->execute();

        self::assertSame($report, $this->block->getData('report'));
    }

    public function testRuntimeFailureLogsOnlyTheExceptionClass(): void
    {
        $input = '00042:茶:+1.250000:1';
        $this->preparePost($input);
        $this->review->expects(self::once())->method('execute')->with($input)
            ->willThrowException(new RuntimeException($input));
        $this->logger->expects(self::once())->method('error')
            ->with('Reservation discrepancy review failed.', ['type' => RuntimeException::class]);

        $this->controller->execute();

        self::assertSame(
            'The review could not be completed. Please try again.',
            (string)$this->block->getData('error')
        );
    }

    private function preparePost(string $input): void
    {
        $this->request->expects(self::once())->method('isPost')->willReturn(true);
        $this->request->expects(self::never())->method('getParam');
        $this->request->expects(self::exactly(2))->method('getPostValue')->willReturnMap([
            ['form_key', null, self::KEY],
            ['raw_report', null, $input],
        ]);
    }
}
