<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Links;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Contracts\BankTransport;

/**
 * One county bank account linked to PayOrchestra: a stable id, a label, the
 * bank settings (profile, account, transport), an optional transport the host
 * supplies (a bound SFTP or MQ client) and an optional ready driver (a host's own
 * BankHostToHost for a bank with a proprietary API, or a test double).
 */
final readonly class BankLink
{
    /**
     * @param  array<string, mixed>  $config  bank settings, as BankConfig::from reads them
     */
    public function __construct(
        public string $id,
        public string $label,
        public array $config,
        public ?BankTransport $transport = null,
        public ?BankHostToHost $driver = null,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) !== 1) {
            throw new InvalidArgumentException('A bank link id is lowercase letters, digits, dash or underscore (max 64).');
        }

        if (! isset($config['account_number']) || ! is_scalar($config['account_number']) || trim((string) $config['account_number']) === '') {
            throw new InvalidArgumentException('A bank link needs an account_number.');
        }
    }

    public function accountKey(): string
    {
        $bank = is_string($this->config['bank_name'] ?? null) ? $this->config['bank_name'] : 'generic_iso20022';

        $account = $this->config['account_number'];

        return strtolower($bank).':'.trim(is_scalar($account) ? (string) $account : '');
    }
}
