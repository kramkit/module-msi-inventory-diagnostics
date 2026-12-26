<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Demand\Report;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class DemandCommand extends Command
{
    /**
     * @param Report $report
     */
    public function __construct(private readonly Report $report)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:demand')
            ->setDescription('Rank recent SKU order volume and show guest watch coverage for one website.')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Required storefront website code')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Lookback in days (1–30, default: 7)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum SKU rows (1–50, default: 20)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one versioned JSON object');
    }

    /**
     * Return aggregate demand and watch coverage, or a sanitized error.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = Command::SUCCESS;
        try {
            $report = $this->report->execute(
                $input->getOption('website'),
                $input->getOption('days'),
                $input->getOption('limit')
            );
        } catch (InputException $exception) {
            $report = $this->error($exception->getMessage());
            $code = Command::INVALID;
        } catch (Throwable) {
            $report = $this->error('Inventory demand could not be read. Verify the Magento configuration.');
            $code = Command::FAILURE;
        }

        if ($input->getOption('json')) {
            $output->writeln(
                json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                OutputInterface::OUTPUT_RAW
            );
        } elseif ($code === Command::SUCCESS) {
            $this->writeText($output, $report);
        } else {
            $output->writeln($report['error'], OutputInterface::OUTPUT_RAW);
        }
        return $code;
    }

    /**
     * Show the observed volume, scope and the exact guest watch status.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        $output->writeln((string)__(
            'Website %1 | %2 to %3 UTC | %4 SKU rows | Guest watch for quantity 1 and website default store',
            $report['website'],
            $report['from_utc'],
            $report['to_utc'],
            count($report['items'])
        ), OutputInterface::OUTPUT_RAW);
        $output->writeln(
            (string)__('Units exclude cancellations and include refunds.'),
            OutputInterface::OUTPUT_RAW
        );
        foreach ($report['items'] as $item) {
            $watch = match ($item['watch_origin']) {
                'automatic' => __('Automatic guest watch'),
                'manual' => __('Manual guest watch'),
                default => __('Guest watch missing'),
            };
            $context = match ($item['default_context_watch_origin']) {
                'automatic' => __('Automatic default-context watch exists'),
                'manual' => __('Manual default-context watch exists'),
                default => __('No default-context watch'),
            };
            $output->writeln((string)__(
                '%1 | %2 distinct orders | %3 units | Latest %4 UTC | %5 | %6',
                $item['sku'],
                $item['order_count'],
                $item['ordered_qty'],
                $item['latest_order_at_utc'],
                $watch,
                $context
            ), OutputInterface::OUTPUT_RAW);
        }
    }

    /**
     * Define the same error contract for invalid input and operational errors.
     *
     * @param string $message
     */
    private function error(string $message): array
    {
        return ['schema_version' => 1, 'status' => 'error', 'error' => $message];
    }
}
