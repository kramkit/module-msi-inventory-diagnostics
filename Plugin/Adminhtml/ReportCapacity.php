<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Plugin\Adminhtml;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Share capacity only between explicit, expensive Admin reports. Never queue a waiting PHP worker.
 */
class ReportCapacity
{
    private const SLOTS = ['kramkit_msi_report_1', 'kramkit_msi_report_2'];

    /**
     * @param LockManagerInterface $locks
     */
    public function __construct(private readonly LockManagerInterface $locks)
    {
    }

    /**
     * An around plugin keeps the release in the same exception scope as the protected read.
     *
     * @param object $subject
     * @param callable $proceed
     * @param mixed $arguments
     * @return array
     * @throws InputException
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecute(object $subject, callable $proceed, mixed ...$arguments): array
    {
        foreach (self::SLOTS as $slot) {
            if (!$this->locks->lock($slot, 0)) {
                continue;
            }
            try {
                return $proceed(...$arguments);
            } finally {
                $this->locks->unlock($slot);
            }
        }

        throw new InputException(__('Two inventory reports are already running. Try again when one finishes.'));
    }
}
