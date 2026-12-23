<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** How a settlement line compares with the host's payment records. */
enum LineStatus: string
{
    case Matched = 'matched';
    case Unmatched = 'unmatched';
    case AmountMismatch = 'amount_mismatch';
    case NetMismatch = 'net_mismatch';
    case FeeOutOfRange = 'fee_out_of_range';
    case Duplicate = 'duplicate';
}
