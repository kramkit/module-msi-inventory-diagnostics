<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\HoldQueue;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\MsiInventoryDiagnostics\Model\DiagnosticInput;
use KramKit\MsiInventoryDiagnostics\Model\Order\Access;
use KramKit\MsiInventoryDiagnostics\Model\Order\Investigate;
use KramKit\MsiInventoryDiagnostics\Model\Order\OrderReader;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;

class Queue
{
    public const DEFAULT_AGE_HOURS = 72;
    public const MAX_AGE_HOURS = 87600;
    private const ITEM_LIMIT = 20;
    private const UTC_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param Access $access
     * @param DiagnosticInput $input
     * @param StoreManagerInterface $stores
     * @param DateTime $clock
     * @param Candidates $candidates
     * @param OrderReader $orders
     * @param Investigate $investigate
     * @param Evidence $evidence
     */
    public function __construct(
        private readonly Access $access,
        private readonly DiagnosticInput $input,
        private readonly StoreManagerInterface $stores,
        private readonly DateTime $clock,
        private readonly Candidates $candidates,
        private readonly OrderReader $orders,
        private readonly Investigate $investigate,
        private readonly Evidence $evidence
    ) {
    }

    /**
     * Read one page of safely attributable evidence without writing order or MSI data.
     *
     * @param array $body Whitelisted POST fields.
     */
    public function execute(array $body): array
    {
        $this->access->assertAllowed();
        [$website, $age, $lifecycle, $sku] = $this->filters($body);
        [$asOf, $cutoff, $before] = $this->pagination($body, $age);
        [$site] = $this->input->websites($this->stores->getWebsites(false, true), $website);
        $storeIds = array_values(array_filter(array_map('intval', $site->getStoreIds())));
        $candidates = $this->candidates->read($storeIds, $lifecycle, $cutoff, $before, $sku);
        $scanLimit = $sku === '' ? Candidates::PAGE_SIZE : Candidates::SKU_WINDOW;
        $last = null;
        $rows = [];
        $outsideSku = 0;
        $scanned = 0;
        foreach ($candidates as $order) {
            if ($scanned === $scanLimit || count($rows) === Candidates::PAGE_SIZE) {
                break;
            }
            ++$scanned;
            $last = $order;
            if ($sku !== '' && !(bool) $order['has_sku']) {
                ++$outsideSku;
                continue;
            }
            $assessment = $this->inspect($order, $website, $sku);
            $rows[] = [
                'increment_id' => $order['increment_id'],
                'store_id' => (int) $order['store_id'],
                'created_at' => $order['created_at'],
                'age_hours' => intdiv($asOf - (int) strtotime($order['created_at'] . ' UTC'), 3600),
                'state' => $order['state'],
            ] + $assessment;
        }
        usort($rows, static fn (array $left, array $right): int =>
            Evidence::PRIORITY[$left['status']] <=> Evidence::PRIORITY[$right['status']]);

        return [
            'filters' => ['website' => $website, 'age_hours' => $age, 'lifecycle' => $lifecycle, 'sku' => $sku],
            'cutoff' => $cutoff,
            'rows' => $rows,
            'candidate_count' => $scanned,
            'outside_sku' => $outsideSku,
            'next' => $scanned < count($candidates) && $last !== null ? [
                'as_of' => $asOf,
                'before_date' => $last['created_at'],
                'before_id' => $last['entity_id'],
            ] : null,
        ];
    }

    /**
     * Validate website, order age and exact SKU filters.
     *
     * @param array $body
     * @return array{string, int, string, string}
     */
    private function filters(array $body): array
    {
        $website = $body['website'] ?? '';
        $age = $body['age_hours'] ?? (string) self::DEFAULT_AGE_HOURS;
        $lifecycle = $body['lifecycle'] ?? 'both';
        $sku = $body['sku'] ?? '';
        if (!is_string($website) || $website === '' || strlen($website) > 32) {
            throw new InputException(__('Select a valid storefront website.'));
        }
        if (!is_string($age) || !preg_match('/\A[1-9][0-9]{0,4}\z/', $age)
            || (int) $age > self::MAX_AGE_HOURS
        ) {
            throw new InputException(__('Enter a minimum order age from 1 to %1 hours.', self::MAX_AGE_HOURS));
        }
        if (!in_array($lifecycle, ['open', 'final', 'both'], true) || !is_string($sku)) {
            throw new InputException(__('Select an order lifecycle and enter a valid SKU or leave it empty.'));
        }

        return [$website, (int) $age, $lifecycle, $sku === '' ? '' : $this->input->sku($sku)];
    }

    /**
     * Keep the same UTC age cutoff when moving to older orders.
     *
     * @param array $body
     * @param int $age
     * @return array{int, string, ?array}
     */
    private function pagination(array $body, int $age): array
    {
        $now = $this->clock->gmtTimestamp();
        $asOf = $body['as_of'] ?? '';
        $date = $body['before_date'] ?? '';
        $id = $body['before_id'] ?? '';
        if ($asOf === '' && $date === '' && $id === '') {
            return [$now, gmdate(self::UTC_FORMAT, $now - $age * 3600), null];
        }

        if (!is_string($asOf) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $asOf) || (int) $asOf > $now
            || !is_string($id) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $id) || (int) $id > 4294967295
            || !is_string($date) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $date)
        ) {
            throw new InputException(__('The page position is invalid. Start a new search.'));
        }
        $cutoff = gmdate(self::UTC_FORMAT, (int) $asOf - $age * 3600);
        $parsed = DateTimeImmutable::createFromFormat('!' . self::UTC_FORMAT, $date, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format(self::UTC_FORMAT) !== $date || $date > $cutoff) {
            throw new InputException(__('The page position is invalid. Start a new search.'));
        }
        return [(int) $asOf, $cutoff, ['created_at' => $date, 'entity_id' => (int) $id]];
    }

    /**
     * Protect the queue's item budget and reuse the native order trace for attribution.
     *
     * @param array $order
     * @param string $website
     * @param string $sku
     */
    private function inspect(array $order, string $website, string $sku): array
    {
        if ($order['increment_id'] === null || (int) $order['store_id'] < 1) {
            return $this->evidence->partial('trace_unavailable');
        }

        try {
            $items = $this->orders->getItems((int) $order['entity_id']);
            if ($items['truncated'] || count($items['rows']) > self::ITEM_LIMIT) {
                return $this->evidence->partial('item_budget');
            }
            $trace = $this->investigate->execute($order['increment_id'], (string) $order['store_id']);
        } catch (LocalizedException) {
            return $this->evidence->partial('trace_unavailable');
        }

        if ($trace['order']['entity_id'] !== (int) $order['entity_id']
            || $trace['order']['state'] !== $order['state']
        ) {
            return $this->evidence->partial('order_changed');
        }
        if ($trace['website_code'] !== $website) {
            return $this->evidence->partial('website_unavailable');
        }
        return $this->evidence->summarize($trace, $sku);
    }
}
