<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\DiagnoseFactory;
use KramKit\MsiInventoryDiagnostics\Model\Support\Evidence;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DiagnoseCommand extends Command
{
    /**
     * @param State $state
     * @param DiagnoseFactory $diagnoses
     * @param TextReport $textReport
     * @param Evidence $evidence
     */
    public function __construct(
        private readonly State $state,
        private readonly DiagnoseFactory $diagnoses,
        private readonly TextReport $textReport,
        private readonly Evidence $evidence
    ) {
        parent::__construct();
    }

    /**
     * Declare the single-SKU investigation and output options.
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:diagnose')
            ->setDescription('Explain Magento inventory availability for a SKU without changing stock.')
            ->addArgument('sku', InputArgument::REQUIRED, 'Product SKU')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Website code (default: compare all)', '')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Exact active store view code', '')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Customer group ID for minimum quantity', '')
            ->addOption('qty', null, InputOption::VALUE_REQUIRED, 'Quantity to request', '1')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the versioned report as JSON')
            ->addOption('redacted', null, InputOption::VALUE_NONE, 'Print redacted support evidence as JSON')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 3 if any website does not pass');
    }

    /**
     * Return the requested presentation and optionally fail on any non-passing website.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $redacted = $input->getOption('redacted');
        $json = $redacted || $input->getOption('json');
        try {
            $report = $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn () => $this->diagnoses->create()->execute(
                $input->getArgument('sku'),
                $input->getOption('website'),
                $input->getOption('qty'),
                $input->getOption('store'),
                $input->getOption('group')
            ));
            if ($redacted) {
                $report = $this->evidence->export($report);
            }
            $body = $json
                ? json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                : $this->textReport->render($report);
            $exit = $input->getOption('strict') && array_diff(array_column($report['websites'], 'status'), ['pass'])
                ? 3 : Command::SUCCESS;
        } catch (\Throwable $e) {
            $invalid = $e instanceof InputException;
            if ($redacted) {
                $body = json_encode([
                    'schema_version' => Evidence::SCHEMA_VERSION,
                    'error' => $invalid ? 'invalid_diagnostic_input' : 'diagnostic_failed',
                ], JSON_THROW_ON_ERROR);
            } else {
                $message = $invalid
                    ? $e->getMessage()
                    : 'Inventory check failed. Verify the Magento MSI configuration.';
                $body = $json ? json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE) : $message;
            }
            $exit = $invalid ? Command::INVALID : Command::FAILURE;
        }
        $output->writeln($body, OutputInterface::OUTPUT_RAW);
        return $exit;
    }
}
