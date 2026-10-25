<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryValuationBalance;
use App\Models\InventoryValuationMovement;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryValuationService;
use App\Services\StockService;
use App\Services\TransactionService;
use App\Services\TransactionVoidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MovingWeightedAverageIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $purchasePrice = '100.00'): array
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'outlet_id' => $outlet->id,
            'is_active' => true,
        ]);
        $suffix = Str::random(8);
        $category = Category::create(['name' => 'Buah '.$suffix, 'slug' => 'buah-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'MWA-'.$suffix,
            'name' => 'Produk MWA '.$suffix,
            'purchase_price' => $purchasePrice,
            'selling_price' => '200.00',
            'is_active' => true,
        ]);

        return compact('outlet', 'owner', 'product');
    }

    public function test_purchases_update_weighted_average_and_are_idempotent(): void
    {
        $context = $this->context();
        $service = app(StockService::class);

        $service->purchaseStock($context['owner'], $context['outlet'], $context['product'], '1.000', '100.00', '2026-10-22', null, null, null, null, null, 'purchase-key-1');
        $service->purchaseStock($context['owner'], $context['outlet'], $context['product'], '1.000', '200.00', '2026-10-22', null, null, null, null, null, 'purchase-key-2');

        $balance = InventoryValuationBalance::firstOrFail();
        $this->assertSame('2.000', $balance->quantity);
        $this->assertSame('300.00', $balance->inventory_value);
        $this->assertSame('150.00', $balance->average_cost);

        $this->expectException(ValidationException::class);
        $service->purchaseStock($context['owner'], $context['outlet'], $context['product'], '1.000', '300.00', '2026-10-22', null, null, null, null, null, 'purchase-key-2');
        $this->assertDatabaseCount('stock_purchases', 2);
    }

    public function test_sale_stores_cost_snapshot_even_after_product_price_changes(): void
    {
        $context = $this->context();
        app(StockService::class)->purchaseStock($context['owner'], $context['outlet'], $context['product'], '2.000', '100.00', '2026-10-22', null, null, null, null, null, 'purchase-key-sale');

        $transaction = app(TransactionService::class)->store($context['owner'], [
            'payment_method' => 'cash',
            'cash_received' => '100.00',
            'items' => [['product_id' => $context['product']->id, 'weight_grams' => 500]],
        ]);

        $context['product']->update(['purchase_price' => '999.00']);
        $item = $transaction->items()->firstOrFail();

        $this->assertSame('100.00', $item->cost_per_unit);
        $this->assertSame('50.00', $item->hpp_amount);
        $this->assertSame('1.500', InventoryValuationBalance::firstOrFail()->quantity);
        $this->assertSame('150.00', InventoryValuationBalance::firstOrFail()->inventory_value);
    }

    public function test_void_restores_the_original_valuation_and_not_current_product_price(): void
    {
        $context = $this->context();
        app(StockService::class)->purchaseStock($context['owner'], $context['outlet'], $context['product'], '1.000', '100.00', '2026-10-22', null, null, null, null, null, 'purchase-key-void');
        $transaction = app(TransactionService::class)->store($context['owner'], [
            'payment_method' => 'cash',
            'cash_received' => '100.00',
            'items' => [['product_id' => $context['product']->id, 'weight_grams' => 500]],
        ]);
        $context['product']->update(['purchase_price' => '999.00']);

        app(TransactionVoidService::class)->void($context['owner'], $transaction, 'Uji reversal valuasi', (string) Str::uuid());

        $balance = InventoryValuationBalance::firstOrFail();
        $this->assertSame('1.000', $balance->quantity);
        $this->assertSame('100.00', $balance->inventory_value);
        $this->assertSame(1, InventoryValuationMovement::where('movement_type', 'sale')->count());
        $this->assertSame(1, InventoryValuationMovement::where('movement_type', 'sale_void')->count());
    }

    public function test_fractional_sale_ending_at_zero_has_no_value_residual(): void
    {
        $context = $this->context();
        app(StockService::class)->purchaseStock($context['owner'], $context['outlet'], $context['product'], '0.100', '100.00', '2026-10-22', null, null, null, null, null, 'purchase-key-zero');

        app(TransactionService::class)->store($context['owner'], [
            'payment_method' => 'cash',
            'cash_received' => '20.00',
            'items' => [['product_id' => $context['product']->id, 'weight_grams' => 100]],
        ]);

        $balance = InventoryValuationBalance::firstOrFail();
        $this->assertSame('0.000', $balance->quantity);
        $this->assertSame('0.00', $balance->inventory_value);
        $this->assertNull($balance->average_cost);
    }
}
