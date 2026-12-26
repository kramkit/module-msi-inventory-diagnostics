<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Report;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\InputException;
use Throwable;

class Download extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    /**
     * @param Context $context
     * @param FormKey $key
     * @param Diagnose $diagnose
     * @param Evidence $evidence
     * @param RawFactory $rawFactory
     */
    public function __construct(
        Context $context,
        private readonly FormKey $key,
        private readonly Diagnose $diagnose,
        private readonly Evidence $evidence,
        private readonly RawFactory $rawFactory
    ) {
        parent::__construct($context);
    }

    /**
     * Generate a fresh redacted report in memory. Never trust a submitted report body.
     */
    public function execute(): Raw
    {
        $result = $this->rawFactory->create();
        $result->setHeader('Content-Type', 'application/json; charset=UTF-8', true);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        /** @var Http $request */
        $request = $this->getRequest();
        $key = $request->getPostValue('form_key');
        if (!$request->isPost() || !is_string($key) || !Security::compareStrings($this->key->getFormKey(), $key)) {
            return $this->failure($result, 403, 'invalid_form_key');
        }

        try {
            $arguments = [];
            foreach (['sku', 'website', 'qty', 'store', 'group'] as $name) {
                $value = $request->getPostValue($name);
                if (!is_string($value)) {
                    return $this->failure($result, 400, 'invalid_diagnostic_input');
                }
                $arguments[] = $value;
            }
            $report = $this->diagnose->execute(...$arguments);
            $body = json_encode($this->evidence->export($report), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        } catch (InputException) {
            return $this->failure($result, 400, 'invalid_diagnostic_input');
        } catch (Throwable) {
            return $this->failure($result, 500, 'diagnostic_failed');
        }
        $result->setHeader('Content-Disposition', 'attachment; filename="inventory-evidence.json"', true);
        $result->setContents($body);
        return $result;
    }

    /**
     * Failure responses must also exclude user input and provider errors.
     *
     * @param Raw $result
     * @param int $status
     * @param string $code
     */
    private function failure(Raw $result, int $status, string $code): Raw
    {
        $result->setHttpResponseCode($status);
        $result->setContents(json_encode([
            'schema_version' => Evidence::SCHEMA_VERSION, 'error' => $code,
        ], JSON_THROW_ON_ERROR));
        return $result;
    }
}
