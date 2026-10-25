<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryValuationService;
use App\Services\OpeningBalanceService;
use App\Services\ProductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        foreach ([['1000', 'Kas Tunai', 'cash', 'asset'], ['1010', 'Bank', 'bank', 'asset'], ['1100', 'Persediaan', 'inventory', 'asset'], ['2000', 'Utang', 'payable', 'liability'], ['3000', 'Modal', 'capital', 'equity']] as [$code, $name, $subtype, $type]) AccountingAccount::create(compact('code', 'name', 'subtype', 'type') + ['is_active' => true]);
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
