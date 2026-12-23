<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

/** RSA SHA-256, base64, in the named header (the bank holds our certificate). */
final readonly class RsaMessageSigner implements MessageSigner
{
    public function __construct(
        private string $privateKeyPem,
        private string $header,
        private ?string $passphrase = null,
    ) {}

    public function headers(string $body): array
    {
        return [$this->header => MessageSignature::sign($body, $this->privateKeyPem, $this->passphrase)];
    }
}
