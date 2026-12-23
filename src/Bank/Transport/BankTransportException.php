<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use Moffhub\Billing\Bank\Exceptions\BankException;

/**
 * The request may have reached the bank but no usable answer came back (a
 * timeout, a 5xx, a 409 duplicate message id). The outcome is UNKNOWN: never
 * record it as failed and never resend with a new reference; ask the bank for
 * the pain.002 or the statement. A subclass of BankException on purpose, so a
 * caller that catches the parent for "known refusal" must catch this first.
 */
final class BankTransportException extends BankException {}
