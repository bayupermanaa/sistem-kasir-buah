<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('finished_product_id')->constrained('products')->restrictOnDelete();
            $table->string('name');
            $table->decimal('standard_output_quantity', 15, 3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['outlet_id', 'finished_product_id']);
        });

        Schema::create('recipe_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity_per_batch', 15, 3);
            $table->timestamps();
            $table->unique(['recipe_id', 'ingredient_product_id']);
        });

        Schema::create('production_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipe_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('batch_number', 80)->unique();
            $table->string('idempotency_key', 100)->unique();
            $table->date('production_date');
            $table->decimal('output_quantity', 15, 3);
            $table->decimal('total_material_cost', 15, 2)->default(0);
            $table->decimal('total_additional_cost', 15, 2)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->decimal('output_unit_cost', 15, 2)->nullable();
            $table->string('status', 20)->default('posted');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['outlet_id', 'production_date']);
        });

        Schema::create('production_batch_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('item_type', 20);
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->timestamps();
            $table->index(['production_batch_id', 'item_type']);
        });

        Schema::create('production_batch_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
            $table->string('description');
            $table->decimal('amount', 15, 2);
            $table->string('payment_method', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_batch_costs');
        Schema::dropIfExists('production_batch_items');
        Schema::dropIfExists('production_batches');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('recipes');
    }
};
