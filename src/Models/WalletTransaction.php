<?php

declare(strict_types=1);

namespace Moffhub\Billing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Moffhub\Billing\Database\Factories\WalletTransactionFactory;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Exceptions\ImmutableWalletTransactionException;

/**
 * One row of the wallet ledger. Append-only: updating or deleting a row through
 * Eloquent throws; a correction is a new refund or adjustment row.
 *
 * @property int $id
 * @property string $ulid
 * @property int $wallet_id
 * @property WalletTransactionType $type
 * @property int $amount signed change in credits
 * @property int $balance_after
 * @property string|null $idempotency_key
 * @property string $source
 * @property string|null $description
 * @property int|null $payment_id
 * @property int|null $related_transaction_id
 * @property array<string, mixed>|null $metadata
 * @property Carbon $created_at
 * @property-read Wallet $wallet
 * @property-read Payment|null $payment
 */
class WalletTransaction extends Model
{
    /** @use HasFactory<WalletTransactionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected static function newFactory(): WalletTransactionFactory
    {
        return WalletTransactionFactory::new();
    }

    protected $guarded = ['id'];

    #[\Override]
    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new ImmutableWalletTransactionException('updated');
        });

        static::deleting(static function (): never {
            throw new ImmutableWalletTransactionException('deleted');
        });
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'type' => WalletTransactionType::class,
            'amount' => 'integer',
            'balance_after' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    #[\Override]
    public function getTable(): string
    {
        return billing_table('wallet_transactions', 'billing_wallet_transactions');
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
