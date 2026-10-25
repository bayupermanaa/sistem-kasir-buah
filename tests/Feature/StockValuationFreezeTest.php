<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockValuationFreezeTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjustment_requires_active_accounting_without_side_effects(): void
    {
        [$owner, $product, $stock] = $this->context();

        $this->actingAs($owner)
            ->post(route('stocks.adjust.store', $product), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Uji freeze',
                'idempotency_key' => (string) str()->uuid(),
            ])
            ->assertSessionHasErrors('accounting');

        $this->assertSame('1.000', $stock->refresh()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_stock_opname_posting_is_rejected_without_active_accounting(): void
    {
        [$owner, $product, $stock] = $this->context();

        $this->actingAs($owner)
            ->post(route('stock.opnames.store'), [
                'opname_date' => now()->toDateString(),
                'items' => [[
                    'product_id' => $product->id,
                    'physical_quantity' => '0.500',
                ]],
            ])
            ->assertSessionHasErrors('accounting');

        $this->assertSame('1.000', $stock->refresh()->quantity);
        $this->assertDatabaseCount('stock_opnames', 0);
        $this->assertDatabaseCount('stock_histories', 0);
        $this->assertDatabaseCount('inventory_valuation_movements', 0);
    }

    public function test_read_only_stock_pages_remain_available(): void
    {
        [$owner] = $this->context();

        $this->actingAs($owner)->get(route('products.index'))->assertOk();
        $this->actingAs($owner)->get(route('stock.histories.index'))->assertOk();
        $this->actingAs($owner)->get(route('stock.opnames.index'))->assertOk();
    }

    private function context(): array
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);
        $owner = User::factory()->create(['role' => 'owner', 'outlet_id' => $outlet->id, 'is_active' => true]);
        $suffix = str()->random(8);
        $category = Category::create(['name' => 'Kategori '.$suffix, 'slug' => 'kategori-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'FREEZE-'.$suffix,
            'name' => 'Produk Freeze '.$suffix,
            'purchase_price' => '10000.00',
            'selling_price' => '15000.00',
            'is_active' => true,
        ]);
        $stock = OutletProductStock::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => '1.000',
            'minimum_stock' => '0.000',
        ]);

        return [$owner, $product, $stock];
    }
}
