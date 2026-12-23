<?php

declare(strict_types=1);

namespace Moffhub\Billing\Enums;

/**
 * Where a wallet change came from. The column is a free string so an app can
 * add its own (promo, referral); these are the ones the package writes itself.
 */
enum WalletSource: string
{
    case TopUp = 'topup';
    case Usage = 'usage';
    case Admin = 'admin';
    case Refund = 'refund';
    case FreeTrial = 'free_trial';
}
