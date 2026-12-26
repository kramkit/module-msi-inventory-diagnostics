<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Comparison;

use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use Magento\Framework\Exception\InputException;

/**
 * Keep a portable inventory snapshot free of messages, order data and extension payloads.
 */
class Baseline
{
    public const VERSION = 1;
    public const BYTES = 2097152;
    public const ADMIN_ROWS = 50;
    public const CLI_ROWS = 500;

    private const FLAGS = ['assigned', 'enabled', 'stock_salable', 'salable', 'requested_salable',
        'manage_stock', 'decimal_qty'];
    private const QUANTITIES = ['stock_qty', 'source_qty', 'reservation_qty', 'salable_qty', 'threshold',
        'min_sale_qty', 'max_sale_qty', 'qty_increment'];
    private const SOURCE_LIMIT = 200;

    /**
     * @param DiagnosticInput $input
     */
    public function __construct(private readonly DiagnosticInput $input)
    {
    }

    /**
     * Retain explicit scope independently of the effective store and catalog SKU.
     *
     * @param array $report
     * @param string $store
     */
    public function record(array $report, string $store): array
    {
        $row = $report['websites'][0];
        $codes = array_values(array_unique(array_column($row['findings'], 'code')));
        sort($codes, SORT_STRING);
        $facts = [
            'status' => $row['status'],
            'effective_store' => $row['store'],
            'stock_id' => $row['stock_id'],
            'backorders' => $row['backorders'],
        ];
        foreach (self::FLAGS as $name) {
            $facts[$name] = $row[$name];
        }
        foreach (self::QUANTITIES as $name) {
            $facts[$name] = $row[$name] === null ? null : round((float)$row[$name], 4);
        }
        $facts['findings'] = $codes;
        $facts['sources'] = [];
        foreach ($row['sources'] as $item) {
            if ($item['linked']) {
                $facts['sources'][] = [
                    'code' => $item['code'],
                    'enabled' => $item['enabled'],
                    'in_stock' => $item['in_stock'],
                    'qty' => $item['qty'] === null ? null : round((float)$item['qty'], 4),
                ];
            }
        }
        usort($facts['sources'], static fn ($a, $b) => strcmp($a['code'], $b['code']));
        $entry = [
            'sku' => $report['sku'],
            'website' => $row['website'],
            'qty' => number_format($report['requested_qty'], 4, '.', ''),
            'store' => $store,
            'group' => $report['customer_group_id'] === null ? '' : (string)$report['customer_group_id'],
            'facts' => $facts,
        ];
        $this->validate($entry);
        return $entry;
    }

    /**
     * Validate the entire document before the first live lookup.
     *
     * @param string $json
     * @param int $limit
     */
    public function decode(string $json, int $limit): array
    {
        $this->check(strlen($json) <= self::BYTES);
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InputException(__('Choose a valid inventory snapshot JSON file.'));
        }
        $this->keys($data, ['schema_version', 'captured_at', 'requests']);
        $this->check($data['schema_version'] === self::VERSION);
        $time = $data['captured_at'];
        $this->check(is_string($time) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $time)
            && strtotime($time) !== false && gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($time)) === $time);
        $rows = $data['requests'];
        $this->check(is_array($rows) && array_is_list($rows) && $rows && count($rows) <= $limit);
        $seen = [];
        foreach ($rows as $row) {
            $this->validate($row);
            $this->unique($seen, $row);
        }
        return $data;
    }

    /**
     * Reject repeated canonical requests to keep change counts meaningful.
     *
     * @param array $seen
     * @param array $row
     */
    public function unique(array &$seen, array $row): void
    {
        $key = implode("\0", [$row['sku'], $row['website'], $row['qty'], $row['store'], $row['group']]);
        if (isset($seen[$key])) {
            throw new InputException(__('Remove duplicate requests for the same SKU, scope and quantity.'));
        }
        $seen[$key] = true;
    }

    /**
     * Ensure replay inputs are bounded and all evidence is composed of recognized scalar fields.
     *
     * @param mixed $row
     */
    private function validate(mixed $row): void
    {
        $this->keys($row, ['sku', 'website', 'qty', 'store', 'group', 'facts']);
        $this->check(is_string($row['sku']) && is_string($row['qty']) && is_string($row['group']));
        $this->input->sku($row['sku']);
        $this->check(number_format($this->input->quantity($row['qty']), 4, '.', '') === $row['qty']);
        $this->check($this->code($row['website']) && ($row['store'] === '' || $this->code($row['store'])));
        $this->check($row['group'] === '' || preg_match('/\A(?:0|[1-9]\d{0,8})\z/', $row['group']));
        $facts = $row['facts'];
        $this->keys($facts, array_merge(
            ['status', 'effective_store', 'stock_id', 'backorders', 'findings', 'sources'],
            self::FLAGS,
            self::QUANTITIES
        ));
        $this->check(in_array($facts['status'], ['pass', 'review', 'blocked', 'unknown'], true));
        $this->check($facts['effective_store'] === null || $this->code($facts['effective_store']));
        $this->check($facts['stock_id'] === null || (is_int($facts['stock_id']) && $facts['stock_id'] > 0));
        $this->check(in_array($facts['backorders'], [null, 0, 1, 2], true));
        foreach (self::FLAGS as $name) {
            $this->check($facts[$name] === null || is_bool($facts[$name]));
        }
        foreach (self::QUANTITIES as $name) {
            $this->check($this->number($facts[$name]));
        }
        $this->validateLists($facts);
    }

    /**
     * Validate sorted source and signal sets, including nullable evidence.
     *
     * @param array $facts
     */
    private function validateLists(array $facts): void
    {
        $codes = $facts['findings'];
        $this->check(is_array($codes) && array_is_list($codes) && count($codes) <= 64);
        $last = '';
        foreach ($codes as $code) {
            $this->check(is_string($code) && preg_match('/\A[a-z0-9_]{1,64}\z/', $code) && strcmp($last, $code) < 0);
            $last = $code;
        }
        $sources = $facts['sources'];
        $this->check(is_array($sources) && array_is_list($sources) && count($sources) <= self::SOURCE_LIMIT);
        $last = '';
        foreach ($sources as $item) {
            $this->keys($item, ['code', 'enabled', 'in_stock', 'qty']);
            $this->check($this->code($item['code'], 255) && strcmp($last, $item['code']) < 0
                && ($item['enabled'] === null || is_bool($item['enabled']))
                && ($item['in_stock'] === null || is_bool($item['in_stock']))
                && $this->number($item['qty']));
            $last = $item['code'];
        }
    }

    /**
     * Accept only finite numeric observations at MSI precision or an explicit unknown.
     *
     * @param mixed $value
     */
    private function number(mixed $value): bool
    {
        return $value === null || ((is_int($value) || is_float($value)) && is_finite($value)
            && abs($value) < 1.0e14 && round($value, 4) === (float)$value);
    }

    /**
     * Bound identifiers without normalizing merchant data.
     *
     * @param mixed $value
     * @param int $max
     */
    private function code(mixed $value, int $max = 32): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value, 'UTF-8') <= $max
            && !preg_match('/\p{Cc}/u', $value);
    }

    /**
     * Reject unexpected fields and partial records.
     *
     * @param mixed $data
     * @param string[] $fields
     */
    private function keys(mixed $data, array $fields): void
    {
        $this->check(is_array($data) && count($data) === count($fields) && !array_diff($fields, array_keys($data)));
    }

    /**
     * Return the same safe feedback for invalid evidence fields.
     *
     * @param bool $valid
     */
    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new InputException(__('Check the inventory snapshot version, fields and size limits.'));
        }
    }
}
