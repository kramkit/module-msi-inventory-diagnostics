<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Sourcehealth;

use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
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
     * @param FormKey $formKey
     * @param Report $report
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly FormKey $formKey,
        private readonly Report $report,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Render the form on GET and check source evidence on a valid POST.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Source Health'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }

        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.sourcehealth');
        if (!$block) {
            return $page;
        }
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || !hash_equals($this->formKey->getFormKey(), $formKey)) {
            $page->setHttpResponseCode(400);
            $block->setData('error', (string)__('Invalid Form Key. Please refresh the page.'));
            return $page;
        }

        try {
            $inputs = [];
            foreach (['sku' => 256, 'website' => 64, 'store' => 64] as $field => $limit) {
                $value = $request->getPostValue($field, '');
                if (!is_string($value) || strlen($value) > $limit || !mb_check_encoding($value, 'UTF-8')) {
                    throw new InputException(__('Enter a SKU of up to 64 characters and select a valid scope.'));
                }
                $inputs[$field] = $value;
            }
            $block->setData('inputs', $inputs);
            $block->setData('report', $this->report->execute($inputs['sku'], $inputs['website'], $inputs['store']));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('MSI source health check failed.', ['type' => $exception::class]);
            $block->setData('error', (string)__('The source health check could not be completed. Please try again.'));
        }

        return $page;
    }
}
