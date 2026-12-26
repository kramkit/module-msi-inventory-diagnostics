<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Network;

use KramKit\MsiInventoryDiagnostics\Model\Network\Presentation;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Results extends Template
{
    /**
     * @param Context $context
     * @param Presentation $presentation
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Presentation $presentation,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Give the template access to shared report labels.
     */
    public function presentation(): Presentation
    {
        return $this->presentation;
    }
}
