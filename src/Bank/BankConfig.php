<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Banks\BankProfile;
use Moffhub\Billing\Bank\Banks\BankProfiles;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Iso20022\Pain001Builder;
use Moffhub\Billing\Bank\Security\MessageSignature;

/**
 * An installation's settings, read once and checked, with the bank profile's
 * defaults filled in where the installation leaves a key empty.
 *
 * Fails closed: production needs an https base URL, a client certificate and
 * key, and the reference of the bank's certification sign-off; a webhook
 * without a secret or bank certificate is never accepted.
 */
final readonly class BankConfig
{
    public const string SANDBOX = 'sandbox';

    public const string PRODUCTION = 'production';

    public const string TRANSPORT_HTTPS = 'https';

    public const string TRANSPORT_SFTP = 'sftp';

    public const string TRANSPORT_MQ = 'mq';

    /** @var list<string> */
    public const array TRANSPORTS = [self::TRANSPORT_HTTPS, self::TRANSPORT_SFTP, self::TRANSPORT_MQ];

    /** CBK: EFT is capped below KES 1,000,000, so from there a transfer goes by RTGS. */
    public const int DEFAULT_RTGS_THRESHOLD_MINOR = 100_000_000;

    /** IPSL publishes PesaLink's per-transaction ceiling as KES 999,999. */
    public const int PESALINK_CEILING_MINOR = 99_999_900;

    public function __construct(
        public BankProfile $profile,
        public string $environment,
        public string $accountNumber,
        public string $accountName,
        public ?string $debtorBankCode,
        public ?string $debtorBic,
        public ?string $baseUrl,
        public ?string $clientCertificate,
        public ?string $clientKey,
        public ?string $clientKeyPassphrase,
        public ?string $caBundle,
        public ?string $signingKey,
        public ?string $signingKeyPassphrase,
        public ?string $bankCertificate,
        public ?string $webhookSecret,
        public string $webhookScheme,
        public string $webhookSignatureHeader,
        public string $outboundSignatureHeader,
        public string $painVersion,
        public string $paymentsPath,
        public string $statementsPath,
        public ?string $healthPath,
        public ?string $tokenPath,
        public ?string $apiKey,
        public ?string $apiSecret,
        public int $rtgsThreshold,
        public Rail $lowValueRail,
        public bool $pesaLink,
        public ?string $referencePattern,
        public ?string $certificationReference,
        public string $transport = self::TRANSPORT_HTTPS,
        public string $sftpOutbox = '/outbox',
        public string $sftpInbox = '/inbox',
        public string $mqOutQueue = 'PAYMENTS.OUT',
        public string $mqInQueue = 'PAYMENTS.IN',
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function from(array $config): self
    {
        $profile = BankProfiles::get(self::string($config, 'bank_name') ?? '');
        $environment = strtolower(self::string($config, 'environment') ?? self::SANDBOX);

        if (! in_array($environment, [self::SANDBOX, self::PRODUCTION], true)) {
            throw new InvalidArgumentException('Config [environment] must be sandbox or production.');
        }

        $account = self::string($config, 'account_number');

        if ($account === null) {
            throw new InvalidArgumentException('Required config key [account_number] must be a non-empty string.');
        }

        $scheme = self::string($config, 'webhook_signature_scheme') ?? $profile->inboundScheme;

        if (! in_array($scheme, MessageSignature::SCHEMES, true)) {
            throw new InvalidArgumentException('Config [webhook_signature_scheme] must be one of: '.implode(', ', MessageSignature::SCHEMES).'.');
        }

        $painVersion = self::string($config, 'pain_version') ?? $profile->painVersion;

        if (! in_array($painVersion, [Pain001Builder::V03, Pain001Builder::V09], true)) {
            throw new InvalidArgumentException('Config [pain_version] must be pain.001.001.03 or pain.001.001.09.');
        }

        $lowValueRail = Rail::tryFrom(strtolower(self::string($config, 'low_value_rail') ?? Rail::Eft->value));

        if (! in_array($lowValueRail, [Rail::Eft, Rail::PesaLink], true)) {
            throw new InvalidArgumentException('Config [low_value_rail] must be eft or pesalink.');
        }

        $pesaLink = self::bool($config, 'pesalink_enabled') ?? $profile->pesaLink;

        if ($lowValueRail === Rail::PesaLink && ! $pesaLink) {
            throw new InvalidArgumentException('Config [low_value_rail] is pesalink but PesaLink is not enabled for this bank.');
        }

        $threshold = self::string($config, 'rtgs_threshold');
        $rtgsThreshold = $threshold === null ? self::DEFAULT_RTGS_THRESHOLD_MINOR : (int) $threshold * 100;

        if ($rtgsThreshold <= 0) {
            throw new InvalidArgumentException('Config [rtgs_threshold] must be a positive amount in KES.');
        }

        $pattern = self::string($config, 'reference_pattern');

        if ($pattern !== null && @preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('Config [reference_pattern] is not a valid regular expression.');
        }

        $transport = strtolower(self::string($config, 'transport') ?? self::TRANSPORT_HTTPS);

        if (! in_array($transport, self::TRANSPORTS, true)) {
            throw new InvalidArgumentException('Config [transport] must be one of: '.implode(', ', self::TRANSPORTS).'.');
        }

        $bankConfig = new self(
            profile: $profile,
            environment: $environment,
            accountNumber: $account,
            accountName: self::string($config, 'account_name') ?? 'County Revenue Account',
            debtorBankCode: self::string($config, 'bank_code') ?? $profile->clearingCode,
            debtorBic: self::string($config, 'bic') ?? $profile->bic,
            baseUrl: self::string($config, 'base_url'),
            clientCertificate: self::string($config, 'client_certificate'),
            clientKey: self::string($config, 'client_key'),
            clientKeyPassphrase: self::string($config, 'client_key_passphrase'),
            caBundle: self::string($config, 'ca_bundle'),
            signingKey: self::string($config, 'signing_key'),
            signingKeyPassphrase: self::string($config, 'signing_key_passphrase'),
            bankCertificate: self::string($config, 'bank_certificate'),
            webhookSecret: self::string($config, 'webhook_secret'),
            webhookScheme: $scheme,
            webhookSignatureHeader: self::string($config, 'webhook_signature_header') ?? $profile->inboundSignatureHeader,
            outboundSignatureHeader: self::string($config, 'signature_header') ?? $profile->outboundSignatureHeader,
            painVersion: $painVersion,
            paymentsPath: self::string($config, 'payments_path') ?? $profile->paymentsPath,
            statementsPath: self::string($config, 'statements_path') ?? $profile->statementsPath,
            healthPath: self::string($config, 'health_path'),
            tokenPath: self::string($config, 'token_path') ?? $profile->tokenPath,
            apiKey: self::string($config, 'api_key'),
            apiSecret: self::string($config, 'api_secret'),
            rtgsThreshold: $rtgsThreshold,
            lowValueRail: $lowValueRail,
            pesaLink: $pesaLink,
            referencePattern: $pattern,
            certificationReference: self::string($config, 'certification_reference'),
            transport: $transport,
            sftpOutbox: self::string($config, 'sftp_outbox') ?? '/outbox',
            sftpInbox: self::string($config, 'sftp_inbox') ?? '/inbox',
            mqOutQueue: self::string($config, 'mq_out_queue') ?? 'PAYMENTS.OUT',
            mqInQueue: self::string($config, 'mq_in_queue') ?? 'PAYMENTS.IN',
        );

        if ($bankConfig->isProduction()) {
            $bankConfig->assertProductionReady();
        }

        return $bankConfig;
    }

    public function isSandbox(): bool
    {
        return $this->environment === self::SANDBOX;
    }

    public function isProduction(): bool
    {
        return $this->environment === self::PRODUCTION;
    }

    private function assertProductionReady(): void
    {
        $required = ['certification_reference' => $this->certificationReference];

        if ($this->transport === self::TRANSPORT_HTTPS) {
            $required = [
                'base_url' => $this->baseUrl,
                'client_certificate' => $this->clientCertificate,
                'client_key' => $this->clientKey,
            ] + $required;
        }

        foreach ($required as $key => $value) {
            if ($value === null) {
                throw new InvalidArgumentException("Required config key [{$key}] must be set for production.");
            }
        }

        if ($this->transport === self::TRANSPORT_HTTPS && ! str_starts_with((string) $this->baseUrl, 'https://')) {
            throw new InvalidArgumentException('Config [base_url] must be an https URL.');
        }

        if ($this->debtorBankCode === null && $this->debtorBic === null) {
            throw new InvalidArgumentException('Config [bank_code] or [bic] is required for the generic profile.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function string(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function bool(array $config, string $key): ?bool
    {
        $value = $config[$key] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return null;
    }
}
