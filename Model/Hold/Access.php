<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Hold;

use KramKit\MsiInventoryDiagnostics\Model\Order\Access as OrderAccess;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;

class Access
{
    public const RESOURCE = 'KramKit_MsiInventoryDiagnostics::view';

    /**
     * @param OrderAccess $orders
     * @param AuthorizationInterface $authorization
     */
    public function __construct(
        private readonly OrderAccess $orders,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * Require the diagnostics report and both order permissions.
     */
    public function isAllowed(): bool
    {
        return $this->authorization->isAllowed(self::RESOURCE) && $this->orders->isAllowed();
    }

    /**
     * Restrict the order-identifying reservation data.
     */
    public function assertAllowed(): void
    {
        if (!$this->isAllowed()) {
            throw new AuthorizationException(__('You do not have permission to view holding orders.'));
        }
    }
}
