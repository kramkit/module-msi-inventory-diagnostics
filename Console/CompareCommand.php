<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Comparison\Baseline;
use KramKit\MsiInventoryDiagnostics\Model\Comparison\Compare;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CompareCommand extends Command
{
    /**
     * @param State $state
     * @param Compare $compare
     */
    public function __construct(private readonly State $state, private readonly Compare $compare)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:compare')
            ->setDescription('Capture inventory requests from CSV or replay a JSON snapshot from standard input.')
            ->addOption('capture', null, InputOption::VALUE_NONE, 'Return a portable JSON snapshot from batch CSV')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit 3 for a worse decision')
            ->addOption('fail-on-change', null, InputOption::VALUE_NONE, 'Exit 3 for any observed change')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Return the full comparison as JSON');
    }

    /**
     * Keep script exit status separate from the complete diagnostic report.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $capture = $input->getOption('capture');
        $asJson = $capture || $input->getOption('json');
        try {
            if ($capture && ($input->getOption('strict') || $input->getOption('fail-on-change'))) {
                throw new InputException(__('Apply comparison policies when replaying the saved snapshot.'));
            }
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() ?? STDIN : STDIN;
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $content = stream_get_contents($stream, Baseline::BYTES + 1);
            if ($content === false) {
                throw new \RuntimeException('Standard input read failed.');
            }
            $report = $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn () => $capture
                ? $this->compare->capture($content, Baseline::CLI_ROWS)
                : $this->compare->execute($content, Baseline::CLI_ROWS));
            if ($capture) {
                $output->writeln($report, OutputInterface::OUTPUT_RAW);
                return Command::SUCCESS;
            }
            $output->writeln($asJson ? $this->json($report) : $this->text($report), OutputInterface::OUTPUT_RAW);
            $counts = $report['totals'];
            return match (true) {
                $counts['incomplete'] > 0 => Command::FAILURE,
                $input->getOption('strict') && $counts['regressed'] > 0 => 3,
                $input->getOption('fail-on-change') && $counts['unchanged'] !== count($report['items']) => 3,
                default => Command::SUCCESS,
            };
        } catch (\Throwable $exception) {
            $invalid = $exception instanceof InputException;
            $message = $invalid ? $exception->getMessage() : (string)__('Inventory comparison failed.');
            $output->writeln($asJson ? $this->json([
                'schema_version' => Baseline::VERSION,
                'error' => $invalid ? 'invalid_input' : 'comparison_failed',
                'message' => $message,
            ]) : $message, OutputInterface::OUTPUT_RAW);
            return $invalid ? Command::INVALID : Command::FAILURE;
        }
    }

    /**
     * Print only changed or incomplete requests and a count across the entire snapshot.
     *
     * @param array $report
     */
    private function text(array $report): string
    {
        $lines = ['Snapshot ' . $report['captured_at'] . ' | Checked ' . $report['checked_at']];
        foreach ($report['items'] as $item) {
            if ($item['verdict'] === 'unchanged') {
                continue;
            }
            $lines[] = sprintf(
                '%s | %s × %s | %s | store %s | group %s | %s → %s',
                $item['verdict'],
                $item['qty'],
                $this->json($item['sku']),
                $this->json($item['website']),
                $item['store'] === '' ? 'default' : $this->json($item['store']),
                $item['group'] === '' ? 'default' : $item['group'],
                $item['before'],
                $item['after'] ?? 'unavailable'
            );
            if ($item['error']) {
                $lines[] = '  ' . $item['error'];
            }
            foreach ($item['changes'] as $change) {
                $source = $change['source'] === null ? '' : 'source ' . $this->json($change['source']) . ' ';
                $lines[] = '  ' . $source . $change['field'] . ' ' . $this->json($change['before'])
                    . ' → ' . $this->json($change['after']);
            }
        }
        $counts = [];
        foreach ($report['totals'] as $key => $count) {
            $counts[] = $key . ' ' . $count;
        }
        $lines[] = implode(' | ', $counts);
        return implode("\n", $lines);
    }

    /**
     * Keep Unicode and escape control characters in terminal output.
     *
     * @param mixed $value
     */
    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
