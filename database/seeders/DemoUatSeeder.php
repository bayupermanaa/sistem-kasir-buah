<?php

namespace Database\Seeders;

use App\Models\AccountingAccount;
use App\Models\AccountingSetting;
use App\Models\Category;
use App\Models\InventoryValuationMovement;
use App\Models\Outlet;
use App\Models\OutletProductStock;
use App\Models\Product;
use App\Models\StockHistory;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccountingLedgerService;
use App\Services\InventoryValuationService;
use App\Services\OpeningBalanceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

class DemoUatSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(AccountingAccountSeeder::class);

        $outlet = Outlet::updateOrCreate(['name' => Outlet::DEFAULT_NAME], [
            'address' => 'Lingkungan Demo UAT',
            'phone' => null,
        ]);
        $owner = User::updateOrCreate(['username' => 'demo-owner'], [
            'name' => 'Owner Demo UAT', 'email' => 'demo-owner@terasfatimah.test', 'role' => 'owner',
            'outlet_id' => $outlet->id, 'is_active' => true, 'password' => Hash::make('DemoOwner!2026'),
        ]);
        User::updateOrCreate(['username' => 'demo-cashier'], [
            'name' => 'Cashier Demo UAT', 'email' => 'demo-cashier@terasfatimah.test', 'role' => 'cashier',
            'outlet_id' => $outlet->id, 'is_active' => true, 'password' => Hash::make('DemoCashier!2026'),
        ]);

        $category = Category::firstOrCreate(['name' => 'Buah Demo UAT'], ['slug' => 'buah-demo-uat', 'is_active' => true]);
        $unit = Unit::firstOrCreate(['symbol' => 'kg'], ['name' => 'Kilogram', 'is_active' => true]);
        $products = [
            ['code' => 'DEMO-APEL', 'name' => 'Apel Fuji Demo', 'quantity' => '2.000', 'cost' => '30000.00'],
            ['code' => 'DEMO-JERUK', 'name' => 'Jeruk Pontianak Demo', 'quantity' => '3.000', 'cost' => '15000.00'],
            ['code' => 'DEMO-MANGGA', 'name' => 'Mangga Harum Demo', 'quantity' => '1.000', 'cost' => '25000.00'],
        ];

        $setting = AccountingSetting::firstOrCreate(['outlet_id' => $outlet->id], ['cutover_date' => '2026-10-01']);
        foreach ($products as $seed) {
            $product = Product::updateOrCreate(['code' => $seed['code']], [
                'category_id' => $category->id, 'unit_id' => $unit->id, 'name' => $seed['name'],
                'selling_price' => '50000.00', 'purchase_price' => $seed['cost'], 'is_active' => true,
            ]);
            $stock = OutletProductStock::updateOrCreate(
                ['outlet_id' => $outlet->id, 'product_id' => $product->id],
                ['quantity' => $seed['quantity'], 'minimum_stock' => '0.500']
            );
            if (! InventoryValuationMovement::query()->where('outlet_id', $outlet->id)->where('product_id', $product->id)->where('movement_type', 'opening_balance')->exists()) {
                app(InventoryValuationService::class)->recordOpeningBalance(
                    $outlet,
                    $product,
                    $seed['quantity'],
                    $this->multiply($seed['quantity'], $seed['cost']),
                    AccountingSetting::class,
                    $setting->id,
                    'Saldo valuasi demo UAT',
                );
            }
            StockHistory::updateOrCreate([
                'outlet_id' => $outlet->id, 'product_id' => $product->id, 'type' => 'initial_stock',
                'reference_type' => self::class, 'reference_id' => $product->id,
            ], [
                'user_id' => $owner->id, 'idempotency_key' => 'demo-initial-'.$product->id,
                'quantity_before' => '0.000', 'quantity_change' => $seed['quantity'], 'quantity_after' => $seed['quantity'],
                'reason' => 'Stok demo UAT',
            ]);
        }

        if (! \App\Models\JournalEntry::query()->where('outlet_id', $outlet->id)->where('journal_type', 'opening_balance')->exists()) {
            app(OpeningBalanceService::class)->post($owner, $outlet, '2026-10-01', [
                'cash_balance' => '500000.00', 'bank_balance' => '0.00', 'inventory_balance' => '130000.00',
                'fixed_asset_balance' => '0.00', 'liabilities_balance' => '0.00', 'capital_balance' => '630000.00',
            ]);
        }

        $product = Product::where('code', 'DEMO-APEL')->firstOrFail();
        if (! \App\Models\StockOpname::query()->where('outlet_id', $outlet->id)->exists()) {
            $item = \App\Models\StockOpname::create([
                'outlet_id' => $outlet->id, 'opname_date' => '2026-10-20', 'created_by' => $owner->id,
                'status' => 'completed', 'notes' => 'Opname demo untuk UAT koreksi', 'idempotency_key' => 'demo-opname-20261020',
            ]);
            foreach ($products as $seed) {
                $demoProduct = Product::where('code', $seed['code'])->firstOrFail();
                \App\Models\StockOpnameItem::create([
                    'stock_opname_id' => $item->id, 'product_id' => $demoProduct->id,
                    'system_quantity' => $seed['quantity'], 'physical_quantity' => $seed['quantity'], 'difference' => '0.000',
                    'quantity_after_snapshot' => $seed['quantity'], 'inventory_value_after_snapshot' => $this->multiply($seed['quantity'], $seed['cost']),
                    'average_cost_before_snapshot' => $seed['cost'], 'average_cost_after_snapshot' => $seed['cost'],
                    'snapshot_stock_history_id' => StockHistory::where('product_id', $demoProduct->id)->latest('id')->value('id'),
                    'snapshot_inventory_valuation_movement_id' => null,
                ]);
            }
        }
    }

    private function multiply(string $quantity, string $cost): string
    {
        return number_format(((float) $quantity) * ((float) $cost), 2, '.', '');
    }
}
