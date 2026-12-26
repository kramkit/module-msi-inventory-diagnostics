<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Watchlist;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Exception\LocalizedException;

/**
 * Bind Admin confirmation to the reviewed additions, the submitted CSV and the current Admin session.
 */
class Confirmation
{
    private const MAX_TOKEN_BYTES = 8192;

    /**
     * @param DeploymentConfig $config
     * @param WatchRequest $requests
     */
    public function __construct(
        private readonly DeploymentConfig $config,
        private readonly WatchRequest $requests
    ) {
    }

    /**
     * Sign the physical line and canonical key for each proposed addition.
     *
     * @param string $csv
     * @param string $formKey
     * @param array $rows
     * @return string
     * @throws LocalizedException
     */
    public function issue(string $csv, string $formKey, array $rows): string
    {
        $additions = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'new') {
                $additions[$row['line']] = $this->requests->key($row);
            }
        }
        $payload = json_encode($additions, JSON_THROW_ON_ERROR);
        return $payload . '.' . $this->signature($payload, $csv, $formKey);
    }

    /**
     * Recover the proposed additions from a confirmation for the exact reviewed CSV.
     *
     * @param string $token
     * @param string $csv
     * @param string $formKey
     * @return array|null
     */
    public function additions(string $token, string $csv, string $formKey): ?array
    {
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            return null;
        }
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        if (strlen($signature) !== 64 || !hash_equals($this->signature($payload, $csv, $formKey), $signature)) {
            return null;
        }
        $additions = json_decode($payload, true, 2, JSON_THROW_ON_ERROR);
        return is_array($additions) && $additions ? $additions : null;
    }

    /**
     * Use Magento's deployment secret to authenticate the confirmation data.
     *
     * @param string $payload
     * @param string $csv
     * @param string $formKey
     * @return string
     */
    private function signature(string $payload, string $csv, string $formKey): string
    {
        $key = $this->config->get(Encryptor::PARAM_CRYPT_KEY);
        if (!is_string($key) || trim($key) === '') {
            throw new LocalizedException(__('Watch list confirmation is unavailable.'));
        }
        return hash_hmac('sha256', "kramkit.msi.watchlist.v1\0" . $formKey . "\0" . $payload . "\0" . $csv, $key);
    }
}
