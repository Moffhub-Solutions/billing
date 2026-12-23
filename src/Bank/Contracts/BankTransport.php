<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Contracts;

use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\TransportResponse;

/**
 * How the driver reaches the bank: the host-to-host HTTPS channel, or the
 * in-process sandbox that stands in for a bank.
 */
interface BankTransport
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $query
     *
     * @throws BankTransportException when the request may have reached the bank but no answer came back
     * @throws \InvalidArgumentException when the path is not an absolute path on the bank host
     */
    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse;
}
