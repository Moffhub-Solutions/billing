<?php

declare(strict_types=1);

namespace Moffhub\Billing\Exceptions;

use RuntimeException;

/**
 * A connect step that failed. The message is safe to show: it never carries the code, a key or a secret.
 */
final class PayOrchestraConnectException extends RuntimeException
{
    public const string REFUSED = 'refused';

    public const string UNREACHABLE = 'unreachable';

    public const string URL_NOT_ALLOWED = 'url_not_allowed';

    public const string NOT_CONFIGURED = 'not_configured';

    public const string STORE_FAILED = 'store_failed';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function refused(): self
    {
        return new self(self::REFUSED, 'The connect code is invalid, expired or already used. Ask for a new one.');
    }

    public static function unreachable(): self
    {
        return new self(self::UNREACHABLE, 'PayOrchestra could not be reached, try again in a moment.');
    }

    public static function urlNotAllowed(string $detail): self
    {
        return new self(self::URL_NOT_ALLOWED, 'PayOrchestra address not allowed: '.$detail.'.');
    }

    public static function notConfigured(string $detail): self
    {
        return new self(self::NOT_CONFIGURED, $detail);
    }

    public static function storeFailed(string $detail): self
    {
        return new self(self::STORE_FAILED, $detail);
    }
}
