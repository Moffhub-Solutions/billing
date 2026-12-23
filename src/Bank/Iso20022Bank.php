<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Moffhub\Billing\Bank\Banks\BankProfiles;
use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Data\BankInstructionResult;
use Moffhub\Billing\Bank\Data\BankNotification;
use Moffhub\Billing\Bank\Data\ChannelHealth;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\Statement;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Data\TransferInstruction;
use Moffhub\Billing\Bank\Data\TransferStatus;
use Moffhub\Billing\Bank\Exceptions\BankException;
use Moffhub\Billing\Bank\Exceptions\BankSignatureException;
use Moffhub\Billing\Bank\Iso20022\CamtParser;
use Moffhub\Billing\Bank\Iso20022\Pain001Builder;
use Moffhub\Billing\Bank\Iso20022\Pain002Parser;
use Moffhub\Billing\Bank\Iso20022\Xml;
use Moffhub\Billing\Bank\Mt940\Mt940Parser;
use Moffhub\Billing\Bank\Security\MessageSignature;
use Moffhub\Billing\Bank\Support\References;
use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\HttpsTransport;
use Moffhub\Billing\Bank\Transport\MqTransport;
use Moffhub\Billing\Bank\Transport\SandboxBank;
use Moffhub\Billing\Bank\Transport\SandboxMessageQueue;
use Moffhub\Billing\Bank\Transport\SandboxSftpClient;
use Moffhub\Billing\Bank\Transport\SftpTransport;
use Moffhub\Billing\Bank\Transport\UnconfiguredMessageQueue;
use Moffhub\Billing\Bank\Transport\UnconfiguredSftpClient;
use Throwable;

/**
 * Bank host-to-host over ISO 20022: a county's collection account at a bank.
 *
 * Canonical home of the code PayOrchestra's `bank-settlement` connector grew
 * (see docs/BANK_HOST_TO_HOST.md). Behaviour is the same:
 *
 * Out: instructions as pain.001 credit transfers on RTGS, EFT, PesaLink or an
 * internal transfer, chosen by amount and destination. The bank answers with
 * pain.002 status reports, at once or later as a push.
 *
 * In: camt.054 debit and credit notifications. A credit names the bill the
 * payer typed (BankNotification::unsolicitedCredit); a debit or a returned
 * debit reports on a payout.
 *
 * Statements: camt.053 (and MT940), uploaded or fetched.
 *
 * `environment: sandbox` swaps the bank for the in-process SandboxBank (or its
 * SFTP/MQ twins), so demos and tests run with no bank, no network and no
 * money. Production refuses to start without mutual TLS material and the
 * bank's certification reference.
 *
 * Sources for the messages: ISO 20022 message definitions pain.001.001.03/.09,
 * pain.002.001.03, camt.053.001.02 to .08 and camt.054 (iso20022.org); CBK
 * KEPSS (RTGS) and the KBA EFT ceiling; IPSL PesaLink limits. Bank profiles are
 * assumptions until a bank signs off its test cycle.
 */
final class Iso20022Bank implements BankHostToHost
{
    private readonly BankConfig $bank;

    private readonly BankTransport $transport;

    /**
     * @param  array<string, mixed>  $config  as BankConfig::from reads them
     * @param  BankTransport|null  $transportOverride  a transport the host supplies (a bound SFTP or MQ client, or a test double)
     */
    public function __construct(array $config, ?BankTransport $transportOverride = null)
    {
        $this->bank = BankConfig::from($config);
        $this->transport = $transportOverride ?? $this->makeTransport($this->bank);
    }

    public function disburse(BankInstruction $instruction): BankInstructionResult
    {
        $bank = $this->bank;
        $transfer = $this->transferFor($bank, $instruction);

        $body = (new Pain001Builder($bank->painVersion))->build(
            transfer: $transfer,
            debtorName: $bank->accountName,
            debtorAccount: $bank->accountNumber,
            debtorBankCode: $bank->debtorBankCode,
            debtorBic: $bank->debtorBic,
        );

        $headers = ['Content-Type' => 'application/xml', 'Accept' => 'application/xml'];

        if ($bank->signingKey !== null) {
            $headers[$bank->outboundSignatureHeader] = MessageSignature::sign($body, $bank->signingKey, $bank->signingKeyPassphrase);
        }

        // From here the bank may have the instruction: every failure is an
        // unknown outcome (BankTransportException), never "not sent".
        $response = $this->transport->send('POST', $bank->paymentsPath, $body, $headers);

        $channelData = [
            'rail' => $transfer->rail->value,
            'message_id' => $transfer->messageId,
            'end_to_end_id' => $transfer->endToEndId,
        ];

        if ($response->status === 409 || $response->status >= 500 || $response->status === 0) {
            // 409: the bank already holds this message id, so an earlier try
            // may have gone through. Only the bank's report can say.
            throw new BankTransportException('The bank did not confirm the transfer (HTTP '.$response->status.'); its outcome is unknown.');
        }

        if (! $response->successful()) {
            return new BankInstructionResult(
                reference: $instruction->reference,
                messageId: $transfer->messageId,
                status: TransferStatus::FAILED,
                rail: $transfer->rail,
                failureReason: 'The bank refused the transfer (HTTP '.$response->status.').',
                channelData: $channelData,
            );
        }

        $status = $this->synchronousStatus($response->body);

        if ($status instanceof TransferStatus && $status->bankReference !== null) {
            $channelData['bank_reference'] = $status->bankReference;
        }

        return new BankInstructionResult(
            reference: $instruction->reference,
            messageId: $transfer->messageId,
            status: $status?->outcome() ?? TransferStatus::PENDING,
            bankReference: $status?->bankReference,
            rail: $transfer->rail,
            failureReason: $status?->failureReason(),
            channelData: $channelData,
        );
    }

    public function handleNotification(array $headers, string $body): BankNotification
    {
        $bank = $this->bank;

        if (trim($body) === '') {
            throw new BankSignatureException('A bank notification must be an XML body.');
        }

        // Verified over the exact bytes received, before anything is parsed.
        MessageSignature::verify($headers, $body, $bank->webhookScheme, $bank->webhookSignatureHeader, $bank->webhookSecret, $bank->bankCertificate);

        try {
            $document = Xml::load($body);

            if (Pain002Parser::isPain002($document)) {
                return $this->statusNotification((new Pain002Parser)->parseDocument($document));
            }

            if (CamtParser::kind($document) === 'camt.054') {
                return $this->movementNotification((new CamtParser($bank->referencePattern))->parseDocument($document), $bank);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new BankSignatureException('The bank notification cannot be read: '.$invalid->getMessage(), 0, $invalid);
        }

        throw new BankSignatureException('Only camt.054 notifications and pain.002 status reports are accepted.');
    }

    public function readStatement(string $contents): Statement
    {
        $trimmed = ltrim((string) preg_replace('/^\xEF\xBB\xBF/', '', $contents));

        if (str_starts_with($trimmed, '<')) {
            $document = Xml::load($trimmed);

            if (CamtParser::kind($document) === null) {
                throw new InvalidArgumentException('The XML file is not a camt.053 statement.');
            }

            return (new CamtParser($this->bank->referencePattern))->parseDocument($document);
        }

        if (Mt940Parser::looksLikeMt940($trimmed)) {
            return (new Mt940Parser($this->bank->referencePattern))->parse($trimmed);
        }

        throw new InvalidArgumentException('The file is neither a camt.053 (XML) nor an MT940 statement.');
    }

    public function fetchStatement(string $from, string $to): Statement
    {
        $bank = $this->bank;

        foreach ([$from, $to] as $date) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                throw new InvalidArgumentException('Statement dates must be YYYY-MM-DD.');
            }
        }

        $response = $this->transport->send('GET', $bank->statementsPath, '', ['Accept' => 'application/xml'], [
            'account' => $bank->accountNumber,
            'from' => $from,
            'to' => $to,
        ]);

        if (! $response->successful()) {
            throw new BankTransportException('The bank did not return the statement (HTTP '.$response->status.').');
        }

        try {
            return $this->readStatement($response->body);
        } catch (InvalidArgumentException $invalid) {
            throw new BankTransportException('The bank statement cannot be read: '.$invalid->getMessage(), 0, $invalid);
        }
    }

    public function channelHealth(): ChannelHealth
    {
        $bank = $this->bank;

        if ($bank->isSandbox()) {
            return new ChannelHealth('healthy', 'Sandbox: a simulated bank. No money moves.');
        }

        if ($bank->healthPath === null) {
            return new ChannelHealth('unknown', 'Not probed: the bank publishes no health endpoint for this installation (set health_path).');
        }

        $started = microtime(true);

        try {
            $response = $this->transport->send('GET', $bank->healthPath, '', ['Accept' => '*/*']);
        } catch (Throwable $e) {
            return new ChannelHealth('down', 'The bank host-to-host channel cannot be reached ('.(new \ReflectionClass($e))->getShortName().').');
        }

        $latency = (microtime(true) - $started) * 1000;

        return $response->successful()
            ? new ChannelHealth('healthy', null, $latency)
            : new ChannelHealth('down', 'The bank answered HTTP '.$response->status.'.', $latency);
    }

    public function describe(): array
    {
        $bank = $this->bank;

        return [
            'bank' => $bank->profile->key,
            'bank_name' => $bank->profile->name,
            'environment' => $bank->environment,
            'account_number' => $bank->accountNumber,
            'profile_documented' => $bank->profile->documented,
            'profile_source' => $bank->profile->source,
            'pain_version' => $bank->painVersion,
            'transport' => $bank->transport,
            'webhook_signature_scheme' => $bank->webhookScheme,
            'pesalink' => $bank->pesaLink,
            'rtgs_threshold' => $bank->rtgsThreshold,
        ];
    }

    /**
     * The shape a host reads an unsolicited credit from.
     *
     * @return array<string, string|null>
     */
    public static function unsolicitedCredit(StatementEntry $entry, ?string $accountNumber = null): array
    {
        return [
            'transaction_id' => $entry->bankReference,
            'account_number' => $accountNumber,
            'account_reference' => $entry->accountReference,
            'payer_name' => $entry->counterpartyName,
            'payer_identifier' => $entry->counterpartyAccount,
            'channel' => 'bank_transfer',
            'rail' => $entry->rail?->value,
            'booked_at' => $entry->bookingDate,
            'value_date' => $entry->valueDate,
            'end_to_end_id' => $entry->endToEndId,
            'narrative' => $entry->narrative,
        ];
    }

    private function transferFor(BankConfig $bank, BankInstruction $instruction): TransferInstruction
    {
        if (strtoupper($instruction->currency) !== 'KES') {
            throw new BankException('Only KES transfers are supported.');
        }

        if ($instruction->amountMinor <= 0) {
            throw new BankException('A transfer must be for more than zero.');
        }

        $metadata = $instruction->metadata;
        $isPhone = ($metadata['destination_type'] ?? null) === 'mobile_wallet' || ($metadata['recipient_type'] ?? null) === 'phone';
        $creditorAccount = trim($instruction->recipientIdentifier);

        if ($isPhone) {
            $creditorAccount = $this->msisdn($creditorAccount);
        } elseif (preg_match('/^[A-Za-z0-9\-]{4,34}$/', $creditorAccount) !== 1) {
            throw new BankException('The destination account number is not a bank account number.');
        }

        $creditorBankCode = null;

        foreach (['bank_code', 'destination_provider'] as $key) {
            if (is_string($metadata[$key] ?? null) && $metadata[$key] !== '') {
                $creditorBankCode = BankProfiles::clearingCodeFor($metadata[$key]);

                if ($creditorBankCode !== null) {
                    break;
                }
            }
        }

        $creditorBic = is_string($metadata['bic'] ?? null) && $metadata['bic'] !== '' ? $metadata['bic'] : null;
        $rail = $this->rail($bank, $instruction, $creditorBankCode, $isPhone);

        if ($rail !== Rail::Internal && $rail !== Rail::PesaLink && $creditorBankCode === null && $creditorBic === null) {
            // Refused before sending: never guess which bank an account is at.
            throw new BankException('The destination bank is not known (send bank_code or a destination provider the driver recognises).');
        }

        $reference = $instruction->reference;
        $endToEnd = References::endToEnd($reference);

        return new TransferInstruction(
            messageId: References::messageId($reference),
            paymentInformationId: $endToEnd,
            endToEndId: $endToEnd,
            amount: $instruction->amountMinor,
            currency: 'KES',
            rail: $rail,
            creditorName: $instruction->recipientName ?? 'Beneficiary',
            creditorAccount: $creditorAccount,
            creditorBankCode: $creditorBankCode,
            creditorBic: $creditorBic,
            remittance: $instruction->reason ?? $reference,
            executionDate: (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d'),
            creditorIsPhone: $isPhone,
        );
    }

    /**
     * Which rail: a rail the caller asked for when the bank and the amount
     * allow it; otherwise a phone number goes by PesaLink, the same bank by
     * internal transfer, from the RTGS threshold by RTGS, and below it by the
     * installation's low value rail.
     */
    private function rail(BankConfig $bank, BankInstruction $instruction, ?string $creditorBankCode, bool $isPhone): Rail
    {
        $amount = $instruction->amountMinor;
        $requested = is_string($instruction->metadata['rail'] ?? null) ? Rail::tryFrom(strtolower($instruction->metadata['rail'])) : null;
        $sameBank = $creditorBankCode !== null && $bank->debtorBankCode !== null && str_starts_with($creditorBankCode, substr($bank->debtorBankCode, 0, 2));

        $rail = match (true) {
            $requested instanceof Rail => $requested,
            $isPhone => Rail::PesaLink,
            $sameBank => Rail::Internal,
            $amount >= $bank->rtgsThreshold => Rail::Rtgs,
            default => $bank->lowValueRail,
        };

        if ($rail === Rail::PesaLink && (! $bank->pesaLink || $amount > BankConfig::PESALINK_CEILING_MINOR)) {
            throw new BankException($bank->pesaLink ? 'The amount is above the PesaLink limit of KES 999,999.' : 'PesaLink is not enabled for this bank.');
        }

        if ($rail === Rail::Eft && $amount >= $bank->rtgsThreshold) {
            throw new BankException('An amount from the RTGS threshold cannot go by EFT.');
        }

        if ($rail === Rail::Internal && ! $sameBank) {
            throw new BankException('An internal transfer needs a destination at the same bank.');
        }

        return $rail;
    }

    private function msisdn(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        if (preg_match('/^(?:254|0)?([17]\d{8})$/', $digits, $match) !== 1) {
            throw new BankException('The destination phone number is not a Kenyan mobile number.');
        }

        return '254'.$match[1];
    }

    private function synchronousStatus(string $body): ?TransferStatus
    {
        if (trim($body) === '' || ! str_starts_with(ltrim($body), '<')) {
            return null;
        }

        try {
            $document = Xml::load($body);

            return Pain002Parser::isPain002($document) ? ((new Pain002Parser)->parseDocument($document)[0] ?? null) : null;
        } catch (InvalidArgumentException) {
            // An acknowledgement the driver cannot read is not a status.
            return null;
        }
    }

    /**
     * @param  list<TransferStatus>  $statuses
     */
    private function statusNotification(array $statuses): BankNotification
    {
        if (count($statuses) !== 1) {
            throw new InvalidArgumentException('A status report must be about one transfer (the driver sends one per message).');
        }

        $status = $statuses[0];
        $reference = $status->originalEndToEndId ?? $status->originalPaymentInformationId ?? $status->originalMessageId;

        return new BankNotification(
            kind: BankNotification::PAIN002,
            reference: References::platformReference($reference),
            bankReference: $status->bankReference ?? $status->originalMessageId,
            status: $status->outcome(),
            failureReason: $status->failureReason(),
            payload: [
                'message' => 'pain.002',
                'iso_status' => $status->isoCode,
                'reason_code' => $status->reasonCode,
                'original_message_id' => $status->originalMessageId,
            ],
        );
    }

    private function movementNotification(Statement $notification, BankConfig $bank): BankNotification
    {
        if (count($notification->entries) !== 1) {
            // Real time notifications carry one movement each. A batched one
            // is refused (its movements are picked up by the camt.053
            // statement import) rather than half processed.
            throw new InvalidArgumentException(sprintf('A camt.054 must carry exactly one movement; this one has %d. Configure single-transaction notifications at the bank; the statement import reconciles the rest.', count($notification->entries)));
        }

        $entry = $notification->entries[0];

        if ($notification->accountNumber !== null && preg_replace('/\D/', '', $notification->accountNumber) !== preg_replace('/\D/', '', $bank->accountNumber)) {
            throw new InvalidArgumentException('The notification is for another account.');
        }

        $status = $entry->status === 'BOOK' ? TransferStatus::COMPLETED : TransferStatus::PENDING;

        // A payout leaving the account, or coming back.
        if ($entry->direction === Direction::Debit || $entry->reversal) {
            return new BankNotification(
                kind: BankNotification::CAMT054,
                reference: References::platformReference($entry->endToEndId ?? $entry->bankReference),
                bankReference: $entry->bankReference,
                status: $entry->reversal ? TransferStatus::FAILED : $status,
                amountMinor: $entry->amount,
                currency: $entry->currency,
                failureReason: $entry->reversal ? 'The bank returned the transfer.' : null,
                payload: ['message' => 'camt.054', 'movement' => $entry->toArray()],
            );
        }

        // Money in that nothing of ours asked for: the bill reference the
        // payer gave is the account the host files it under.
        return new BankNotification(
            kind: BankNotification::CAMT054,
            reference: $entry->accountReference ?? $entry->endToEndId ?? $entry->bankReference,
            bankReference: $entry->bankReference,
            status: $status,
            amountMinor: $entry->amount,
            currency: $entry->currency,
            payload: ['message' => 'camt.054'],
            unsolicitedCredit: self::unsolicitedCredit($entry, $notification->accountNumber ?? $bank->accountNumber),
        );
    }

    private function makeTransport(BankConfig $bank): BankTransport
    {
        if ($bank->transport === BankConfig::TRANSPORT_SFTP) {
            return new SftpTransport($bank->isSandbox() ? new SandboxSftpClient($bank->accountNumber) : new UnconfiguredSftpClient, $bank->sftpOutbox, $bank->sftpInbox);
        }

        if ($bank->transport === BankConfig::TRANSPORT_MQ) {
            return new MqTransport($bank->isSandbox() ? new SandboxMessageQueue($bank->accountNumber) : new UnconfiguredMessageQueue, $bank->mqOutQueue, $bank->mqInQueue);
        }

        if ($bank->isSandbox()) {
            return new SandboxBank($bank->accountNumber);
        }

        return new HttpsTransport(
            baseUrl: (string) $bank->baseUrl,
            clientCertificate: $bank->clientCertificate,
            clientKey: $bank->clientKey,
            clientKeyPassphrase: $bank->clientKeyPassphrase,
            caBundle: $bank->caBundle,
            tokenPath: $bank->tokenPath,
            clientId: $bank->apiKey,
            clientSecret: $bank->apiSecret,
        );
    }
}
