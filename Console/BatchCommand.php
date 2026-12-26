<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use JsonException;
use KramKit\MsiInventoryDiagnostics\Model\Batch\CsvRows;
use KramKit\MsiInventoryDiagnostics\Model\DiagnoseFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class BatchCommand extends Command
{
    /**
     * @param State $state
     * @param DiagnoseFactory $diagnoses
     * @param CsvRows $rows
     */
    public function __construct(
        private readonly State $state,
        private readonly DiagnoseFactory $diagnoses,
        private readonly CsvRows $rows
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:batch')
            ->setDescription('Read MSI diagnostic requests as CSV from stdin and return one JSON line per record.')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 3 if any diagnosis does not pass');
    }

    /**
     * Print results as they are processed, remembering the highest-priority exit condition.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() ?? STDIN : STDIN;
        $failed = false;
        $invalid = false;
        $nonpass = false;
        foreach ($this->rows->read($stream) as $line => $record) {
            $result = is_array($record) ? $this->diagnose($record) : [
                'status' => $record === 'input_read_failed' ? 'error' : 'invalid',
                'error' => $record,
            ];
            $status = $this->write($output, $line, $result);
            $failed = $failed || $status === 'error';
            $invalid = $invalid || $status === 'invalid';
            $nonpass = $nonpass || $status !== 'pass';
        }

        return match (true) {
            $failed => Command::FAILURE,
            $invalid => Command::INVALID,
            $nonpass && $input->getOption('strict') => 3,
            default => Command::SUCCESS,
        };
    }

    /**
     * Return scalar evidence from one website without exposing report messages or exception details.
     *
     * @param array $fields Five string fields in CSV column order.
     */
    private function diagnose(array $fields): array
    {
        [$sku, $website, $qty, $store, $group] = $fields;
        try {
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $this->diagnoses->create()->execute($sku, $website, $qty, $store, $group, false)
            );
            $row = $report['websites'][0];
            $codes = array_values(array_unique(array_column($row['findings'], 'code')));
            sort($codes, SORT_STRING);
            return [
                'status' => $row['status'],
                'sku' => $report['sku'],
                'website' => $row['website'],
                'store' => $row['store'],
                'customer_group_id' => $report['customer_group_id'],
                'requested_qty' => $report['requested_qty'],
                'stock_id' => $row['stock_id'],
                'stock_qty' => $row['stock_qty'],
                'source_qty' => $row['source_qty'],
                'reservation_qty' => $row['reservation_qty'],
                'salable_qty' => $row['salable_qty'],
                'finding_codes' => $codes,
            ];
        } catch (InputException) {
            return ['status' => 'invalid', 'error' => 'invalid_diagnostic_input'];
        } catch (Throwable) {
            return ['status' => 'error', 'error' => 'diagnostic_failed'];
        }
    }

    /**
     * Emit one compact JSON object without Symfony terminal formatting.
     *
     * @param OutputInterface $output
     * @param int $line
     * @param array $result
     */
    private function write(OutputInterface $output, int $line, array $result): string
    {
        $record = ['schema_version' => 1, 'line' => $line];
        try {
            $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $json = json_encode($record + $result, $flags);
        } catch (JsonException) {
            $result = ['status' => 'error', 'error' => 'diagnostic_failed'];
            $json = json_encode($record + $result, JSON_THROW_ON_ERROR);
        }
        $output->writeln($json, OutputInterface::OUTPUT_RAW);
        return $result['status'];
    }
}
