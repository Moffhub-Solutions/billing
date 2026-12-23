<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Moffhub\Billing\Enums\WalletSource;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Events\WalletCredited;
use Moffhub\Billing\Events\WalletDebited;
use Moffhub\Billing\Events\WalletDepleted;
use Moffhub\Billing\Events\WalletLowBalance;
use Moffhub\Billing\Exceptions\InsufficientCreditsException;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Models\Wallet;
use Moffhub\Billing\Models\WalletTransaction;

/**
 * The prepaid credit wallet: an integer balance per billable and an append-only
 * ledger of every change.
 *
 * A credit means whatever the calling app says it means: the service stores
 * whole credits and debits the integer it is given (1 per lookup, 3 for a
 * three-segment SMS). Every write takes a row lock on the wallet inside a
 * transaction, so concurrent debits can never overspend, and an idempotency
 * key makes a retried call return the original row instead of applying twice.
 * Events fire after the outermost transaction commits.
 */
class WalletService
{
    /**
     * Current balance in credits (0 for a billable with no wallet yet).
     */
    public function balance(Model $billable): int
    {
        return $this->findWallet($billable)->balance ?? 0;
    }

    public function findWallet(Model $billable): ?Wallet
    {
        return Wallet::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->first();
    }

    /**
     * The billable's wallet, created empty on first use.
     */
    public function wallet(Model $billable): Wallet
    {
        return $this->findWallet($billable) ?? DB::transaction(fn (): Wallet => $this->lockedWallet($billable));
    }

    /**
     * Whether a debit of $amount would succeed right now.
     *
     * @param  int|null  $overdraft  credits the balance may go below zero, overriding the config
     */
    public function canAfford(Model $billable, int $amount, ?int $overdraft = null): bool
    {
        $floor = $this->floor($overdraft);

        return $floor === null || ($this->balance($billable) - $amount) >= $floor;
    }

    /**
     * Add credits.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function credit(
        Model $billable,
        int $amount,
        WalletSource|string $source = WalletSource::Admin,
        ?string $idempotencyKey = null,
        ?string $description = null,
        array $metadata = [],
        ?Payment $payment = null,
    ): WalletTransaction {
        $this->assertPositive($amount);

        return $this->apply($billable, WalletTransactionType::Credit, $amount, $source, $idempotencyKey, $description, $metadata, $payment, null, 0);
    }

    /**
     * Spend credits. Throws InsufficientCreditsException when the balance (plus
     * any allowed overdraft) cannot cover it. A repeated idempotency key
     * returns the original debit and spends nothing more.
     *
     * @param  array<string, mixed>  $metadata
     * @param  int|null  $overdraft  credits the balance may go below zero for this call, overriding the config
     *
     * @throws InsufficientCreditsException
     */
    public function debit(
        Model $billable,
        int $amount,
        ?string $idempotencyKey = null,
        ?string $description = null,
        array $metadata = [],
        WalletSource|string $source = WalletSource::Usage,
        ?int $overdraft = null,
    ): WalletTransaction {
        $this->assertPositive($amount);

        return $this->apply($billable, WalletTransactionType::Debit, -$amount, $source, $idempotencyKey, $description, $metadata, null, null, $this->floor($overdraft));
    }

    /**
     * Return credits for an earlier debit, in full or in part. A second call
     * for the same debit cannot return more than was spent; with no explicit key
     * a full refund is idempotent.
     */
    public function refund(
        WalletTransaction $debit,
        ?int $amount = null,
        ?string $idempotencyKey = null,
        ?string $description = null,
    ): WalletTransaction {
        if ($debit->type !== WalletTransactionType::Debit) {
            throw new InvalidArgumentException('Only a debit can be refunded.');
        }

        if ($amount !== null) {
            $this->assertPositive($amount);
        }

        return DB::transaction(function () use ($debit, $amount, $idempotencyKey, $description): WalletTransaction {
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($debit->wallet_id);

            $alreadyRefunded = (int) WalletTransaction::query()
                ->where('related_transaction_id', $debit->id)
                ->where('type', WalletTransactionType::Refund->value)
                ->sum('amount');
            $remaining = abs($debit->amount) - $alreadyRefunded;
            $refund = $amount ?? $remaining;

            $key = $idempotencyKey ?? ($amount === null ? 'refund:'.$debit->ulid : null);
            $existing = $key === null ? null : $this->existing($wallet, $key);

            if ($existing instanceof WalletTransaction) {
                return $existing;
            }

            if ($refund < 1 || $refund > $remaining) {
                throw new InvalidArgumentException("Cannot refund {$refund} credits: {$remaining} of this debit remain refundable.");
            }

            return $this->apply($wallet->billable, WalletTransactionType::Refund, $refund, WalletSource::Refund, $key, $description ?? 'Refund of '.$debit->ulid, [], null, $debit->id, 0);
        });
    }

    /**
     * A signed correction (positive adds, negative removes), for staff fixes and
     * clawbacks. A negative adjustment may not take the balance below zero unless
     * $allowNegative is set (a refunded top-up whose credits are already spent).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function adjust(
        Model $billable,
        int $amount,
        string $reason,
        WalletSource|string $source = WalletSource::Admin,
        ?string $idempotencyKey = null,
        array $metadata = [],
        bool $allowNegative = false,
        ?Payment $payment = null,
    ): WalletTransaction {
        if ($amount === 0) {
            throw new InvalidArgumentException('An adjustment must change the balance.');
        }

        return $this->apply($billable, WalletTransactionType::Adjustment, $amount, $source, $idempotencyKey, $reason, $metadata, $payment, null, $allowNegative ? null : 0);
    }

    /**
     * Set (or clear with null) the balance at or below which WalletLowBalance fires.
     */
    public function setLowBalanceThreshold(Model $billable, ?int $threshold): Wallet
    {
        return DB::transaction(function () use ($billable, $threshold): Wallet {
            $wallet = $this->lockedWallet($billable);
            $wallet->low_balance_threshold = $threshold;
            $wallet->low_balance_notified_at = null;
            $wallet->save();

            return $wallet;
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  int|null  $floor  lowest balance a debit may leave, null for none
     */
    protected function apply(
        Model $billable,
        WalletTransactionType $type,
        int $delta,
        WalletSource|string $source,
        ?string $idempotencyKey,
        ?string $description,
        array $metadata,
        ?Payment $payment,
        ?int $relatedTransactionId,
        ?int $floor,
    ): WalletTransaction {
        return DB::transaction(function () use ($billable, $type, $delta, $source, $idempotencyKey, $description, $metadata, $payment, $relatedTransactionId, $floor): WalletTransaction {
            $wallet = $this->lockedWallet($billable);

            if ($idempotencyKey !== null) {
                $existing = $this->existing($wallet, $idempotencyKey);

                if ($existing instanceof WalletTransaction) {
                    return $existing;
                }
            }

            $before = $wallet->balance;
            $after = $before + $delta;

            if ($delta < 0 && $floor !== null && $after < $floor) {
                throw new InsufficientCreditsException(-$delta, max(0, $before - $floor));
            }

            $transaction = new WalletTransaction([
                'ulid' => Str::ulid()->toBase32(),
                'type' => $type,
                'amount' => $delta,
                'balance_after' => $after,
                'idempotency_key' => $idempotencyKey,
                'source' => $source instanceof WalletSource ? $source->value : $source,
                'description' => $description,
                'payment_id' => $payment?->id,
                'related_transaction_id' => $relatedTransactionId,
                'metadata' => $metadata === [] ? null : $metadata,
            ]);
            $wallet->transactions()->save($transaction);

            $wallet->balance = $after;
            $lowBalance = $this->trackLowBalance($wallet, $delta, $after);
            $wallet->save();

            $this->dispatchAfterCommit($billable, $wallet, $transaction, $lowBalance, $before, $after);

            return $transaction;
        });
    }

    /**
     * Update the once-per-crossing marker and say whether this change crossed
     * below the threshold. Only a spend can trigger it; a balance back above the
     * threshold re-arms it.
     *
     * @return int|null the threshold that was crossed, or null
     */
    protected function trackLowBalance(Wallet $wallet, int $delta, int $after): ?int
    {
        $threshold = $wallet->low_balance_threshold ?? $this->configInt('billing.wallet.low_balance_threshold');

        if ($threshold === null) {
            return null;
        }

        if ($after > $threshold) {
            $wallet->low_balance_notified_at = null;

            return null;
        }

        if ($delta < 0 && $wallet->low_balance_notified_at === null) {
            $wallet->low_balance_notified_at = now();

            return $threshold;
        }

        return null;
    }

    protected function dispatchAfterCommit(Model $billable, Wallet $wallet, WalletTransaction $transaction, ?int $lowBalanceThreshold, int $before, int $after): void
    {
        DB::afterCommit(function () use ($billable, $wallet, $transaction, $lowBalanceThreshold, $before, $after): void {
            if ($transaction->amount > 0) {
                WalletCredited::dispatch($billable, $wallet, $transaction);

                return;
            }

            WalletDebited::dispatch($billable, $wallet, $transaction);

            if ($lowBalanceThreshold !== null) {
                WalletLowBalance::dispatch($billable, $wallet, $lowBalanceThreshold, $after);
            }

            if ($before > 0 && $after <= 0) {
                WalletDepleted::dispatch($billable, $wallet, $after);
            }
        });
    }

    protected function existing(Wallet $wallet, string $idempotencyKey): ?WalletTransaction
    {
        return WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * Fetch the billable's wallet with a row lock, creating it when missing.
     * Must run inside a transaction.
     */
    protected function lockedWallet(Model $billable): Wallet
    {
        $wallet = $this->findLocked($billable);

        if ($wallet instanceof Wallet) {
            return $wallet;
        }

        try {
            DB::transaction(function () use ($billable): void {
                $created = new Wallet([
                    'ulid' => Str::ulid()->toBase32(),
                    'billable_type' => $billable->getMorphClass(),
                    'billable_id' => $billable->getKey(),
                    'balance' => 0,
                ]);
                $created->save();
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created it first: use that one.
        }

        return $this->findLocked($billable) ?? throw new \RuntimeException('The wallet could not be created.');
    }

    protected function findLocked(Model $billable): ?Wallet
    {
        return Wallet::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->lockForUpdate()
            ->first();
    }

    /**
     * Lowest balance a spend may leave: 0 normally, below zero when overdraft is
     * allowed, null for no floor at all.
     */
    protected function floor(?int $overdraft): ?int
    {
        if ($overdraft !== null) {
            return -max(0, $overdraft);
        }

        if (! (bool) config('billing.wallet.allow_negative', false)) {
            return 0;
        }

        $limit = $this->configInt('billing.wallet.overdraft_limit');

        return $limit === null ? null : -max(0, $limit);
    }

    protected function configInt(string $key): ?int
    {
        $value = config($key);

        return is_numeric($value) ? (int) $value : null;
    }

    protected function assertPositive(int $amount): void
    {
        if ($amount < 1) {
            throw new InvalidArgumentException('The amount must be a positive number of credits.');
        }
    }
}
