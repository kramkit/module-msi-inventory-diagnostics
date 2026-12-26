<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Sourcehealth;

use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Report;
use KramKit\MsiInventoryDiagnostics\Block\Adminhtml\ScopeOptions;
use KramKit\MsiInventoryDiagnostics\Model\Hold\Access as HoldAccess;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Labels;
use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Results extends Report
{
    /**
     * @param Context $context
     * @param StoreManagerInterface $storeManager
     * @param ScopeOptions $options
     * @param HoldAccess $holds
     * @param CatalogEvidence $products
     * @param Labels $labels
     * @param array $data
     */
    public function __construct(
        Context $context,
        StoreManagerInterface $storeManager,
        ScopeOptions $options,
        HoldAccess $holds,
        CatalogEvidence $products,
        private readonly Labels $labels,
        array $data = []
    ) {
        parent::__construct($context, $storeManager, $options, $holds, $products, $data);
    }

    /**
     * Get the report labels shared with the command.
     */
    public function labels(): Labels
    {
        return $this->labels;
    }

    /**
     * Prepare the summary facts for the selected website.
     *
     * @param array $report
     */
    public function facts(array $report): array
    {
        return [
            [__('SKU'), $report['sku']],
            [__('Website'), $report['website']],
            [__('Store view'), $report['store']],
            [__('Stock'), $this->getStockLabel($report['stock_id'], $report['stock_name'])],
            [__('Manage Stock'), $this->formatFlag($report['manage_stock'])],
            [__('Linked sources inspected'), $report['summary']['sources']],
            [__('Evaluated sources'), $report['summary']['evaluated']],
            [__('Below threshold'), $report['summary']['below_threshold']],
        ];
    }
}
