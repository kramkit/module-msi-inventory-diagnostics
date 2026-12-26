<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Monitor;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Monitor\Dashboard;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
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
     * @param Monitor $monitor
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly Monitor $monitor,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Read the dashboard or process a submitted monitoring action.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        /** @var Http $request */
        $request = $this->getRequest();
        $filter = $request->getQueryValue('filter', '');
        $filter = is_string($filter) && preg_match('/\A[a-z]{1,16}\z/', $filter) ? $filter : '';
        $page = $request->getQueryValue('page', '1');
        $page = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) ? (int) $page : 1;

        $value = $request->getQueryValue('watch_id');
        $watchId = is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value)
            && (int)$value <= 4294967295 ? (int)$value : null;
        if ($request->isPost()) {
            return $this->change($request, $filter, $page, $watchId);
        }

        /** @var Page $result */
        $result = $this->pageFactory->create();
        $result->setActiveMenu(self::ADMIN_RESOURCE);
        $result->getConfig()->getTitle()->prepend(__('Inventory Monitor'));
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $block = $result->getLayout()->getBlock('kramkit.msi.diagnostics.monitor');
        if ($block instanceof Dashboard) {
            try {
                $filter = isset($block->getStateOptions()[$filter]) ? $filter : '';
                if ($watchId !== null) {
                    $filter = '';
                    $block->setData('dashboard', $this->monitor->focus($watchId));
                } else {
                    $block->setData('dashboard', $this->monitor->view($filter, $page));
                }
                $block->setData('filter', $filter);
            } catch (Throwable $exception) {
                $this->logger->error('Inventory monitor dashboard could not be loaded.', ['exception' => $exception]);
                $block->setData('error', (string)__('The inventory monitor could not be loaded. Please try again.'));
            }
        }

        return $result;
    }

    /**
     * Apply a form-key protected action and redirect back to the dashboard.
     *
     * @param Http $request
     * @param string $filter
     * @param int $page
     * @param int|null $watchId
     * @return Redirect
     */
    private function change(Http $request, string $filter, int $page, ?int $watchId): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $query = $watchId === null ? compact('filter', 'page') : ['watch_id' => $watchId];
        $redirect->setPath('msidiagnostics/monitor/index', ['_query' => $query]);
        $redirect->setHttpResponseCode(303);

        try {
            $formKey = $request->getPostValue('form_key');
            if (!is_string($formKey) || $formKey === '' || $request->getParam('form_key') !== $formKey
                || !$this->_formKeyValidator->validate($request)
            ) {
                throw new InputException(__('Invalid Form Key. Please refresh the page.'));
            }

            $action = $request->getPostValue('monitor_action');
            if (!is_string($action)) {
                throw new InputException(__('Select a valid monitoring action.'));
            }
            $input = [
                'sku' => $request->getPostValue('sku', ''),
                'website' => $request->getPostValue('website', ''),
                'qty' => $request->getPostValue('qty', '1'),
                'id' => $request->getPostValue('id', ''),
            ];
            if ($watchId !== null && (!in_array($action, ['recheck', 'ack', 'remove'], true)
                || $input['id'] !== (string)$watchId)
            ) {
                throw new InputException(__('Reopen the selected watch and try again.'));
            }
            if ($action === 'watch') {
                $input['store'] = $request->getPostValue('store', '');
                $input['group'] = $request->getPostValue('group', '');
            }
            if ($action === 'catalog') {
                $input['catalog_limit'] = $request->getPostValue('catalog_limit', '10');
            }
            if ($action === 'workload') {
                $input = ['profile' => $request->getPostValue('profile', '')];
            }
            $success = $this->monitor->change($action, $input);
            if ($watchId !== null && $action === 'remove') {
                $redirect->setPath('msidiagnostics/monitor/index');
            }
            $this->messageManager->addSuccessMessage($success['message']);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (Throwable $exception) {
            $this->logger->error('Inventory monitor action failed.', ['exception' => $exception]);
            $this->messageManager->addErrorMessage(__('The inventory monitor action could not be completed.'));
        }

        return $redirect;
    }
}
