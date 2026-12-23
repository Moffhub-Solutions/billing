<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a payment was collected: the point, its GPS accuracy and the collecting
 * device. All nullable (gateway payments have none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(billing_table('payments', 'billing_payments'), function (Blueprint $table): void {
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->decimal('accuracy_m', 8, 2)->nullable();
            $table->string('device_id', 64)->nullable()->index();
            $table->index(['lat', 'lng']);
        });
    }

    public function down(): void
    {
        Schema::table(billing_table('payments', 'billing_payments'), function (Blueprint $table): void {
            $table->dropIndex(['lat', 'lng']);
            $table->dropIndex(['device_id']);
            $table->dropColumn(['lat', 'lng', 'accuracy_m', 'device_id']);
        });
    }
};
