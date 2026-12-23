<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

/**
 * A SWIFT-style message queue (IBM MQ, as used by SWIFT Alliance Access and
 * several core banking gateways). Placeholder contract: no MQ library ships
 * with the backbone, so production binds an implementation or fails closed.
 */
interface MessageQueueClient
{
    /**
     * @throws BankTransportException when the message may not have been queued
     */
    public function publish(string $queue, string $body, string $correlationId): void;

    /**
     * The next message on the queue with this correlation id, or null.
     *
     * @throws BankTransportException
     */
    public function consume(string $queue, string $correlationId): ?string;
}
