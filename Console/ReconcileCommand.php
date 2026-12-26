<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Compare;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Csv;
use KramKit\MsiInventoryDiagnostics\Model\Reconcile\Labels;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class ReconcileCommand extends Command
{
    /**
     * @param Compare $compare
     * @param Labels $labels
     */
    public function __construct(
        private readonly Compare $compare,
        private readonly Labels $labels
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:reconcile')
            ->setDescription('Compare a warehouse CSV feed from stdin with persisted Magento source items.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the versioned report as JSON')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 3 if any valid row needs review');
    }

    /**
     * Compare standard input with MSI and print the selected presentation.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool)$input->getOption('json');
        $error = 'input_read_failed';
        try {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() ?? STDIN : STDIN;
            // Read the existing stdin resource without accepting or opening a filesystem path.
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $csv = stream_get_contents($stream, Csv::MAX_BYTES + 1);
            if ($csv === false) {
                throw new \RuntimeException('Unable to read standard input.');
            }
            $error = 'reconciliation_failed';
            $report = $this->compare->execute($csv, Csv::CLI_ROWS);
            if ($json) {
                $output->writeln($this->encode($report), OutputInterface::OUTPUT_RAW);
            } else {
                $this->writeText($output, $report);
            }

            return match (true) {
                $report['status'] === 'invalid' => Command::INVALID,
                $report['status'] === 'differences' && $input->getOption('strict') => 3,
                default => Command::SUCCESS,
            };
        } catch (Throwable) {
            $body = $json
                ? $this->encode(['schema_version' => 1, 'status' => 'error', 'error' => $error])
                : (string)$this->labels->finding($error);
            $output->writeln($body, OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }

    /**
     * Print one row per physical line and totals in plain text.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        if ($report['error'] !== null) {
            $message = $this->labels->finding($report['error']);
            $output->writeln(
                (string)($report['error_line'] === null
                    ? $message : __('Line %1. %2', $report['error_line'], $message)),
                OutputInterface::OUTPUT_RAW
            );
            return;
        }

        foreach ($report['rows'] as $row) {
            $line = __('Line %1. %2', $row['line'], $this->labels->status($row['status']));
            if ($row['source_code'] !== null && $row['sku'] !== null) {
                $line .= ' ' . __('Source %1, SKU %2.', $this->encode($row['source_code']), $this->encode($row['sku']));
            }
            if ($row['magento_quantity'] !== null) {
                $line .= ' ' . __(
                    'Feed quantity %1. Magento quantity %2. Delta %3. Feed status %4. Magento status %5.',
                    $row['feed_quantity'],
                    $row['magento_quantity'],
                    $row['quantity_delta'],
                    $row['feed_status'],
                    $row['magento_status']
                );
            }
            foreach ($row['finding_codes'] as $finding) {
                $line .= ' ' . $this->labels->finding($finding);
            }
            $output->writeln((string)$line, OutputInterface::OUTPUT_RAW);
        }

        $totals = $report['totals'];
        $output->writeln((string)__(
            '%1 rows, %2 matched, %3 need review, %4 invalid.',
            $totals['rows'],
            $totals['matched'],
            $totals['different'],
            $totals['invalid']
        ), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Encode output with intact Unicode and escaped control characters.
     *
     * @param array|string $value
     */
    private function encode(array|string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
