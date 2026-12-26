<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model;

use Magento\Framework\Exception\InputException;

class DiagnosticInput
{
    private const MAX_WEBSITES = 20;

    /**
     * Validate the identifier without changing spaces or Unicode characters.
     *
     * @param string $sku
     */
    public function sku(string $sku): string
    {
        if (trim($sku) === '' || preg_match('/[\x00-\x1F\x7F]/', $sku)
            || !mb_check_encoding($sku, 'UTF-8') || mb_strlen($sku, 'UTF-8') > 64
        ) {
            throw new InputException(__('Enter a product SKU of up to 64 characters without control characters.'));
        }
        return $sku;
    }

    /**
     * Reject exponential notation, excess precision and quantities outside the supported range.
     *
     * @param string $value
     */
    public function quantity(string $value): float
    {
        if (!preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $value) || (float)$value <= 0) {
            throw new InputException(__('Use 0.0001 to 99999999.9999 with up to four decimal places.'));
        }
        return (float)$value;
    }

    /**
     * Select storefront websites by exact code and cap comparison work.
     *
     * @param \Magento\Store\Api\Data\WebsiteInterface[] $websites
     * @param string $code
     * @return \Magento\Store\Api\Data\WebsiteInterface[]
     */
    public function websites(array $websites, string $code): array
    {
        if ($code !== '') {
            if (!isset($websites[$code])) {
                throw new InputException(__('Select a valid storefront website code.'));
            }
            return [$websites[$code]];
        }
        if (!$websites) {
            throw new InputException(__('No storefront websites are available.'));
        }
        if (count($websites) > self::MAX_WEBSITES) {
            throw new InputException(__('Select one website. Compare up to %1 websites at once.', self::MAX_WEBSITES));
        }
        return array_values($websites);
    }
}
