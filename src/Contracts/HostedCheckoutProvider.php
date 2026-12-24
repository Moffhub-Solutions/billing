<?php

declare(strict_types=1);

namespace Moffhub\Billing\Contracts;

/**
 * A provider that can open a hosted payment page for a payer who is not in the product at the time
 * (a link sent by email or message). The payer pays on the provider's page and the provider reports the
 * result through its normal callback.
 */
interface HostedCheckoutProvider
{
    /**
     * Create a hosted payment session.
     *
     * Options: reference (the product's own reference, echoed back on the callback), description,
     * payer_name, payer_email, payer_phone, success_url, cancel_url, metadata, callback_url.
     *
     * @param  array<string, mixed>  $options
     * @return array{success: bool, session_url: string|null, session_id: string|null, expires_at: string|null, error?: string}
     */
    public function createHostedSession(int $amount, string $currency, array $options = []): array;
}
