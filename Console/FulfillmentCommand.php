<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\CheckFactory;
use KramKit\MsiInventoryDiagnostics\Model\Fulfillment\CsvInput;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class FulfillmentCommand extends Command
{
    /**
     * @param State $state
     * @param CheckFactory $checks
     */
    public function __construct(private readonly State $state, private readonly CheckFactory $checks)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:fulfillment')
            ->setDescription('Check physical coverage and sales decisions for a CSV basket on one website.')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required storefront website code')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Optional active store view code', '')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Optional customer group ID', '')
            ->addOption(
                'exclude-source',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Rehearse an outage for one linked source'
            )
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit 3 for failed sales or missing allocations')
            ->addOption('require-single-source', null, InputOption::VALUE_NONE, 'Require a one-source allocation')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object');
    }

    /**
     * Read a bounded basket from stdin and run with the same area as the Admin report.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = $input->getOption('json');
        try {
            $website = (string)$input->getOption('website');
            if ($website === '') {
                throw new InputException(__('Select a storefront website with --website.'));
            }
            $exclusions = (array)$input->getOption('exclude-source');
            $excluded = $exclusions[0] ?? null;
            if ($exclusions !== [] && (count($exclusions) !== 1 || !is_string($excluded) || $excluded === '')) {
                throw new InputException(__('Specify --exclude-source once with one source code.'));
            }
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() ?? STDIN : STDIN;
            // Read the existing stdin resource within the same size bound as the Admin form.
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $csv = stream_get_contents($stream, CsvInput::MAX_BYTES + 1);
            if ($csv === false) {
                throw new \RuntimeException('Unable to read fulfillment input.');
            }
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $this->checks->create()->execute(
                    $csv,
                    $website,
                    (string)$input->getOption('store'),
                    (string)$input->getOption('group'),
                    $excluded
                )
            );
            if ($json) {
                $this->writeJson($output, $report);
            } else {
                $this->writeText($output, $report);
            }
            return $this->passesPolicy($input, $report) ? Command::SUCCESS : 3;
        } catch (InputException $exception) {
            $this->writeError($output, $json, 'invalid', $exception->getMessage());
            return Command::INVALID;
        } catch (Throwable) {
            $this->writeError($output, $json, 'error', (string)__('The fulfillment check could not be completed.'));
            return Command::FAILURE;
        }
    }

    /**
     * Apply the requested allocation policy to the live check and any outage rehearsal.
     *
     * @param InputInterface $input
     * @param array $report
     */
    private function passesPolicy(InputInterface $input, array $report): bool
    {
        $strict = $input->getOption('strict');
        $singleSource = $input->getOption('require-single-source');
        if ($strict && $report['sales_status'] !== 'accepted') {
            return false;
        }
        $snapshots = isset($report['outage']) ? [$report, $report['outage']] : [$report];
        foreach ($snapshots as $snapshot) {
            $allocation = $snapshot['allocation'];
            if ($singleSource && ($allocation['source_count'] ?? 0) !== 1) {
                return false;
            }
            if ($strict && $snapshot['physical']['status'] !== 'no_physical_lines' && $allocation === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Print a concise human-readable snapshot.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        $physical = $report['physical'];
        $output->writeln(
            (string)__(
                'Website %1 | Physical coverage %2 | Magento sales %3',
                $report['website'],
                $physical['status'],
                $report['sales_status']
            ),
            OutputInterface::OUTPUT_RAW
        );
        if ($physical['common_sources']) {
            $output->writeln(
                (string)__('Common sources %1', implode(', ', $physical['common_sources'])),
                OutputInterface::OUTPUT_RAW
            );
        }
        foreach ($report['lines'] as $line) {
            $output->writeln(
                (string)__('%1 × %2 | %3 | Magento sales %4', $line['requested_qty'], $line['sku'], $line['issue']
                    ?? $line['physical']['status'], $line['sales']['status']),
                OutputInterface::OUTPUT_RAW
            );
        }
        $this->writeAllocation($output, $report['allocation']);
        if (isset($report['outage'])) {
            $this->writeOutage($output, $report['outage']);
        }
    }

    /**
     * Print the hypothetical physical results separately from the observed Magento sales decisions.
     *
     * @param OutputInterface $output
     * @param array $outage
     */
    private function writeOutage(OutputInterface $output, array $outage): void
    {
        $output->writeln(
            (string)__(
                'Outage rehearsal with %1 offline | Physical coverage %2',
                $outage['excluded_source'],
                $outage['physical']['status']
            ),
            OutputInterface::OUTPUT_RAW
        );
        $output->writeln(
            (string)__('Magento sales checks reflect live conditions only.'),
            OutputInterface::OUTPUT_RAW
        );
        if ($outage['physical']['common_sources']) {
            $output->writeln(
                (string)__('Remaining common sources %1', implode(', ', $outage['physical']['common_sources'])),
                OutputInterface::OUTPUT_RAW
            );
        }
        if ($outage['lost_common_sources']) {
            $output->writeln(
                (string)__('Lost common sources %1', implode(', ', $outage['lost_common_sources'])),
                OutputInterface::OUTPUT_RAW
            );
        }
        foreach ($outage['short_lines'] as $line) {
            $output->writeln(
                (string)__('%1 | Short by %2', $line['sku'], $line['shortage_qty']),
                OutputInterface::OUTPUT_RAW
            );
        }
        $this->writeAllocation($output, $outage['allocation']);
    }

    /**
     * Print the illustrative allocation for one physical snapshot.
     *
     * @param OutputInterface $output
     * @param array|null $allocation
     */
    private function writeAllocation(OutputInterface $output, ?array $allocation): void
    {
        if ($allocation === null) {
            $output->writeln((string)__('No physical allocation suggested.'), OutputInterface::OUTPUT_RAW);
            return;
        }
        $summary = match ($allocation['method']) {
            'single_source' => __('One source covers every physical line.'),
            'minimum_sources' => __('Minimum source count %1.', $allocation['source_count']),
            default => __(
                'Estimated allocation across %1 sources. Smaller combinations may exist.',
                $allocation['source_count']
            ),
        };
        $output->writeln((string)__('Illustrative only. %1', $summary), OutputInterface::OUTPUT_RAW);
        foreach ($allocation['lines'] as $line) {
            foreach ($line['assignments'] as $assignment) {
                $output->writeln(
                    (string)__('%1 × %2 from %3', $assignment['qty'], $line['sku'], $assignment['source']),
                    OutputInterface::OUTPUT_RAW
                );
            }
        }
    }

    /**
     * Keep error output in the selected format.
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
        $output->writeln($message, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Emit one compact JSON result.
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
