<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Comparison;

use KramKit\MsiInventoryDiagnostics\Model\Comparison\Baseline;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\InputException;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_MsiInventoryDiagnostics::view';

    /**
     * @param Context $context
     * @param PageFactory $pages
     * @param RawFactory $files
     * @param FormKey $key
     * @param Compare $compare
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly RawFactory $files,
        private readonly FormKey $key,
        private readonly Compare $compare
    ) {
        parent::__construct($context);
    }

    /**
     * Keep snapshots out of URLs, Admin sessions, logs and persistent file storage.
     */
    public function execute(): Page|Raw
    {
        /** @var Http $request */
        $request = $this->getRequest();
        $data = [];
        if ($request->isPost()) {
            try {
                $key = $request->getPostValue('form_key');
                if (!is_string($key) || !Security::compareStrings($this->key->getFormKey(), $key)) {
                    throw new InputException(__('Invalid Form Key. Please refresh the page.'));
                }
                $action = $request->getPostValue('operation');
                if ($action === 'compare') {
                    $data['report'] = $this->compare->execute($this->upload($request), Baseline::ADMIN_ROWS);
                } else {
                    $csv = match ($action) {
                        'capture' => $request->getPostValue('requests'),
                        'single' => $this->single($request),
                        default => null,
                    };
                    if (!is_string($csv)) {
                        throw new InputException(__('Enter a list of inventory requests.'));
                    }
                    return $this->download($this->compare->capture($csv, Baseline::ADMIN_ROWS));
                }
            } catch (InputException $exception) {
                $data['error'] = $exception->getMessage();
            } catch (\Throwable) {
                $data['error'] = (string)__('The inventory comparison could not be completed. Try again.');
            }
        }
        /** @var Page $page */
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_MsiInventoryDiagnostics::comparison');
        $page->getConfig()->getTitle()->prepend(__('Inventory Comparison'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        $block = $page->getLayout()->getBlock('kramkit.msi.comparison');
        if ($block) {
            $block->addData($data);
        }
        return $page;
    }

    /**
     * Accept only the current HTTP upload. Never open a path supplied in the POST data.
     *
     * @param Http $request
     */
    private function upload(Http $request): string
    {
        $file = $request->getFiles('snapshot');
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
        ) {
            throw new InputException(__('Choose a snapshot JSON file up to 2 MiB.'));
        }
        $json = file_get_contents($file['tmp_name'], false, null, 0, Baseline::BYTES + 1);
        // phpcs:enable Magento2.Functions.DiscouragedFunction
        if ($json === false || strlen($json) > Baseline::BYTES) {
            throw new InputException(__('Choose a snapshot JSON file up to 2 MiB.'));
        }
        return $json;
    }

    /**
     * Quote every field before reusing the bounded batch parser for the product shortcut.
     *
     * @param Http $request
     */
    private function single(Http $request): string
    {
        $values = [];
        foreach (['sku', 'website', 'qty', 'store', 'group'] as $name) {
            $value = $request->getPostValue($name);
            if (!is_string($value) || strlen($value) > 256 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new InputException(__('Check the product request and try again.'));
            }
            $values[] = '"' . str_replace('"', '""', $value) . '"';
        }
        return "sku,website,qty,store,group\n" . implode(',', $values);
    }

    /**
     * Return the current snapshot as a private in-memory download.
     *
     * @param string $json
     */
    private function download(string $json): Raw
    {
        $file = $this->files->create();
        $file->setHeader('Content-Type', 'application/json; charset=UTF-8', true);
        $file->setHeader('Content-Disposition', 'attachment; filename="inventory-snapshot.json"', true);
        $file->setHeader('Cache-Control', 'private, no-store', true);
        $file->setHeader('X-Content-Type-Options', 'nosniff', true);
        $file->setContents($json);
        return $file;
    }
}
