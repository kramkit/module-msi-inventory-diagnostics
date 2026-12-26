<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Sample the cron host once per eligible pass. Never poll load from a customer or Admin page.
 */
class LoadGuard
{
    private const PATH = 'cataloginventory/kramkit_msi_monitor/max_load';

    /**
     * @param ScopeConfigInterface $config
     */
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    /**
     * An explicitly configured threshold must not silently allow work if the signal is unavailable.
     */
    public function stopReason(): ?string
    {
        $limit = trim((string)$this->config->getValue(self::PATH));
        if ($limit === '' || $limit === '0') {
            return null;
        }
        if (!preg_match('/\A[1-9][0-9]{0,4}\z/', $limit)) {
            return 'load_unavailable';
        }
        $load = $this->oneMinuteAverage();
        if ($load === null || !is_finite($load) || $load < 0) {
            return 'load_unavailable';
        }
        return $load >= (int)$limit ? 'host_busy' : null;
    }

    /**
     * The host may lack this operating system metric or disable the PHP function.
     */
    protected function oneMinuteAverage(): ?float
    {
        if (!function_exists('sys_getloadavg')) {
            return null;
        }
        return sys_getloadavg()[0] ?? null;
    }
}
