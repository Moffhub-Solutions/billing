<?php

declare(strict_types=1);

namespace Moffhub\Billing\Enums;

enum WalletTransactionType: string
{
    /** Credits added: a top-up, a grant, a free trial. */
    case Credit = 'credit';

    /** Credits spent by an operation the app defines. */
    case Debit = 'debit';

    /** Credits returned for an earlier debit. */
    case Refund = 'refund';

    /** A signed correction by staff, or a clawback of a refunded top-up. */
    case Adjustment = 'adjustment';

    /** Credits that lapsed. Reserved: the package does not expire credits itself. */
    case Expiry = 'expiry';
}
