<?php

declare(strict_types=1);

namespace Moffhub\Billing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Moffhub\Billing\Enums\WalletSource;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Models\Wallet;
use Moffhub\Billing\Models\WalletTransaction;

/**
 * @extends Factory<WalletTransaction>
 */
class WalletTransactionFactory extends Factory
{
    protected $model = WalletTransaction::class;

    public function definition(): array
    {
        return [
            'ulid' => Str::ulid()->toBase32(),
            'wallet_id' => Wallet::factory(),
            'type' => WalletTransactionType::Credit,
            'amount' => 100,
            'balance_after' => 100,
            'source' => WalletSource::Admin->value,
        ];
    }
}
