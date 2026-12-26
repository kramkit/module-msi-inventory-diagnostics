<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Watchlist;

use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Labels;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Form extends Template
{
    /**
     * @param Context $context
     * @param Labels $labels
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Labels $labels,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Provide English source labels for results rendered in Admin.
     *
     * @return Labels
     */
    public function getLabels(): Labels
    {
        return $this->labels;
    }
}
