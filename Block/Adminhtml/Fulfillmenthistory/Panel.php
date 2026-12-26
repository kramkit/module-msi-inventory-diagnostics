<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Fulfillmenthistory;

use KramKit\MsiInventoryDiagnostics\Model\FulfillmentHistory\Reader;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;
use Throwable;

class Panel extends Template
{
    /**
     * @param Context $context
     * @param Reader $reader
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Reader $reader,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Load evidence for the entity ID in the successful order trace.
     */
    public function getHistory(): ?array
    {
        $report = $this->getData('report');
        $orderId = $report['order']['entity_id'] ?? null;
        if (!is_int($orderId) || $orderId < 1) {
            return null;
        }

        try {
            return $this->reader->execute($orderId);
        } catch (Throwable $exception) {
            $this->_logger->error('Order fulfillment history could not be loaded.', ['type' => $exception::class]);
            return ['status' => 'unavailable'];
        }
    }

    /**
     * Translate the invoice or credit memo state.
     *
     * @param string $state
     */
    public function getStateLabel(string $state): Phrase
    {
        return match ($state) {
            'open' => __('Open'),
            'paid' => __('Paid'),
            'refunded' => __('Refunded'),
            'canceled' => __('Canceled'),
            default => __('Unknown state'),
        };
    }
}
