<?php

declare(strict_types=1);

namespace Moffhub\Billing\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A wallet cannot cover a debit. Renders as 402 Payment Required.
 */
class InsufficientCreditsException extends HttpException
{
    public function __construct(
        public readonly int $required,
        public readonly int $available,
    ) {
        parent::__construct(402, "Insufficient credits: {$required} required, {$available} available.");
    }
}
