<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Incident\Signals;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class IncidentsCommand extends Command
{
    private const EXIT_OPEN = 3;

    /**
     * @param Report $reader
     * @param Signals $signals
     */
    public function __construct(private readonly Report $reader, private readonly Signals $signals)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:incidents')
            ->setDescription('Review grouped incidents from saved inventory monitor observations')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Exact website code')
            ->addOption('signal', null, InputOption::VALUE_REQUIRED, 'Exact inventory signal code')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the versioned incident report as JSON')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 3 for matching open alerts');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool)$input->getOption('json');
        try {
            $report = $this->reader->view(
                (string)($input->getOption('website') ?? ''),
                (string)($input->getOption('signal') ?? '')
            );
            $this->write($output, $json, $report);

            return $input->getOption('strict') && $report['summary']['states']['open'] > 0
                ? self::EXIT_OPEN : self::SUCCESS;
        } catch (InputException $exception) {
            $this->write($output, $json, ['schema_version' => 1, 'error' => $exception->getMessage()]);
            return self::INVALID;
        } catch (LocalizedException $exception) {
            $this->write($output, $json, ['schema_version' => 1, 'error' => $exception->getMessage()]);
            return self::FAILURE;
        } catch (Throwable) {
            $this->write($output, $json, [
                'schema_version' => 1,
                'error' => (string)__('The incident report could not be loaded. Verify the Magento configuration.'),
            ]);
            return self::FAILURE;
        }
    }

    /**
     * Print the selected format with terminal formatting disabled.
     *
     * @param OutputInterface $output
     * @param bool $json
     * @param array $data
     */
    private function write(OutputInterface $output, bool $json, array $data): void
    {
        if ($json) {
            $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $output->writeln(json_encode($data, $flags), OutputInterface::OUTPUT_RAW);
            return;
        }

        $text = $data['error'] ?? $this->render($data);
        $output->writeln(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $text), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Show the incident counts, timing and next check in plain text.
     *
     * @param array $data
     * @return string
     */
    private function render(array $data): string
    {
        $summary = $data['summary'];
        $states = $summary['states'];
        $freshness = $data['freshness'];
        $lines = [
            sprintf('Inventory incidents | %s UTC', $data['generated_at']),
            sprintf(
                'Groups %d | Unacknowledged %d | Acknowledged %d | Recovering %d | Verifying %d',
                $summary['groups'],
                $states['open'],
                $states['acknowledged'],
                $states['recovering'],
                $states['verifying']
            ),
            sprintf(
                'Website coverage | Fresh (%d min) %d | Stale %d | Never checked %d | Latest check failed %d',
                $freshness['max_age_minutes'],
                $freshness['fresh'],
                $freshness['stale'],
                $freshness['never_checked'],
                $freshness['failed']
            ),
        ];
        foreach ($data['groups'] as $group) {
            $scope = $group['scope'];
            $lines[] = '';
            $lines[] = sprintf(
                '%s | %s | SKUs %d | Websites %d | Requests %d',
                $group['signal'],
                $scope['type'] === 'stock'
                    ? sprintf('Stock #%d', $scope['stock_id'])
                    : sprintf('Website %s', $scope['website']),
                count($group['skus']),
                count($group['websites']),
                $group['affected_requests']
            );
            $lines[] = sprintf(
                '  Unacknowledged %d | Acknowledged %d | Recovering %d | Oldest active %s UTC | Stale %d',
                $group['states']['open'],
                $group['states']['acknowledged'],
                $group['states']['recovering'],
                $group['oldest_active_at'],
                $group['freshness']['stale']
            );
            $lines[] = '  ' . $this->signals->nextCheck($group['signal']);
        }

        return implode(PHP_EOL, $lines);
    }
}
