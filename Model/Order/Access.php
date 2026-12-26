<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Order;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;

class Access
{
    public const RESOURCE = 'KramKit_MsiInventoryDiagnostics::orders';
    private const SALES_RESOURCE = 'Magento_Sales::actions_view';

    /**
     * @param AuthorizationInterface $authorization
     */
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    /**
     * Require access to both the investigation and the native order view.
     */
    public function isAllowed(): bool
    {
        return $this->authorization->isAllowed(self::RESOURCE)
            && $this->authorization->isAllowed(self::SALES_RESOURCE);
    }

    /**
     * Prevent unrestricted access through internal order data readers.
     */
    public function assertAllowed(): void
    {
        if (!$this->isAllowed()) {
            throw new AuthorizationException(__('You do not have permission to investigate orders.'));
        }
    }
}
