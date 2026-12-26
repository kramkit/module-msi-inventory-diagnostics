<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Watchlist;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Watchlist\Form;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Confirmation;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::monitor';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param FormKey $formKey
     * @param Import $import
     * @param Confirmation $confirmation
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly FormKey $formKey,
        private readonly Import $import,
        private readonly Confirmation $confirmation,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Display the editor, preview a protected submission, or apply its confirmed CSV.
     *
     * @return Page
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::watchlist');
        $page->getConfig()->getTitle()->prepend(__('Watch List Import'));
        $page->setHeader('Cache-Control', 'private, no-store', true);

        /** @var Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.watchlist');
        if ($block instanceof Form) {
            $this->submit($request, $block);
        }
        return $page;
    }

    /**
     * Require the form key and operation from the POST body. Confirm the exact reviewed input before applying.
     *
     * @param Http $request
     * @param Form $block
     * @return void
     */
    private function submit(Http $request, Form $block): void
    {
        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || $formKey === ''
            || !Security::compareStrings($this->formKey->getFormKey(), $formKey)
        ) {
            $block->setData('error', __('Invalid Form Key. Please refresh the page.'));
            return;
        }
        $operation = $request->getPostValue('operation');
        if ($operation !== 'preview' && $operation !== 'apply') {
            $block->setData('error', __('Choose Preview watch list to review the CSV.'));
            return;
        }
        $csv = $request->getPostValue('requests');
        if (!is_string($csv) || strlen($csv) > Import::ADMIN_BYTES) {
            $block->setData('error', __('Enter up to 50 CSV data rows within 1 MiB.'));
            return;
        }
        $csv = str_replace("\r\n", "\n", $csv);
        $block->setData('requests', $csv);

        try {
            $apply = $operation === 'apply';
            $additions = null;
            if ($apply) {
                $confirmation = $request->getPostValue('confirmation');
                if (is_string($confirmation)) {
                    $additions = $this->confirmation->additions($confirmation, $csv, $formKey);
                }
                if ($additions === null) {
                    $block->setData('error', __('Preview the current CSV and confirm the import.'));
                    return;
                }
            }
            $report = $this->import->fromText($csv, $apply, $additions);
            $block->setData('report', $report);
            if (!$apply && $report['status'] === 'ready') {
                $block->setData(
                    'confirmation',
                    $this->confirmation->issue($csv, $formKey, $report['rows'])
                );
            }
        } catch (Throwable $exception) {
            $this->logger->error('The watch list import could not be completed.', ['exception' => $exception]);
            $block->setData('error', __('The watch list import could not be completed. Try again.'));
        }
    }
}
