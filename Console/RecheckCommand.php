<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Recheck\Selection;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class RecheckCommand extends Command
{
    /**
     * @param Selection $selection
     * @param State $state
     */
    public function __construct(
        private readonly Selection $selection,
        private readonly State $state
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:recheck')
            ->setDescription('Review or run a bounded recheck of saved watches in a confirmed inventory incident')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Exact incident group ID')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Exact website code')
            ->addOption('signal', null, InputOption::VALUE_REQUIRED, 'Exact inventory signal code')
            ->addOption('watch-id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Member watch ID')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the versioned report as JSON')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Record one monitor observation per selected watch');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $exit = self::SUCCESS;
        try {
            $args = [
                (string)($input->getOption('group') ?? ''),
                (string)($input->getOption('website') ?? ''),
                (string)($input->getOption('signal') ?? ''),
                $input->getOption('watch-id'),
            ];
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $input->getOption('apply')
                    ? $this->selection->apply(...$args) : $this->selection->preview(...$args)['report']
            );
            if ($report['status'] === 'partial') {
                $exit = self::FAILURE;
            }
        } catch (InputException $exception) {
            $exit = self::INVALID;
            $report = ['schema_version' => 1, 'error' => $exception->getMessage()];
        } catch (LocalizedException $exception) {
            $exit = self::FAILURE;
            $report = ['schema_version' => 1, 'error' => $exception->getMessage()];
        } catch (Throwable) {
            $exit = self::FAILURE;
            $report = ['schema_version' => 1, 'error' => (string)__('The incident recheck could not be completed.')];
        }

        if ($input->getOption('json')) {
            $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $output->writeln(json_encode($report, $flags), OutputInterface::OUTPUT_RAW);
            return $exit;
        }
        $lines = $this->lines($report);
        $output->writeln(preg_replace('/[\x00-\x1F\x7F]/', ' ', $lines), OutputInterface::OUTPUT_RAW);
        return $exit;
    }

    /**
     * Present the review, selection instructions or individual execution outcomes.
     *
     * @param array $report
     * @return list<string>
     */
    private function lines(array $report): array
    {
        if (isset($report['error'])) {
            return [$report['error']];
        }

        $lines = [sprintf(
            'Incident %s | %d selected of %d current member watches',
            $report['group_id'],
            count($report['watch_ids']),
            count($report['member_watch_ids'])
        )];
        if ($report['status'] === 'selection_required') {
            $lines[] = sprintf('Select up to %d watches with repeated --watch-id=ID options.', $report['limit']);
            $lines[] = 'Member watch IDs: ' . implode(', ', $report['member_watch_ids']);
            return $lines;
        }
        if ($report['status'] === 'preview') {
            $lines[] = 'Preview. Use --apply to record checks for the current selection.';
        }
        $outcomes = array_column($report['results'] ?? [], null, 'watch_id');
        foreach ($report['requests'] as $request) {
            $outcome = $outcomes[$request['watch_id']] ?? null;
            $status = $request['state'];
            if ($outcome !== null) {
                $status = sprintf(
                    '%s | %s → %s',
                    $outcome['status'],
                    $outcome['before_state'],
                    $outcome['after_state'] ?? 'unavailable'
                );
            }
            $lines[] = sprintf(
                '#%d | SKU %s | Website %s | Store %s | Customer group %s | Quantity %s | %s',
                $request['watch_id'],
                $request['sku'],
                $request['website'],
                $request['store'] === '' ? 'default' : $request['store'],
                $request['customer_group_id'] ?? 'default',
                $request['requested_qty'],
                $status
            );
        }
        return $lines;
    }
}
