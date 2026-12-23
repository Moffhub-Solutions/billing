<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Exceptions\BankException;
use Moffhub\Billing\Bank\Health\ConnectionHealthCheck;
use Moffhub\Billing\Bank\Health\HealthCheckResult;
use Moffhub\Billing\Bank\Iso20022Bank;
use Moffhub\Billing\Bank\Links\BankLink;
use Moffhub\Billing\Bank\Links\BankLinkRegistry;
use Moffhub\Billing\Bank\Security\CallableEncryptor;
use Moffhub\Billing\Bank\Security\HmacMessageSigner;
use Moffhub\Billing\Bank\Transport\SandboxMessageQueue;
use Moffhub\Billing\Bank\Transport\SandboxSftpClient;
use Moffhub\Billing\Bank\Transport\SecuredTransport;
use Moffhub\Billing\Bank\Transport\TransportResponse;
use PHPUnit\Framework\TestCase;

final class HostToHostTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function config(array $extra = []): array
    {
        return $extra + ['bank_name' => 'generic_iso20022', 'environment' => 'sandbox', 'account_number' => '0123456789', 'bank_code' => '68', 'webhook_secret' => 's'];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function connector(array $extra = []): BankHostToHost
    {
        return new Iso20022Bank($this->config($extra));
    }

    public function test_sandbox_https_link_passes_the_health_check(): void
    {
        $report = (new ConnectionHealthCheck($this->connector(), 'main', 'Main'))->run();

        $this->assertTrue($report->passed(), $report->toText());
        $this->assertCount(3, $report->checks);
        $this->assertStringContainsString('Result: PASS', $report->toText());
        $this->assertStringContainsString('PASS', $report->toHtml());
        $this->assertSame('PASS', $report->toArray()['result']);
    }

    public function test_sftp_and_mq_sandbox_links_pass_the_round_trip(): void
    {
        foreach (['sftp', 'mq'] as $transport) {
            $report = (new ConnectionHealthCheck($this->connector(['transport' => $transport]), $transport, $transport))->run();
            $this->assertTrue($report->passed(), $transport.': '.$report->toText());
            $this->assertStringContainsString('settled', $report->checks[2]->detail);
        }
    }

    public function test_sftp_sandbox_drop_holds_the_files(): void
    {
        $client = new SandboxSftpClient('0123456789');
        $client->put('/outbox/x.txt', 'hi');

        $this->assertSame(['x.txt'], $client->list('/outbox'));
        $this->assertContains('camt053_'.gmdate('Y-m-d').'.xml', $client->list('/inbox'));
    }

    public function test_production_sftp_and_mq_fail_closed_without_a_client(): void
    {
        foreach (['sftp', 'mq'] as $transport) {
            $connector = $this->connector(['environment' => 'production', 'transport' => $transport, 'certification_reference' => 'KCB-CERT-1']);
            $report = (new ConnectionHealthCheck($connector))->run();

            $this->assertFalse($report->passed());
            $this->assertStringContainsString('bind a Transport', $report->checks[1]->detail);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->connector(['environment' => 'production', 'transport' => 'sftp']);
    }

    public function test_unknown_transport_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->connector(['transport' => 'carrier-pigeon']);
    }

    public function test_a_failing_live_link_reports_fail(): void
    {
        $transport = new RecordingTransport(new TransportResponse(503, 'down'), new TransportResponse(500, 'err'));
        $connector = new Iso20022Bank($this->config(['environment' => 'production', 'transport' => 'sftp', 'certification_reference' => 'C', 'health_path' => '/health']), $transport);

        $report = (new ConnectionHealthCheck($connector))->run();

        $this->assertFalse($report->passed());
        $this->assertSame(HealthCheckResult::SKIP, $report->checks[2]->status);
        $this->assertStringContainsString('FAIL', $report->toHtml());
    }

    public function test_registry_caps_links_at24_and_rejects_duplicates(): void
    {
        $registry = new BankLinkRegistry;

        for ($i = 1; $i <= 24; $i++) {
            $registry->add(new BankLink('bank-'.$i, 'Bank '.$i, $this->config(['account_number' => (string) (1000 + $i)])));
        }

        $this->assertSame(24, $registry->count());

        try {
            $registry->add(new BankLink('bank-25', 'Bank 25', $this->config(['account_number' => '2000'])));
            $this->fail('The 25th link must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('At most 24', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $registry->add(new BankLink('dup', 'Dup', $this->config(['account_number' => '1001'])));
    }

    public function test_registry_rejects_a_bad_link_and_checks_all_banks(): void
    {
        $registry = new BankLinkRegistry([
            new BankLink('a', 'A', $this->config(['account_number' => '1'])),
            new BankLink('b', 'B', $this->config(['account_number' => '2', 'transport' => 'mq'])),
        ]);

        $reports = $registry->healthCheckAll();
        $this->assertSame(['a', 'b'], array_keys($reports));
        $this->assertTrue($reports['a']->passed() && $reports['b']->passed());
        $this->assertSame('2', $registry->driver('b')->describe()['account_number']);

        $this->expectException(InvalidArgumentException::class);
        $registry->add(new BankLink('bad', 'Bad', $this->config(['account_number' => '3', 'environment' => 'production'])));
    }

    public function test_secured_transport_signs_then_encrypts_and_decrypts_answers(): void
    {
        $inner = new RecordingTransport(new TransportResponse(200, strrev('answer')));
        $secured = new SecuredTransport(
            $inner,
            new HmacMessageSigner('k', 'X-Sig'),
            new CallableEncryptor(static fn (string $p): string => strrev($p), static fn (string $c): string => strrev($c)),
        );

        $response = $secured->send('POST', '/payments', 'plain');

        $this->assertSame('answer', $response->body);
        $this->assertSame('nialp', $inner->last()['body']);
        $this->assertSame(hash_hmac('sha256', 'plain', 'k'), $inner->last()['headers']['X-Sig']);
    }

    public function test_mq_sandbox_statement_and_payment(): void
    {
        $queue = new SandboxMessageQueue('0123456789');
        $this->assertStringContainsString('BkToCstmrStmt', $queue->statement('2026-12-01', '2026-12-01'));
        $this->assertNull($queue->consume('PAYMENTS.IN', 'none'));
    }

    public function test_sandbox_payment_amounts_still_choose_the_outcome_over_sftp(): void
    {
        $connector = $this->connector(['transport' => 'sftp']);
        $response = $connector->disburse(new BankInstruction('0f8fad5b-d9cb-469f-a165-70867728950e', 5_000_099, 'KES', '1234567890', 'X', 'r', ['destination_provider' => 'kcb']));

        $this->assertSame('failed', $response->status);
        $this->assertInstanceOf(BankException::class, new BankException('x'));
    }
}
