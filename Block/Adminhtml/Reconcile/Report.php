<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Reconcile;

use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Labels;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Report extends Template
{
    /**
     * @param Context $context
     * @param Labels $labels
     * @param array $data
     */
    public function __construct(Context $context, private readonly Labels $labels, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * Return translations for reconciliation results.
     */
    public function getLabels(): Labels
    {
        return $this->labels;
    }

    /**
     * Only offer SKU diagnosis to roles that can access it.
     */
    public function canDiagnose(): bool
    {
        return $this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::view');
    }
}
