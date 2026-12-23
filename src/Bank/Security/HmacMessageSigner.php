<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

/** HMAC SHA-256 (hex) with a secret shared with the bank, in the named header. */
final readonly class HmacMessageSigner implements MessageSigner
{
    public function __construct(
        private string $secret,
        private string $header,
    ) {}

    public function headers(string $body): array
    {
        return [$this->header => MessageSignature::hmac($body, $this->secret)];
    }
}
