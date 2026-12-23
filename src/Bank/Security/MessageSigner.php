<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

/** Signs an outbound message body; returns the headers to attach. */
interface MessageSigner
{
    /**
     * @return array<string, string>
     */
    public function headers(string $body): array;
}
