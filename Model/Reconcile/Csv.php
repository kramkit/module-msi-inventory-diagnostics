<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Reconcile;

/**
 * Parse exact identifier pairs before any inventory reads.
 */
class Csv
{
    public const HEADER = 'source_code,sku,quantity,status';
    public const MAX_BYTES = 1048576;
    public const CLI_ROWS = 1000;
    public const ADMIN_ROWS = 200;
    private const MAX_LINE_BYTES = 4096;
    private const FIELD = '(?:"(?:[^"\p{Cc}]|"")*"|[^,"\p{Cc}]*)';

    /**
     * @param Decimal $decimal
     */
    public function __construct(private readonly Decimal $decimal)
    {
    }

    /**
     * Return structural feed errors or all physical data lines with row findings.
     *
     * @param string $input
     * @param int $maxRows
     * @return array
     */
    public function parse(string $input, int $maxRows): array
    {
        if (strlen($input) > self::MAX_BYTES) {
            return ['error' => 'input_size_limit', 'line' => null];
        }

        $lines = preg_split('/\r?\n/', $input, $maxRows + 3);
        if (str_ends_with($input, "\n")) {
            array_pop($lines);
        }
        $header = array_shift($lines);
        if (str_starts_with($header, "\xEF\xBB\xBF")) {
            $header = substr($header, 3);
        }
        if ($header !== self::HEADER) {
            return ['error' => 'invalid_header', 'line' => 1];
        }
        if (!$lines) {
            return ['error' => 'no_data', 'line' => null];
        }
        if (count($lines) > $maxRows) {
            return ['error' => 'row_limit', 'line' => $maxRows + 2];
        }

        $rows = [];
        $pairs = [];
        foreach ($lines as $index => $line) {
            $rows[$index] = $this->parseLine($line, $index + 2);
            $row = $rows[$index];
            if ($row['source_code'] !== null && $row['sku'] !== null) {
                $pairs[$row['source_code']][$row['sku']][] = $index;
            }
        }

        foreach ($pairs as $sourcePairs) {
            foreach ($sourcePairs as $indexes) {
                if (count($indexes) < 2) {
                    continue;
                }
                foreach ($indexes as $index) {
                    $rows[$index]['finding_codes'][] = 'duplicate_pair';
                }
            }
        }

        return ['rows' => $rows];
    }

    /**
     * Validate a record, keeping only parsed values and stable finding codes.
     *
     * @param string $line
     * @param int $number
     * @return array
     */
    private function parseLine(string $line, int $number): array
    {
        $row = [
            'line' => $number,
            'source_code' => null,
            'sku' => null,
            'feed_quantity' => null,
            'feed_status' => null,
            'finding_codes' => [],
        ];
        if (strlen($line) > self::MAX_LINE_BYTES) {
            $row['finding_codes'][] = 'line_size_limit';
            return $row;
        }
        if (!preg_match('/\A' . self::FIELD . '(?:,' . self::FIELD . '){3}\z/u', $line)) {
            $row['finding_codes'][] = 'invalid_csv';
            return $row;
        }

        [$source, $sku, $quantity, $status] = str_getcsv($line, ',', '"', '');
        if (trim($source) === '' || mb_strlen($source, 'UTF-8') > 255) {
            $row['finding_codes'][] = 'invalid_source_code';
        } else {
            $row['source_code'] = $source;
        }
        if (trim($sku) === '' || mb_strlen($sku, 'UTF-8') > 64) {
            $row['finding_codes'][] = 'invalid_sku';
        } else {
            $row['sku'] = $sku;
        }
        $units = $this->decimal->units($quantity);
        if ($units === null) {
            $row['finding_codes'][] = 'invalid_quantity';
        } else {
            $row['feed_quantity'] = $this->decimal->format($units);
        }
        if ($status !== '0' && $status !== '1') {
            $row['finding_codes'][] = 'invalid_status';
        } else {
            $row['feed_status'] = (int)$status;
        }

        return $row;
    }
}
