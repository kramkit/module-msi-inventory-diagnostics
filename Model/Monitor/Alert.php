<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Notification\MessageInterface;

/**
 * One role-scoped Admin message for all confirmed incidents. No SKU or order data leaves the report.
 */
class Alert implements MessageInterface
{
    /**
     * @param AuthorizationInterface $authorization
     * @param AlertSignal $signal
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly AlertSignal $signal
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getIdentity(): string
    {
        return 'kramkit_msi_confirmed_incidents';
    }

    /**
     * @inheritdoc
     */
    public function isDisplayed(): bool
    {
        return $this->authorization->isAllowed('KramKit_MsiInventoryDiagnostics::monitor')
            && $this->signal->isOpen();
    }

    /**
     * @inheritdoc
     */
    public function getText(): string
    {
        return (string)__('Confirmed inventory alerts need review under Stores > Inventory > Inventory Incidents.');
    }

    /**
     * @inheritdoc
     */
    public function getSeverity(): int
    {
        return self::SEVERITY_MAJOR;
    }
}
