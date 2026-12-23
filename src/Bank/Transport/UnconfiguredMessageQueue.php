<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use Moffhub\Billing\Bank\Exceptions\BankException;

/** Fail-closed MQ client for production until the host binds a real one. */
final class UnconfiguredMessageQueue implements MessageQueueClient
{
    public function publish(string $queue, string $body, string $correlationId): void
    {
        throw $this->refusal();
    }

    public function consume(string $queue, string $correlationId): ?string
    {
        throw $this->refusal();
    }

    private function refusal(): BankException
    {
        return new BankException('The MQ transport is a placeholder in production: bind a Transport\\MessageQueueClient and pass an MqTransport to the driver.');
    }
}
