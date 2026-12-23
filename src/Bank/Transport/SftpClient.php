<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

/**
 * The file operations a bank's SFTP host-to-host drop needs. The driver
 * ships the sandbox implementation only: no SSH library is installed in the
 * backbone, so a production client (phpseclib or ext-ssh2) is bound by the
 * host and must implement this interface.
 */
interface SftpClient
{
    /**
     * @throws BankTransportException when the file may not have arrived
     */
    public function put(string $path, string $contents): void;

    /**
     * @return list<string> file names (not paths) in the directory
     *
     * @throws BankTransportException
     */
    public function list(string $directory): array;

    /**
     * @throws BankTransportException
     */
    public function get(string $path): ?string;
}
