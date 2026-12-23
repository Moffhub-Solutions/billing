<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use Moffhub\Billing\Bank\Exceptions\BankException;

/**
 * What a production SFTP link gets until the host binds a real SftpClient:
 * every call refuses, so nothing pretends to talk to a bank.
 */
final class UnconfiguredSftpClient implements SftpClient
{
    public function put(string $path, string $contents): void
    {
        throw $this->refusal();
    }

    public function list(string $directory): array
    {
        throw $this->refusal();
    }

    public function get(string $path): ?string
    {
        throw $this->refusal();
    }

    private function refusal(): BankException
    {
        return new BankException('The SFTP transport has no client in production: bind a Transport\\SftpClient (phpseclib or ext-ssh2) and pass a SftpTransport to the driver.');
    }
}
