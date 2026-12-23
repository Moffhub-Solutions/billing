<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankTransport;

/**
 * Host-to-host over a message queue. A pain.001 is published with its MsgId as
 * the correlation id; the pain.002 is read back by the same id (200) or the
 * answer is 202 and arrives later. Statements: a camt.053 published under the
 * correlation id `STMT-{from}-{to}` on the inbound queue, 404 when absent.
 * PLACEHOLDER: the queue naming and correlation scheme are assumptions.
 */
final class MqTransport implements BankTransport
{
    public function __construct(
        private readonly MessageQueueClient $queue,
        private readonly string $outQueue = 'PAYMENTS.OUT',
        private readonly string $inQueue = 'PAYMENTS.IN',
    ) {}

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('The path must be absolute.');
        }

        if ($method === 'POST' && str_ends_with($path, '/payments')) {
            if (preg_match('~<MsgId>([A-Za-z0-9_.-]+)</MsgId>~', $body, $match) !== 1) {
                return new TransportResponse(400, 'Not a pain.001');
            }

            $this->queue->publish($this->outQueue, $body, $match[1]);
            $report = $this->queue->consume($this->inQueue, $match[1]);

            return $report === null ? new TransportResponse(202, '') : new TransportResponse(200, $report, ['content-type' => 'application/xml']);
        }

        if ($method === 'GET' && str_ends_with($path, '/statements')) {
            $id = 'STMT-'.($query['from'] ?? '').'-'.($query['to'] ?? '');
            $statement = $this->queue instanceof SandboxMessageQueue
                ? $this->queue->statement($query['from'] ?? gmdate('Y-m-d'), $query['to'] ?? gmdate('Y-m-d'))
                : $this->queue->consume($this->inQueue, $id);

            return $statement === null ? new TransportResponse(404, 'No statement') : new TransportResponse(200, $statement, ['content-type' => 'application/xml']);
        }

        if ($method === 'GET' && str_ends_with($path, '/health')) {
            return new TransportResponse(200, 'ok');
        }

        return new TransportResponse(404, 'Not found');
    }
}
