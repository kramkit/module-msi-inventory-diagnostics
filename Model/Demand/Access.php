<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Demand;

use Magento\Framework\AuthorizationInterface;

class Access
{
    public const RESOURCE = 'KramKit_MsiInventoryDiagnostics::monitor';
    public const MENU_ID = 'KramKit_MsiInventoryDiagnostics::demand';
    private const SALES_RESOURCE = 'Magento_Sales::actions_view';

    /**
     * @param AuthorizationInterface $authorization
     */
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    /**
     * Require both monitoring and native sales order access for demand data.
     */
    public function isAllowed(): bool
    {
        return $this->authorization->isAllowed(self::RESOURCE)
            && $this->authorization->isAllowed(self::SALES_RESOURCE);
    }
}
