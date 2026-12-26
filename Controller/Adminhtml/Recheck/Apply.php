<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Recheck;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Recheck\Review;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Confirmation;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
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

class Apply extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::monitor';

    /**
     * @param Context $context
     * @param PageFactory $pageFactory
     * @param FormKey $formKey
     * @param Selection $selection
     * @param Confirmation $confirmation
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly FormKey $formKey,
        private readonly Selection $selection,
        private readonly Confirmation $confirmation,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Apply only the signed selection confirmed by a valid Admin POST.
     *
     * @return Page
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::incident');
        $page->getConfig()->getTitle()->prepend(__('Incident Recheck Results'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.recheck');
        if ($block instanceof Review) {
            $this->apply($page, $block);
        }
        return $page;
    }

    /**
     * Validate the submitted form key and consume the reviewed watch IDs from the token.
     *
     * @param Page $page
     * @param Review $block
     */
    private function apply(Page $page, Review $block): void
    {
        try {
            /** @var Http $request */
            $request = $this->getRequest();
            $formKey = $request->getPostValue('form_key');
            if (!$request->isPost() || !is_string($formKey) || $formKey === ''
                || !Security::compareStrings($this->formKey->getFormKey(), $formKey)
            ) {
                throw new InputException(__('Invalid Form Key. Please refresh the page.'));
            }
            $token = $request->getPostValue('confirmation');
            if (!is_string($token)) {
                throw new InputException(__('Review a new incident recheck preview before applying it.'));
            }
            $confirmed = $this->confirmation->consume($token, $formKey);
            $block->setData('return_filters', $confirmed['filters'] + ['group' => $confirmed['group']]);
            $block->setData('report', $this->selection->apply(
                $confirmed['group'],
                $confirmed['filters']['website'],
                $confirmed['filters']['signal'],
                $confirmed['ids'],
                $confirmed['revision']
            ));
        } catch (InputException $exception) {
            $page->setHttpResponseCode(400);
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $page->setHttpResponseCode(503);
            $this->logger->error('Incident recheck could not be completed.', ['type' => $exception::class]);
            $block->setData('error', __('The incident recheck could not be completed. Please try again.'));
        }
    }
}
