<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Network;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Zend_Db_Expr;

class ReadTopology
{
    public const LIMITS = [
        'websites' => 256,
        'active_store_views' => 4096,
        'stocks' => 512,
        'sources' => 1024,
        'website_links' => 512,
        'source_links' => 4096,
    ];

    /**
     * @param ResourceConnection $resources
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Read bounded metadata in one statement so all tables share a consistent read.
     */
    public function execute(): array
    {
        try {
            $connection = $this->resources->getConnection();
            $parts = $this->selects();
            $branches = [];
            foreach ($parts as $kind => $part) {
                $part->limit(self::LIMITS[$kind] + 1);
                $branches[] = $connection->select()->from(
                    ['bounded' => $part],
                    ['kind' => new Zend_Db_Expr($connection->quote($kind)), 'entity_id', 'code', 'label', 'value']
                );
            }
            $result = $connection->fetchAll($connection->select()->union($branches, Select::SQL_UNION_ALL));
        } catch (Throwable $exception) {
            $this->logger->error('MSI inventory network metadata read failed.', ['type' => $exception::class]);
            return ['status' => 'read_failed', 'limits' => self::LIMITS, 'limited_datasets' => [], 'rows' => []];
        }

        $rows = array_fill_keys(array_keys(self::LIMITS), []);
        foreach ($result as $row) {
            $rows[$row['kind']][] = $row;
        }

        $limited = [];
        foreach (self::LIMITS as $kind => $limit) {
            if (count($rows[$kind]) > $limit) {
                $limited[] = $kind;
            }
        }

        return [
            'status' => $limited === [] ? 'complete' : 'limit_exceeded',
            'limits' => self::LIMITS,
            'limited_datasets' => $limited,
            'rows' => $limited === [] ? $rows : [],
        ];
    }

    /**
     * Project the metadata tables into a common shape. Joins respect Magento database code comparison.
     *
     * @return Select[]
     */
    private function selects(): array
    {
        $connection = $this->resources->getConnection();
        $website = $this->resources->getTableName('store_website');
        $store = $this->resources->getTableName('store');
        $stock = $this->resources->getTableName('inventory_stock');
        $source = $this->resources->getTableName('inventory_source');
        $websiteLink = $this->resources->getTableName('inventory_stock_sales_channel');
        $sourceLink = $this->resources->getTableName('inventory_source_stock_link');
        $none = new Zend_Db_Expr('NULL');

        return [
            'websites' => $connection->select()
                ->from($website, ['entity_id' => 'website_id', 'code', 'label' => 'name', 'value' => $none])
                ->where('website_id > 0')
                ->order('website_id ASC'),
            'active_store_views' => $connection->select()
                ->from($store, ['entity_id' => 'website_id', 'code' => $none, 'label' => $none, 'value' => $none])
                ->where('is_active = ?', 1)
                ->where('store_id > 0')
                ->where('website_id > 0')
                ->order('store_id ASC'),
            'stocks' => $connection->select()
                ->from($stock, ['entity_id' => 'stock_id', 'code' => $none, 'label' => 'name', 'value' => $none])
                ->order('stock_id ASC'),
            'sources' => $connection->select()
                ->from(
                    $source,
                    ['entity_id' => $none, 'code' => 'source_code', 'label' => 'name', 'value' => 'enabled']
                )
                ->order('source_code ASC'),
            'website_links' => $connection->select()
                ->from(
                    ['channel' => $websiteLink],
                    ['entity_id' => 'stock_id', 'code', 'label' => 'website.code', 'value' => $none]
                )
                ->joinLeft(['website' => $website], 'channel.code = website.code AND website.website_id > 0', [])
                ->where('channel.type = ?', SalesChannelInterface::TYPE_WEBSITE)
                ->where('channel.code <> ?', WebsiteInterface::ADMIN_CODE)
                ->order('channel.code ASC'),
            'source_links' => $connection->select()
                ->from(
                    ['link' => $sourceLink],
                    [
                        'entity_id' => 'stock_id',
                        'code' => 'source_code',
                        'label' => 'source.source_code',
                        'value' => 'priority',
                    ]
                )
                ->joinLeft(['source' => $source], 'link.source_code = source.source_code', [])
                ->order('link.link_id ASC'),
        ];
    }
}
