<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Moffhub\Billing\Bank\BankManager;
use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Events\BankCreditReceived;
use Moffhub\Billing\Bank\Events\BankInstructionFailed;
use Moffhub\Billing\Bank\Events\BankInstructionPending;
use Moffhub\Billing\Bank\Events\BankInstructionSettled;
use Moffhub\Billing\Bank\Links\BankLink;
use Moffhub\Billing\Bank\Links\BankLinkRegistry;
use Moffhub\Billing\Bank\Security\MessageSignature;
use Moffhub\Billing\Bank\Transport\BankTransportException;
use Moffhub\Billing\Bank\Transport\SandboxMessages;
use Moffhub\Billing\Bank\Transport\TransportResponse;
use Moffhub\Billing\Tests\BaseTestCase;

final class BankManagerTest extends BaseTestCase
{
    private const string ACCOUNT = '1100223344';

    /** @return array<string, mixed> */
    private function settings(string $account = self::ACCOUNT): array
    {
        return ['bank_name' => 'equity', 'environment' => 'sandbox', 'account_number' => $account, 'webhook_secret' => 's', 'webhook_signature_header' => 'X-Signature', 'webhook_signature_scheme' => 'hmac_sha256'];
    }

    private function instruction(string $ref, int $amount): BankInstruction
    {
        return new BankInstruction($ref, $amount, 'KES', '1234567890', 'Partner', 'Payout', ['destination_provider' => 'kcb']);
    }

    public function test_the_manager_is_bound_and_reads_links_from_config(): void
    {
        config(['billing.bank.links' => ['main' => ['label' => 'Main', ...$this->settings()]]]);
        app()->forgetInstance(BankLinkRegistry::class);
        app()->forgetInstance(BankManager::class);

        $manager = app()->make(BankManager::class);

        $this->assertSame(['main'], array_keys($manager->registry()->all()));
        $this->assertSame('Main', $manager->registry()->get('main')->label);
    }

    public function test_disburse_dispatches_settled_failed_and_pending(): void
    {
        Event::fake();
        $manager = app()->make(BankManager::class);
        $manager->link(new BankLink('main', 'Main', $this->settings()));

        $settled = $manager->disburse('main', $this->instruction('ref-ok', 5_000_000));
        $failed = $manager->disburse('main', $this->instruction('ref-bad', 5_000_099));
        $pending = $manager->disburse('main', $this->instruction('ref-hold', 5_000_013));

        $this->assertTrue($settled->settled());
        $this->assertTrue($failed->failed());
        Event::assertDispatched(BankInstructionSettled::class, fn (BankInstructionSettled $e): bool => $e->reference === 'ref-ok' && $e->linkId === 'main' && $e->bankReference !== null);
        Event::assertDispatched(BankInstructionFailed::class, fn (BankInstructionFailed $e): bool => $e->reference === 'ref-bad' && str_contains((string) $e->reason, 'AC04'));
        Event::assertDispatched(BankInstructionPending::class, fn (BankInstructionPending $e): bool => $e->reference === 'ref-hold' && ! $e->unknown);
        $this->assertSame('pending', $pending->status);
    }

    public function test_an_unknown_outcome_is_dispatched_as_unknown_pending_and_rethrown(): void
    {
        Event::fake();
        $transport = new class implements BankTransport
        {
            public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
            {
                return new TransportResponse(503, '');
            }
        };
        $manager = app()->make(BankManager::class);
        $manager->link(new BankLink('main', 'Main', $this->settings(), $transport));

        try {
            $manager->disburse('main', $this->instruction('ref-x', 5_000_000));
            $this->fail('Expected an unknown outcome.');
        } catch (BankTransportException) {
            Event::assertDispatched(BankInstructionPending::class, fn (BankInstructionPending $e): bool => $e->unknown && $e->reference === 'ref-x');
            Event::assertNotDispatched(BankInstructionFailed::class);
        }
    }

    public function test_receive_dispatches_outcomes_and_unsolicited_credits(): void
    {
        Event::fake();
        $manager = app()->make(BankManager::class);
        $manager->link(new BankLink('main', 'Main', $this->settings()));

        $report = SandboxMessages::statusReport('PO0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', '0F8FAD5BD9CB469FA16570867728950E', 'ACSC', null, null, 'FT1');
        $manager->receive('main', ['x-signature' => MessageSignature::hmac($report, 's')], $report);
        Event::assertDispatched(BankInstructionSettled::class, fn (BankInstructionSettled $e): bool => $e->source === 'notification' && $e->bankReference === 'FT1');

        $credit = SandboxMessages::notification(self::ACCOUNT, new StatementEntry(Direction::Credit, 1_250_050, 'KES', '2026-12-01', '2026-12-01', 'FT9', null, 'LR-1', 'JANE', '0712', 'Rates', Rail::PesaLink));
        $manager->receive('main', ['x-signature' => MessageSignature::hmac($credit, 's')], $credit);
        Event::assertDispatched(BankCreditReceived::class, fn (BankCreditReceived $e): bool => $e->reference === 'LR-1' && $e->amountMinor === 1_250_050);
    }

    public function test_health_check_and_statement_through_a_link_and_conversion(): void
    {
        $manager = app()->make(BankManager::class);
        $manager->link(new BankLink('main', 'Main', $this->settings()));

        $report = $manager->healthCheck('main');
        $this->assertTrue($report->passed(), $report->toText());
        $this->assertSame(['main'], array_keys($manager->healthCheckAll()));

        $driver = $manager->driver('main');
        $statement = $driver->readStatement((string) file_get_contents(__DIR__.'/../Fixtures/Bank/camt053.xml'));
        $reconciliation = $statement->toReconciliation();

        $this->assertCount(count($statement->entries), $reconciliation->transactions);
        $this->assertSame('camt.053', $reconciliation->format);
        $this->assertSame($reconciliation->totalCredits(), number_format(array_sum(array_map(static fn (StatementEntry $e): int => $e->direction === Direction::Credit ? $e->amount : 0, $statement->entries)) / 100, 2, '.', ''));

        $this->assertSame([], $manager->statement('main', '2026-12-01', '2026-12-01')->entries);
    }

    public function test_an_unknown_link_and_a_25th_link_are_refused(): void
    {
        $manager = app()->make(BankManager::class);

        try {
            $manager->driver('nope');
            $this->fail('Unknown link.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown bank link', $e->getMessage());
        }

        for ($i = 1; $i <= 24; $i++) {
            $manager->link(new BankLink('b'.$i, 'B'.$i, $this->settings((string) (2000 + $i))));
        }

        $this->expectException(InvalidArgumentException::class);
        $manager->link(new BankLink('b25', 'B25', $this->settings('9999')));
    }
}
