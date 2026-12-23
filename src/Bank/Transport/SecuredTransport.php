<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Security\MessageEncryptor;
use Moffhub\Billing\Bank\Security\MessageSigner;

/**
 * Decorator that applies the signing and encryption hooks to any transport
 * (SFTP, MQ, HTTPS). Outbound bodies are signed over the plain message, then
 * encrypted; inbound successful bodies are decrypted.
 */
final class SecuredTransport implements BankTransport
{
    public function __construct(
        private readonly BankTransport $inner,
        private readonly ?MessageSigner $signer = null,
        private readonly ?MessageEncryptor $encryptor = null,
    ) {}

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        if ($body !== '') {
            if ($this->signer instanceof MessageSigner) {
                $headers += $this->signer->headers($body);
            }

            if ($this->encryptor instanceof MessageEncryptor) {
                $body = $this->encryptor->encrypt($body);
            }
        }

        $response = $this->inner->send($method, $path, $body, $headers, $query);

        if ($this->encryptor instanceof MessageEncryptor && $response->successful() && $response->body !== '') {
            return new TransportResponse($response->status, $this->encryptor->decrypt($response->body), $response->headers);
        }

        return $response;
    }
}
