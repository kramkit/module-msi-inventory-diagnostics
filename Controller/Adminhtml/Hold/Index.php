<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Hold;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Hold\Listing;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Access;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Investigate;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpPostActionInterface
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
     * Display holding orders from a validated diagnostics form.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Holding Orders'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.hold');
        if (!$request->isPost() || !$this->_isAllowed() || !$block instanceof Listing) {
            return $page;
        }
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || !Security::compareStrings($this->formKey->getFormKey(), $formKey)) {
            $block->setData('error', (string) __('Invalid Form Key. Please refresh the page.'));
            return $page;
        }

        try {
            $sku = $request->getPostValue('sku', '');
            $website = $request->getPostValue('website', '');
            if (!is_string($sku) || !is_string($website)) {
                throw new InputException(__('Enter a SKU and select a storefront website.'));
            }
            $block->setData('report', $this->investigate->execute($sku, $website));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('Holding orders investigation failed.', ['type' => $exception::class]);
            $block->setData('error', (string) __('The holding orders investigation could not be completed.'));
        }
        return $page;
    }
}
