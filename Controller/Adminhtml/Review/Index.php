<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Review;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Review\Preview;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\ReservationReview\Review;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Access::RESOURCE;

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Access $access
     * @param FormKey $formKey
     * @param Review $review
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Access $access,
        private readonly FormKey $formKey,
        private readonly Review $review,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    protected function _isAllowed(): bool
    {
        return $this->access->isAllowed();
    }

    /**
     * Show the form and review only the submitted POST body.
     */
    public function execute(): Page
    {
        $this->access->assertAllowed();
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Reservation Discrepancy Review'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.review');
        if (!$block instanceof Preview) {
            return $page;
        }
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || !Security::compareStrings($this->formKey->getFormKey(), $formKey)) {
            $block->setData('error', __('Invalid Form Key. Please refresh the page.'));
            return $page;
        }
        $input = $request->getPostValue('raw_report');
        if (!is_string($input)) {
            $block->setData('error', __('Paste raw reservation discrepancy lines.'));
            return $page;
        }

        try {
            $block->setData('report', $this->review->execute($input));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('Reservation discrepancy review failed.', ['type' => $exception::class]);
            $block->setData('error', __('The review could not be completed. Please try again.'));
        }
        return $page;
    }
}
