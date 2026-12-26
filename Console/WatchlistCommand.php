<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Import;
use KramKit\MsiInventoryDiagnostics\Model\Watchlist\Labels;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class WatchlistCommand extends Command
{
    /**
     * @param State $state
     * @param Import $import
     * @param Labels $labels
     */
    public function __construct(
        private readonly State $state,
        private readonly Import $import,
        private readonly Labels $labels
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:watchlist')
            ->setDescription('Preview a CSV watch list from stdin or explicitly apply an atomic import.')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Save valid new watches and their first observations')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one versioned JSON report');
    }

    /**
     * Run under the same Magento area as the Admin import.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool)$input->getOption('apply');
        try {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() ?? STDIN : STDIN;
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $this->import->execute($stream, $apply)
            );
        } catch (Throwable) {
            $report = [
                'schema_version' => 1,
                'mode' => $apply ? 'apply' : 'preview',
                'status' => 'error',
                'error' => 'import_failed',
                'counts' => array_fill_keys(Import::ROW_STATUSES, 0),
                'rows' => [],
            ];
        }
        if ($input->getOption('json')) {
            $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $output->writeln(json_encode($report, $flags), OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($output, $report);
        }

        return match ($report['status']) {
            'blocked' => Command::INVALID,
            'error' => Command::FAILURE,
            default => Command::SUCCESS,
        };
    }

    /**
     * Print line outcomes and remove terminal controls from catalog or extension text.
     *
     * @param OutputInterface $output
     * @param array $report
     * @return void
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        $lines = [(string)$this->labels->status($report['status'])];
        if ($report['error'] !== null) {
            $lines[] = (string)$this->labels->error($report['error'], Import::CLI_ROWS);
        }
        foreach ($report['rows'] as $row) {
            $detail = $row['message'] ?? (isset($row['error'])
                ? (string)$this->labels->error($row['error'], Import::CLI_ROWS) : '');
            if ($row['status'] === 'duplicate') {
                $detail = (string)__('Same watch as line %1.', $row['duplicate_of']);
            } elseif ($row['status'] === 'automatic_conflict') {
                $detail = (string)__('Catalog discovery already tracks this exact watch.');
            }
            $scope = isset($row['sku'])
                ? implode(', ', [$row['sku'], $row['website'], $row['qty'], $row['store'], $row['group']])
                : '';
            $fields = [
                (string)__('Line %1', $row['line']),
                (string)$this->labels->row($row['status']),
                $scope,
                $detail,
            ];
            $lines[] = implode(' | ', array_filter($fields, static fn (string $value): bool => $value !== ''));
        }
        $output->writeln(
            array_map(
                static fn (string $line): string => (string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $line),
                $lines
            ),
            OutputInterface::OUTPUT_RAW
        );
    }
}
