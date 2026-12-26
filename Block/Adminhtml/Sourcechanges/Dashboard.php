<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Sourcechanges;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Dashboard extends Template
{
    /**
     * Give the operator a next step when evidence is incomplete.
     *
     * @param string $status
     */
    public function coverageMessage(string $status): Phrase
    {
        return match ($status) {
            'tracking' => __('The last two checks have comparable source data.'),
            'limited' => __('Only part of the source data could be compared. Review live source assignments.'),
            'baseline' => __('A baseline is saved. Check this watch again to compare the same stock.'),
            default => __('No current source sample is available. Run a fresh check.'),
        };
    }

    /**
     * Show only the fields with an observed change.
     *
     * @param array $event
     */
    public function differences(array $event): array
    {
        $labels = [
            'qty' => __('Quantity'), 'linked' => __('Linked to stock'),
            'enabled' => __('Source enabled'), 'in_stock' => __('Item in stock'),
        ];
        $lines = [];
        foreach ($event['fields'] as $field) {
            $lines[] = __(
                '%1 changed from %2 to %3',
                $labels[$field],
                $this->value($event['before'][$field]),
                $this->value($event['after'][$field])
            );
        }

        return $lines;
    }

    /**
     * Route to live inventory settings only with the separate diagnosis permission.
     */
    public function thresholdUrl(): ?string
    {
        return $this->_authorization->isAllowed('KramKit_MsiInventoryDiagnostics::view')
            ? $this->getUrl('msidiagnostics/sourcehealth/index', ['_current' => false]) : null;
    }

    /**
     * Distinguish physical zero from an unavailable value.
     *
     * @param int|float|bool|null $value
     */
    private function value(int|float|bool|null $value): Phrase|string
    {
        return match ($value) {
            null => __('Unavailable'),
            true => __('Yes'),
            false => __('No'),
            default => (string)$value,
        };
    }
}
