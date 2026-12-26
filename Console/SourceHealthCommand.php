<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Labels;
use KramKit\MsiInventoryDiagnostics\Model\SourceHealth\Report;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class SourceHealthCommand extends Command
{
    /**
     * @param State $state
     * @param Report $report
     * @param Labels $labels
     */
    public function __construct(
        private readonly State $state,
        private readonly Report $report,
        private readonly Labels $labels
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:source-health')
            ->setDescription('Check one SKU against low-quantity notification thresholds on a website stock.')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Required product SKU')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required storefront website code')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Optional active store view code', '')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit 3 when the report needs review');
    }

    /**
     * Use the same application area as the Admin report.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = $input->getOption('json');
        try {
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $this->report->execute(
                    (string)$input->getOption('sku'),
                    (string)$input->getOption('website'),
                    (string)$input->getOption('store')
                )
            );
            if ($json) {
                $this->writeJson($output, $report);
            } else {
                $this->writeText($output, $report);
            }
            return $input->getOption('strict') && $report['status'] === 'review' ? 3 : Command::SUCCESS;
        } catch (InputException $exception) {
            $this->writeError($output, $json, 'invalid', $exception->getMessage());
            return Command::INVALID;
        } catch (Throwable) {
            $this->writeError($output, $json, 'error', (string)__('The source health check could not be completed.'));
            return Command::FAILURE;
        }
    }

    /**
     * Keep raw values literal and show threshold provenance alongside quantities.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        $output->writeln(
            (string)__(
                'SKU %1 | Website %2 | Store %3 | Stock %4',
                $this->plain($report['sku']),
                $this->plain($report['website']),
                $this->plain($report['store']),
                $report['stock_id'] ?? __('Unavailable')
            ),
            OutputInterface::OUTPUT_RAW
        );
        $summary = $report['summary'];
        $output->writeln(
            (string)__(
                '%1 | %2 linked sources inspected | %3 evaluated | %4 below threshold',
                $this->labels->result($report['status']),
                $summary['sources'],
                $summary['evaluated'],
                $summary['below_threshold']
            ),
            OutputInterface::OUTPUT_RAW
        );
        $issues = $report['issues'];
        if (!in_array($report['applicability'], ['applicable', 'product_status_unavailable'], true)) {
            array_unshift($issues, $report['applicability']);
        }
        foreach ($issues as $issue) {
            $output->writeln((string)$this->labels->issue($issue), OutputInterface::OUTPUT_RAW);
        }
        foreach ($report['sources'] as $row) {
            $output->writeln(
                (string)__(
                    '%1 | %2 | On hand %3 | Threshold %4 (%5) | Shortfall %6',
                    $this->plain($row['source_code']),
                    $this->labels->source($row['status']),
                    $row['quantity'] ?? __('Unavailable'),
                    $row['threshold'] ?? __('Unavailable'),
                    $this->labels->thresholdOrigin($row['threshold_origin']),
                    $row['shortfall'] ?? '—'
                ),
                OutputInterface::OUTPUT_RAW
            );
        }
    }

    /**
     * Report input and execution failures in the selected format.
     *
     * @param OutputInterface $output
     * @param bool $json
     * @param string $status
     * @param string $message
     */
    private function writeError(OutputInterface $output, bool $json, string $status, string $message): void
    {
        if ($json) {
            $this->writeJson($output, ['schema_version' => 1, 'status' => $status, 'error' => $message]);
            return;
        }
        $output->writeln($this->plain($message), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Keep merchant data on a single terminal line in plain text output.
     *
     * @param string $value
     */
    private function plain(string $value): string
    {
        return preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', ' ', $value) ?? '';
    }

    /**
     * Emit one versioned JSON object.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeJson(OutputInterface $output, array $report): void
    {
        $output->writeln(
            json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            OutputInterface::OUTPUT_RAW
        );
    }
}
