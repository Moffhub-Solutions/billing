<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Contracts;

use Moffhub\Billing\Bank\Data\BankInstruction;
use Moffhub\Billing\Bank\Data\BankInstructionResult;
use Moffhub\Billing\Bank\Data\BankNotification;
use Moffhub\Billing\Bank\Data\ChannelHealth;
use Moffhub\Billing\Bank\Data\Statement;
use Moffhub\Billing\Bank\Exceptions\BankException;
use Moffhub\Billing\Bank\Exceptions\BankSignatureException;
use Moffhub\Billing\Bank\Transport\BankTransportException;

/**
 * A county's account at one bank, over the bank's host-to-host channel.
 *
 * Out: send an instruction (pain.001 credit transfer on RTGS, EFT, PesaLink or
 * an internal transfer). In: verify and read the bank's pushes (pain.002,
 * camt.054). Statements: camt.053 or MT940, uploaded or fetched. The bundled
 * implementation is Iso20022Bank; a host can bind its own for a bank with a
 * proprietary API.
 */
interface BankHostToHost
{
    /**
     * Send one instruction. Returns the bank's answer (pending when the bank
     * answers later by pain.002).
     *
     * @throws BankTransportException when the outcome is unknown (timeout, 5xx, 409 duplicate): never treat as failed
     * @throws BankException when nothing was sent (bad destination, unsupported rail or currency)
     */
    public function disburse(BankInstruction $instruction): BankInstructionResult;

    /**
     * Verify the signature over the exact bytes received, then read the push.
     *
     * @param  array<string, string>  $headers
     *
     * @throws BankSignatureException
     */
    public function handleNotification(array $headers, string $body): BankNotification;

    /**
     * A camt.053 or MT940 file as uploaded, recognised by its content.
     *
     * @throws \InvalidArgumentException when the file is neither, or cannot be read
     */
    public function readStatement(string $contents): Statement;

    /**
     * The statement for a range of booking dates (YYYY-MM-DD), from the bank.
     *
     * @throws \InvalidArgumentException when a date is not YYYY-MM-DD
     * @throws BankTransportException when the bank does not return a readable statement
     */
    public function fetchStatement(string $from, string $to): Statement;

    /** Probe the channel (sandbox: healthy; live: the bank's health path, else unknown). */
    public function channelHealth(): ChannelHealth;

    /**
     * Non secret description of the link (bank, environment, account, transport, rails).
     *
     * @return array<string, mixed>
     */
    public function describe(): array;
}
