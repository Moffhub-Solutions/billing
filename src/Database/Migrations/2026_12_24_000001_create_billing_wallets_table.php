<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(billing_table('wallets', 'billing_wallets'), function (Blueprint $table): void {
            $table->id();
            $table->ulid()->unique();
            $table->morphs('billable');
            // Whole credits; signed so an app that allows overdraft can go below zero.
            $table->bigInteger('balance')->default(0);
            $table->unsignedBigInteger('low_balance_threshold')->nullable();
            $table->timestamp('low_balance_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['billable_type', 'billable_id'], 'billing_wallets_billable_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(billing_table('wallets', 'billing_wallets'));
    }
};
