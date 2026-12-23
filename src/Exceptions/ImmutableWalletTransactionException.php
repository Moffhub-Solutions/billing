<?php

declare(strict_types=1);

namespace Moffhub\Billing\Exceptions;

use LogicException;

/**
 * Wallet transactions are an append-only ledger: corrections are new rows.
 */
class ImmutableWalletTransactionException extends LogicException
{
    public function __construct(string $action)
    {
        parent::__construct("Wallet transactions are append-only and cannot be {$action}. Record a refund or adjustment instead.");
    }
}
