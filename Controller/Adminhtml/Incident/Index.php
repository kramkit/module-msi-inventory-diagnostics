<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Incident;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Incident\Dashboard;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::monitor';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Report $reader
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Report $reader,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Display the saved evidence and preserve cache and role boundaries.
     *
     * @return Page
     */
    public function execute(): Page
    {
        /** @var Page $result */
        $result = $this->pageFactory->create();
        $result->setActiveMenu('KramKit_MsiInventoryDiagnostics::incident');
        $result->getConfig()->getTitle()->prepend(__('Inventory Incidents'));
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $block = $result->getLayout()->getBlock('kramkit.msi.diagnostics.incident');
        if ($block instanceof Dashboard) {
            try {
                /** @var Http $request */
                $request = $this->getRequest();
                $website = $request->getQueryValue('website', '');
                $signal = $request->getQueryValue('signal', '');
                $group = $request->getQueryValue('group', '');
                $page = $request->getQueryValue('page', '1');
                if (!is_string($website) || !is_string($signal) || !is_string($group) || strlen($group) > 220) {
                    throw new InputException(__('Select a valid incident or filter.'));
                }
                $page = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) ? (int)$page : 1;
                $block->setData('report', $this->reader->view($website, $signal));
                $block->setData('group', $group);
                $block->setData('page', $page);
            } catch (InputException $exception) {
                $result->setHttpResponseCode(400);
                $block->setData('error', $exception->getMessage());
            } catch (LocalizedException $exception) {
                $result->setHttpResponseCode(503);
                $block->setData('error', $exception->getMessage());
            } catch (Throwable $exception) {
                $result->setHttpResponseCode(503);
                $this->logger->error('Inventory incident report could not be loaded.', ['type' => $exception::class]);
                $block->setData('error', (string)__('The incident report could not be loaded. Please try again.'));
            }
        }

        return $result;
    }
}
