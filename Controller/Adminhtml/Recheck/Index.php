<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Recheck;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Recheck\Review;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Confirmation;
use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Index extends Action implements HttpGetActionInterface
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
     * Present the exact current scope and selected watches before any probes run.
     *
     * @return Page
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->pageFactory->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::incident');
        $page->getConfig()->getTitle()->prepend(__('Review Incident Recheck'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $block = $page->getLayout()->getBlock('kramkit.msi.diagnostics.recheck');
        if ($block instanceof Review) {
            $this->preview($page, $block);
        }
        return $page;
    }

    /**
     * Read filters and selected IDs from the query string and mint a matching confirmation.
     *
     * @param Page $page
     * @param Review $block
     */
    private function preview(Page $page, Review $block): void
    {
        try {
            /** @var Http $request */
            $request = $this->getRequest();
            $group = $request->getQueryValue('group', '');
            $website = $request->getQueryValue('website', '');
            $signal = $request->getQueryValue('signal', '');
            $watchIds = $request->getQueryValue('watch_ids', '');
            if (!is_string($group) || !is_string($website) || !is_string($signal)
                || !is_string($watchIds) || strlen($watchIds) > 300
            ) {
                throw new InputException(__('Choose an exact incident group and valid watch IDs.'));
            }
            $ids = $watchIds === '' ? [] : array_map('trim', explode(',', $watchIds));
            $plan = $this->selection->preview($group, $website, $signal, $ids);
            $block->setData('report', $plan['report']);
            if ($plan['report']['status'] === 'preview') {
                $block->setData('confirmation', $this->confirmation->issue($plan, $this->formKey->getFormKey()));
            }
        } catch (InputException $exception) {
            $page->setHttpResponseCode(400);
            $block->setData('error', $exception->getMessage());
        } catch (Throwable $exception) {
            $page->setHttpResponseCode(503);
            $this->logger->error('Incident recheck preview could not be loaded.', ['type' => $exception::class]);
            $block->setData('error', __('The incident recheck preview could not be loaded. Please try again.'));
        }
    }
}
