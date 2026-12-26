<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Block\Adminhtml\Recheck;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Review extends Template
{
    /**
     * Open the selected incident workspace with the same scope.
     *
     * @param array $query
     * @return string
     */
    public function getIncidentUrl(array $query): string
    {
        return $this->getUrl('msidiagnostics/incident/index', [
            '_current' => false,
            '_query' => array_filter($query, static fn (string $value): bool => $value !== ''),
        ]);
    }

    /**
     * Open the preview screen with exact group and filters supplied by the form.
     *
     * @return string
     */
    public function getPreviewUrl(): string
    {
        return $this->getUrl('msidiagnostics/recheck/index', ['_current' => false]);
    }

    /**
     * Submit the confirmation to the POST-only action.
     *
     * @return string
     */
    public function getApplyUrl(): string
    {
        return $this->getUrl('msidiagnostics/recheck/apply', ['_current' => false]);
    }

    /**
     * Label each possible result from a grouped recheck.
     *
     * @param string $status
     * @return Phrase
     */
    public function getStatusLabel(string $status): Phrase
    {
        return match ($status) {
            'recorded' => __('Observation recorded'),
            'probe_failed' => __('Probe failed and the failure was recorded'),
            'record_failed' => __('Could not record the observation'),
            'not_checked' => __('Time limit reached before this check'),
            'open' => __('Unacknowledged'),
            'acknowledged' => __('Acknowledged'),
            'recovering' => __('Recovering'),
            'resolved' => __('Resolved'),
            'verifying' => __('Verifying'),
            'clear' => __('Clear'),
            'pending' => __('Pending'),
            default => __('Unavailable'),
        };
    }
}
