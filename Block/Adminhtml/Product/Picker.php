<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Product;

use Magento\Backend\Block\Template;

class Picker extends Template
{
    /**
     * Return the component lookup completed for this report.
     */
    public function getComponents(): ?array
    {
        $parent = $this->getParentBlock();
        return $parent ? ($parent->getData('report')['components'] ?? null) : null;
    }

    /**
     * Keep the submitted report scope when the administrator chooses another SKU.
     */
    public function getReportInputs(): array
    {
        $parent = $this->getParentBlock();
        $inputs = $parent ? ($parent->getData('inputs') ?? []) : [];
        $scope = ['website' => '', 'qty' => '1', 'store' => ''];
        if (array_key_exists('group', $inputs)) {
            $scope['group'] = '';
        }

        return array_intersect_key($inputs, $scope) + $scope;
    }

    /**
     * Identify each item by exact SKU and show any selected option values or bundle title.
     *
     * @param array $item
     * @return string
     */
    public function getItemLabel(array $item): string
    {
        $parts = [$item['name'] === '' ? $item['sku'] : (string)__('%1 (%2)', $item['name'], $item['sku'])];
        if ($item['options'] !== '') {
            $parts[] = $item['options'];
        }
        if ($item['group'] !== '') {
            array_unshift($parts, $item['group']);
        }

        return implode(' — ', $parts);
    }
}
