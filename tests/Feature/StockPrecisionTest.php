<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockPrecisionTest extends TestCase
{
    use RefreshDatabase;

    private function stockContext(bool $active = true): array
    {
        $outlet = Outlet::firstOrCreate(['name' => Outlet::DEFAULT_NAME]);
        $owner = User::factory()->create([
            'role' => 'owner',
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'outlet_id' => $outlet->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
        $suffix = str()->random(8);
        $category = Category::create(['name' => 'Buah '.$suffix, 'slug' => 'buah-'.$suffix, 'is_active' => true]);
        $unit = Unit::create(['name' => 'Kilogram '.$suffix, 'symbol' => 'kg'.$suffix, 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'code' => 'PREC-'.$suffix,
            'name' => 'Produk Presisi '.$suffix,
            'purchase_price' => '10000.00',
            'selling_price' => '15000.00',
            'is_active' => $active,
        ]);
        $stock = OutletProductStock::create([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'quantity' => '1.000',
            'minimum_stock' => '0.300',
        ]);

        return compact('outlet', 'owner', 'cashier', 'product', 'stock');
    }

    public function test_manual_adjustment_requires_active_accounting_before_mutation(): void
    {
        $context = $this->stockContext();

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            app(StockService::class)->adjustStock($context['owner'], $context['outlet'], $context['product'], 'adjustment_out', '0.100', 'Uji presisi', idempotencyKey: (string) Str::uuid());
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('accounting', $exception->errors());
            throw $exception;
        }

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
    }

    public function test_cashier_cannot_adjust_stock_manually(): void
    {
        $context = $this->stockContext();

        $this->actingAs($context['cashier'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_out',
                'quantity' => '0.100',
                'reason' => 'Tidak berwenang',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertForbidden();

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
    }

    public function test_inactive_product_cannot_be_adjusted(): void
    {
        $context = $this->stockContext(false);

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), [
                'type' => 'adjustment_in',
                'quantity' => '0.100',
                'reason' => 'Produk nonaktif',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('product');

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
    }

    public function test_repeated_idempotency_key_does_not_change_stock_twice(): void
    {
        $context = $this->stockContext();
        $key = (string) Str::uuid();
        $payload = [
            'type' => 'adjustment_out',
            'quantity' => '0.100',
            'reason' => 'Koreksi satu kali',
            'idempotency_key' => $key,
        ];

        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), $payload)
            ->assertSessionHasErrors('accounting');
        $this->actingAs($context['owner'])
            ->post(route('stocks.adjust.store', $context['product']), $payload)
            ->assertSessionHasErrors('accounting');

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
    }

    public function test_manual_adjustment_rejects_unavailable_types(): void
    {
        $context = $this->stockContext();

        foreach (['restock', 'processed', 'return_in', 'return_out'] as $type) {
            $this->actingAs($context['owner'])
                ->post(route('stocks.adjust.store', $context['product']), [
                    'type' => $type,
                    'quantity' => '0.100',
                    'reason' => 'Jenis belum tersedia',
                    'idempotency_key' => (string) Str::uuid(),
                ])
                ->assertSessionHasErrors('type');
        }

        $this->assertSame('1.000', OutletProductStock::firstOrFail()->quantity);
        $this->assertDatabaseCount('stock_histories', 0);
    }
}
