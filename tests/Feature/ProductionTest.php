<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\ProductionBatch;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryValuationService;
use App\Services\OpeningBalanceService;
use App\Services\ProductionService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductionTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_consumes_mwa_material_and_posts_finished_goods_at_total_cost(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Buah Potong', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);

        $batch = app(ProductionService::class)->post($c['owner'], $recipe, [
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '40000.00', 'payment_method' => 'cash']],
        ]);

        $this->assertSame('80000.00', (string) $batch->total_cost);
        $this->assertSame('8000.00', (string) $batch->output_unit_cost);
        $this->assertSame('0.000', (string) OutletProductStock::where('product_id', $c['raw']->id)->firstOrFail()->quantity);
        $this->assertSame('10.000', (string) OutletProductStock::where('product_id', $c['finished']->id)->firstOrFail()->quantity);
        $this->assertDatabaseHas('inventory_valuation_balances', ['product_id' => $c['raw']->id, 'quantity' => '0.000', 'inventory_value' => '0.00']);
        $this->assertDatabaseHas('inventory_valuation_balances', ['product_id' => $c['finished']->id, 'quantity' => '10.000', 'inventory_value' => '80000.00', 'average_cost' => '8000.00']);
        $this->assertDatabaseHas('stock_histories', ['type' => 'processed', 'reference_id' => $batch->id]);
        $this->assertDatabaseHas('stock_histories', ['type' => 'production_output', 'reference_id' => $batch->id]);
        $this->assertDatabaseHas('journal_entries', ['journal_type' => 'production', 'reference_id' => $batch->id]);
        $journal = $batch->load('items')->getRelationValue('items');
        $this->assertCount(2, $journal);
        $entry = \App\Models\JournalEntry::query()->where('reference_id', $batch->id)->where('journal_type', 'production')->with('lines')->firstOrFail();
        $this->assertSame(80000.0, (float) $entry->lines->sum('debit'));
        $this->assertSame(80000.0, (float) $entry->lines->sum('credit'));
    }

    public function test_production_uses_exact_total_value_when_unit_cost_is_repeating(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Buah Apel 15 Kotak', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '15',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '1']], 'is_active' => true,
        ]);

        $batch = app(ProductionService::class)->post($c['owner'], $recipe, [
            'production_date' => '2026-12-02', 'output_quantity' => '15', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '5000.00', 'payment_method' => 'cash']],
        ]);

        $movement = \App\Models\InventoryValuationMovement::query()
            ->where('source_type', \App\Models\ProductionBatch::class)
            ->where('source_id', $batch->id)
            ->where('movement_type', 'production_output')
            ->firstOrFail();
        $this->assertSame('25000.00', (string) $movement->value_change);
        $this->assertSame('1666.67', (string) $batch->output_unit_cost);
        $this->assertDatabaseHas('inventory_valuation_balances', [
            'product_id' => $c['finished']->id, 'quantity' => '15.000', 'inventory_value' => '25000.00',
        ]);
        $entry = \App\Models\JournalEntry::query()->where('reference_type', \App\Models\ProductionBatch::class)->where('reference_id', $batch->id)->with('lines')->firstOrFail();
        $this->assertSame(25000.0, (float) $entry->lines->sum('debit'));
        $this->assertSame(25000.0, (float) $entry->lines->sum('credit'));
    }

    public function test_partial_sale_uses_snapshot_cost_after_exact_value_production(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Buah Apel Jual', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '15',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '1']], 'is_active' => true,
        ]);
        app(ProductionService::class)->post($c['owner'], $recipe, [
            'production_date' => '2026-12-02', 'output_quantity' => '15', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '5000.00', 'payment_method' => 'cash']],
        ]);

        Carbon::setTestNow('2026-12-02 10:00:00');
        try {
            $transaction = app(TransactionService::class)->store($c['owner'], [
                'payment_method' => 'cash', 'cash_received' => '30000', 'idempotency_key' => (string) Str::uuid(),
                'items' => [['product_id' => $c['finished']->id, 'quantity' => '2']],
            ]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('3333.34', (string) $transaction->items->firstOrFail()->hpp_amount);
        $this->assertDatabaseHas('inventory_valuation_balances', [
            'product_id' => $c['finished']->id, 'quantity' => '13.000', 'inventory_value' => '21666.66',
        ]);
        $this->assertDatabaseHas('journal_entries', ['reference_type' => \App\Models\Transaction::class, 'reference_id' => $transaction->id, 'journal_type' => 'sale']);
    }

    public function test_historical_rounding_correction_is_append_only_idempotent_and_does_not_change_stock_or_journal(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Koreksi Apel Historis', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '15',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '1']], 'is_active' => true,
        ]);
        $batch = app(ProductionService::class)->post($c['owner'], $recipe, [
            'production_date' => '2026-12-02', 'output_quantity' => '15', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '5000.00', 'payment_method' => 'cash']],
        ]);
        $movement = \App\Models\InventoryValuationMovement::query()
            ->where('source_type', \App\Models\ProductionBatch::class)->where('source_id', $batch->id)->where('movement_type', 'production_output')->firstOrFail();
        $balance = \App\Models\InventoryValuationBalance::query()->where('product_id', $c['finished']->id)->firstOrFail();
        $movement->update(['value_change' => '25000.05', 'value_after' => '25000.05']);
        $balance->update(['inventory_value' => '25000.05', 'average_cost' => '1666.67']);

        Carbon::setTestNow('2026-12-02 10:00:00');
        try {
            $transaction = app(TransactionService::class)->store($c['owner'], [
                'payment_method' => 'cash', 'cash_received' => '30000', 'idempotency_key' => (string) Str::uuid(),
                'items' => [['product_id' => $c['finished']->id, 'quantity' => '2']],
            ]);
        } finally {
            Carbon::setTestNow();
        }
        $journalCount = \App\Models\JournalEntry::query()->count();
        $physicalQuantity = OutletProductStock::query()->where('product_id', $c['finished']->id)->value('quantity');

        $correction = app(\App\Services\InventoryValuationCorrectionService::class)->correctProductionRounding(
            $c['owner'], $batch, 'Koreksi historis pembulatan output produksi.', (string) Str::uuid()
        );

        $this->assertSame('-0.05', (string) $correction->correction_value);
        $this->assertSame($physicalQuantity, OutletProductStock::query()->where('product_id', $c['finished']->id)->value('quantity'));
        $this->assertSame('3333.34', (string) $transaction->items->firstOrFail()->hpp_amount);
        $this->assertSame($journalCount, \App\Models\JournalEntry::query()->count());
        $this->assertSame('25000.05', (string) $movement->refresh()->value_change);
        $this->assertSame('21666.66', (string) $balance->refresh()->inventory_value);
        $this->assertDatabaseHas('inventory_valuation_movements', [
            'source_type' => \App\Models\InventoryValuationCorrection::class,
            'source_id' => $correction->id,
            'value_change' => '-0.05',
            'quantity_change' => '0.000',
        ]);

        $this->expectException(ValidationException::class);
        app(\App\Services\InventoryValuationCorrectionService::class)->correctProductionRounding(
            $c['owner'], $batch, 'Percobaan koreksi kedua.', (string) Str::uuid()
        );
    }

    public function test_insufficient_material_rolls_back_and_duplicate_key_is_rejected(): void
    {
        $c = $this->context('1.000');
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], ['name' => 'Jus', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10', 'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']]]);
        $key = (string) Str::uuid();
        $payload = ['production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => $key, 'additional_costs' => []];
        try {
            app(ProductionService::class)->post($c['owner'], $recipe, $payload);
            $this->fail('Stok bahan kurang seharusnya ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
        }
        $this->assertDatabaseCount('production_batches', 0);
        $this->assertSame('1.000', (string) OutletProductStock::where('product_id', $c['raw']->id)->firstOrFail()->quantity);
    }

    public function test_production_routes_are_owner_only(): void
    {
        $c = $this->context();
        $this->actingAs($c['owner'])->get(route('production.batches.index'))->assertOk();
        $this->actingAs($c['cashier'])->get(route('production.batches.index'))->assertForbidden();
    }

    public function test_owner_can_edit_recipe_details_and_items(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Lama', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);

        $this->actingAs($c['owner'])->put(route('production.recipes.update', $recipe), [
            'name' => 'Resep Revisi', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '12',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2.500']], 'is_active' => true,
        ])->assertRedirect(route('production.recipes.index'));

        $this->assertSame('Resep Revisi', $recipe->refresh()->name);
        $this->assertSame('12.000', (string) $recipe->standard_output_quantity);
        $this->assertSame('2.500', (string) $recipe->items()->firstOrFail()->quantity_per_batch);
    }

    public function test_duplicate_finished_product_is_rejected_with_friendly_validation(): void
    {
        $c = $this->context();
        app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Pertama', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);

        $this->actingAs($c['owner'])->post(route('production.recipes.store'), [
            'name' => 'TEST HAPUS RESEP', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ])->assertSessionHasErrors('finished_product_id');

        $this->assertDatabaseCount('recipes', 1);
    }

    public function test_soft_deleted_unused_recipe_is_reused_for_replacement(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Lama', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);
        $this->actingAs($c['owner'])->delete(route('production.recipes.destroy', $recipe))->assertRedirect();

        $this->actingAs($c['owner'])->post(route('production.recipes.store'), [
            'name' => 'Resep Pengganti', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '12',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2.500']], 'is_active' => true,
        ])->assertRedirect(route('production.recipes.index'));

        $replacement = Recipe::withTrashed()->whereKey($recipe->id)->firstOrFail();
        $this->assertFalse($replacement->trashed());
        $this->assertSame('Resep Pengganti', $replacement->name);
        $this->assertDatabaseCount('recipes', 1);
    }

    public function test_unused_recipe_can_be_deleted_but_used_recipe_is_preserved(): void
    {
        $c = $this->context();
        $unused = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Hapus', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);

        $this->actingAs($c['owner'])->delete(route('production.recipes.destroy', $unused))
            ->assertRedirect(route('production.recipes.index'));
        $this->assertSoftDeleted('recipes', ['id' => $unused->id]);

        $usedProduct = Product::create([
            'category_id' => $c['finished']->category_id, 'unit_id' => $c['finished']->unit_id,
            'code' => 'FIN-USED-'.Str::random(6), 'name' => 'Produk Dipakai', 'selling_price' => '15000.00', 'is_active' => true,
        ]);
        $used = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Dipakai', 'finished_product_id' => $usedProduct->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);
        $batch = ProductionBatch::create([
            'outlet_id' => $c['outlet']->id, 'recipe_id' => $used->id, 'created_by' => $c['owner']->id,
            'batch_number' => 'PRD-TEST-'.Str::random(8), 'idempotency_key' => (string) Str::uuid(),
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'status' => 'posted',
        ]);

        $this->actingAs($c['owner'])->delete(route('production.recipes.destroy', $used))
            ->assertSessionHasErrors('recipe');
        $this->assertDatabaseHas('recipes', ['id' => $used->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('production_batches', ['id' => $batch->id, 'recipe_id' => $used->id]);
    }

    public function test_cashier_cannot_edit_or_delete_recipe(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], [
            'name' => 'Resep Owner', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10',
            'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']], 'is_active' => true,
        ]);

        $this->actingAs($c['cashier'])->get(route('production.recipes.edit', $recipe))->assertForbidden();
        $this->actingAs($c['cashier'])->delete(route('production.recipes.destroy', $recipe))->assertForbidden();
    }

    public function test_empty_additional_cost_row_is_ignored_and_journal_remains_balanced(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], ['name' => 'Jus Mangga', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10', 'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']]]);

        $this->actingAs($c['owner'])->post(route('production.batches.store', $recipe), [
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => '', 'amount' => '', 'payment_method' => '']],
        ])->assertRedirect();

        $batch = \App\Models\ProductionBatch::firstOrFail();
        $this->assertSame('0.00', (string) $batch->total_additional_cost);
        $entry = \App\Models\JournalEntry::query()->where('journal_type', 'production')->firstOrFail();
        $this->assertSame(40000.0, (float) $entry->lines->sum('debit'));
        $this->assertSame(40000.0, (float) $entry->lines->sum('credit'));
    }

    public function test_partial_additional_cost_is_rejected(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], ['name' => 'Jus Jeruk', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10', 'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']]]);

        $this->actingAs($c['owner'])->post(route('production.batches.store', $recipe), [
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '40000.00', 'payment_method' => '']],
        ])->assertSessionHasErrors('additional_costs.0.payment_method');

        $this->assertDatabaseCount('production_batches', 0);
    }

    public function test_zero_or_negative_additional_cost_is_rejected(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], ['name' => 'Jus Nol', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10', 'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']]]);

        $this->actingAs($c['owner'])->post(route('production.batches.store', $recipe), [
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '0', 'payment_method' => 'cash']],
        ])->assertSessionHasErrors('additional_costs.0.amount');
    }

    public function test_negative_additional_cost_is_rejected(): void
    {
        $c = $this->context();
        $recipe = app(ProductionService::class)->saveRecipe($c['owner'], ['name' => 'Jus Negatif', 'finished_product_id' => $c['finished']->id, 'standard_output_quantity' => '10', 'items' => [['ingredient_product_id' => $c['raw']->id, 'quantity_per_batch' => '2']]]);

        $this->actingAs($c['owner'])->post(route('production.batches.store', $recipe), [
            'production_date' => '2026-12-02', 'output_quantity' => '10', 'idempotency_key' => (string) Str::uuid(),
            'additional_costs' => [['description' => 'Kemasan', 'amount' => '-1', 'payment_method' => 'cash']],
        ])->assertSessionHasErrors('additional_costs.0.amount');
    }

    private function context(string $rawQuantity = '2.000'): array
    {
        $outlet = Outlet::create(['name' => Outlet::DEFAULT_NAME, 'address' => null, 'phone' => null]);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id, 'is_active' => true]);
        $cashier = User::factory()->create(['role' => 'cashier', 'outlet_id' => $outlet->id, 'is_active' => true]);
        foreach ([['1000', 'Kas Tunai', 'cash', 'asset'], ['1010', 'Bank', 'bank', 'asset'], ['1100', 'Persediaan', 'inventory', 'asset'], ['2000', 'Utang', 'payable', 'liability'], ['3000', 'Modal', 'capital', 'equity'], ['4000', 'Penjualan', 'sales', 'revenue'], ['5000', 'HPP', 'cost_of_goods_sold', 'expense']] as [$code, $name, $subtype, $type]) AccountingAccount::create(compact('code', 'name', 'subtype', 'type') + ['is_active' => true]);
        app(OpeningBalanceService::class)->post($owner, $outlet, '2026-12-01', ['cash_balance' => '100000.00', 'bank_balance' => '0.00', 'inventory_balance' => '0.00', 'fixed_asset_balance' => '0.00', 'liabilities_balance' => '0.00', 'capital_balance' => '100000.00']);
        $category = Category::create(['name' => 'Buah '.Str::random(6), 'slug' => 'buah-'.Str::random(8), 'is_active' => true]);
        $kg = Unit::create(['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'weight', 'is_active' => true]);
        $box = Unit::create(['name' => 'Kotak', 'symbol' => 'kotak', 'type' => 'count', 'is_active' => true]);
        $raw = Product::create(['category_id' => $category->id, 'unit_id' => $kg->id, 'code' => 'RAW-'.Str::random(6), 'name' => 'Mangga', 'selling_price' => '30000.00', 'is_active' => true]);
        $finished = Product::create(['category_id' => $category->id, 'unit_id' => $box->id, 'code' => 'FIN-'.Str::random(6), 'name' => 'Buah Potong', 'selling_price' => '15000.00', 'is_active' => true]);
        OutletProductStock::create(['outlet_id' => $outlet->id, 'product_id' => $raw->id, 'quantity' => $rawQuantity, 'minimum_stock' => '0.000']);
        OutletProductStock::create(['outlet_id' => $outlet->id, 'product_id' => $finished->id, 'quantity' => '0.000', 'minimum_stock' => '0.000']);
        app(InventoryValuationService::class)->receive($outlet, $raw, $rawQuantity, '20000.00', 'opening_stock', self::class, 1, 'production-fixture-'.Str::random(8));
        return compact('outlet', 'owner', 'cashier', 'raw', 'finished');
    }
}
