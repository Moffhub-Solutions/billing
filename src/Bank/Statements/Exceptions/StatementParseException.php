<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Exceptions;

use RuntimeException;

final class StatementParseException extends RuntimeException
{
    public static function because(string $format, string $reason): self
    {
        return new self(sprintf('Could not read the %s statement: %s', $format, $reason));
    }
}
