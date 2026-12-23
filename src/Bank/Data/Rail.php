<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * The Kenyan payment rail a credit transfer travels on.
 *
 * RTGS (KEPSS, run by the Central Bank of Kenya) settles high values the same
 * day. EFT clears through the Kenya Bankers Association ACH, usually the next
 * working day. PesaLink (Integrated Payment Services Ltd) is instant and has a
 * per-transaction ceiling. An internal transfer never leaves the bank.
 */
enum Rail: string
{
    case Rtgs = 'rtgs';
    case Eft = 'eft';
    case PesaLink = 'pesalink';
    case Internal = 'internal';

    public function label(): string
    {
        return match ($this) {
            self::Rtgs => 'RTGS',
            self::Eft => 'EFT',
            self::PesaLink => 'PesaLink',
            self::Internal => 'Internal transfer',
        };
    }

    /**
     * The ISO 20022 service level code sent in PmtTpInf/SvcLvl/Cd. URGP is
     * "urgent payment" (a high value, same day rail); NURG is non-urgent.
     */
    public function serviceLevel(): string
    {
        return match ($this) {
            self::Rtgs, self::PesaLink => 'URGP',
            self::Eft, self::Internal => 'NURG',
        };
    }

    /**
     * The proprietary local instrument a bank uses to pick the rail. Banks
     * publish their own codes in the host-to-host specification; these are
     * the defaults a profile may override.
     */
    public function localInstrument(): string
    {
        return match ($this) {
            self::Rtgs => 'RTGS',
            self::Eft => 'EFT',
            self::PesaLink => 'PESALINK',
            self::Internal => 'INTERNAL',
        };
    }
}
