<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Fulfillment;

use KramKit\MsiInventoryDiagnostics\Model\Diagnose;
use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Product\CatalogEvidence;
use KramKit\MsiInventoryDiagnostics\Model\Scope;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Check
{
    /**
     * @param CsvInput $csv
     * @param DiagnosticInput $input
     * @param Scope $scope
     * @param StoreManagerInterface $stores
     * @param CatalogEvidence $products
     * @param Diagnose $diagnose
     * @param Quantity $quantity
     * @param PhysicalAvailability $physical
     * @param SourceAllocation $allocation
     * @param LoggerInterface $logger
     * @param Outage $outage
     */
    public function __construct(
        private readonly CsvInput $csv,
        private readonly DiagnosticInput $input,
        private readonly Scope $scope,
        private readonly StoreManagerInterface $stores,
        private readonly CatalogEvidence $products,
        private readonly Diagnose $diagnose,
        private readonly Quantity $quantity,
        private readonly PhysicalAvailability $physical,
        private readonly SourceAllocation $allocation,
        private readonly LoggerInterface $logger,
        private readonly Outage $outage
    ) {
    }

    /**
     * Compare aggregate requests for one website without changing store or inventory data.
     *
     * @param string $csv
     * @param string $website
     * @param string $store
     * @param string $group
     * @param string|null $excludedSource
     */
    public function execute(
        string $csv,
        string $website,
        string $store = '',
        string $group = '',
        ?string $excludedSource = null
    ): array {
        if ($website === '') {
            throw new InputException(__('Select a storefront website.'));
        }
        $this->input->websites($this->stores->getWebsites(false, true), $website);
        $this->scope->resolve($website, $store);
        $groupId = $this->scope->group($group);

        $requests = $this->csv->parse($csv);
        $outage = $excludedSource === null ? null : $this->outage->resolve($website, $excludedSource);
        $lines = [];
        foreach ($this->aggregate($requests) as $request) {
            $lines[] = $this->inspect($request, $website, $store, $group);
        }

        $present = static fn (mixed $value): bool => $value !== null && $value !== '';
        $stocks = array_values(array_unique(array_filter(array_column($lines, 'stock_id'), $present)));
        $views = array_values(array_unique(array_filter(array_column($lines, 'store'), $present)));
        $mixedContext = count($stocks) > 1 || count($views) > 1;
        $sales = array_column(array_column($lines, 'sales'), 'status');
        $salesStatus = match (true) {
            $mixedContext => 'unknown',
            in_array('blocked', $sales, true) => 'blocked',
            in_array('unknown', $sales, true) => 'unknown',
            default => 'accepted',
        };
        $physical = $this->physical->basket($lines, $mixedContext);
        $report = [
            'schema_version' => 1,
            'generated_at' => gmdate(DATE_ATOM),
            'website' => $website,
            'store' => count($views) === 1 ? $views[0] : null,
            'customer_group_id' => $groupId,
            'stock_id' => count($stocks) === 1 ? $stocks[0] : null,
            'physical' => $physical,
            'sales_status' => $salesStatus,
            'lines' => $lines,
            'allocation' => $this->allocation->suggest($physical, $salesStatus, $lines),
        ];
        if ($outage !== null) {
            $report['outage'] = $this->outage->compare($outage, $report);
        }
        return $report;
    }

    /**
     * Merge case and collation aliases using the canonical product identity before checking requested quantity.
     *
     * @param array $rows
     */
    private function aggregate(array $rows): array
    {
        $lookups = [];
        $requests = [];
        foreach ($rows as $row) {
            $sku = $row['sku'];
            $lookups[$sku] ??= $this->identify($sku);
            $product = $lookups[$sku];
            $key = isset($product['id']) ? 'id:' . $product['id'] : 'sku:' . $sku;
            $requests[$key] ??= $product + ['units' => 0, 'row_count' => 0];
            $requests[$key]['units'] += $row['units'];
            ++$requests[$key]['row_count'];
            if ($requests[$key]['units'] > Quantity::MAX_UNITS) {
                throw new InputException(__('The combined quantity for %1 exceeds 99999999.9999.', $product['sku']));
            }
        }

        return $requests;
    }

    /**
     * Preserve a missing product separately from an unavailable catalog lookup.
     *
     * @param string $sku
     */
    private function identify(string $sku): array
    {
        try {
            return $this->products->identify($sku) + ['issue' => null];
        } catch (NoSuchEntityException) {
            return ['sku' => $sku, 'type' => null, 'issue' => 'unknown_sku'];
        } catch (Throwable $exception) {
            $this->logger->error('MSI fulfillment catalog lookup failed.', ['type' => $exception::class]);
            return ['sku' => $sku, 'type' => null, 'issue' => 'read_failed'];
        }
    }

    /**
     * Combine native requested-quantity decisions and independent source observations for one canonical SKU.
     *
     * @param array $request
     * @param string $website
     * @param string $store
     * @param string $group
     */
    private function inspect(array $request, string $website, string $store, string $group): array
    {
        $sku = $request['sku'];
        $qty = $this->quantity->format($request['units']);
        $type = $request['type'];
        $issue = $request['issue'];
        $status = match ($type) {
            'virtual', 'downloadable' => 'non_physical',
            'simple', null => 'unknown',
            'configurable', 'bundle', 'grouped' => 'composite',
            default => 'unsupported',
        };
        $line = [
            'sku' => $sku,
            'type' => $type,
            'requested_qty' => $qty,
            'row_count' => $request['row_count'],
            'issue' => $issue,
            'stock_id' => null,
            'store' => null,
            'physical' => [
                'status' => $status,
                'eligible_qty' => null,
                'eligible_qty_complete' => false,
                'shortage_qty' => null,
                'sources' => [],
                'source_snapshot' => false,
            ],
            'sales' => [
                'status' => 'unknown',
                'requested_salable' => null,
                'decimal_qty' => null,
                'salable_qty' => null,
                'reservation_qty' => null,
                'messages' => [],
                'native_errors' => [],
            ],
        ];
        if ($issue !== null) {
            return $line;
        }

        try {
            $report = $this->diagnose->execute($sku, $website, $qty, $store, $group, false);
            $row = $report['websites'][0];
            if ($report['sku'] !== $sku || $report['product_type'] !== $type || $row['website'] !== $website) {
                throw new \UnexpectedValueException('Fulfillment catalog or scope changed during the check.');
            }
            $line['stock_id'] = $row['stock_id'];
            $line['store'] = $row['store'];
            $line['sales'] = $this->sales($row);
            if ($type === 'simple') {
                $line['physical'] = $this->physical->line($row, $request['units']);
            }
            return $line;
        } catch (Throwable $exception) {
            $this->logger->error('MSI fulfillment line check failed.', ['type' => $exception::class]);
            return array_replace($line, ['issue' => 'read_failed']);
        }
    }

    /**
     * Retain catalog and native sales blockers alongside requested-quantity observations.
     *
     * @param array $row
     */
    private function sales(array $row): array
    {
        $messages = array_values(array_filter(
            $row['findings'],
            static fn (array $finding): bool => $finding['severity'] !== 'info'
        ));
        return [
            'status' => match (true) {
                $row['status'] === 'blocked' => 'blocked',
                $row['status'] === 'unknown', $row['requested_salable'] !== true => 'unknown',
                default => 'accepted',
            },
            'requested_salable' => $row['requested_salable'],
            'decimal_qty' => $row['decimal_qty'] ?? null,
            'salable_qty' => $row['salable_qty'],
            'reservation_qty' => $row['reservation_qty'],
            'messages' => $messages,
            'native_errors' => array_map(
                static fn (array $error): array =>
                    ['code' => (string)$error['code'], 'message' => (string)$error['message']],
                $row['errors']
            ),
        ];
    }
}
