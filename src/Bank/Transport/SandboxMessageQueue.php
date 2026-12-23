<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

/** An in-memory queue manager with the SandboxBank answering on the other side. */
final class SandboxMessageQueue implements MessageQueueClient
{
    /** @var array<string, array<string, string>> queue => correlation id => body */
    private array $queues = [];

    private readonly SandboxBank $bank;

    public function __construct(string $account)
    {
        $this->bank = new SandboxBank($account);
    }

    public function publish(string $queue, string $body, string $correlationId): void
    {
        $this->queues[$queue][$correlationId] = $body;

        if (str_ends_with($queue, '.OUT')) {
            $answer = $this->bank->send('POST', '/payments', $body);

            if ($answer->successful()) {
                $this->queues[substr($queue, 0, -4).'.IN'][$correlationId] = $answer->body;
            }
        }
    }

    public function consume(string $queue, string $correlationId): ?string
    {
        $message = $this->queues[$queue][$correlationId] ?? null;
        unset($this->queues[$queue][$correlationId]);

        return $message;
    }

    public function statement(string $from, string $to): string
    {
        return $this->bank->send('GET', '/statements', '', [], ['from' => $from, 'to' => $to])->body;
    }
}
