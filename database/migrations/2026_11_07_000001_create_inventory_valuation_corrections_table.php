<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_valuation_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id');
            $table->foreignId('production_batch_id');
            $table->foreignId('product_id');
            $table->foreignId('inventory_valuation_movement_id')->nullable();
            $table->foreignId('created_by');
            $table->decimal('original_value', 15, 2);
            $table->decimal('expected_value', 15, 2);
            $table->decimal('correction_value', 15, 2);
            $table->string('reason');
            $table->string('idempotency_key', 100);
            $table->timestamps();
            $table->foreign('outlet_id', 'ivc_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
            $table->foreign('production_batch_id', 'ivc_batch_fk')->references('id')->on('production_batches')->restrictOnDelete();
            $table->foreign('product_id', 'ivc_product_fk')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('inventory_valuation_movement_id', 'ivc_movement_fk')->references('id')->on('inventory_valuation_movements')->restrictOnDelete();
            $table->foreign('created_by', 'ivc_creator_fk')->references('id')->on('users')->restrictOnDelete();
            $table->unique('production_batch_id', 'ivc_batch_unique');
            $table->unique('idempotency_key', 'ivc_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_valuation_corrections');
    }
};
