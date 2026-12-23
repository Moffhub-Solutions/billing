<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Banks;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Iso20022\Pain001Builder;
use Moffhub\Billing\Bank\Security\MessageSignature;

/**
 * The bank profiles the driver knows.
 *
 * `generic_iso20022` assumes nothing about a bank: every endpoint, header and
 * certificate comes from the installation. The four named profiles start from
 * what is known about each bank and are ASSUMED until the bank's own
 * host-to-host specification confirms them:
 *
 * - Clearing codes are the Kenya Bankers Association two digit bank codes used
 *   in EFT and RTGS (KCB 01, NCBA 07, Co-op 11, Equity 68). BICs are the
 *   banks' published SWIFT codes. Both are public, still confirm them.
 * - Signature headers and schemes come from the banks' REST APIs as the
 *   moffhub/billing drivers call them (KcbBuniProvider, JengaProvider,
 *   CoopBankProvider, NcbaProvider). Those drivers are themselves marked
 *   sandbox defaults, and a bank's host-to-host channel may differ from its
 *   REST API.
 * - The pain.001 version is .001.03 for all four: the version Kenyan banks
 *   commonly take on host-to-host. Assumed.
 */
final class BankProfiles
{
    public const string GENERIC = 'generic_iso20022';

    /**
     * @return array<string, BankProfile>
     */
    public static function all(): array
    {
        return [
            self::GENERIC => new BankProfile(
                key: self::GENERIC,
                name: 'Generic ISO 20022 host-to-host',
                clearingCode: null,
                bic: null,
                painVersion: Pain001Builder::V03,
                inboundScheme: MessageSignature::HMAC_SHA256,
                inboundSignatureHeader: 'X-Signature',
                outboundSignatureHeader: 'X-Signature',
                pesaLink: false,
                paymentsPath: '/payments',
                statementsPath: '/statements',
                tokenPath: null,
                documented: true,
                source: 'No bank-specific assumption: every value is configured on the installation.',
            ),
            'kcb' => new BankProfile(
                key: 'kcb',
                name: 'KCB Bank Kenya',
                clearingCode: '01',
                bic: 'KCBLKENX',
                painVersion: Pain001Builder::V03,
                inboundScheme: MessageSignature::RSA_SHA256,
                inboundSignatureHeader: 'X-KCB-Signature',
                outboundSignatureHeader: 'X-KCB-Signature',
                pesaLink: true,
                paymentsPath: '/payments',
                statementsPath: '/statements',
                tokenPath: null,
                documented: false,
                source: 'Assumed. Signature header and public-key signing from moffhub/billing KcbBuniProvider (KCB Buni IPN); KCB documents SHA-1 there, SHA-256 is assumed for host-to-host. Clearing code 01 (KBA). BIC KCBLKENX (SWIFT).',
                aliases: ['kcb', 'kcb bank', 'kcb bank kenya', 'kenya commercial bank'],
            ),
            'equity' => new BankProfile(
                key: 'equity',
                name: 'Equity Bank Kenya',
                clearingCode: '68',
                bic: 'EQBLKENA',
                painVersion: Pain001Builder::V03,
                inboundScheme: MessageSignature::RSA_SHA256,
                inboundSignatureHeader: 'X-Jenga-Signature',
                outboundSignatureHeader: 'signature',
                pesaLink: true,
                paymentsPath: '/payments',
                statementsPath: '/statements',
                tokenPath: null,
                documented: false,
                source: 'Assumed. RSA SHA-256 signing with a merchant key and the "signature" and X-Jenga-Signature headers from moffhub/billing JengaProvider (Jenga API). Clearing code 68 (KBA). BIC EQBLKENA (SWIFT).',
                aliases: ['equity', 'equity bank', 'equity bank kenya', 'jenga'],
            ),
            'coop' => new BankProfile(
                key: 'coop',
                name: 'Co-operative Bank of Kenya',
                clearingCode: '11',
                bic: 'KCOOKENA',
                painVersion: Pain001Builder::V03,
                inboundScheme: MessageSignature::HMAC_SHA256,
                inboundSignatureHeader: 'X-Signature',
                outboundSignatureHeader: 'X-Signature',
                pesaLink: true,
                paymentsPath: '/payments',
                statementsPath: '/statements',
                tokenPath: '/token',
                documented: false,
                source: 'Assumed. OAuth2 client credentials token at /token and PesaLink as the default inter-bank transfer from moffhub/billing CoopBankProvider (Co-op Connect API). Clearing code 11 (KBA). BIC KCOOKENA (SWIFT).',
                aliases: ['coop', 'co-op', 'co-op bank', 'cooperative bank', 'co-operative bank', 'co-operative bank of kenya'],
            ),
            'ncba' => new BankProfile(
                key: 'ncba',
                name: 'NCBA Bank Kenya',
                clearingCode: '07',
                bic: 'CBAFKENX',
                painVersion: Pain001Builder::V03,
                inboundScheme: MessageSignature::HMAC_SHA256,
                inboundSignatureHeader: 'X-NCBA-Signature',
                outboundSignatureHeader: 'X-NCBA-Signature',
                pesaLink: true,
                paymentsPath: '/payments',
                statementsPath: '/statements',
                tokenPath: null,
                documented: false,
                source: 'Assumed. HMAC signature in X-NCBA-Signature and PesaLink as the default transfer from moffhub/billing NcbaProvider. Clearing code 07 (KBA, inherited from CBA). BIC CBAFKENX (SWIFT).',
                aliases: ['ncba', 'ncba bank', 'ncba bank kenya', 'cba', 'nic'],
            ),
        ];
    }

    public static function get(string $key): BankProfile
    {
        $profile = self::all()[strtolower(trim($key))] ?? null;

        if (! $profile instanceof BankProfile) {
            throw new InvalidArgumentException('Unsupported bank. Supported: '.implode(', ', array_keys(self::all())).'.');
        }

        return $profile;
    }

    /**
     * The clearing code for a bank as a payout destination names it: a two
     * digit code, a five digit sort code (bank and branch), or a known name.
     */
    public static function clearingCodeFor(string $bank): ?string
    {
        $bank = trim($bank);

        if (preg_match('/^\d{2}$/', $bank) === 1 || preg_match('/^\d{5}$/', $bank) === 1) {
            return $bank;
        }

        $name = strtolower($bank);

        foreach (self::all() as $profile) {
            if ($profile->key === $name || in_array($name, $profile->aliases, true)) {
                return $profile->clearingCode;
            }
        }

        return null;
    }
}
