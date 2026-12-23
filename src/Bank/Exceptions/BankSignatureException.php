<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Exceptions;

/**
 * A bank notification that is unsigned, badly signed, unreadable or not a
 * message the driver accepts. Answer 401/400 and do not process it.
 */
final class BankSignatureException extends BankException {}
