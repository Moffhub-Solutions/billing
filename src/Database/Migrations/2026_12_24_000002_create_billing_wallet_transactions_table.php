<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(billing_table('wallet_transactions', 'billing_wallet_transactions'), function (Blueprint $table): void {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('wallet_id')->constrained(billing_table('wallets', 'billing_wallets'))->cascadeOnDelete();
            $table->string('type', 16)->index();
            // Signed change in credits: positive adds, negative removes.
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->string('idempotency_key', 191)->nullable();
            $table->string('source', 32)->index();
            $table->string('description')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained(billing_table('payments', 'billing_payments'))->nullOnDelete();
            // The debit this row refunds, when type is refund.
            $table->unsignedBigInteger('related_transaction_id')->nullable()->index();
            $table->json('metadata')->nullable();
            // Append-only: no updated_at.
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['wallet_id', 'idempotency_key'], 'billing_wallet_tx_idempotency_unique');
            $table->index(['wallet_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(billing_table('wallet_transactions', 'billing_wallet_transactions'));
    }
};
