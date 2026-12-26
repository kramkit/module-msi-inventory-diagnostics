<?php

declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Console;

use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Workload;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorCommand extends Command
{
    private const OPTIONS = [
        'list' => ['page', 'filter', 'id', 'require-schedule'],
        'watch' => ['sku', 'website', 'qty', 'store', 'group'],
        'remove' => ['id'],
        'ack' => ['id'],
        'recheck' => ['id'],
        'run' => [],
        'pause' => [],
        'resume' => [],
        'catalog' => ['website', 'disable-catalog', 'catalog-limit'],
        'workload' => ['profile'],
    ];

    /**
     * @param State $state
     * @param Monitor $monitor
     */
    public function __construct(
        private readonly State $state,
        private readonly Monitor $monitor
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:msi:monitor')
            ->setDescription('Inspect and manage the MSI inventory monitor.')
            ->addArgument('action', InputArgument::OPTIONAL, implode(', ', array_keys(self::OPTIONS)), 'list')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Product SKU to watch')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Website code for watch or catalog')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Optional active store view for this watch')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Customer group ID for this watch (0 for guests)')
            ->addOption('qty', null, InputOption::VALUE_REQUIRED, 'Requested quantity for watch (default: 1)')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Entry ID for list, remove, ack, or recheck')
            ->addOption('disable-catalog', null, InputOption::VALUE_NONE, 'Stop discovering catalog entries')
            ->addOption('catalog-limit', null, InputOption::VALUE_REQUIRED, 'Products per discovery batch (1 to 500)')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Batch workload: quiet, balanced, or extended')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'Page number for list (default: 1)')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED, 'Exact monitor entry state for list')
            ->addOption('max-age', null, InputOption::VALUE_REQUIRED, 'Maximum age of a check in minutes (1 to 43200)')
            ->addOption('require-schedule', null, InputOption::VALUE_NONE, 'Exit 3 unless scheduled checks are healthy')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the versioned monitor report as JSON')
            ->addOption(
                'strict',
                null,
                InputOption::VALUE_NONE,
                'Exit with code 3 for alerts, unreadable rows in this run or view, or age gaps'
            );
    }

    /**
     * Apply the requested action and report the current monitor status.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = $input->getOption('json');
        $message = null;
        try {
            $action = (string)$input->getArgument('action');
            $this->validateOptions($input, $action);
            $page = filter_var($input->getOption('page') ?? '1', FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($page === false) {
                throw new InputException(__('Enter a positive page number.'));
            }
            $ageOption = $input->getOption('max-age');
            $maxAge = filter_var($ageOption ?? Monitor::DEFAULT_MAX_AGE_MINUTES, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => Monitor::MAX_AGE_MINUTES],
            ]);
            if ($maxAge === false) {
                throw new InputException(__(
                    'Enter a whole number from 1 to %1 for --max-age.',
                    Monitor::MAX_AGE_MINUTES
                ));
            }
            $id = $action === 'list' ? $input->getOption('id') : null;
            if ($id !== null && (!preg_match('/\A[1-9][0-9]{0,9}\z/', $id) || (int)$id > 4294967295
                || $input->getOption('filter') !== null || $input->getOption('page') !== null
            )) {
                throw new InputException(__('Choose one positive watch ID without a page or state filter.'));
            }
            $filter = (string)($input->getOption('filter') ?? '');
            if ($action !== 'list') {
                $params = $this->changeParameters($input, $action);
                $result = $this->state->emulateAreaCode(
                    Area::AREA_ADMINHTML,
                    fn (): array => $this->monitor->change($action, $params)
                );
                $message = (string)$result['message'];
            }
            $view = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn (): array => $id === null
                    ? $this->monitor->view($filter, $page, $maxAge)
                    : $this->monitor->focus((int)$id, $maxAge)
            );
            if ($id !== null && !$view['items']) {
                throw new InputException(__('The selected watch no longer exists.'));
            }
            $data = ['schema_version' => 1] + $view;
            if ($message !== null) {
                $data['message'] = $message;
            }
            if ($action === 'run') {
                $data['batch'] = array_intersect_key($result, array_flip([
                    'checked', 'discovered', 'history_skipped', 'history_watch_id',
                ]));
            }
            $this->write($output, $json, $data, $json ? '' : $this->render($view, $message));

            $freshness = $view['freshness'];
            $coverageGap = $ageOption !== null && ($freshness['stale'] > 0 || $freshness['never_checked'] > 0);
            $scheduleGap = $input->getOption('require-schedule') && $view['schedule']['status'] !== 'ok';
            $unreadable = !empty($data['batch']['history_skipped'])
                || in_array(true, array_column($view['items'], 'history_unavailable'), true);
            $alert = $input->getOption('strict') && ($view['open'] > 0 || $coverageGap || $unreadable);
            return $alert || $scheduleGap ? 3 : Command::SUCCESS;
        } catch (InputException $exception) {
            $this->writeError($output, $json, $exception->getMessage(), $message);
            return Command::INVALID;
        } catch (LocalizedException $exception) {
            $this->writeError($output, $json, $exception->getMessage(), $message);
            return Command::FAILURE;
        } catch (Throwable) {
            $this->writeError(
                $output,
                $json,
                'The monitor operation failed. Verify the Magento configuration.',
                $message
            );
            return Command::FAILURE;
        }
    }

    /**
     * Reject flags for other actions before any monitor state is read or changed.
     *
     * @param InputInterface $input
     * @param string $action
     * @throws InputException
     */
    private function validateOptions(InputInterface $input, string $action): void
    {
        if (!isset(self::OPTIONS[$action])) {
            throw new InputException(__('Unknown monitor action "%1".', $action));
        }
        foreach (array_unique(array_merge(...array_values(self::OPTIONS))) as $option) {
            $value = $input->getOption($option);
            if ($value !== null && $value !== false && !in_array($option, self::OPTIONS[$action], true)) {
                throw new InputException(__('The --%1 option does not apply to %2.', $option, $action));
            }
        }
    }

    /**
     * Keep the service input limited to the fields for this action.
     *
     * @param InputInterface $input
     * @param string $action
     * @return array<string, string>
     */
    private function changeParameters(InputInterface $input, string $action): array
    {
        return match ($action) {
            'watch' => [
                'sku' => $this->requiredOption($input, 'sku'),
                'website' => $this->requiredOption($input, 'website'),
                'qty' => (string)($input->getOption('qty') ?? '1'),
            ] + array_filter([
                'store' => $input->getOption('store'),
                'group' => $input->getOption('group'),
            ], static fn ($value) => $value !== null),
            'workload' => ['profile' => $this->workloadProfile($input)],
            'remove', 'ack', 'recheck' => ['id' => $this->requiredOption($input, 'id')],
            'catalog' => ['website' => $this->catalogWebsite($input)] + ($input->getOption('catalog-limit') === null
                ? [] : ['catalog_limit' => $this->requiredOption($input, 'catalog-limit')]),
            default => [],
        };
    }

    /**
     * Validate the workload before saving settings; selecting a profile never runs a batch.
     *
     * @param InputInterface $input
     * @return string
     * @throws InputException
     */
    private function workloadProfile(InputInterface $input): string
    {
        $profile = $this->requiredOption($input, 'profile');
        if (!isset(Workload::PROFILES[$profile])) {
            throw new InputException(__('Choose quiet, balanced, or extended for --profile.'));
        }
        return $profile;
    }

    /**
     * Require the dedicated flag to disable catalog discovery.
     *
     * @param InputInterface $input
     * @return string
     * @throws InputException
     */
    private function catalogWebsite(InputInterface $input): string
    {
        if ($input->getOption('disable-catalog') && $input->getOption('catalog-limit') !== null) {
            throw new InputException(__('Choose a website to set the catalog batch size.'));
        }
        if (!$input->getOption('disable-catalog')) {
            return $this->requiredOption($input, 'website');
        }
        if ($input->getOption('website') !== null) {
            throw new InputException(__('Choose either --website or --disable-catalog.'));
        }

        return '';
    }

    /**
     * Return an explicitly supplied option with blank values excluded.
     *
     * @param InputInterface $input
     * @param string $name
     * @return string
     * @throws InputException
     */
    private function requiredOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        if (!is_string($value) || trim($value) === '') {
            throw new InputException(__('Enter a value for --%1.', $name));
        }

        return $value;
    }

    /**
     * Display watch state and recent evidence as plain text.
     *
     * @param array $view
     * @param string|null $message
     * @return string
     */
    private function render(array $view, ?string $message): string
    {
        $lines = $message === null ? [] : [$message, ''];
        $lines[] = sprintf(
            'Monitoring %s | Catalog website %s | Catalog cursor %d | Configured catalog limit %d',
            $view['enabled'] ? 'enabled' : 'paused',
            $view['catalog'] === '' ? 'disabled' : $view['catalog'],
            $view['cursor'],
            $view['catalog_limit'] ?? 10
        );
        $lines[] = sprintf(
            'Tracked %d | Unacknowledged alerts %d | Cycles %d | Last manual or scheduled batch (UTC) %s',
            $view['tracked'],
            $view['open'],
            $view['cycles'],
            $view['last_run'] ?? 'unknown'
        );
        $profile = $view['profile'] ?? Workload::DEFAULT_PROFILE;
        $caps = Workload::PROFILES[$profile] ?? Workload::PROFILES[Workload::DEFAULT_PROFILE];
        $lines[] = sprintf(
            'Workload %s | Batch budget %d s, up to %d watch checks and %d catalog products',
            $profile,
            $caps['seconds'],
            $caps['watches'],
            min($caps['products'], $view['catalog_limit'] ?? 10)
        );
        $lines[] = 'Caps apply to manual and scheduled batches. Time is checked between items. '
            . 'One slow item may exceed the budget. Three consecutive failed probes stop the batch. '
            . 'Scheduled work also stops after three consecutive items taking at least 100 ms each.';
        if (!empty($view['capacity']['minimum_passes'])) {
            $capacity = $view['capacity'];
            $lines[] = sprintf(
                'Best scheduled rotation: %d passes at %d-minute intervals, %d minutes per full rotation.',
                $capacity['minimum_passes'],
                $capacity['interval_minutes'],
                $capacity['minimum_rotation_minutes']
            );
            if (!$capacity['within_age_limit']) {
                $lines[] = 'The watch cap cannot meet this age target. Reduce the list or review the target.';
            }
        }
        $scheduled = $view['last_scheduled'] ?? null;
        $lines[] = $scheduled === null ? 'Last scheduled activity: no scheduled batch recorded.' : sprintf(
            'Last scheduled activity (UTC) %s | Profile %s | %d ms | Checked %d | Discovered %d | Failed %d | Stop %s',
            $scheduled['at'],
            $scheduled['profile'],
            $scheduled['elapsed_ms'],
            $scheduled['checked'],
            $scheduled['discovered'],
            $scheduled['failed'],
            $scheduled['stop']
        );
        if (!empty($scheduled['history_skipped'])) {
            $lines[] = sprintf(
                'Skipped %d watches with unreadable history. Review watch #%d.',
                $scheduled['history_skipped'],
                $scheduled['history_watch_id']
            );
        }
        if ($scheduled !== null) {
            $lines[] = match ($scheduled['stop']) {
                'time_limit', 'item_limit' => 'Remaining work is deferred. Continue with the next scheduled or manual '
                    . 'batch, or choose a larger workload profile.',
                'paused' => 'Enable scheduled checks to resume automatic work.',
                'probe_failures' => 'Check Magento logs and probe configuration before retrying.',
                'host_busy' => 'The next scheduled pass will retry. Review load on the cron host.',
                'load_unavailable' => 'Check inventory load settings and PHP load average support on the cron host.',
                'slow_checks' => 'Check database load and watch age. The next scheduled batch will retry.',
                'completed' => 'The scheduled batch completed within its workload caps.',
                default => 'No scheduled completion details are available.',
            };
        }
        if (isset($view['schedule'])) {
            $schedule = $view['schedule'];
            $lines[] = 'Schedule ' . $schedule['status'] . ' | ' . $schedule['cron']['evidence'];
            $lines[] = $schedule['action'];
        }
        $freshness = $view['freshness'];
        $lines[] = sprintf(
            'All tracked entries | Fresh (within %d minutes) %d | Stale %d | Never checked %d',
            $freshness['max_age_minutes'],
            $freshness['fresh'],
            $freshness['stale'],
            $freshness['never_checked']
        );
        $lines[] = sprintf(
            'Oldest check (UTC) %s',
            $freshness['oldest_checked_at'] === null
                ? 'unavailable'
                : sprintf('%s (%d seconds ago)', $freshness['oldest_checked_at'], $freshness['oldest_age_seconds'])
        );
        $lines[] = sprintf('Page %d of %d | %d matching entries', $view['page'], $view['pages'], $view['total']);

        foreach ($view['items'] as $item) {
            $lines[] = '';
            $lines[] = sprintf(
                '#%d [%s] %s | Website %s | Quantity %s | %s',
                $item['id'],
                strtoupper($item['state']),
                $item['sku'],
                $item['website'],
                $item['qty'],
                $item['auto'] ? 'Catalog' : 'Manual'
            );
            if (($item['store'] ?? '') !== '' || isset($item['customer_group_id'])) {
                $lines[] = sprintf(
                    '  Store %s | Group %s',
                    $item['store'] !== '' ? $item['store'] : 'website default',
                    $item['customer_group_id'] ?? 'default'
                );
            }
            $lines[] = sprintf(
                '  Checked (UTC) %s | Alert opened (UTC) %s | Freshness %s',
                $item['checked_at'] ?? '-',
                $item['opened_at'] ?? '-',
                str_replace('_', ' ', $item['freshness'])
            );
            if (!empty($item['history_unavailable'])) {
                $lines[] = '  Unreadable history. Restore a backup or remove and recreate this watch.';
            }
            if ($item['timeline'] ?? []) {
                $lines[] = '  Recent states ' . implode(' → ', array_column($item['timeline'], 'state'));
            }
            if ($item['last'] !== null) {
                $last = $item['last'];
                $lines[] = sprintf('  Result %s | Findings %s', $last['status'], implode(', ', $last['codes']) ?: '-');
                $lines[] = sprintf(
                    '  Stock %s | Salable %s | Net reservations %s | Linked sources %s',
                    $last['stock_qty'] ?? '-',
                    $last['salable_qty'] ?? '-',
                    $last['reservation_qty'] ?? '-',
                    $last['source_qty'] ?? '-'
                );
            }
            if (isset($item['source_history'])) {
                $history = $item['source_history'];
                $lines[] = sprintf(
                    '  Source history %s | Sample (UTC) %s',
                    $history['status'],
                    $history['sampled_at'] ?? '-'
                );
                foreach (array_reverse($history['changes']) as $event) {
                    $lines[] = sprintf(
                        '    %s UTC | Stock #%d | Source %s | %s',
                        $event['at'],
                        $event['stock_id'],
                        $event['source_code'],
                        implode(', ', array_map(fn (string $field): string => sprintf(
                            '%s %s -> %s',
                            $field,
                            $this->formatValue($event['before'][$field]),
                            $this->formatValue($event['after'][$field])
                        ), $event['fields']))
                    );
                }
            }
            foreach ($item['changes'] as $change) {
                $lines[] = sprintf(
                    '  %s %s -> %s',
                    $change['field'],
                    $this->formatValue($change['from']),
                    $this->formatValue($change['to'])
                );
            }
        }

        return implode(PHP_EOL, array_map($this->stripTerminalControls(...), $lines));
    }

    /**
     * Render available scalar evidence, with a dash for missing observations.
     *
     * @param mixed $value
     * @return string
     */
    private function formatValue(mixed $value): string
    {
        return match ($value) {
            null => '-',
            true => 'yes',
            false => 'no',
            default => (string)$value,
        };
    }

    /**
     * Preserve a completed write's confirmation if the following read fails.
     *
     * @param OutputInterface $output
     * @param bool $json
     * @param string $error
     * @param string|null $message
     */
    private function writeError(OutputInterface $output, bool $json, string $error, ?string $message): void
    {
        $data = ['schema_version' => 1, 'error' => $error];
        $text = $this->stripTerminalControls($error);
        if ($message !== null) {
            $data['message'] = $message;
            $text = $this->stripTerminalControls($message) . PHP_EOL . $text;
        }
        $this->write($output, $json, $data, $text);
    }

    /**
     * Print the selected format without Symfony style tags.
     *
     * @param OutputInterface $output
     * @param bool $json
     * @param array $data
     * @param string $text
     */
    private function write(OutputInterface $output, bool $json, array $data, string $text): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $output->writeln($json ? json_encode($data, $flags) : $text, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Keep catalog and exception text from emitting terminal control characters.
     *
     * @param string $line
     * @return string
     */
    private function stripTerminalControls(string $line): string
    {
        return (string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $line);
    }
}
