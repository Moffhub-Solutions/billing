<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers\Concerns;

/**
 * A deterministic, no-network "sandbox" driver for a provider.
 *
 * Used by the providers whose live contract is unpublished or needs
 * credentials (Equitel, eCitizen/Pesaflow, UnionPay acquirers, the CBK
 * gateway), so demos, routing tests and the host app's CI run today and
 * production only needs credentials. It never claims a live link:
 *
 *  - every sandbox id starts with "SBX-" and every answer carries
 *    `metadata.sandbox = true`;
 *  - the outcome is chosen by the caller and encoded in the id, so a status
 *    query is repeatable: options['sandbox_outcome'] is `completed` (default),
 *    `pending` or `failed`;
 *  - the sandbox refuses to run when the application environment is
 *    `production` (a sandbox payment must never settle a real bill), unless
 *    `billing.allow_sandbox_in_production` is set for a staging copy that runs
 *    with APP_ENV=production.
 *
 * @property string $driver
 */
trait DeterministicSandbox
{
    protected function isSandbox(): bool
    {
        return $this->driver === 'sandbox';
    }

    /** True when the sandbox is selected but the application is in production. */
    protected function sandboxBlocked(): bool
    {
        return $this->isSandbox()
            && app()->environment('production')
            && config('billing.allow_sandbox_in_production', false) !== true;
    }

    /** Sandbox id: SBX-{code}-{hash12}-{C|P|F}, repeatable for the same reference. */
    protected function sandboxId(string $code, string $reference, string $outcome = 'completed'): string
    {
        $letter = match ($outcome) {
            'failed' => 'F',
            'pending' => 'P',
            default => 'C',
        };

        return 'SBX-'.strtoupper($code).'-'.strtoupper(substr(hash('sha256', $code.'|'.$reference), 0, 12)).'-'.$letter;
    }

    /** Normalised status ("completed", "pending", "failed") of a sandbox id, or null when it is not one. */
    protected function sandboxStatus(string $id): ?string
    {
        if (preg_match('/^SBX-[A-Z0-9]+-[A-F0-9]{12}-([CPF])$/', $id, $m) !== 1) {
            return null;
        }

        return match ($m[1]) {
            'C' => 'completed',
            'F' => 'failed',
            default => 'pending',
        };
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function sandboxOutcome(array $options): string
    {
        $outcome = $options['sandbox_outcome'] ?? 'completed';

        return in_array($outcome, ['completed', 'pending', 'failed'], true) ? $outcome : 'completed';
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{success: bool, provider_payment_id: string|null, provider_reference: string|null, status: string, metadata: array<string, mixed>}
     */
    protected function chargeFailure(string $message, array $extra = []): array
    {
        return [
            'success' => false,
            'provider_payment_id' => null,
            'provider_reference' => null,
            'status' => 'failed',
            'metadata' => ['error' => $message] + $extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{success: bool, provider_refund_id: string|null, status: string, metadata: array<string, mixed>}
     */
    protected function refundFailure(string $message, array $extra = []): array
    {
        return [
            'success' => false,
            'provider_refund_id' => null,
            'status' => 'failed',
            'metadata' => ['error' => $message] + $extra,
        ];
    }
}
