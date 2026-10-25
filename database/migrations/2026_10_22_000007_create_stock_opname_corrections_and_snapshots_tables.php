<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table): void {
            $table->foreignId('stock_history_id')->nullable()->after('difference');
            $table->foreignId('inventory_valuation_movement_id')->nullable()->after('stock_history_id');
            $table->foreignId('snapshot_stock_history_id')->nullable()->after('inventory_valuation_movement_id');
            $table->foreignId('snapshot_inventory_valuation_movement_id')->nullable()->after('snapshot_stock_history_id');
            $table->foreign('stock_history_id', 'soi_history_fk')->references('id')->on('stock_histories')->restrictOnDelete();
            $table->foreign('inventory_valuation_movement_id', 'soi_valuation_fk')->references('id')->on('inventory_valuation_movements')->restrictOnDelete();
            $table->foreign('snapshot_stock_history_id', 'soi_snapshot_history_fk')->references('id')->on('stock_histories')->restrictOnDelete();
            $table->foreign('snapshot_inventory_valuation_movement_id', 'soi_snapshot_valuation_fk')->references('id')->on('inventory_valuation_movements')->restrictOnDelete();
            $table->decimal('quantity_after_snapshot', 15, 3)->nullable()->after('snapshot_inventory_valuation_movement_id');
            $table->decimal('inventory_value_after_snapshot', 15, 2)->nullable()->after('quantity_after_snapshot');
            $table->decimal('average_cost_before_snapshot', 15, 2)->nullable()->after('inventory_value_after_snapshot');
            $table->decimal('average_cost_after_snapshot', 15, 2)->nullable()->after('average_cost_before_snapshot');
        });

        Schema::create('stock_opname_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->restrictOnDelete();
            $table->date('correction_date');
            $table->text('reason');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status')->default('completed');
            $table->uuid('idempotency_key')->unique();
            $table->timestamps();

            $table->index(['outlet_id', 'correction_date']);
        });

        Schema::create('stock_opname_correction_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_opname_correction_id');
            $table->foreignId('stock_opname_item_id')->unique();
            $table->foreignId('product_id');
            $table->decimal('original_physical_quantity', 15, 3);
            $table->decimal('corrected_physical_quantity', 15, 3);
            $table->decimal('quantity_change', 15, 3);
            $table->decimal('system_quantity_before', 15, 3);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('value_change', 15, 2)->nullable();
            $table->foreignId('original_stock_history_id')->nullable();
            $table->foreignId('original_inventory_valuation_movement_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('stock_opname_correction_id', 'soi_correction_fk')->references('id')->on('stock_opname_corrections')->cascadeOnDelete();
            $table->foreign('stock_opname_item_id', 'soi_correction_item_fk')->references('id')->on('stock_opname_items')->restrictOnDelete();
            $table->foreign('product_id', 'soi_correction_product_fk')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('original_stock_history_id', 'soi_original_history_fk')->references('id')->on('stock_histories')->restrictOnDelete();
            $table->foreign('original_inventory_valuation_movement_id', 'soi_original_valuation_fk')->references('id')->on('inventory_valuation_movements')->restrictOnDelete();

            $table->index(['stock_opname_correction_id', 'product_id'], 'so_correction_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_correction_items');
        Schema::dropIfExists('stock_opname_corrections');

        Schema::table('stock_opname_items', function (Blueprint $table): void {
            $table->dropForeign('soi_history_fk');
            $table->dropForeign('soi_valuation_fk');
            $table->dropForeign('soi_snapshot_history_fk');
            $table->dropForeign('soi_snapshot_valuation_fk');
            $table->dropColumn([
                'stock_history_id',
                'inventory_valuation_movement_id',
                'snapshot_stock_history_id',
                'snapshot_inventory_valuation_movement_id',
                'quantity_after_snapshot',
                'inventory_value_after_snapshot',
                'average_cost_before_snapshot',
                'average_cost_after_snapshot',
            ]);
        });
    }
};
