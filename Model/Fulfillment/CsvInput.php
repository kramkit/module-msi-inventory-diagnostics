<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use Magento\Framework\Exception\InputException;

class CsvInput
{
    public const MAX_BYTES = 16384;
    private const MAX_ROWS = 20;
    private const FIELD = '(?:"(?:[^"\x00-\x1F\x7F]|"")*"|[^,"\x00-\x1F\x7F]*)';

    /**
     * @param DiagnosticInput $input
     * @param Quantity $quantity
     */
    public function __construct(
        private readonly DiagnosticInput $input,
        private readonly Quantity $quantity
    ) {
    }

    /**
     * Read one SKU and positive quantity per data row, preserving spaces in SKU fields.
     *
     * @param string $csv
     * @return list<array{sku: string, units: int}>
     */
    public function parse(string $csv): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw new InputException(__('Paste up to 20 SKU and quantity rows within 16 KB.'));
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }

        $rows = [];
        $first = true;
        foreach (preg_split('/\r\n|\n|\r/', $csv) as $index => $record) {
            if ($record === '') {
                continue;
            }
            $line = $index + 1;
            if (!preg_match('/\A' . self::FIELD . ',' . self::FIELD . '\z/u', $record)) {
                throw new InputException(__('CSV row %1 must contain exactly two fields, SKU and quantity.', $line));
            }
            [$sku, $qty] = str_getcsv($record, ',', '"', '');
            if ($first) {
                $first = false;
                if (strcasecmp($sku, 'sku') === 0 && strcasecmp($qty, 'qty') === 0) {
                    continue;
                }
            }
            if (count($rows) === self::MAX_ROWS) {
                throw new InputException(__('Enter no more than 20 SKU and quantity rows.'));
            }
            try {
                $rows[] = ['sku' => $this->input->sku($sku), 'units' => $this->quantity->parse($qty)];
            } catch (InputException $exception) {
                throw new InputException(__('CSV row %1. %2', $line, $exception->getMessage()));
            }
        }
        if (!$rows) {
            throw new InputException(__('Enter at least one SKU and quantity row.'));
        }

        return $rows;
    }
}
