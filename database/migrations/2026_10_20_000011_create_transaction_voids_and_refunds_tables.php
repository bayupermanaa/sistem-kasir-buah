<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_voids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->string('idempotency_key', 100)->unique();
            $table->timestamp('voided_at')->useCurrent();
            $table->timestamps();

            $table->index(['outlet_id', 'voided_at']);
        });

        Schema::create('transaction_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('transaction_void_id')->unique()->constrained('transaction_voids')->restrictOnDelete();
            $table->foreignId('transaction_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->string('method', 20);
            $table->decimal('amount', 15, 2);
            $table->string('status', 20)->default('pending');
            $table->string('external_reference')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'status']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('transaction_refunds') && DB::table('transaction_refunds')->exists()) {
            throw new \RuntimeException('Migration void tidak dapat di-rollback setelah refund tercatat.');
        }

        if (Schema::hasTable('transaction_voids') && DB::table('transaction_voids')->exists()) {
            throw new \RuntimeException('Migration void tidak dapat di-rollback setelah pembatalan tercatat.');
        }

        Schema::dropIfExists('transaction_refunds');
        Schema::dropIfExists('transaction_voids');
    }
};
