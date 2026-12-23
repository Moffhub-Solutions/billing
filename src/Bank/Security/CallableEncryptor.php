<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

use Closure;

/** Adapts two closures (for example around gnupg or openssl_cms_encrypt) to the hook. */
final readonly class CallableEncryptor implements MessageEncryptor
{
    /**
     * @param  Closure(string): string  $encrypt
     * @param  Closure(string): string  $decrypt
     */
    public function __construct(
        private Closure $encrypt,
        private Closure $decrypt,
    ) {}

    public function encrypt(string $plain): string
    {
        return ($this->encrypt)($plain);
    }

    public function decrypt(string $cipher): string
    {
        return ($this->decrypt)($cipher);
    }
}
