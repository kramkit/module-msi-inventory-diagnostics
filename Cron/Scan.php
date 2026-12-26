<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Cron;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;

class Scan
{
    /**
     * @param Monitor $monitor
     */
    public function __construct(private readonly Monitor $monitor)
    {
    }

    /**
     * Run the bounded schedule under the same lock as manual investigations.
     */
    public function execute(): void
    {
        $this->monitor->scheduled();
    }
}
