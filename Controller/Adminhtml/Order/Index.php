<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Order;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Order\Trace;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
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
     * @param Investigate $investigate
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Access $access,
        private readonly FormKey $formKey,
        private readonly Investigate $investigate,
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
     * Display the form and investigate a submitted order.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Order Reservation Trace'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.order');
        if (!$block instanceof Trace) {
            return $page;
        }
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || !Security::compareStrings($this->formKey->getFormKey(), $formKey)) {
            $block->setData('error', (string)__('Invalid Form Key. Please refresh the page.'));
            return $page;
        }

        try {
            $incrementId = $request->getPostValue('increment_id', '');
            $storeId = $request->getPostValue('store_id', '');
            if (!is_string($incrementId) || !is_string($storeId)) {
                throw new InputException(__('Enter an order number and select a store view if needed.'));
            }
            if (mb_check_encoding($incrementId, 'UTF-8')) {
                $block->setData('inputs', [
                    'increment_id' => mb_substr($incrementId, 0, 50, 'UTF-8'),
                    'store_id' => substr($storeId, 0, 5),
                ]);
            }
            $block->setData('report', $this->investigate->execute($incrementId, $storeId));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('Order reservation investigation failed.', ['type' => $exception::class]);
            $block->setData('error', (string)__('The investigation could not be completed. Please try again.'));
        }
        return $page;
    }
}
