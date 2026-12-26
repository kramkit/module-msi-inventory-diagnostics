<?php
declare(strict_types=1);

namespace KramKit\MsiInventoryDiagnostics\Model\Recheck;

use Magento\Backend\Model\Session;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;

class Confirmation
{
    private const SESSION_KEY = 'kramkit_msi_recheck_confirmations';
    private const MAX_OPEN = 10;
    private const LIFETIME_SECONDS = 600;
    private const MAX_BYTES = 2048;

    /**
     * @param DeploymentConfig $config
     * @param Session $session
     */
    public function __construct(private readonly DeploymentConfig $config, private readonly Session $session)
    {
    }

    /**
     * Sign the exact reviewed selection and bind a single-use token to the current Admin session.
     *
     * @param array $plan
     * @param string $formKey
     * @return string
     */
    public function issue(array $plan, string $formKey): string
    {
        $report = $plan['report'];
        if (empty($report['watch_ids'])) {
            throw $this->invalid();
        }
        $payload = json_encode([
            'group' => $report['group_id'],
            'filters' => $report['filters'],
            'ids' => $report['watch_ids'],
            'revision' => $plan['revision'],
            'nonce' => bin2hex(random_bytes(16)),
        ], JSON_THROW_ON_ERROR);
        $signature = $this->signature($payload, $formKey);
        $open = $this->openConfirmations();
        $open[$signature] = time() + self::LIFETIME_SECONDS;
        $this->session->setData(self::SESSION_KEY, array_slice($open, -self::MAX_OPEN, null, true));
        return $payload . '.' . $signature;
    }

    /**
     * Recover and consume a reviewed selection once before applying it.
     *
     * @param string $token
     * @param string $formKey
     * @return array
     */
    public function consume(string $token, string $formKey): array
    {
        $separator = strrpos($token, '.');
        if (strlen($token) > self::MAX_BYTES || $separator === false) {
            throw $this->invalid();
        }
        $payload = substr($token, 0, $separator);
        $signature = substr($token, $separator + 1);
        $open = $this->openConfirmations();
        if (!isset($open[$signature]) || !hash_equals($this->signature($payload, $formKey), $signature)) {
            throw $this->invalid();
        }
        unset($open[$signature]);
        $this->session->setData(self::SESSION_KEY, $open);

        return json_decode($payload, true, 6, JSON_THROW_ON_ERROR);
    }

    /**
     * Keep only currently valid confirmations in the session.
     *
     * @return array
     */
    private function openConfirmations(): array
    {
        $now = time();
        return array_filter(
            (array)$this->session->getData(self::SESSION_KEY),
            static fn (int $expires): bool => $expires >= $now
        );
    }

    /**
     * Authenticate the confirmation with Magento's deployment secret.
     *
     * @param string $payload
     * @param string $formKey
     * @return string
     */
    private function signature(string $payload, string $formKey): string
    {
        $key = $this->config->get(Encryptor::PARAM_CRYPT_KEY);
        if (!is_string($key) || trim($key) === '') {
            throw new LocalizedException(__('Incident recheck confirmation is unavailable.'));
        }
        return hash_hmac('sha256', "kramkit.msi.recheck.v1\0" . $formKey . "\0" . $payload, $key);
    }

    /**
     * Require a new preview after expiration, invalid input or use.
     *
     * @return InputException
     */
    private function invalid(): InputException
    {
        return new InputException(__('Review a new incident recheck preview before applying it.'));
    }
}
