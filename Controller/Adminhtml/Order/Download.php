<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Controller\Adminhtml\Order;

use KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory\Reader;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Support\OrderEvidence;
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
    public const ADMIN_RESOURCE = Access::RESOURCE;

    /**
     * @param Context $context
     * @param Access $access
     * @param FormKey $formKey
     * @param Investigate $investigate
     * @param Reader $history
     * @param OrderEvidence $evidence
     * @param RawFactory $rawFactory
     */
    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly FormKey $formKey,
        private readonly Investigate $investigate,
        private readonly Reader $history,
        private readonly OrderEvidence $evidence,
        private readonly RawFactory $rawFactory
    ) {
        parent::__construct($context);
    }

    /**
     * Require the same two grants as the order screen.
     */
    protected function _isAllowed(): bool
    {
        return $this->access->isAllowed();
    }

    /**
     * Reread the trace around the document snapshot and never serialize POST data.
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
        if (!$request->isPost() || !is_string($key) || !Security::compareStrings($this->formKey->getFormKey(), $key)) {
            return $this->error($result, 403, 'invalid_form_key');
        }

        try {
            $increment = $request->getPostValue('increment_id');
            $store = $request->getPostValue('store_id', '');
            if (!is_string($increment) || !is_string($store)) {
                return $this->error($result, 400, 'invalid_order_request');
            }
            $report = $this->investigate->execute($increment, $store);
            $history = $this->history->execute((int)$report['order']['entity_id']);
            if ($history['status'] === 'changed' || $this->investigate->execute($increment, $store) !== $report) {
                return $this->error($result, 409, 'order_evidence_changed');
            }
            $body = json_encode($this->evidence->export($report, $history), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        } catch (InputException) {
            return $this->error($result, 400, 'invalid_order_request');
        } catch (Throwable) {
            return $this->error($result, 500, 'order_evidence_unavailable');
        }
        $result->setHeader('Content-Disposition', 'attachment; filename="order-inventory-evidence.json"', true);
        $result->setContents($body);
        return $result;
    }

    /**
     * Keep order references and exception text out of error bodies.
     *
     * @param Raw $result
     * @param int $status
     * @param string $code
     */
    private function error(Raw $result, int $status, string $code): Raw
    {
        $result->setHttpResponseCode($status);
        $result->setContents(json_encode([
            'schema_version' => OrderEvidence::SCHEMA_VERSION, 'error' => $code,
        ], JSON_THROW_ON_ERROR));
        return $result;
    }
}
