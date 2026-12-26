<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\SourceChanges\Report;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class SourceChangesCommand extends Command
{
    /**
     * @param Report $reader
     */
    public function __construct(private readonly Report $reader)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:source-changes')
            ->setDescription('Find saved source changes without running live inventory checks')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Exact source code', '')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Exact website code', '')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Exact product SKU', '')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Look back 1, 7 or 30 days', '7')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'Page of 25 observations', '1')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print a versioned report as JSON')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 3 for matching observations');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool)$input->getOption('json');
        try {
            $report = $this->reader->view(array_intersect_key(
                $input->getOptions(),
                array_flip(['source', 'website', 'sku', 'days', 'page'])
            ));
            $this->write($output, $json, $report);

            return $input->getOption('strict') && $report['summary']['observations'] ? 3 : self::SUCCESS;
        } catch (InputException $exception) {
            $this->write($output, $json, ['schema_version' => 1, 'error' => $exception->getMessage()]);
            return self::INVALID;
        } catch (LocalizedException $exception) {
            $this->write($output, $json, ['schema_version' => 1, 'error' => $exception->getMessage()]);
            return self::FAILURE;
        } catch (Throwable) {
            $this->write($output, $json, [
                'schema_version' => 1,
                'error' => (string)__('The source history could not be loaded. Verify the Magento configuration.'),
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

        if (isset($data['error'])) {
            $output->writeln($this->plain($data['error']), OutputInterface::OUTPUT_RAW);
            return;
        }
        $summary = $data['summary'];
        $coverage = $data['coverage'];
        $lines = [
            sprintf(
                'Source changes | %s to %s UTC | Page %d/%d',
                $data['from'],
                $data['generated_at'],
                $data['page'],
                $data['pages']
            ),
            sprintf(
                'Observations %d | Watches %d | SKUs %d | Sources %d',
                $summary['observations'],
                $summary['watches'],
                $summary['skus'],
                $summary['sources']
            ),
            sprintf(
                'SKU and website coverage | Tracking %d | Baseline %d | Limited %d | Unavailable %d | Stale %d',
                $coverage['tracking'],
                $coverage['baseline'],
                $coverage['limited'],
                $coverage['unavailable'],
                $coverage['stale']
            ),
        ];
        foreach ($data['changes'] as $event) {
            $parts = [];
            foreach ($event['fields'] as $key) {
                $parts[] = $key . ' ' . json_encode($event['before'][$key]) . ' -> '
                    . json_encode($event['after'][$key]);
            }
            $lines[] = sprintf(
                '%s UTC | #%d %s | Website %s | Stock #%d | Source %s | Linked %s | %s',
                $event['at'],
                $event['watch_id'],
                $event['sku'],
                $event['website'],
                $event['stock_id'],
                $event['source_code'],
                $event['after']['linked'] ? 'yes' : 'no',
                implode(', ', $parts)
            );
        }
        $output->writeln(array_map($this->plain(...), $lines), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Keep user-controlled values on a single terminal line.
     *
     * @param string $text
     */
    private function plain(string $text): string
    {
        return preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', ' ', $text) ?? '';
    }
}
