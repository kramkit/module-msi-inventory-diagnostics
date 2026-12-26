<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Plugin\Adminhtml;

use KramKit\MsiInventoryDiagnostics\Model\Demand\Access;
use Magento\Backend\Model\Menu\Item;

class DemandMenu
{
    /**
     * @param Access $access
     */
    public function __construct(private readonly Access $access)
    {
    }

    /**
     * Match the double permission check on the demand controller.
     *
     * @param Item $subject
     * @param bool $result
     */
    public function afterIsAllowed(Item $subject, bool $result): bool
    {
        return $result && ($subject->getId() !== Access::MENU_ID || $this->access->isAllowed());
    }
}
