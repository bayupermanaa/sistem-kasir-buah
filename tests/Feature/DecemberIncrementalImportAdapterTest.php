<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\Unit;
use App\Services\DecemberIncrementalImportAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DecemberIncrementalImportAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_december_workbook_dry_run_is_incremental_and_does_not_use_opening_balance(): void
    {
        $path = 'C:\\backup-sistem-kasir-buah\\Laporan_Transaksi_Teras_Buah_Fatimah_Desember_2026-v6.xlsx';
        if (! is_file($path)) {
            $this->markTestSkipped('Workbook Desember v6 tidak tersedia pada lingkungan test.');
        }

        $outlet = Outlet::create(['name' => 'Outlet Test Desember']);
        $category = Category::create(['name' => 'Buah Segar', 'slug' => 'buah-segar']);
        $unit = Unit::create(['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'weight', 'is_active' => true]);
        foreach (range(1, 22) as $number) {
            $code = sprintf('BRG-%03d', $number);
            $product = Product::create([
                'category_id' => $category->id,
                'unit_id' => $unit->id,
                'code' => $code,
                'name' => $code,
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'is_active' => true,
            ]);
            OutletProductStock::create(['outlet_id' => $outlet->id, 'product_id' => $product->id, 'quantity' => 100, 'minimum_stock' => 0]);
        }

        $plan = app(DecemberIncrementalImportAdapter::class)->plan($path, $outlet, '2026-12-08');

        $this->assertSame(33, $plan['counts']['products']);
        $this->assertSame(11, $plan['counts']['new_products']);
        $this->assertSame(568, $plan['counts']['sales']);
        $this->assertSame(1287, $plan['counts']['details']);
        $this->assertSame(8, count($plan['expenses']['pending']));
        $this->assertSame(23, count($plan['expenses']['skipped']));
        $this->assertSame(252, $plan['counts']['future_events']);
        $this->assertNotEmpty($plan['stock_projection']['negative_details']);
        $this->assertNotEmpty($plan['stock_projection']['negative_details'][0]['code']);
        $this->assertNotEmpty($plan['stock_projection']['negative_details'][0]['source_reference']);
        $this->assertStringContainsString('Saldo awal Excel tidak digunakan', $plan['policy']);
    }
}
