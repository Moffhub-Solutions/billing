<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Security;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Exceptions\BankSignatureException;
use OpenSSLAsymmetricKey;

/**
 * Signing what we send and verifying what a bank sends, over the exact bytes
 * of the message body, carried in an HTTP header.
 *
 * Outbound: RSA with SHA-256 using the installation's signing key (the key
 * whose certificate the bank registered at onboarding), base64 in a header.
 *
 * Inbound, one of:
 * - `hmac_sha256`: HMAC-SHA256 of the body with a secret shared with the bank,
 *   hex or base64 in the header;
 * - `rsa_sha256`: an RSA SHA-256 signature by the bank's own key, checked
 *   against the bank certificate stored on the installation.
 *
 * Either way, a missing secret or certificate rejects every message: nothing
 * is ever accepted unverified.
 */
final class MessageSignature
{
    public const string HMAC_SHA256 = 'hmac_sha256';

    public const string RSA_SHA256 = 'rsa_sha256';

    /** @var list<string> */
    public const array SCHEMES = [self::HMAC_SHA256, self::RSA_SHA256];

    public static function sign(string $body, string $privateKeyPem, ?string $passphrase = null): string
    {
        $key = openssl_pkey_get_private($privateKeyPem, $passphrase ?? '');

        if (! $key instanceof OpenSSLAsymmetricKey) {
            throw new InvalidArgumentException('The signing key cannot be read (wrong format or passphrase).');
        }

        $signature = '';

        if (! openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new InvalidArgumentException('The message could not be signed.');
        }

        return base64_encode($signature);
    }

    /**
     * @param  array<string, string>  $headers
     *
     * @throws BankSignatureException
     */
    public static function verify(array $headers, string $body, string $scheme, string $headerName, ?string $secret, ?string $bankCertificate): void
    {
        $provided = self::header($headers, $headerName);

        if ($provided === null || trim($provided) === '') {
            throw new BankSignatureException('The bank notification is not signed.');
        }

        $provided = trim($provided);

        $valid = match ($scheme) {
            self::HMAC_SHA256 => self::hmacMatches($body, $provided, $secret),
            self::RSA_SHA256 => self::rsaMatches($body, $provided, $bankCertificate),
            default => false,
        };

        if (! $valid) {
            throw new BankSignatureException('The bank notification signature does not verify.');
        }
    }

    /**
     * The HMAC a sender with the shared secret would put in the header (hex).
     * Used by the sandbox to sign the notifications it simulates.
     */
    public static function hmac(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    private static function hmacMatches(string $body, string $provided, ?string $secret): bool
    {
        if ($secret === null || $secret === '') {
            return false;
        }

        $raw = hash_hmac('sha256', $body, $secret, true);

        return hash_equals(bin2hex($raw), strtolower($provided))
            || hash_equals(base64_encode($raw), $provided);
    }

    private static function rsaMatches(string $body, string $provided, ?string $bankCertificate): bool
    {
        if ($bankCertificate === null || trim($bankCertificate) === '') {
            return false;
        }

        $key = openssl_pkey_get_public($bankCertificate);
        $signature = base64_decode($provided, true);

        if (! $key instanceof OpenSSLAsymmetricKey || $signature === false) {
            return false;
        }

        return openssl_verify($body, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        $wanted = strtolower($name);

        foreach ($headers as $key => $value) {
            if (strtolower($key) === $wanted) {
                return $value;
            }
        }

        return null;
    }
}
