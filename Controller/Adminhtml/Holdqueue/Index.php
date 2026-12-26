<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Holdqueue;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Holdqueue\Results;
use KramKit\MsiInventoryDiagnostics\Model\HoldQueue\Queue;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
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
    private const FIELDS = ['website', 'age_hours', 'lifecycle', 'sku', 'as_of', 'before_date', 'before_id'];

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Access $access
     * @param FormKey $formKey
     * @param Queue $queue
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Access $access,
        private readonly FormKey $formKey,
        private readonly Queue $queue,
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
     * Display the queue form or read one page from an authorized POST.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Order Hold Queue'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$this->_isAllowed()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.holdqueue');
        if (!$block instanceof Results) {
            return $page;
        }
        $key = $request->getPostValue('form_key');
        if (!is_string($key) || !Security::compareStrings($this->formKey->getFormKey(), $key)) {
            $block->setData('error', (string) __('Invalid Form Key. Please refresh the page.'));
            return $page;
        }

        try {
            $body = [];
            foreach (self::FIELDS as $field) {
                $body[$field] = $request->getPostValue($field);
            }
            $block->setData('report', $this->queue->execute($body));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('Order hold queue could not be read.', ['type' => $exception::class]);
            $block->setData('error', (string) __('The order hold queue could not be read. Please try again.'));
        }
        return $page;
    }
}
