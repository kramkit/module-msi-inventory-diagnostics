<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Reconcile;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Reconcile\Report;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Labels;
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
use Throwable;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::reconcile';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param FormKey $formKey
     * @param Compare $compare
     * @param Labels $labels
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly FormKey $formKey,
        private readonly Compare $compare,
        private readonly Labels $labels
    ) {
        parent::__construct($context);
    }

    /**
     * Display the form or compare a feed submitted with a valid Admin form key.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Warehouse Reconciliation'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.reconcile');
        if (!$block instanceof Report) {
            return $page;
        }
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || !Security::compareStrings($this->formKey->getFormKey(), $formKey)) {
            $block->setData('error', __('Invalid Form Key. Please refresh the page.'));
            return $page;
        }
        $csv = $request->getPostValue('csv');
        if (!is_string($csv)) {
            $block->setData('error', __('Paste a CSV feed to compare.'));
            return $page;
        }

        try {
            $block->setData('report', $this->compare->execute($csv, Csv::ADMIN_ROWS));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable) {
            $block->setData('error', $this->labels->finding('reconciliation_failed'));
        }

        return $page;
    }
}
