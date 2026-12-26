<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Order;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Sales\Block\Adminhtml\Order\View\Tab\Info;
use Magento\Sales\Api\Data\OrderInterface;

class Shortcut extends Template
{
    /**
     * @param Context $context
     * @param Access $access
     * @param array $data
     */
    public function __construct(Context $context, private readonly Access $access, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * Reuse the native order already on screen. Skip orders without a stable store context.
     *
     * @return array{increment_id: string, store_id: int}|null
     */
    public function getTraceRequest(): ?array
    {
        if (!$this->access->isAllowed()) {
            return null;
        }
        $info = $this->getLayout()->getBlock('order_tab_info');
        $order = $info instanceof Info ? $info->getOrder() : null;
        if (!$order instanceof OrderInterface || $order->getStoreId() === null || !$order->getEntityId()
            || trim((string)$order->getIncrementId()) === ''
        ) {
            return null;
        }

        return ['increment_id' => (string)$order->getIncrementId(), 'store_id' => (int)$order->getStoreId()];
    }
}
