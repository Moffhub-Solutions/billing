<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers\Support;

/**
 * THE ONE PLACE THE EQUITEL CONTRACT IS ASSUMED.
 *
 * Equitel (Equity's mobile wallet, "Eazzy") collections go through Equity's
 * Jenga API (https://developer.jengaapi.io). The Jenga portal is a rendered
 * site that could not be read automatically, so these shapes follow the Jenga
 * v3 conventions (token at /authentication/api/v3/authenticate/merchant with
 * an Api-Key header, an RSA `signature` header, status at
 * /v3-apis/transaction-api/v3.0/payments/{reference}) plus the Jenga STK/USSD
 * push for telco wallets. They MUST be confirmed against the Jenga
 * documentation of the merchant's own account. Only this class changes then.
 */
final class EquitelMapper
{
    public const TOKEN_PATH = '/authentication/api/v3/authenticate/merchant';

    public const PUSH_PATH = '/v3-apis/transaction-api/v3.0/stkussdpush/initiate';

    public const STATUS_PATH = '/v3-apis/transaction-api/v3.0/payments/';

    /**
     * @return array<string, mixed>
     */
    public static function pushBody(string $merchantAccount, string $merchantName, string $reference, int $minor, string $msisdn, string $callbackUrl): array
    {
        return [
            'merchant' => ['accountNumber' => $merchantAccount, 'countryCode' => 'KE', 'name' => $merchantName],
            'payment' => [
                'ref' => $reference,
                'amount' => number_format($minor / 100, 2, '.', ''),
                'currency' => 'KES',
                'telco' => 'Equitel',
                'mobileNumber' => $msisdn,
                'date' => gmdate('Y-m-d'),
                'callBackUrl' => $callbackUrl,
                'pushType' => 'STK',
            ],
        ];
    }

    /** The string the Jenga signature covers for a push (assumed): account + ref + mobile + telco + amount + currency. */
    public static function pushSignatureString(string $merchantAccount, string $reference, string $msisdn, string $amount): string
    {
        return $merchantAccount.$reference.$msisdn.'Equitel'.$amount.'KES';
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public static function accepted(array $response): bool
    {
        $status = $response['status'] ?? null;
        $code = $response['code'] ?? null;

        return $status === true
            || (is_string($status) && in_array(strtolower($status), ['success', 'pending', 'ok'], true))
            || (is_scalar($code) && (string) $code === '0');
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public static function transactionId(array $response): ?string
    {
        $data = $response['data'] ?? null;

        foreach ([$response['transactionId'] ?? null, is_array($data) ? ($data['transactionId'] ?? null) : null, $response['reference'] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** Normalised status: completed, failed or pending. */
    public static function state(mixed $raw): string
    {
        if ($raw === true) {
            return 'completed';
        }

        return match (strtolower(is_scalar($raw) ? (string) $raw : '')) {
            'completed', 'success', 'successful', 'paid' => 'completed',
            'failed', 'error', 'cancelled', 'canceled', 'rejected', 'expired' => 'failed',
            default => 'pending',
        };
    }

    /**
     * @param  array<array-key, mixed>  $data  a status answer or a callback
     * @return array{id: string|null, reference: string|null, status: mixed, amount: int|null, currency: string|null, message: string|null}
     */
    public static function read(array $data): array
    {
        $node = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $amount = $node['amount'] ?? null;

        return [
            'id' => self::string($node['transactionId'] ?? $node['transactionReference'] ?? null),
            'reference' => self::string($node['reference'] ?? $node['ref'] ?? $node['orderRef'] ?? null),
            'status' => $node['status'] ?? $node['transactionStatus'] ?? null,
            'amount' => is_numeric($amount) ? (int) round((float) $amount * 100) : null,
            'currency' => self::string($node['currency'] ?? null),
            'message' => self::string($node['message'] ?? $node['description'] ?? null),
        ];
    }

    private static function string(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
