<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use Magento\Framework\Exception\InputException;

class UnreadableHistory extends InputException
{
    /**
     * Report that a watch cannot use its saved observations.
     */
    public function __construct()
    {
        parent::__construct(__('Saved observations for this watch could not be read.'));
    }
}
