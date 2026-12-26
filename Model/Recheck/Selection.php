<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Recheck;

use KramKit\MsiInventoryDiagnostics\Model\Incident\Report;
use KramKit\MsiInventoryDiagnostics\Model\Monitor\Monitor;
use Magento\Framework\Exception\InputException;

class Selection
{
    /**
     * @param Report $incidents
     * @param Monitor $monitor
     */
    public function __construct(private readonly Report $incidents, private readonly Monitor $monitor)
    {
    }

    /**
     * Review the exact current membership and assemble the selected saved requests.
     *
     * @param string $group
     * @param string $website
     * @param string $signal
     * @param array $watchIds
     * @return array
     */
    public function preview(string $group, string $website = '', string $signal = '', array $watchIds = []): array
    {
        if ($group === '' || strlen($group) > 220) {
            throw new InputException(__('Choose an exact incident group ID.'));
        }
        $ids = $this->ids($watchIds);
        $snapshot = $this->incidents->forRecheck($website, $signal);
        $incident = array_column($snapshot['groups'], null, 'id')[$group] ?? null;
        if ($incident === null || empty($incident['watch_ids'])) {
            throw new InputException(__('The incident group is unavailable for these filters.'));
        }

        $members = $incident['watch_ids'];
        sort($members, SORT_NUMERIC);
        if (array_diff($ids, $members)) {
            throw new InputException(__('Every selected watch must currently belong to this incident group.'));
        }
        $limit = Monitor::RECHECK_LIMIT;
        if (!$ids && count($members) <= $limit) {
            $ids = $members;
        }

        $requestsById = array_column($snapshot['requests'], null, 'watch_id');
        $revisions = $requests = [];
        foreach ($ids as $id) {
            $request = $requestsById[$id];
            $revisions[$id] = $request['revision'];
            unset($request['revision']);
            $requests[] = $request;
        }

        return [
            'report' => [
                'schema_version' => 1,
                'status' => $ids ? 'preview' : 'selection_required',
                'group_id' => $group,
                'signal' => $incident['signal'],
                'scope' => $incident['scope'],
                'filters' => $snapshot['filters'],
                'member_watch_ids' => $members,
                'watch_ids' => $ids,
                'limit' => $limit,
                'requests' => $requests,
            ],
            'revision' => hash('sha256', json_encode([$members, $revisions], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Re-read group membership under the monitor lock before executing any probe.
     *
     * @param string $group
     * @param string $website
     * @param string $signal
     * @param array $watchIds
     * @param string|null $expectedRevision
     * @return array
     */
    public function apply(
        string $group,
        string $website = '',
        string $signal = '',
        array $watchIds = [],
        ?string $expectedRevision = null
    ): array {
        $result = $this->monitor->recheckSelection(
            function () use ($group, $website, $signal, $watchIds, $expectedRevision): array {
                $preview = $this->preview($group, $website, $signal, $watchIds);
                if ($expectedRevision !== null
                    && (!$watchIds || !hash_equals($expectedRevision, $preview['revision']))
                ) {
                    throw new InputException(__(
                        'The incident group or a selected watch changed. Review a new preview.'
                    ));
                }
                if ($preview['report']['status'] === 'selection_required') {
                    throw new InputException(__(
                        'Select up to %1 specific watches from this group.',
                        Monitor::RECHECK_LIMIT
                    ));
                }
                return $preview['report'];
            }
        );
        $statuses = array_column($result['results'], 'status');
        $states = array_column($result['results'], 'after_state');
        $result['status'] = array_diff($statuses, ['recorded']) || in_array(null, $states, true)
            ? 'partial' : 'applied';
        return $result;
    }

    /**
     * Canonicalize explicit watch IDs before matching them against the group.
     *
     * @param array $values
     * @return list<int>
     */
    private function ids(array $values): array
    {
        if (count($values) > Monitor::RECHECK_LIMIT) {
            throw new InputException(__('Select up to %1 specific watches from this group.', Monitor::RECHECK_LIMIT));
        }
        $ids = [];
        foreach ($values as $value) {
            if ((!is_string($value) && !is_int($value))
                || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)
                || (int)$value > 4294967295
                || isset($ids[(int)$value])
            ) {
                throw new InputException(__('Enter distinct numeric watch IDs.'));
            }
            $ids[(int)$value] = (int)$value;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
