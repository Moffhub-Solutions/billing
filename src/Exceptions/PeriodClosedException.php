<?php

declare(strict_types=1);

namespace Moffhub\Billing\Exceptions;

use RuntimeException;

/** A reversal cannot be posted because today's accounting period is closed. */
final class PeriodClosedException extends RuntimeException {}
