<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Report;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::view';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param Diagnose $diagnose
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Diagnose $diagnose,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Display the form or run a diagnosis for submitted inputs.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('MSI Inventory Diagnostics'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }

        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.report');
        if (!$block) {
            return $page;
        }

        try {
            $sku = $request->getPostValue('sku', '');
            $website = $request->getPostValue('website', '');
            $qty = $request->getPostValue('qty', '1');
            $store = $request->getPostValue('store', '');
            $group = $request->getPostValue('group', '');
            if (!is_string($sku) || !is_string($website) || !is_string($qty)
                || !is_string($store) || !is_string($group)
            ) {
                throw new InputException(__('Enter a SKU, select a website, and enter a valid requested quantity.'));
            }

            $block->setData('inputs', [
                'sku' => mb_substr($sku, 0, 65),
                'website' => mb_substr($website, 0, 65),
                'qty' => mb_substr($qty, 0, 32),
                'store' => mb_substr($store, 0, 65),
                'group' => mb_substr($group, 0, 10),
            ]);
            $block->setData('report', $this->diagnose->execute($sku, $website, $qty, $store, $group));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('MSI inventory diagnosis failed.', ['type' => $exception::class]);
            $block->setData('error', (string)__('The diagnosis could not be completed. Please try again.'));
        }

        return $page;
    }
}
