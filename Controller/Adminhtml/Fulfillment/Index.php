<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Fulfillment;

use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Check;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\CsvInput;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\Outage;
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
     * @param Check $check
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly FormKey $formKey,
        private readonly Check $check,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Display the form on GET and run the check only with a valid posted form key.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::fulfillment');
        $page->getConfig()->getTitle()->prepend(__('Fulfillment Check'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.fulfillment');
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
            $limits = [
                'website' => 64,
                'store' => 64,
                'group' => 9,
                'items' => CsvInput::MAX_BYTES,
                'exclude_source' => Outage::MAX_SOURCE_CODE_LENGTH * 4,
            ];
            foreach ($limits as $field => $limit) {
                $value = $request->getPostValue($field, '');
                if (!is_string($value) || strlen($value) > $limit || !mb_check_encoding($value, 'UTF-8')) {
                    throw new InputException(__('Check the scope, source code, and CSV input limits.'));
                }
                $inputs[$field] = $value;
            }
            $block->setData('inputs', $inputs);
            if ($inputs['items'] === '' && $request->getPostValue('prepare') === 'outage') {
                // The network shortcut only fills the form. Revalidate the live mapping on submission.
                return $page;
            }
            $block->setData('report', $this->check->execute(
                $inputs['items'],
                $inputs['website'],
                $inputs['store'],
                $inputs['group'],
                $inputs['exclude_source'] === '' ? null : $inputs['exclude_source']
            ));
        } catch (InputException $exception) {
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('MSI fulfillment check failed.', ['type' => $exception::class]);
            $block->setData('error', (string)__('The fulfillment check could not be completed. Please try again.'));
        }

        return $page;
    }
}
