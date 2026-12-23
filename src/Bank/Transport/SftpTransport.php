<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankTransport;

/**
 * Host-to-host over a file drop. The driver speaks request and answer, so
 * this maps the same calls onto files:
 *
 * - POST payments: the pain.001 goes to `{outbox}/pain001_{MsgId}.xml`. If the
 *   bank's `pain002_{MsgId}.xml` is already in `{inbox}` it is the answer (200),
 *   otherwise 202 and the status arrives later as a pain.002 (webhook or poll).
 * - GET statements: the newest `camt053_*.xml` in `{inbox}` (404 when none).
 * - GET health: lists the inbox (200 when it can be read).
 *
 * File naming is an assumption; banks name their files in their own
 * specification, so the patterns are the one place to adapt.
 */
final class SftpTransport implements BankTransport
{
    public function __construct(
        private readonly SftpClient $client,
        private readonly string $outbox = '/outbox',
        private readonly string $inbox = '/inbox',
    ) {}

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('The path must be absolute.');
        }

        $outbox = rtrim($this->outbox, '/');
        $inbox = rtrim($this->inbox, '/');

        if ($method === 'POST' && str_ends_with($path, '/payments')) {
            if (preg_match('~<MsgId>([A-Za-z0-9_.-]+)</MsgId>~', $body, $match) !== 1) {
                return new TransportResponse(400, 'Not a pain.001');
            }

            $this->client->put($outbox.'/pain001_'.$match[1].'.xml', $body);
            $report = $this->client->get($inbox.'/pain002_'.$match[1].'.xml');

            return $report === null ? new TransportResponse(202, '') : new TransportResponse(200, $report, ['content-type' => 'application/xml']);
        }

        if ($method === 'GET' && str_ends_with($path, '/statements')) {
            $statements = array_values(array_filter($this->client->list($inbox), static fn (string $name): bool => str_starts_with($name, 'camt053_')));

            if ($statements === []) {
                return new TransportResponse(404, 'No statement');
            }

            $contents = $this->client->get($inbox.'/'.end($statements));

            return $contents === null ? new TransportResponse(404, 'No statement') : new TransportResponse(200, $contents, ['content-type' => 'application/xml']);
        }

        if ($method === 'GET' && str_ends_with($path, '/health')) {
            $this->client->list($inbox);

            return new TransportResponse(200, 'ok');
        }

        return new TransportResponse(404, 'Not found');
    }
}
