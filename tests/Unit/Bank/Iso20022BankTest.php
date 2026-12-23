<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Exceptions\BankException;
use Moffhub\Billing\Bank\Exceptions\BankSignatureException;
use Moffhub\Billing\Bank\Iso20022\Xml;
use Moffhub\Billing\Bank\Iso20022Bank;
use Moffhub\Billing\Bank\Security\MessageSignature;
use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\SandboxMessages;
use Moffhub\Billing\Bank\Transport\TransportResponse;
use PHPUnit\Framework\TestCase;

final class Iso20022BankTest extends TestCase
{
    private const string SECRET = 'county-shared-secret';

    private const string ACCOUNT = '1100223344';

    private const string BATCH = '0f8fad5b-d9cb-469f-a165-70867728950e';

    /**
     * @param  array<string, mixed>  $extra
     */
    private function connector(array $extra = [], ?RecordingTransport $transport = null): BankHostToHost
    {
        return new Iso20022Bank($extra + [
            'bank_name' => 'equity',
            'environment' => 'sandbox',
            'account_number' => self::ACCOUNT,
            'account_name' => 'Trans Nzoia County Revenue',
            'webhook_secret' => self::SECRET,
            'webhook_signature_scheme' => 'hmac_sha256',
            'webhook_signature_header' => 'X-Signature',
        ], $transport);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function payout(int $amount = 5_000_000, array $metadata = ['destination_provider' => 'kcb'], string $account = '1234567890'): BankInstruction
    {
        return new BankInstruction(self::BATCH, $amount, 'KES', $account, 'Trans Nzoia County Treasury', 'Settlement batch '.self::BATCH, $metadata);
    }

    /**
     * @return array<string, string>
     */
    private function signed(string $body): array
    {
        return ['x-signature' => MessageSignature::hmac($body, self::SECRET)];
    }

    private function credit(string $reference = 'LR-2026-0001', int $amount = 1_250_050, string $bankReference = 'FT26335AB12C', bool $reversal = false, Direction $direction = Direction::Credit, ?string $endToEnd = null): string
    {
        return SandboxMessages::notification(self::ACCOUNT, new StatementEntry(
            direction: $direction,
            amount: $amount,
            currency: 'KES',
            bookingDate: '2026-12-01',
            valueDate: '2026-12-01',
            bankReference: $bankReference,
            endToEndId: $endToEnd,
            accountReference: $reference,
            counterpartyName: 'JANE WANJIKU',
            counterpartyAccount: '0712345678901',
            narrative: 'Land rates',
            rail: Rail::PesaLink,
            reversal: $reversal,
        ));
    }

    public function test_the_sandbox_settles_a_payout_and_answers_like_a_bank(): void
    {
        $response = $this->connector()->disburse($this->payout());

        $this->assertSame('completed', $response->status);
        $this->assertSame('PO0F8FAD5BD9CB469FA16570867728950E', $response->messageId);
        $this->assertSame('eft', $response->channelData['rail'] ?? null);
        $bankReference = $response->bankReference;
        $this->assertIsString($bankReference);
        $this->assertStringStartsWith('SBX', $bankReference);
        $this->assertNull($response->failureReason);
    }

    public function test_the_sandbox_rejects_on_ninety_nine_cents_and_holds_on_thirteen(): void
    {
        $rejected = $this->connector()->disburse($this->payout(1_000_099));
        $this->assertSame('failed', $rejected->status);
        $this->assertStringContainsString('AC04', (string) $rejected->failureReason);

        $pending = $this->connector()->disburse($this->payout(1_000_013));
        $this->assertSame('pending', $pending->status);
    }

    public function test_a_payout_is_a_pain001_signed_and_sent_to_the_payments_path(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $public = openssl_pkey_get_details($key)['key'] ?? '';
        $this->assertIsString($pem);

        $transport = new RecordingTransport(new TransportResponse(202, ''));
        $response = $this->connector(['signing_key' => $pem, 'payments_path' => '/h2h/v1/payments'], $transport)
            ->disburse($this->payout(120_000_000));

        $this->assertSame('pending', $response->status);
        $sent = $transport->last();
        $this->assertSame('POST', $sent['method']);
        $this->assertSame('/h2h/v1/payments', $sent['path']);
        $this->assertSame('application/xml', $sent['headers']['Content-Type']);

        // Equity's profile signs in the "signature" header (assumed, see BankProfiles).
        $signature = base64_decode($sent['headers']['signature'], true);
        $this->assertIsString($signature);
        $this->assertSame(1, openssl_verify($sent['body'], $signature, $public, OPENSSL_ALGO_SHA256));

        $document = Xml::load($sent['body']);
        $this->assertSame('1200000.00', Xml::text($document->documentElement ?? $document, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/Amt/InstdAmt'));
        $this->assertSame('EQBLKENA', Xml::text($document->documentElement ?? $document, 'CstmrCdtTrfInitn/PmtInf/DbtrAgt/FinInstnId/BIC'));
        $this->assertSame('01', Xml::text($document->documentElement ?? $document, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/CdtrAgt/FinInstnId/ClrSysMmbId/MmbId'));
        $this->assertSame('RTGS', Xml::text($document->documentElement ?? $document, 'CstmrCdtTrfInitn/PmtInf/PmtTpInf/LclInstrm/Prtry'));
    }

    public function test_the_rail_follows_amount_bank_and_destination(): void
    {
        $rail = function (int $amount, array $metadata, array $config = [], string $account = '1234567890'): string {
            $transport = new RecordingTransport(new TransportResponse(202, ''));
            $this->connector($config, $transport)->disburse($this->payout($amount, $metadata, $account));

            return (string) Xml::text(Xml::load($transport->last()['body'])->documentElement ?? Xml::load($transport->last()['body']), 'CstmrCdtTrfInitn/PmtInf/PmtTpInf/LclInstrm/Prtry');
        };

        $this->assertSame('RTGS', $rail(100_000_000, ['destination_provider' => 'kcb']));
        $this->assertSame('EFT', $rail(99_999_999, ['destination_provider' => 'KCB Bank']));
        $this->assertSame('PESALINK', $rail(5_000_000, ['destination_provider' => 'kcb'], ['low_value_rail' => 'pesalink']));
        $this->assertSame('INTERNAL', $rail(500_000_000, ['destination_provider' => 'equity']));
        $this->assertSame('PESALINK', $rail(5_000_000, ['destination_type' => 'mobile_wallet'], [], '0712 345 678'));
        $this->assertSame('RTGS', $rail(5_000_000, ['bank_code' => '11', 'rail' => 'rtgs']));
    }

    public function test_a_payout_that_cannot_be_sent_is_refused_before_anything_leaves(): void
    {
        foreach ([
            [$this->payout(5_000_000, []), 'destination bank is not known'],
            [$this->payout(100_000_000, ['destination_type' => 'mobile_wallet'], '0712345678'), 'PesaLink limit'],
            [$this->payout(100_000_000, ['destination_provider' => 'kcb', 'rail' => 'eft']), 'cannot go by EFT'],
            [$this->payout(5_000_000, ['destination_provider' => 'kcb', 'rail' => 'internal']), 'same bank'],
            [$this->payout(5_000_000, ['destination_provider' => 'kcb'], 'not an account!'), 'not a bank account'],
            [new BankInstruction(self::BATCH, 100, 'USD', '1234567890', 'X', null, ['bank_code' => '01']), 'Only KES'],
        ] as [$request, $message]) {
            $transport = new RecordingTransport;

            try {
                $this->connector([], $transport)->disburse($request);
                $this->fail('Expected a refusal: '.$message);
            } catch (BankException $e) {
                // A plain BankException: the backbone releases the payout.
                $this->assertSame(BankException::class, $e::class);
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertSame([], $transport->sent);
            }
        }
    }

    public function test_a_timeout_or_duplicate_leaves_the_outcome_unknown_and_a_refusal_fails(): void
    {
        foreach ([new BankTransportException('timed out'), new TransportResponse(409, 'duplicate'), new TransportResponse(503, '')] as $answer) {
            try {
                $this->connector([], new RecordingTransport($answer))->disburse($this->payout());
                $this->fail('An unanswered transfer must be unknown, not failed.');
            } catch (BankTransportException) {
                $this->addToAssertionCount(1);
            }
        }

        $refused = $this->connector([], new RecordingTransport(new TransportResponse(422, 'bad account')))->disburse($this->payout());
        $this->assertSame('failed', $refused->status);
        $this->assertStringContainsString('422', (string) $refused->failureReason);
    }

    public function test_a_signed_credit_notification_becomes_an_unsolicited_credit_for_the_bill_reference(): void
    {
        $body = $this->credit();
        $result = $this->connector()->handleNotification($this->signed($body), $body);

        $this->assertSame('LR-2026-0001', $result->reference);
        $this->assertSame('FT26335AB12C', $result->bankReference);
        $this->assertSame('completed', $result->status);
        $this->assertSame(1_250_050, $result->amountMinor);
        $this->assertSame('KES', $result->currency);
        $this->assertSame([
            'transaction_id' => 'FT26335AB12C',
            'account_number' => self::ACCOUNT,
            'account_reference' => 'LR-2026-0001',
            'payer_name' => 'JANE WANJIKU',
            'payer_identifier' => '0712345678901',
            'channel' => 'bank_transfer',
            'rail' => 'pesalink',
            'booked_at' => '2026-12-01',
            'value_date' => '2026-12-01',
            'end_to_end_id' => null,
            'narrative' => 'LR-2026-0001 Land rates',
        ], $result->unsolicitedCredit);
    }

    public function test_a_reference_pattern_finds_the_bill_in_free_text(): void
    {
        $body = $this->credit('PAYMENT FOR BILL lr-2026-0042 THANKS');
        $result = $this->connector(['reference_pattern' => '/\b(LR-\d{4}-\d{4})\b/i'])->handleNotification($this->signed($body), $body);

        $this->assertSame('LR-2026-0042', $result->reference);
    }

    public function test_unsigned_forged_or_misaddressed_notifications_are_rejected(): void
    {
        $body = $this->credit();
        $connector = $this->connector();

        foreach ([
            [[], $body],
            [['x-signature' => MessageSignature::hmac($body, 'wrong-secret')], $body],
            [$this->signed($body), str_replace('1250050', '9250050', str_replace('12500.50', '92500.50', $body))],
            [$this->signed(''), ''],
        ] as [$headers, $payload]) {
            try {
                $connector->handleNotification($headers, $payload);
                $this->fail('A notification that does not verify must be rejected.');
            } catch (BankSignatureException) {
                $this->addToAssertionCount(1);
            }
        }

        // No secret configured: nothing is ever accepted.
        $noSecret = $this->connector(['webhook_secret' => '']);
        $this->expectException(BankSignatureException::class);
        $noSecret->handleNotification($this->signed($body), $body);
    }

    public function test_a_notification_for_another_account_or_with_many_movements_is_refused(): void
    {
        $other = SandboxMessages::notification('9999999999', new StatementEntry(Direction::Credit, 100, 'KES', '2026-12-01', null, 'FT1', null, 'LR-1'));
        $many = str_replace('</Ntfctn>', preg_replace('/^.*(<Ntry>.*<\/Ntry>).*$/s', '$1', $this->credit()).'</Ntfctn>', $this->credit());

        foreach ([$other, (string) $many, '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>', '<Document><Unknown/></Document>'] as $body) {
            try {
                $this->connector()->handleNotification($this->signed($body), $body);
                $this->fail('Expected a refusal.');
            } catch (BankSignatureException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rsa_signed_notifications_verify_against_the_bank_certificate(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $this->assertIsString($pem);
        $public = (string) (openssl_pkey_get_details($key)['key'] ?? '');

        $body = $this->credit();
        $connector = $this->connector(['bank_name' => 'kcb', 'webhook_signature_scheme' => '', 'webhook_signature_header' => '', 'bank_certificate' => $public]);
        $result = $connector->handleNotification(['X-KCB-Signature' => MessageSignature::sign($body, $pem)], $body);

        $this->assertSame('LR-2026-0001', $result->reference);

        $this->expectException(BankSignatureException::class);
        $connector->handleNotification(['X-KCB-Signature' => base64_encode('forged')], $body);
    }

    public function test_a_status_report_names_the_payout_by_its_batch(): void
    {
        $settled = SandboxMessages::statusReport('PO0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', 'ACSC', null, null, 'FT26335ZZ');
        $result = $this->connector()->handleNotification($this->signed($settled), $settled);

        $this->assertSame(self::BATCH, $result->reference);
        $this->assertSame('FT26335ZZ', $result->bankReference);
        $this->assertSame('completed', $result->status);

        $rejected = SandboxMessages::statusReport('PO0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', 'RJCT', 'AC01', 'Incorrect account number');
        $failed = $this->connector()->handleNotification($this->signed($rejected), $rejected);

        $this->assertSame('failed', $failed->status);
        $this->assertSame('Rejected by the bank: AC01 Incorrect account number', $failed->failureReason);

        $accepted = SandboxMessages::statusReport('PO1', 'X', '0F8FAD5BD9CB469FA16570867728950E', 'ACSP');
        $this->assertSame('pending', $this->connector()->handleNotification($this->signed($accepted), $accepted)->status);
    }

    public function test_a_debit_notification_confirms_a_payout_and_a_returned_transfer_fails_it(): void
    {
        $debit = $this->credit('PAYOUT', 5_000_000, 'FT26335DB01', false, Direction::Debit, '0F8FAD5BD9CB469FA16570867728950E');
        $result = $this->connector()->handleNotification($this->signed($debit), $debit);

        $this->assertSame(self::BATCH, $result->reference);
        $this->assertSame('completed', $result->status);
        $this->assertFalse($result->isUnsolicitedCredit());

        $returned = $this->credit('PAYOUT', 5_000_000, 'FT26336RV01', true, Direction::Credit, '0F8FAD5BD9CB469FA16570867728950E');
        $failed = $this->connector()->handleNotification($this->signed($returned), $returned);

        $this->assertSame(self::BATCH, $failed->reference);
        $this->assertSame('failed', $failed->status);
    }

    public function test_statements_are_read_from_camt053_and_mt940(): void
    {
        $connector = $this->connector();

        $camt = $connector->readStatement((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/camt053.xml'));
        $this->assertSame('camt.053', $camt->format);
        $this->assertCount(4, $camt->entries);

        $mt940 = $connector->readStatement((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/statement.mt940'));
        $this->assertSame('mt940', $mt940->format);
        $this->assertCount(3, $mt940->entries);

        $this->expectException(\InvalidArgumentException::class);
        $connector->readStatement('date,amount\n2026-12-01,100');
    }

    public function test_the_sandbox_statement_is_empty_and_health_says_it_is_simulated(): void
    {
        $connector = $this->connector();

        $this->assertSame([], $connector->fetchStatement('2026-12-01', '2026-12-01')->entries);
        $this->assertSame('healthy', $connector->channelHealth()->status);
        $this->assertStringContainsString('No money moves', (string) $connector->channelHealth()->message);
    }

    public function test_production_health_probes_the_configured_path_only(): void
    {
        $production = [
            'environment' => 'production',
            'base_url' => 'https://h2h.bank.example',
            'client_certificate' => 'cert',
            'client_key' => 'key',
            'certification_reference' => 'UAT-1',
        ];

        $this->assertSame('unknown', $this->connector($production, new RecordingTransport)->channelHealth()->status);
        $this->assertSame('healthy', $this->connector($production + ['health_path' => '/ping'], new RecordingTransport(new TransportResponse(200, 'ok')))->channelHealth()->status);
        $this->assertSame('down', $this->connector($production + ['health_path' => '/ping'], new RecordingTransport(new BankTransportException('x')))->channelHealth()->status);
    }
}
