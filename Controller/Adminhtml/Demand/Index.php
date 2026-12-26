<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Demand;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Demand\Dashboard;
use KramKit\MsiInventoryDiagnostics\Model\Demand\Access;
use KramKit\MsiInventoryDiagnostics\Model\Demand\Report;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Access::RESOURCE;

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Access $access
     * @param Report $report
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Access $access,
        private readonly Report $report,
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
     * Render the filters and load results when a website is specified.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(Access::MENU_ID);
        $page->getConfig()->getTitle()->prepend(__('Inventory Demand'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        /** @var Http $request */
        $request = $this->getRequest();
        $website = $request->getQueryValue('website');
        if ($website === null) {
            return $page;
        }

        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.demand');
        if ($block instanceof Dashboard) {
            try {
                $block->setData('report', $this->report->execute(
                    $website,
                    $request->getQueryValue('days'),
                    $request->getQueryValue('limit')
                ));
            } catch (InputException $exception) {
                $block->setData('error', $exception->getMessage());
            } catch (Throwable $exception) {
                $this->logger->error('Inventory demand report failed.', ['type' => $exception::class]);
                $block->setData('error', (string)__('Inventory demand could not be loaded. Please try again.'));
            }
        }
        return $page;
    }
}
