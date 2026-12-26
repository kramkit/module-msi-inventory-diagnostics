<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Monitor;

use Magento\Framework\App\CacheInterface;
use Throwable;

/**
 * The Admin notification reads a short-lived flag. Only the monitor queries the watch table.
 */
class AlertSignal
{
    private const KEY = 'kramkit_msi_open_alert';
    private const LIFETIME = 900;

    /**
     * @param CacheInterface $cache
     */
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * The dashboard remains authoritative when the cache is unavailable.
     */
    public function isOpen(): bool
    {
        try {
            return $this->cache->load(self::KEY) === '1';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Publish no business data. Cache failures must never block unlocking or change a saved result.
     *
     * @param WatchStore $store
     */
    public function refresh(WatchStore $store): void
    {
        try {
            if ($store->hasOpenAlert()) {
                $this->cache->save('1', self::KEY, [], self::LIFETIME);
            } elseif ($this->isOpen()) {
                $this->cache->remove(self::KEY);
            }
        } catch (Throwable) {
            // A subsequent monitor pass will retry. A stale positive also has a finite lifetime.
            return;
        }
    }
}
