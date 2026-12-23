<?php

declare(strict_types=1);

namespace Moffhub\Billing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Moffhub\Billing\PaymentManager;

class StoreWalletTopUpRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $manager = app(PaymentManager::class);
        $enabled = $manager->getEnabledProviders();
        $allowedProviders = $enabled !== [] ? $enabled : $manager->getAvailableProviders();

        $defaultProvider = billing_setting('default_provider');
        if (is_string($defaultProvider) && $defaultProvider !== '' && ! in_array($defaultProvider, $allowedProviders, true)) {
            $allowedProviders[] = $defaultProvider;
        }

        $custom = (bool) config('billing.wallet.allow_custom_topup', false);

        return [
            'pack' => [$custom ? 'required_without:credits' : 'required', 'string', 'max:64'],
            'credits' => $custom ? ['required_without:pack', 'integer', 'min:1'] : ['prohibited'],
            'price' => $custom ? ['required_with:credits', 'integer', 'min:1'] : ['prohibited'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'provider' => ['sometimes', 'string', Rule::in($allowedProviders)],
            'options' => ['sometimes', 'array'],
            'options.phone' => ['sometimes', 'string', 'max:20'],
            'options.reference' => ['sometimes', 'string', 'max:255'],
            'options.notes' => ['sometimes', 'string', 'max:500'],
        ];
    }
}
