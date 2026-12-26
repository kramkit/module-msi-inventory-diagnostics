<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Sourcechanges;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Sourcechanges\Dashboard;
use KramKit\MsiInventoryDiagnostics\Model\SourceChanges\Report;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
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
        $result->setActiveMenu('KramKit_MsiInventoryDiagnostics::monitor');
        $result->getConfig()->getTitle()->prepend(__('Source Changes'));
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $block = $result->getLayout()->getBlock('kramkit.msi.diagnostics.sourcechanges');
        if ($block instanceof Dashboard) {
            try {
                /** @var Http $request */
                $request = $this->getRequest();
                $input = [];
                if ($request->isPost()) {
                    foreach (['sku', 'source', 'website', 'days', 'page'] as $key) {
                        $value = $request->getPostValue($key);
                        if ($value !== null) {
                            $input[$key] = $value;
                        }
                    }
                }
                $block->setData('report', $this->reader->view($input));
            } catch (InputException $exception) {
                $result->setHttpResponseCode(400);
                $block->setData('error', $exception->getMessage());
            } catch (LocalizedException $exception) {
                $result->setHttpResponseCode(503);
                $block->setData('error', $exception->getMessage());
            } catch (Throwable $exception) {
                $result->setHttpResponseCode(503);
                $this->logger->error('Inventory source history could not be loaded.', ['type' => $exception::class]);
                $block->setData('error', (string)__('The source history could not be loaded. Please try again.'));
            }
        }

        return $result;
    }
}
