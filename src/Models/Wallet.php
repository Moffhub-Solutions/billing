<?php

declare(strict_types=1);

namespace Moffhub\Billing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Moffhub\Billing\Database\Factories\WalletFactory;

/**
 * A billable's prepaid balance of credits. Written only through WalletService.
 *
 * @property int $id
 * @property string $ulid
 * @property string $billable_type
 * @property int $billable_id
 * @property int $balance
 * @property int|null $low_balance_threshold
 * @property Carbon|null $low_balance_notified_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Model $billable
 */
class Wallet extends Model
{
    /** @use HasFactory<WalletFactory> */
    use HasFactory;

    protected static function newFactory(): WalletFactory
    {
        return WalletFactory::new();
    }

    protected $guarded = ['id'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'low_balance_threshold' => 'integer',
            'low_balance_notified_at' => 'datetime',
        ];
    }

    #[\Override]
    public function getTable(): string
    {
        return billing_table('wallets', 'billing_wallets');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<WalletTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }
}
