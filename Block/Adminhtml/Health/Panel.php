<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Health;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Panel extends Template
{
    /**
     * Read infrastructure health from the block data or the enclosing report.
     *
     * @return array|null
     */
    public function getHealth(): ?array
    {
        $health = $this->getData('health');
        if (is_array($health)) {
            return $health;
        }

        $parent = $this->getParentBlock();
        $report = $parent ? $parent->getData('report') : null;
        $health = is_array($report) ? ($report['health'] ?? null) : null;

        return is_array($health) ? $health : null;
    }

    /**
     * Translate a health status.
     *
     * @param string $status
     * @return Phrase
     */
    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'ok' => __('OK'),
            'review' => __('Review'),
            default => __('Unknown'),
        };
    }
}
