<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Network;

use KramKit\MsiInventoryDiagnostics\Model\Network\Report;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::view';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Report $report
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Report $report
    ) {
        parent::__construct($context);
    }

    /**
     * Render the current inventory network for authorized Admin users.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::network');
        $page->getConfig()->getTitle()->prepend(__('Inventory Network'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.network');
        if ($block) {
            $block->setData('report', $this->report->execute());
        }

        return $page;
    }
}
