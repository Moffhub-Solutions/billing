<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers;

use Moffhub\Billing\Providers\Concerns\DeterministicSandbox;

/**
 * Placeholder for a Central Bank of Kenya payment gateway (the "CBK Payment
 * Gateway integration" tender requirement), with a deterministic sandbox.
 *
 * WHAT IS KNOWN (December 2026): CBK is banker to the national and county
 * governments and runs the Kenya Electronic Payment and Settlement System
 * (KEPSS, RTGS) and internet banking for MDAs and counties
 * (https://www.centralbank.go.ke/banking-services/), and regulates payment
 * service providers under the National Payment System Act 2011. CBK has NOT
 * published a payment gateway API, onboarding process or message format for
 * county revenue collection, and none was found in public sources.
 *
 * So this is a stub by design:
 *  - `sandbox` driver: charges and queries answer deterministically (no
 *    network, no money), so demos and routing tests can run;
 *  - `live` driver: every operation fails closed with a plain message,
 *    isConfigured() is false, and no webhook is ever verified. Nothing here
 *    claims a live CBK link.
 *
 * Until CBK publishes a gateway, TSA and CBK-account settlement are served by
 * bank statements (camt.053, MT940) and bank host-to-host. Replace the
 * operations when CBK issues an interface specification.
 */
class CbkGatewayProvider extends BasePaymentProvider
{
    use DeterministicSandbox;

    public const UNAVAILABLE = 'The CBK payment gateway is not available: CBK has published no gateway interface. Only the sandbox runs.';

    public function __construct(protected string $driver = 'live') {}

    #[\Override]
    public function charge(int $amount, string $currency, array $options = []): array
    {
        if (! $this->isSandbox() || $this->sandboxBlocked()) {
            return $this->chargeFailure(self::UNAVAILABLE);
        }

        $reference = $this->optionString($options, 'reference');

        if ($reference === '' || $amount <= 0 || ($currency !== '' && strtoupper($currency) !== 'KES')) {
            return $this->chargeFailure('The sandbox takes a reference and a positive KES amount.');
        }

        $id = $this->sandboxId('CBK', $reference, $this->sandboxOutcome($options));

        return ['success' => true, 'provider_payment_id' => $id, 'provider_reference' => $reference, 'status' => 'pending', 'metadata' => ['sandbox' => true, 'note' => 'Deterministic CBK sandbox: no network call was made.']];
    }

    #[\Override]
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array
    {
        return $this->refundFailure(self::UNAVAILABLE);
    }

    #[\Override]
    public function getPaymentStatus(string $providerPaymentId): string
    {
        return $this->isSandbox() && ! $this->sandboxBlocked() ? ($this->sandboxStatus($providerPaymentId) ?? 'unknown') : 'unknown';
    }

    #[\Override]
    public function isConfigured(): bool
    {
        return $this->isSandbox() && ! $this->sandboxBlocked();
    }

    #[\Override]
    public function getName(): string
    {
        return 'cbk';
    }
}
