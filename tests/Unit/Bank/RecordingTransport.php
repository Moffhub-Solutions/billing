<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\TransportResponse;

/**
 * A bank that answers from a script and remembers what it was sent.
 */
final class RecordingTransport implements BankTransport
{
    /** @var list<array{method: string, path: string, body: string, headers: array<string, string>, query: array<string, string>}> */
    public array $sent = [];

    /** @var list<TransportResponse|BankTransportException> */
    private array $answers;

    public function __construct(TransportResponse|BankTransportException ...$answers)
    {
        $this->answers = array_values($answers);
    }

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        $this->sent[] = ['method' => $method, 'path' => $path, 'body' => $body, 'headers' => $headers, 'query' => $query];
        $answer = array_shift($this->answers) ?? new TransportResponse(202, '');

        if ($answer instanceof BankTransportException) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * @return array{method: string, path: string, body: string, headers: array<string, string>, query: array<string, string>}
     */
    public function last(): array
    {
        $last = $this->sent[count($this->sent) - 1] ?? null;

        if ($last === null) {
            throw new \LogicException('Nothing was sent.');
        }

        return $last;
    }
}
