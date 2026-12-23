<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

/**
 * Payload encryption hook (PGP or CMS/S-MIME, as banks require on file drops).
 * No PGP or CMS library is bundled: a bank's scheme is bound by the host as an
 * implementation of this interface (see CallableEncryptor for a thin adapter).
 */
interface MessageEncryptor
{
    public function encrypt(string $plain): string;

    public function decrypt(string $cipher): string;
}
