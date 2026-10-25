<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_valuation_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('movement_type', 40);
            $table->decimal('quantity_change', 15, 3);
            $table->decimal('value_change', 15, 2);
            $table->decimal('quantity_before', 15, 3);
            $table->decimal('quantity_after', 15, 3);
            $table->decimal('value_before', 15, 2);
            $table->decimal('value_after', 15, 2);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(
                ['source_type', 'source_id', 'product_id', 'movement_type'],
                'inventory_valuation_source_unique'
            );
            $table->index(
                ['outlet_id', 'product_id', 'created_at'],
                'inventory_valuation_movements_outlet_product_created_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_valuation_movements');
    }
};
