<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Batch;

use Generator;
use RuntimeException;
use Throwable;

/**
 * Read bounded UTF-8 CSV with one record per physical line.
 */
class CsvRows
{
    private const HEADER = 'sku,website,qty,store,group';
    private const MAX_ROWS = 1000;
    private const MAX_LINE_BYTES = 4096;
    private const MAX_INPUT_BYTES = 1048576;
    private const FIELD = '(?:"(?:[^"\x00-\x1F\x7F]|"")*"|[^,"\x00-\x1F\x7F]*)';

    /**
     * Yield validated fields or a stable input error, keyed by physical line number.
     *
     * @param resource $stream
     * @return Generator<int, array{string, string, string, string, string}|string>
     */
    public function read($stream): Generator
    {
        $bytes = 0;
        $line = 0;
        try {
            while (true) {
                ++$line;
                $record = $this->readChunk($stream);
                if ($record === null) {
                    if ($line === 1) {
                        yield $line => 'invalid_header';
                    }
                    return;
                }
                if ($line > self::MAX_ROWS + 1) {
                    yield $line => 'row_limit';
                    return;
                }

                $oversized = strlen($record) > self::MAX_LINE_BYTES;
                $chunk = $record;
                do {
                    $bytes += strlen($chunk);
                    if ($bytes > self::MAX_INPUT_BYTES) {
                        yield $line => 'input_size_limit';
                        return;
                    }
                    if (!$oversized || str_ends_with($chunk, "\n")) {
                        break;
                    }
                    $chunk = $this->readChunk($stream);
                } while ($chunk !== null);

                if ($oversized) {
                    yield $line => 'line_size_limit';
                    if ($line === 1) {
                        return;
                    }
                    continue;
                }

                $record = preg_replace('/\r?\n\z/', '', $record);
                if ($line === 1) {
                    if (str_starts_with($record, "\xEF\xBB\xBF")) {
                        $record = substr($record, 3);
                    }
                    if ($record !== self::HEADER) {
                        yield $line => 'invalid_header';
                        return;
                    }
                    continue;
                }
                yield $line => $this->parse($record);
            }
        } catch (Throwable) {
            yield $line => 'input_read_failed';
        }
    }

    /**
     * Read at most one byte beyond the allowed line size.
     *
     * @param resource $stream
     */
    private function readChunk($stream): ?string
    {
        // Read the existing stdin resource with a fixed length, without opening a path.
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $chunk = fgets($stream, self::MAX_LINE_BYTES + 2);
        if ($chunk === false && !feof($stream)) {
            throw new RuntimeException('Unable to read batch input.');
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction
        return $chunk === false ? null : $chunk;
    }

    /**
     * Validate CSV quoting, character encoding and the required fields before diagnosis.
     *
     * @param string $record
     * @return array{string, string, string, string, string}|string
     */
    private function parse(string $record): array|string
    {
        if (!preg_match('/\A' . self::FIELD . '(?:,' . self::FIELD . '){4}\z/u', $record)) {
            return 'invalid_csv';
        }
        $fields = str_getcsv($record, ',', '"', '');
        if (trim($fields[0]) === '' || trim($fields[1]) === '') {
            return 'missing_sku_or_website';
        }
        if ($fields[2] === '') {
            $fields[2] = '1';
        }
        return $fields;
    }
}
