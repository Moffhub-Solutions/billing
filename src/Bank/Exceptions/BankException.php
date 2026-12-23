<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Exceptions;

use RuntimeException;

/**
 * A bank host-to-host refusal that is known: nothing was sent, or the bank
 * said no. Callers may release the instruction. See BankTransportException for
 * the unknown-outcome case, which must never be treated as "not sent".
 */
class BankException extends RuntimeException {}
