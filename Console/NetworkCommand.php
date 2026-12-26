<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Network\Presentation;
use KramKit\MsiInventoryDiagnostics\Model\Network\Report;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class NetworkCommand extends Command
{
    /**
     * @param Report $report
     * @param Presentation $presentation
     */
    public function __construct(
        private readonly Report $report,
        private readonly Presentation $presentation
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:network')
            ->setDescription('Review MSI website, stock, and source assignments and configuration risks.')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit 3 for critical or warning findings')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one versioned JSON object');
    }

    /**
     * Read the inventory network and apply the selected output and exit code.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->report->execute();
        if ($input->getOption('json')) {
            $output->writeln(
                json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                OutputInterface::OUTPUT_RAW
            );
        } elseif ($report['status'] !== 'complete') {
            $this->write($output, (string)$this->presentation->incomplete($report));
        } else {
            $this->writeText($output, $report);
        }

        if ($report['status'] !== 'complete') {
            return Command::FAILURE;
        }
        if ($input->getOption('strict') && ($report['summary']['critical'] > 0 || $report['summary']['warning'] > 0)) {
            return 3;
        }
        return Command::SUCCESS;
    }

    /**
     * Print topology once per website, stock, and source.
     *
     * @param OutputInterface $output
     * @param array $report
     */
    private function writeText(OutputInterface $output, array $report): void
    {
        $summary = $report['summary'];
        $this->write($output, (string)__(
            '%1 websites | %2 stocks (%3 shared, %4 orphaned) | %5 sources (%6 shared, %7 disabled, %8 unlinked)',
            $summary['websites'],
            $summary['stocks'],
            $summary['shared_stocks'],
            $summary['orphan_stocks'],
            $summary['sources'],
            $summary['shared_sources'],
            $summary['disabled_sources'],
            $summary['unlinked_sources']
        ));
        $this->write($output, (string)__(
            'Configuration findings · %1 critical, %2 warnings',
            $summary['critical'],
            $summary['warning']
        ));
        $this->write($output, (string)__('Metadata only. Check SKU availability separately.'));
        foreach ($report['websites'] as $website) {
            $stock = match ($website['stock_status']) {
                'linked' => __('#%1', $website['stock_id']),
                'missing_stock' => __('Missing stock #%1', $website['stock_id']),
                default => __('Unassigned'),
            };
            $this->write($output, (string)__(
                'Website %1 (%2) | Stock %3 | %4 active store views | Sole source %5',
                $website['code'],
                $website['name'],
                $stock,
                $website['active_store_view_count'],
                $website['sole_source_code'] ?? __('None')
            ));
        }

        foreach ($report['stocks'] as $stock) {
            $sources = [];
            foreach ($stock['source_links'] as $link) {
                $sources[] = (string)__('%1 [%2, priority %3]', $link['code'], $this->presentation->sourceState(
                    $link['state']
                ), $link['priority']);
            }
            $this->write($output, (string)__(
                'Stock #%1 (%2) | Websites %3 | %4 enabled sources | Ordered links %5',
                $stock['id'],
                $stock['name'],
                $stock['website_codes'] === [] ? __('Unassigned') : implode(', ', $stock['website_codes']),
                $stock['enabled_source_count'],
                $sources === [] ? __('None') : implode(', ', $sources)
            ));
        }

        foreach ($report['sources'] as $source) {
            $this->write($output, (string)__(
                'Source %1 (%2) | %3 | Stock IDs %4 | Websites relying on this source alone %5',
                $source['code'],
                $source['name'],
                $this->presentation->sourceState($source['enabled'] ? 'enabled' : 'disabled'),
                $source['stock_ids'] === [] ? __('Unlinked') : implode(', ', $source['stock_ids']),
                $source['sole_website_codes'] === [] ? __('None') : implode(', ', $source['sole_website_codes'])
            ));
        }

        foreach ($report['findings'] as $finding) {
            [$message, $nextStep] = $this->presentation->finding($finding);
            $this->write($output, (string)__(
                '[%1] %2 %3',
                $this->presentation->severity($finding['severity']),
                $message,
                $nextStep
            ));
        }
    }

    /**
     * Keep merchant-supplied data from introducing terminal control codes or extra lines.
     *
     * @param OutputInterface $output
     * @param string $text
     */
    private function write(OutputInterface $output, string $text): void
    {
        $output->writeln(preg_replace('/[\x00-\x1f\x7f]/', ' ', $text) ?? $text, OutputInterface::OUTPUT_RAW);
    }
}
