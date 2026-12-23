<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank;

use Illuminate\Contracts\Events\Dispatcher;
use Moffhub\Billing\Bank\Contracts\BankHostToHost;
use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Data\BankInstructionResult;
use Moffhub\Billing\Bank\Data\BankNotification;
use Moffhub\Billing\Bank\Data\Statement;
use Moffhub\Billing\Bank\Data\TransferStatus;
use Moffhub\Billing\Bank\Events\BankCreditReceived;
use Moffhub\Billing\Bank\Events\BankInstructionFailed;
use Moffhub\Billing\Bank\Events\BankInstructionPending;
use Moffhub\Billing\Bank\Events\BankInstructionSettled;
use Moffhub\Billing\Bank\Health\ConnectionHealthCheck;
use Moffhub\Billing\Bank\Health\HealthReport;
use Moffhub\Billing\Bank\Links\BankLink;
use Moffhub\Billing\Bank\Links\BankLinkRegistry;
use Moffhub\Billing\Bank\Transport\BankTransportException;

/**
 * The entry point a host app uses: resolves a bank link by id (up to 24 per
 * installation) and sends, reads and proves through it, dispatching
 * BankInstructionSettled, BankInstructionFailed, BankInstructionPending and
 * BankCreditReceived so the host reacts to bank outcomes without polling code.
 *
 *   $bank = app(BankManager::class);
 *   $bank->link(new BankLink('kcb-main', 'KCB main', ['bank_name' => 'kcb', ...]));
 *   $result = $bank->disburse('kcb-main', new BankInstruction(...));
 */
final class BankManager
{
    public function __construct(
        private readonly BankLinkRegistry $links,
        private readonly Dispatcher $events,
    ) {}

    public function registry(): BankLinkRegistry
    {
        return $this->links;
    }

    public function link(BankLink $link): void
    {
        $this->links->add($link);
    }

    public function unlink(string $id): void
    {
        $this->links->remove($id);
    }

    public function driver(string $linkId): BankHostToHost
    {
        return $this->links->driver($linkId);
    }

    /**
     * Send an instruction. An unknown outcome (BankTransportException) is
     * dispatched as BankInstructionPending(unknown: true) and rethrown.
     *
     * @throws BankTransportException
     */
    public function disburse(string $linkId, BankInstruction $instruction): BankInstructionResult
    {
        try {
            $result = $this->driver($linkId)->disburse($instruction);
        } catch (BankTransportException $unknown) {
            $this->events->dispatch(new BankInstructionPending($linkId, $instruction->reference, 'send', true));

            throw $unknown;
        }

        $this->dispatchOutcome($linkId, $result->reference, $result->status, $result->bankReference, $result->failureReason, 'send');

        return $result;
    }

    /**
     * Verify and apply a bank push for a link. Returns the parsed notification.
     *
     * @param  array<string, string>  $headers
     */
    public function receive(string $linkId, array $headers, string $body): BankNotification
    {
        $notification = $this->driver($linkId)->handleNotification($headers, $body);

        if ($notification->isUnsolicitedCredit()) {
            $this->events->dispatch(new BankCreditReceived($linkId, $notification->reference, $notification->amountMinor, $notification->currency, $notification->unsolicitedCredit ?? []));

            return $notification;
        }

        $this->dispatchOutcome($linkId, $notification->reference, $notification->status, $notification->bankReference, $notification->failureReason, 'notification');

        return $notification;
    }

    public function statement(string $linkId, string $from, string $to): Statement
    {
        return $this->driver($linkId)->fetchStatement($from, $to);
    }

    public function healthCheck(string $linkId): HealthReport
    {
        $link = $this->links->get($linkId);

        return (new ConnectionHealthCheck($this->driver($linkId), $link->id, $link->label))->run();
    }

    /**
     * @return array<string, HealthReport> by link id
     */
    public function healthCheckAll(): array
    {
        return $this->links->healthCheckAll();
    }

    private function dispatchOutcome(string $linkId, string $reference, string $status, ?string $bankReference, ?string $reason, string $source): void
    {
        $this->events->dispatch(match ($status) {
            TransferStatus::COMPLETED => new BankInstructionSettled($linkId, $reference, $bankReference, $source),
            TransferStatus::FAILED => new BankInstructionFailed($linkId, $reference, $reason, $source),
            default => new BankInstructionPending($linkId, $reference, $source),
        });
    }
}
